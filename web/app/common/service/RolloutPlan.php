<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\{Job, Node, User};
use DomainException;
use think\facade\Db;

/** One immutable list per plan. The revision fences stale pages and stale workers. */
final class RolloutPlan
{
    public static function ids(mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input) || !$input || count($input) > 50
            || count(array_filter($input, fn($i) => is_int($i) && $i > 0)) !== count($input)
            || count(array_unique($input)) !== count($input)) {
            throw new DomainException('请选择 1–50 个不重复的自营节点');
        }
        return $input;
    }

    public static function authorized(?User $user): bool
    {
        return $user && (int) $user->status === 1 && !(int) $user->must_change_password
            && in_array($user->role, ['admin', 'superadmin'], true);
    }

    private static function actor(User $user, string $ip): array
    {
        return ['id' => (int) $user->id, 'name' => $user->username, 'ip' => $ip];
    }

    public static function create(string $title, array $ids, array $ports, int $size, User $user, string $ip): int
    {
        if ($title === '' || mb_strlen($title) > 100 || $size < 1 || $size > 10) {
            throw new DomainException('请填写变更名称，每批允许 1–10 台');
        }
        $items = [];
        foreach ($ids as $pos => $id) {
            $node = Node::find($id);
            if (!$node) {
                throw new DomainException("自营节点 #{$id} 不存在");
            }
            $items[$id] = [
                'id' => $id, 'name' => $node->name, 'identity' => RolloutChecks::identity($node),
                'batch' => $pos === 0 ? 1 : intdiv($pos - 1, $size) + 2,
                'base' => (int) $node->config_version, 'after' => $ports, 'status' => 'checking',
                'direction' => 'apply', 'events' => [], 'message' => '等待预检',
            ];
        }
        return self::write(function () use ($items, $ids, $title, $user, $ip): int {
            $ctx = ['order' => $ids, 'queue' => $ids, 'batch' => 0, 'actor' => self::actor($user, $ip)];
            $id = (int) Db::name('rollouts')->insertGetId([
                'title' => $title, 'author' => $user->username, 'created_at' => date('Y-m-d H:i:s'),
                'state' => 'previewing', 'revision' => 0, 'context_json' => '{}',
            ]);
            foreach ($items as $item) {
                Db::name('rollout_nodes')->insert(['plan_id' => $id, 'node_id' => $item['id'], 'record_json' => self::json($item)]);
            }
            self::save(['id' => $id, 'revision' => 0, 'state' => 'previewing', 'ctx' => $ctx]);
            return $id;
        });
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }

    public static function load(int $id): array
    {
        return Db::transaction(function () use ($id) {
            $p = Db::name('rollouts')->find($id);
            if (!$p) {
                throw new DomainException('变更不存在');
            }
            $p['id'] = $id;
            $p['revision'] = (int) $p['revision'];
            $p['ctx'] = json_decode($p['context_json'], true, 512, JSON_THROW_ON_ERROR);
            unset($p['context_json']);
            $raw = Db::name('rollout_nodes')->where('plan_id', $id)->column('record_json', 'node_id');
            foreach ($p['ctx']['order'] as $nodeId) {
                $p['items'][$nodeId] = json_decode($raw[$nodeId], true, 512, JSON_THROW_ON_ERROR);
            }
            return $p;
        });
    }

    public static function view(int $id): array
    {
        $p = self::load($id);
        $ctx = $p['ctx'];
        unset($p['ctx']);
        foreach ($p['items'] as &$item) {
            unset($item['identity']);
        }
        $p['items'] = array_values($p['items']);
        $p['batch'] = $ctx['batch'];
        $p['resumable'] = $ctx['resumable'] ?? false;
        $p['current'] = $ctx['queue'][0] ?? null;
        $p['job_id'] = $ctx['job_id'];
        $p['job_status'] = $ctx['job_id'] ? Job::where('id', $ctx['job_id'])->value('status') : null;
        return $p;
    }

    // Take SQLite's write lock before any ORM schema reads. Only retry lock
    // acquisition, never the callback, the remote request or a commit failure.
    public static function write(callable $fn): mixed
    {
        if (Db::connect()->getConfig('type') !== 'sqlite') {
            return Db::transaction($fn);
        }
        $table = Db::connect()->getConfig('prefix') . 'rollouts';
        Db::connect()->free();
        $locked = false;
        for ($try = 0; ; $try++) {
            try {
                return Db::transaction(function () use ($fn, $table, &$locked) {
                    Db::execute("UPDATE {$table} SET revision = revision WHERE 0");
                    $locked = true;
                    return $fn();
                });
            } catch (\Throwable $e) {
                if ($locked || $try >= 6 || !str_contains($e->getMessage(), 'database is locked')) {
                    throw $e;
                }
                usleep(random_int(10000, 40000) * ($try + 1));
            }
        }
    }

    // Must be called in the transaction that also writes the node receipt or decision.
    public static function save(array $p, array $changed = [], int $delay = 0, bool $reserve = false): void
    {
        // Acquire the write lock before the ORM inspects the job table. With SQLite
        // a deferred read transaction cannot always be upgraded during a heartbeat.
        $table = Db::connect()->getConfig('prefix') . 'rollouts';
        $won = Db::execute("UPDATE {$table} SET revision=revision+1 WHERE id=? AND revision=?", [
            $p['id'], $p['revision'],
        ]);
        if ($won !== 1) {
            throw new DomainException('变更进度已更新，请刷新后确认');
        }
        $ctx = $p['ctx'];
        if (!$reserve) {
            $ctx['job_id'] = in_array($p['state'], ['previewing', 'running', 'rolling_back', 'verifying'], true)
                ? JobService::push('rollout_step', [
                    'plan_id' => $p['id'], 'node_id' => $ctx['queue'][0],
                    'operator_id' => $ctx['actor']['id'], 'operator_name' => $ctx['actor']['name'],
                ], $delay) : null;
        }
        Db::name('rollouts')->where('id', $p['id'])->update([
            'state' => $p['state'], 'context_json' => self::json($ctx),
        ]);
        foreach ($changed as $id) {
            Db::name('rollout_nodes')->where('plan_id', $p['id'])->where('node_id', $id)
                ->update(['record_json' => self::json($p['items'][$id])]);
        }
    }

    public static function event(array &$item, array $actor, string $status, string $message): void
    {
        $item['status'] = $status;
        $item['message'] = $message;
        $item['events'][] = [
            'at' => date('Y-m-d H:i:s'), 'operator' => $actor['name'], 'operator_id' => $actor['id'],
            'direction' => $item['direction'], 'version' => $item['receipt'] ?? null,
            'status' => $status, 'message' => $message,
        ];
    }

    public static function action(int $id, array $data, User $user, string $ip): void
    {
        $p = self::load($id);
        if (($data['revision'] ?? null) !== $p['revision']) {
            throw new DomainException('变更进度已更新，请刷新后确认');
        }
        $ctx = &$p['ctx'];
        $state = $p['state'];
        $actor = self::actor($user, $ip);
        $changed = [];
        $action = $data['action'] ?? '';
        if ($action === 'start' && in_array($state, ['ready', 'waiting'], true)) {
            $ctx['batch']++;
            $ctx['queue'] = [];
            foreach ($p['items'] as $item) {
                if ($item['batch'] === $ctx['batch'] && $item['status'] === 'pending') {
                    $ctx['queue'][] = $item['id'];
                }
            }
            if (!$ctx['queue']) {
                throw new DomainException('没有可执行的批次');
            }
            $p['state'] = 'running';
        } elseif ($action === 'rollback' && in_array($state, ['completed', 'waiting', 'paused', 'rollback_done'], true)) {
            if (($p['items'][$ctx['queue'][0] ?? 0]['status'] ?? '') === 'uncertain') {
                throw new DomainException('当前节点结果未知，请先复核后再发起回滚');
            }
            $ctx['queue'] = self::ids($data['node_ids'] ?? null);
            foreach ($ctx['queue'] as $key) {
                $item = $p['items'][$key] ?? null;
                if (!$item || $item['direction'] !== 'apply' || !in_array($item['status'], ['applied', 'probe_failed'], true)) {
                    throw new DomainException('只能回滚本计划已确认生效且尚未回滚的节点');
                }
            }
            $p['state'] = 'rolling_back';
        } elseif (in_array($action, ['accept', 'reject'], true) && $state === 'manual') {
            $key = $ctx['queue'][0];
            $note = is_string($data['note'] ?? null) ? trim($data['note']) : '';
            if ($note === '' || mb_strlen($note) > 240 || ($data['node_id'] ?? null) !== $key) {
                throw new DomainException('请核对节点并填写 1–240 字的验收记录');
            }
            $ok = $action === 'accept';
            self::event($p['items'][$key], $actor, $ok ? 'verifying' : 'probe_failed', ($ok ? '人工通过，复核运行版本。' : '人工拒绝。') . $note);
            $changed[] = $key;
            $ctx['accepted'] = $ok;
            $p['state'] = $ok ? 'verifying' : 'paused';
        } elseif ($action === 'recheck' && $state === 'paused' && isset($ctx['queue'][0])) {
            $key = $ctx['queue'][0];
            if (!in_array($p['items'][$key]['status'], ['uncertain', 'probe_failed'], true)) {
                throw new DomainException('该节点不可复核，请重新创建计划');
            }
            $ctx['accepted'] = false;
            $ctx['recheck'] = true;
            $p['state'] = 'verifying';
        } elseif ($action === 'resume' && $state === 'paused' && !empty($ctx['resumable'])) {
            $p['state'] = $ctx['mode'];
        } elseif ($action === 'recover' && $ctx['job_id'] && Job::where('id', $ctx['job_id'])->value('status') === 'failed') {
            // A job that acquired a receipt always resumes with a read, never a send.
            $p['state'] = $state;
        } else {
            throw new DomainException('当前状态不允许此操作');
        }
        if (in_array($p['state'], ['running', 'rolling_back'], true)) {
            $ctx['mode'] = $p['state'];
            $ctx['accepted'] = $ctx['recheck'] = $ctx['resumable'] = false;
        }
        $ctx['actor'] = $actor;
        self::write(fn() => self::save($p, $changed));
    }
}
