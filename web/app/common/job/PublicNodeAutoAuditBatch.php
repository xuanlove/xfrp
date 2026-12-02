<?php
declare(strict_types=1);

namespace app\common\job;

use app\common\model\Job as JobModel;
use app\common\service\AutoAuditService;
use app\common\service\JobService;
use app\common\service\SettingService;

/**
 * 批量 AI 自动审核任务
 * payload: {operator_id?: int, operator_name?: string}
 * 运行中通过 JobService::progress 实时写入进度，供前端轮询。
 */
class PublicNodeAutoAuditBatch implements JobHandler
{
    public static function type(): string
    {
        return 'public_node_auto_audit_batch';
    }

    public function handle(array $payload, JobModel $job): array
    {
        $strategy = (new SettingService())->getAiStrategy();
        if (!$strategy['auto_apply']) {
            return [
                'total'   => 0,
                'message' => '自动审核未开启（ai_auto_apply=0），任务跳过',
            ];
        }

        $operatorId   = isset($payload['operator_id']) ? (int) $payload['operator_id'] : null;
        $operatorName = (string) ($payload['operator_name'] ?? 'system');

        return (new AutoAuditService())->auditAllPending($operatorId, $operatorName, function (array $summary) use ($job) {
            JobService::progress($job, $summary);
        });
    }
}
