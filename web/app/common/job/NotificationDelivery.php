<?php
declare(strict_types=1);

namespace app\common\job;

use app\common\model\Job;
use app\common\service\{JobService, NotificationLog};

final class NotificationDelivery implements JobHandler
{
    public static function type(): string
    {
        return 'notification_delivery';
    }

    public function handle(array $payload, Job $job): array
    {
        JobService::progress($job, ['attempt_id' => (int) $payload['attempt_id']]);
        return NotificationLog::deliver((int) $payload['attempt_id'], (int) $job->id);
    }
}
