<?php
declare(strict_types=1);

namespace app\common\job;

use app\common\model\Job as JobModel;
use app\common\model\PublicNode as PublicNodeModel;
use app\common\service\AutoAuditService;

/**
 * 单节点 AI 自动审核任务
 * payload: {node_id: int, operator_id?: int, operator_name?: string}
 */
class PublicNodeAutoAudit implements JobHandler
{
    public static function type(): string
    {
        return 'public_node_auto_audit';
    }

    public function handle(array $payload, JobModel $job): array
    {
        $node = PublicNodeModel::find((int) ($payload['node_id'] ?? 0));
        if (!$node) {
            return ['status' => 'skipped', 'error' => '节点不存在或已删除'];
        }
        if (!\app\common\service\PublicReview::pending($node)) {
            return [
                'status' => 'skipped',
                'error'  => '节点当前状态为 ' . $node->audit_status . '，无需自动审核',
            ];
        }

        $operatorId   = isset($payload['operator_id']) ? (int) $payload['operator_id'] : null;
        $operatorName = (string) ($payload['operator_name'] ?? 'system');

        return (new AutoAuditService())->auditOne($node, $operatorId, $operatorName);
    }
}
