<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\job\DashboardTokenRefreshBatch;
use app\common\job\JobHandler;
use app\common\job\NodeHealthCheckBatch;
use app\common\job\NotifyAuditResult;
use app\common\job\PublicNodeAutoAudit;
use app\common\job\PublicNodeAutoAuditBatch;
use app\common\job\PublicNodeHealthCheckBatch;
use app\common\model\Job as JobModel;

/**
 * 异步任务队列服务（数据库驱动）
 *
 * 用法：
 *   $jobId = JobService::push(PublicNodeAutoAuditBatch::type(), ['operator_id' => 1]);
 *   由 php think xfrp:queue-work 常驻消费，也可在请求内调用 runNext() 同步消化。
 *
 * 特性：
 *   - 失败自动重试（attempts < max_attempts），线性退避 60s * attempts
 *   - processing 超时（>30 分钟）的任务可被重新认领
 */
class JobService
{
    /** 任务类型 => 处理器映射 */
    public const HANDLERS = [
        'rollout_step' => \app\common\job\RolloutStep::class,
        'node_recheck' => \app\common\job\NodeRecheck::class,
        'public_node_recheck' => \app\common\job\PublicNodeRecheck::class,
        'public_node_auto_audit_batch'  => PublicNodeAutoAuditBatch::class,
        'public_node_auto_audit'        => PublicNodeAutoAudit::class,
        'notify_audit_result'           => NotifyAuditResult::class, // pre-upgrade jobs
        'notification_delivery'         => \app\common\job\NotificationDelivery::class,
        'node_health_check_batch'       => NodeHealthCheckBatch::class,
        'public_node_health_check_batch'=> PublicNodeHealthCheckBatch::class,
        'dashboard_token_refresh_batch' => DashboardTokenRefreshBatch::class,
    ];

    /** processing 状态超时（秒），超时可被重新认领 */
    protected const RESERVE_TIMEOUT = 1800;

    /** 任务执行默认超时（秒），处理器可通过 timeoutSeconds() 方法覆盖 */
    public const DEFAULT_JOB_TIMEOUT = 300;

    /** @var \WeakMap<JobModel, int>|null */
    private static ?\WeakMap $deadlines = null;

    /**
     * 入队
     * @return int 任务ID
     */
    public static function push(string $type, array $payload = [], int $delaySeconds = 0, string $queue = 'default', ?string $recheckKey = null): int
    {
        if (!isset(self::HANDLERS[$type])) {
            throw new \InvalidArgumentException("未注册的任务类型: {$type}");
        }

        $job = JobModel::create([
            'queue'        => $queue,
            'type'         => $type,
            'payload'      => json_encode($payload, JSON_UNESCAPED_UNICODE),
            'status'       => 'pending',
            'attempts'     => 0,
            'max_attempts' => $recheckKey === null ? 3 : 1,
            ...($recheckKey !== null ? ['recheck_key' => $recheckKey] : []),
            'available_at' => date('Y-m-d H:i:s', time() + max(0, $delaySeconds)),
        ]);

        return (int) $job->id;
    }

    /**
     * 取出一条可执行任务并标记 processing（事务内锁行，原子认领）
     */
    public function reserve(?string $queue = null): ?JobModel
    {
        $now = date('Y-m-d H:i:s');
        $expired = date('Y-m-d H:i:s', time() - self::RESERVE_TIMEOUT);
        $base = static function () use ($queue) {
            $query = JobModel::where([]);
            if ($queue !== null) {
                $query->where('queue', $queue);
            }
            return $query;
        };

        $base()->where('status', 'processing')->where('reserved_at', '<', $expired)
            ->whereColumn('attempts', '>=', 'max_attempts')
            ->update(['status' => 'failed', 'finished_at' => $now, 'error' => '任务租约过期且已达最大尝试次数']);

        // Recover expired leases ahead of newly queued work, even when the queue stays busy.
        $job = $base()->where('status', 'processing')->where('reserved_at', '<', $expired)
            ->whereColumn('attempts', '<', 'max_attempts')->order('reserved_at', 'asc')->order('id', 'asc')->find();
        if (!$job) {
            $job = $base()->where('status', 'pending')->whereColumn('attempts', '<', 'max_attempts')
                ->where(static function ($query) use ($now): void {
                    $query->whereNull('available_at')->whereOr('available_at', '<=', $now);
                })->order('id', 'asc')->find();
        }
        if (!$job) {
            return null;
        }

        $claim = JobModel::where('id', $job->id)->where('status', $job->status)->where('attempts', $job->attempts);
        if ($job->status === 'processing') {
            $claim->where('reserved_at', '<', $expired);
        }
        $changes = ['status' => 'processing', 'reserved_at' => $now, 'attempts' => $job->attempts + 1];
        if ($claim->update($changes) !== 1) {
            return null;
        }
        $job->setAttrs($changes);
        return $job;
    }

