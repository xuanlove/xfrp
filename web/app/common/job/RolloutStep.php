<?php
declare(strict_types=1);

namespace app\common\job;

use app\common\model\{Job, Node, NodeConfig, User};
use app\common\service\{ConfigDeployment, JobService, RolloutChecks, RolloutPlan};
use DomainException;

final class RolloutStep implements JobHandler
{
    public static function type(): string
    {
        return 'rollout_step';
    }

    public function handle(array $payload, Job $job): array
    {
        $id = (int) $payload['plan_id'];
        $p = RolloutPlan::load($id);
        $ctx = $p['ctx'];
        if ($ctx['job_id'] !== (int) $job->id) {
            return ['skipped' => 1];
        }
        $key = $ctx['queue'][0];
        $item = &$p['items'][$key];
        $user = User::find($ctx['actor']['id']);
        $node = Node::find($key);
        if (!RolloutPlan::authorized($user)) {
            throw new \RuntimeException('变更权限已失效，请由管理员核实后恢复');
        }
        JobService::progress($job, ['total' => 1]);
        $delay = 0;
        if ($p['state'] === 'previewing') {
            try {
                if (!$node) {
                    throw new DomainException('节点已删除');
                }
                RolloutChecks::check($node, $item, $item['after'], $item['base']);
                RolloutPlan::event($item, $ctx['actor'], 'pending', '预检通过，尚未下发');
            } catch (\Throwable $e) {
                RolloutPlan::event($item, $ctx['actor'], 'blocked', self::reason($e));
            }
            array_shift($p['ctx']['queue']);
            if (!$p['ctx']['queue']) {
                $p['state'] = in_array('blocked', array_column($p['items'], 'status'), true) ? 'blocked' : 'ready';
            }
        } elseif ($p['state'] === 'verifying') {
            $delay = self::verify($p, $key, $node);
        } elseif (in_array($p['state'], ['running', 'rolling_back'], true)) {
            return $this->send($p, $key, $node, $user, $job);
        } else {
            throw new DomainException('当前任务状态无效');
        }
        RolloutPlan::write(fn() => RolloutPlan::save($p, [$key], $delay));
        return ['checked' => 1];
    }

    private static function reason(\Throwable $e): string
    {
        return $e instanceof DomainException ? $e->getMessage() : '无法读取或校验管理数据，请检查 XFrp 接入和凭据';
    }

    private function send(array $p, int $key, ?Node $node, User $user, Job $job): array
    {
        $ctx = $p['ctx'];
        $item = &$p['items'][$key];
        $rollback = $p['state'] === 'rolling_back';
        $base = $rollback ? $item['target'] : $item['base'];
        $ports = $rollback ? $item['before'] : $item['after'];
        $item['direction'] = $rollback ? 'rollback' : 'apply';
        if ($rollback && $node && ((int) $node->config_version > $base
            || (int) NodeConfig::where('node_id', $key)->max('version') > $base)) {
            RolloutPlan::event($item, $ctx['actor'], 'skipped', '已有后续变更，跳过回滚，请人工核实');
            self::advance($p);
            RolloutPlan::write(fn() => RolloutPlan::save($p, [$key]));
            return ['skipped' => 1];
        }
        try {
            if (!$node) {
                throw new DomainException('节点已删除');
            }
            RolloutChecks::check($node, $item, $ports, $base);
            [$client, $secret] = RolloutChecks::endpoint($node);
            $claim = function (Node $locked, int $version) use (&$p, &$item, $ctx, $key, $rollback, $job): void {
                if (RolloutChecks::identity($locked) !== $item['identity']) {
                    throw new DomainException('节点信息已变更');
                }
                JobService::progress($job, ['total' => 1]);
                $item[$rollback ? 'rollback_version' : 'target'] = $version;
                $item['receipt'] = $version;
                $item['sent_at'] = time();
                RolloutPlan::event($item, $ctx['actor'], 'verifying', '已登记版本，等待运行回执和心跳');
                $p['state'] = 'verifying';
                // Same DB transaction as NodeConfig::create. A crash from here on must never trigger a second write.
                RolloutPlan::save($p, [$key], 0, true);
            };
            (new ConfigDeployment())->deploy(
                $node, $user, $ctx['actor']['ip'], $client, $secret, ['allowPorts' => $ports],
                $rollback ? $item['base'] : null, $base, $claim
            );
        } catch (\Throwable $e) {
            $fresh = RolloutPlan::load($p['id']);
            if ($fresh['revision'] !== $p['revision']) {
                // The reservation may have committed before transport or bookkeeping failed.
                return $this->scheduleVerification($fresh, $job);
            }
            RolloutPlan::event($item, $ctx['actor'], 'failed', self::reason($e));
            $p['state'] = 'paused';
            RolloutPlan::write(fn() => RolloutPlan::save($p, [$key]));
            return ['failed' => 1];
        }
        return $this->scheduleVerification(RolloutPlan::load($p['id']), $job);
    }

    private function scheduleVerification(array $p, Job $job): array
    {
        if ($p['state'] !== 'verifying' || $p['ctx']['job_id'] !== (int) $job->id) {
            return ['skipped' => 1];
        }
        RolloutPlan::write(fn() => RolloutPlan::save($p, [], 1));
        return ['checked' => 1];
    }

    private static function verify(array &$p, int $key, ?Node $node): int
    {
        $item = &$p['items'][$key];
        $ctx = &$p['ctx'];
        try {
            if (!$node) {
                throw new DomainException('节点不存在，结果未知');
            }
            $result = RolloutChecks::verify($node, $item);
        } catch (DomainException $e) {
            $p['state'] = 'paused';
            RolloutPlan::event($item, $ctx['actor'], 'uncertain', $e->getMessage());
            return 0;
        } catch (\Throwable $e) {
            $result = 'waiting';
        }
        if ($result === 'waiting') {
            if (!$ctx['recheck'] && time() - $item['sent_at'] < 120) {
                return 3;
            }
            $p['state'] = 'paused';
            RolloutPlan::event($item, $ctx['actor'], 'uncertain', '未确认运行版本或心跳，请复核，禁止重发');
        } elseif ($result === 'failed') {
            $p['state'] = 'paused';
            RolloutPlan::event($item, $ctx['actor'], 'probe_failed', '版本及心跳已确认，受控隧道收发失败');
        } elseif ($result === 'manual' && !$ctx['accepted']) {
            $p['state'] = 'manual';
            RolloutPlan::event($item, $ctx['actor'], 'manual', '版本及心跳已确认，请人工验证业务收发');
        } else {
            RolloutPlan::event($item, $ctx['actor'], $item['direction'] === 'apply' ? 'applied' : 'rolled_back',
                $result === 'manual' ? '人工验收和版本复核通过' : '版本、心跳及受控隧道收发通过');
            self::advance($p);
        }
        return 0;
    }

    private static function advance(array &$p): void
    {
        $ctx = &$p['ctx'];
        $ctx['accepted'] = false;
        array_shift($ctx['queue']);
        if ($ctx['queue']) {
            $ctx['resumable'] = $ctx['recheck'];
            $p['state'] = $ctx['resumable'] ? 'paused' : $ctx['mode'];
        } elseif ($ctx['mode'] === 'rolling_back') {
            $p['state'] = 'rollback_done';
        } else {
            $p['state'] = in_array('pending', array_column($p['items'], 'status'), true) ? 'waiting' : 'completed';
        }
    }
}
