<?php

declare(strict_types=1);

namespace Tests\Unit;

use app\common\model\Job as JobModel;
use app\common\service\JobService;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * JobService 重试逻辑单元测试
 *
 * 通过反射调用 protected fail()（任务失败处理），配合捕获 save() 的
 * 模型替身验证：
 *   - attempts < max_attempts：回 pending + 指数退避 available_at
 *   - attempts >= max_attempts：标记 failed + finished_at
 */
final class JobServiceTest extends TestCase
{
    /**
     * 捕获 save() 调用的 Job 替身（不落库）
     * 参考 think\model\Virtual：覆盖 getFields() 返回 $type 声明的字段，
     * 避免构造/赋值时读取数据库表结构。
     */
    private function makeFakeJob(int $attempts, int $maxAttempts = 3): JobModel
    {
        return new class ([
            'id'           => 999,
            'queue'        => 'default',
            'type'         => 'test_job',
            'payload'      => '{}',
            'status'       => 'processing',
            'attempts'     => $attempts,
            'max_attempts' => $maxAttempts,
        ]) extends JobModel {
            public array $saved = [];

            protected function getFields(?string $field = null)
            {
                $schema = array_merge($this->getOption('schema', []), $this->getOption('type', []));
                return $field ? ($schema[$field] ?? null) : $schema;
            }

            public function getQuery()
            {
                throw new \RuntimeException('fake job: db query not supported');
            }

            public function save(array | object $data = [], $where = [], bool $refresh = false): bool
            {
                if (!empty($data)) {
                    $this->setAttrs((array) $data);
                }
                $this->saved[] = (array) $data;
                return true;
            }
        };
    }

    private function invokeFail(JobService $service, JobModel $job): void
    {
        $method = new ReflectionMethod(JobService::class, 'fail');
        $method->invoke($service, $job, 'boom');
    }

    public function testFailBelowMaxAttemptsRetriesWithBackoff(): void
    {
        $service = new class extends JobService {
            protected function finishJob(JobModel $job, array $values): bool
            {
                return $job->save($values);
            }
        };

        foreach ([1, 2] as $attempts) {
            $job = $this->makeFakeJob($attempts, 3);
            $this->invokeFail($service, $job);

            $this->assertSame('pending', $job->status, "attempts={$attempts} 应回到 pending 重试");
            $this->assertSame('boom', $job->error);
            $this->assertNull($job->reserved_at);

            // 指数退避：60s * attempts
            $wait = strtotime((string) $job->available_at) - time();
            $this->assertGreaterThanOrEqual(60 * $attempts - 2, $wait);
            $this->assertLessThanOrEqual(60 * $attempts + 2, $wait);

            // 未标记 finished
            $this->assertArrayNotHasKey('finished_at', $job->saved[0]);
        }
    }

    public function testFailAtMaxAttemptsMarksFailed(): void
    {
        $service = new class extends JobService {
            protected function finishJob(JobModel $job, array $values): bool
            {
                return $job->save($values);
            }
        };
        $job = $this->makeFakeJob(3, 3);

        $this->invokeFail($service, $job);

        $this->assertSame('failed', $job->status);
        $this->assertSame('boom', $job->error);
        $this->assertNotNull($job->finished_at);
    }

    public function testFailBeyondMaxAttemptsAlsoFailed(): void
    {
        $service = new class extends JobService {
            protected function finishJob(JobModel $job, array $values): bool
            {
                return $job->save($values);
            }
        };
        $job = $this->makeFakeJob(5, 3);

        $this->invokeFail($service, $job);

        $this->assertSame('failed', $job->status);
    }

    /**
     * 退避时间序列：60s → 120s → 180s（线性 60*attempts）
     */
    public function testBackoffGrowsWithAttempts(): void
    {
        $service = new class extends JobService {
            protected function finishJob(JobModel $job, array $values): bool
            {
                return $job->save($values);
            }
        };
        $waits = [];

        foreach ([1, 2, 3] as $attempts) {
            $job = $this->makeFakeJob($attempts, 99);
            $this->invokeFail($service, $job);
            $waits[] = strtotime((string) $job->available_at) - time();
        }

        $this->assertGreaterThan($waits[0], $waits[1]);
        $this->assertGreaterThan($waits[1], $waits[2]);
    }

    public function testRegisteredHandlerTypes(): void
    {
        // HANDLERS 映射的类必须真实存在（防止类型注册与类名漂移）
        foreach (JobService::HANDLERS as $type => $class) {
            $this->assertNotSame('', $type);
            $this->assertTrue(class_exists($class), "处理器类不存在: {$class} (type={$type})");
        }
    }

    public function testReserveOnSQLiteReclaimsExpiredJobWithNewWorkReady(): void
    {
        $queue = 'unit-' . bin2hex(random_bytes(6));
        $service = new JobService();
        self::assertNull($service->reserve($queue));
        try {
            $type = \app\common\job\NodeHealthCheckBatch::type();
            $abandoned = JobService::push($type, [], 0, $queue);
            $exhausted = JobService::push($type, [], 0, $queue);
            $ready = JobService::push($type, [], 0, $queue);
            $past = date('Y-m-d H:i:s', time() - 86400);
            JobModel::where('id', $abandoned)->update(['status' => 'processing', 'reserved_at' => $past, 'attempts' => 1]);
            JobModel::where('id', $exhausted)->update(['status' => 'processing', 'reserved_at' => $past, 'attempts' => 3]);
            self::assertSame(2, JobService::stats()['lease_expired']);

            $reserved = $service->reserve($queue);
            self::assertSame($abandoned, (int) $reserved->id);
            self::assertSame(2, (int) $reserved->attempts);
            self::assertSame('failed', JobModel::findOrFail($exhausted)->status);
            self::assertSame(0, JobService::stats()['lease_expired']);
            self::assertSame($ready, (int) $service->reserve($queue)->id);
        } finally {
            JobModel::where('queue', $queue)->delete();
        }
    }
}
