<?php
declare(strict_types=1);

namespace app\common\job;

use app\common\model\Job as JobModel;

/**
 * 异步任务处理器接口
 *
 * 处理器可选实现 timeoutSeconds(): int 声明自身执行超时（秒），
 * 默认 JobService::DEFAULT_JOB_TIMEOUT（300s）；超时由 pcntl_alarm
 * 硬中断（POSIX），Windows 下依赖处理器内部网络调用的自身超时。
 */
interface JobHandler
{
    /**
     * 任务类型标识（入队时使用）
     */
    public static function type(): string;

    /**
     * 执行任务
     * @param array   $payload 任务参数
     * @param JobModel $job     任务记录（可调用 JobService::progress 写进度）
     * @return array 执行结果（存入 jobs.result）
     * @throws \Throwable 执行失败（触发重试）
     */
    public function handle(array $payload, JobModel $job): array;

    /**
     * 执行超时（秒），可选实现，默认 JobService::DEFAULT_JOB_TIMEOUT
     */
    // public function timeoutSeconds(): int;
}
