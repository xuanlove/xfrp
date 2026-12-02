<?php
declare(strict_types=1);

namespace app\common\job;

use app\common\model\Job as JobModel;
use app\common\model\PublicNode as PublicNodeModel;
use app\common\service\NotifyService;
use app\common\service\JobService;

/**
 * 审核结果通知任务（邮件 / Webhook）
 * payload: {node_id: int, result: approved|rejected, remark: string}
 */
class NotifyAuditResult implements JobHandler
{
    public static function type(): string
    {
        return 'notify_audit_result';
    }

    public function handle(array $payload, JobModel $job): array
    {
        $node = PublicNodeModel::withTrashed()->find((int) ($payload['node_id'] ?? 0));
        if (!$node) {
            return ['skipped' => true, 'error' => '节点不存在'];
        }

        if (!JobService::beginNotification($job)) {
            return ['skipped' => true, 'delivery' => 'uncertain'];
        }

        return (new NotifyService())->notifyAuditResult(
            $node,
            (string) ($payload['result'] ?? ''),
            (string) ($payload['remark'] ?? '')
        );
    }
}
