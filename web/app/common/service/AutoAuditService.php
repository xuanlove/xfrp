<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\PublicNode as PublicNodeModel;
use app\common\job\NotifyAuditResult;
use think\facade\Db;

/**
 * 公共节点自动审核服务
 * 统一承载"AI 审核 + 策略决策 + 应用结论 + 通知 + 审计日志"链路，
 * 供管理接口（单节点）、批量任务（队列）与定时命令共用。
 */
class AutoAuditService
{
    /**
     * 对单个节点执行自动审核
     * @param int|null    $operatorId   操作者用户ID（null = 系统定时任务）
     * @param string      $operatorName 操作者用户名
     * @return array {id, name, status: approved/rejected/skipped/failed, action, error}
     */
    public function auditOne(PublicNodeModel $node, ?int $operatorId = null, string $operatorName = 'system'): array
    {
        $item = [
            'id'     => (int) $node->id,
            'name'   => (string) $node->name,
            'status' => 'skipped',
            'action' => null,
            'error'  => null,
        ];

        $service  = new AiAuditService();
        $strategy = (new SettingService())->getAiStrategy();

        try {
            $result = $service->audit($node);
        } catch (\Throwable $e) {
            $item['status'] = 'failed';
            $item['error']  = $e->getMessage();
            return $item;
        }

        if (!($result['enabled'] ?? false)) {
            $item['status'] = 'failed';
            $item['error']  = $result['message'] ?? 'AI 审核未开启';
            return $item;
        }
        if (isset($result['error'])) {
            $item['status'] = 'failed';
            $item['error']  = $result['error'];
            return $item;
        }

        $action = $service->decideAutoAction($result, $strategy);
        if ($action === null) {
            return $item; // skipped：策略不满足自动处理条件
        }

        $remark    = (string) ($result['ai']['reason'] ?? ($action === 'approve' ? 'AI 自动审核通过' : 'AI 自动审核拒绝'));
        $newStatus = $action === 'approve' ? 'approved' : 'rejected';

        $jobId = Db::transaction(function () use ($node, $newStatus, $remark, $operatorId): ?int {
            $updated = PublicNodeModel::where('id', $node->id)->where('audit_status', 'pending')->update([
                'audit_status' => $newStatus,
                'audit_remark' => $remark,
                'audited_by' => $operatorId,
                'audited_at' => date('Y-m-d H:i:s'),
                'is_visible' => $newStatus === 'approved' ? 1 : 0,
            ]);
            if ($updated !== 1) {
                return null;
            }
            return JobService::push(NotifyAuditResult::type(), [
                'node_id' => (int) $node->id,
                'result' => $newStatus,
                'remark' => $remark,
            ]);
        });
        if ($jobId === null) {
            return $item;
        }

        AuditLogger::log('public_node', 'ai_auto_audit', [
            'user_id'     => $operatorId,
            'user_name'   => $operatorName,
            'target_type' => 'public_node',
            'target_id'   => (string) $node->id,
            'description' => 'AI 自动审核公共节点：' . $node->name,
            'detail'      => [
                'frp_type'   => $node->frp_type ?? 'frp',
                'action'     => $action,
                'new_status' => $newStatus,
                'notification_job_id' => $jobId,
            ],
        ]);

        $item['status'] = $newStatus;
        $item['action'] = $action;

        return $item;
    }

    /**
     * 审核全部待审核（pending）节点
     * @param callable|null $onProgress 每完成一个节点回调 fn(array $summary, array $item)
     * @return array {total, approved, rejected, skipped, failed, items}
     */
    public function auditAllPending(?int $operatorId = null, string $operatorName = 'system', ?callable $onProgress = null): array
    {
        $nodes = PublicNodeModel::where('audit_status', 'pending')->order('id', 'asc')->select();

        $summary = [
            'total'    => count($nodes),
            'approved' => 0,
            'rejected' => 0,
            'skipped'  => 0,
            'failed'   => 0,
            'items'    => [],
        ];

        foreach ($nodes as $node) {
            $item = $this->auditOne($node, $operatorId, $operatorName);

            $summary[$item['status']]++;
            $summary['items'][] = $item;

            if ($onProgress !== null) {
                $onProgress($summary, $item);
            }
        }

        return $summary;
    }
}