    /**
     * 执行一条任务（取件 -> 运行 -> 完成/失败）
     * @return array|null 执行报告，null = 队列空闲
     */
    public function runNext(?string $queue = null): ?array
    {
        $job = $this->reserve($queue);
        if (!$job) {
            return null;
        }

        $report = [
            'id'      => $job->id,
            'type'    => $job->type,
            'status'  => 'completed',
            'result'  => null,
        ];

        try {
            $handlerClass = self::HANDLERS[$job->type] ?? null;
            if ($handlerClass === null) {
                throw new \RuntimeException('未注册的任务类型: ' . $job->type);
            }
            /** @var JobHandler $handler */
            $handler = new $handlerClass();
            $result  = $this->runWithTimeout($handler, $job);
            $report['result'] = $result;

            if (!$this->finishJob($job, [
                'status'      => 'completed',
                'result'      => json_encode($result, JSON_UNESCAPED_UNICODE),
                'error'       => null,
                'finished_at' => date('Y-m-d H:i:s'),
            ])) {
                $report['status'] = 'lease_lost';
            }
        } catch (\Throwable $e) {
            $report['status'] = $this->fail($job, $e->getMessage())
                ? ($job->status === 'failed' ? 'failed' : 'retry')
                : 'lease_lost';
            $report['error']  = $e->getMessage();
        }

        return $report;
    }

    /**
     * 带执行超时保护地运行任务处理器
     *
     * 批量任务（如批量巡检）逐节点发起网络调用，单次调用虽有 curl 超时，
     * 但节点数多时累计耗时可远超预期，卡死的 Worker 会一直占用任务。
     * 此处用 pcntl_alarm 兜底：超时抛 RuntimeException，走既有
     * fail()/重试路径（Windows 无 pcntl，无法硬中断，依赖各服务
     * 自身的网络超时，进程级保护由 RESERVE_TIMEOUT 认领回收兜底）。
     */
    protected function runWithTimeout(JobHandler $handler, JobModel $job): array
    {
        $timeout = self::DEFAULT_JOB_TIMEOUT;
        if (method_exists($handler, 'timeoutSeconds')) {
            $timeout = max(30, (int) $handler->timeoutSeconds());
        }

        self::$deadlines ??= new \WeakMap();
        self::$deadlines[$job] = time() + $timeout;
        $useAlarm = function_exists('pcntl_signal') && function_exists('pcntl_alarm');
        if ($useAlarm) {
            $previousHandler = pcntl_signal_get_handler(SIGALRM);
            $wasAsync = pcntl_async_signals(true);
            pcntl_signal(SIGALRM, static function () use ($timeout): void {
                throw new \RuntimeException("任务执行超时（{$timeout}s）");
            });
            pcntl_alarm($timeout);
        }
        try {
            // A long-lived worker must see the current monitor and notification settings.
            SettingService::flushCache();
            $result = $handler->handle($job->payload, $job);
            self::checkDeadline($job);
            return $result;
        } finally {
            if ($useAlarm) {
                pcntl_alarm(0);
                pcntl_signal(SIGALRM, $previousHandler);
                pcntl_async_signals($wasAsync);
            }
            unset(self::$deadlines[$job]);
        }
    }

    private static function checkDeadline(JobModel $job): void
    {
        if (time() >= (self::$deadlines[$job] ?? PHP_INT_MAX)) {
            throw new \RuntimeException('任务执行超时');
        }
    }

    /**
     * 任务失败：未超最大次数则重回 pending（退避 60s * attempts），否则标记 failed
     */
    protected function fail(JobModel $job, string $error): bool
    {
        if ($job->attempts < $job->max_attempts) {
            return $this->finishJob($job, [
                'status' => 'pending',
                'error' => $error,
                'available_at' => date('Y-m-d H:i:s', time() + 60 * $job->attempts),
                'reserved_at' => null,
            ]);
        }
        return $this->finishJob($job, [
            'status' => 'failed',
            'error' => $error,
            'finished_at' => date('Y-m-d H:i:s'),
        ]);
    }

    protected function finishJob(JobModel $job, array $values): bool
    {
        if (self::lease($job)->update($values) !== 1) {
            return false;
        }
        $job->setAttrs($values);
        return true;
    }

    private static function lease(JobModel $job)
    {
        return JobModel::where('id', $job->id)->where('status', 'processing')->where('attempts', $job->attempts)
            ->where('reserved_at', '>=', date('Y-m-d H:i:s', time() - self::RESERVE_TIMEOUT));
    }

    // Notification delivery uses an at-most-once claim. A worker that dies
    // after claiming delivery leaves an explicit uncertain outcome on retry.
    public static function beginNotification(JobModel $job): bool
    {
        self::checkDeadline($job);
        return self::lease($job)->whereNull('result')
            ->update(['result' => '{"delivery":"started"}']) === 1;
    }

    public static function progress(JobModel $job, array $result): void
    {
        self::checkDeadline($job);
        $changed = self::lease($job)->update([
            'result' => json_encode($result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'reserved_at' => date('Y-m-d H:i:s'),
        ]);
        if ($changed !== 1 && !self::lease($job)->find()) {
            throw new \RuntimeException('任务租约已失效');
        }
    }

    /**
     * 队列统计
     */
    public static function stats(): array
    {
        $rows = JobModel::field('status, COUNT(*) AS total')->group('status')->select()->toArray();
        $stats = ['pending' => 0, 'processing' => 0, 'completed' => 0, 'failed' => 0];
        foreach ($rows as $row) {
            $stats[$row['status']] = (int) $row['total'];
        }
        $stats['lease_expired'] = JobModel::where('status', 'processing')
            ->where('reserved_at', '<', date('Y-m-d H:i:s', time() - self::RESERVE_TIMEOUT))->count();
        return $stats;
    }
}
