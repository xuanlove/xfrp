<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\AuditLog as AuditLogModel;
use think\Response;

/**
 * 审计日志控制器
 * 只读查询所有敏感操作记录
 * 仅 superadmin/admin 可访问
 */
class AuditLog extends BaseController
{
    /**
     * 审计日志列表
     * GET /admin/audit-logs
     * 支持 category / action / user_id / target_type / date_from / date_to 筛选
     */
    public function index(): Response
    {
        if (!$this->canViewAuditLogs()) {
            return error('权限不足', 403, null, 403);
        }

        $query = AuditLogModel::order('id', 'desc');

        $category = (string) $this->request->get('category', '');
        if ($category !== '') {
            $query->where('category', $category);
        }

        $action = (string) $this->request->get('action', '');
        if ($action !== '') {
            $query->where('action', $action);
        }

        $userId = $this->request->get('user_id', '');
        if ($userId !== '' && $userId !== null) {
            $query->where('user_id', (int) $userId);
        }

        $targetType = (string) $this->request->get('target_type', '');
        if ($targetType !== '') {
            $query->where('target_type', $targetType);
        }

        $targetId = (string) $this->request->get('target_id', '');
        if ($targetId !== '') {
            $query->where('target_id', $targetId);
        }

        $status = (string) $this->request->get('status', '');
        if ($status !== '') {
            $query->where('status', $status);
        }

        $dateFrom = (string) $this->request->get('date_from', '');
        if ($dateFrom !== '') {
            $query->where('create_time', '>=', $dateFrom);
        }

        $dateTo = (string) $this->request->get('date_to', '');
        if ($dateTo !== '') {
            $query->where('create_time', '<=', $dateTo);
        }

        $pageSize = (int) $this->request->get('pageSize', 20);
        $pageSize = max(1, min(100, $pageSize));

        return paginate($query->paginate($pageSize));
    }

    // ------------------------------------------------------------------
    // 辅助方法
    // ------------------------------------------------------------------

    /**
     * 是否有审计日志查看权限（superadmin / admin）
     */
    protected function canViewAuditLogs(): bool
    {
        $user = $this->request->currentUser;
        return $user && in_array($user->role, ['superadmin', 'admin'], true);
    }
}
