<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\InviteCode as InviteCodeModel;
use app\common\service\AuditLogger;
use app\common\service\SettingService;
use think\Response;

/**
 * 邀请码管理控制器
 * 仅 superadmin/admin 可访问
 * - 批量生成
 * - 列表查询（支持状态/关键字筛选）
 * - 删除
 * - 批量清理已过期
 */
class InviteCode extends BaseController
{
    /**
     * 邀请码列表
     * GET /admin/invite-codes
     */
    public function index(): Response
    {
        if (!$this->canManage()) {
            return error('权限不足', 403, null, 403);
        }

        $query = InviteCodeModel::order('id', 'desc');

        $status = (string) $this->request->get('status', '');
        if (in_array($status, ['unused', 'used', 'expired'], true)) {
            $query->where('status', $status);
        }

        $keyword = (string) $this->request->get('keyword', '');
        if ($keyword !== '') {
            $query->where('code|remark|created_name', 'like', '%' . $keyword . '%');
        }

        $pageSize = $this->pageSize();
        return paginate($query->paginate($pageSize));
    }

    /**
     * 批量生成邀请码
     * POST /admin/invite-codes/batch
     * 字段：count(1-500), ttl(秒，0=永久), remark?
     */
    public function batch(): Response
    {
        if (!$this->canManage()) {
            return error('权限不足', 403, null, 403);
        }

        // 邀请注册模式才允许生成
        $setting = new SettingService();
        if ($setting->get('register_mode') !== 'invite') {
            return error('当前注册模式非邀请注册，无需生成邀请码', 400);
        }

        $count = (int) $this->request->post('count', 1);
        $ttl   = (int) $this->request->post('ttl', 0);
        $remark= (string) $this->request->post('remark', '');

        if ($count < 1 || $count > 500) {
            return error('生成数量须在 1-500 之间', 400);
        }
        if ($ttl < 0 || $ttl > 31536000) {
            return error('有效期不合法', 400);
        }

        $currentUser = $this->request->currentUser;
        $codes = InviteCodeModel::batchGenerate(
            $count,
            (int) $currentUser->id,
            (string) $currentUser->username,
            $ttl,
            $remark
        );

        AuditLogger::log('invite_code', 'create', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'invite_code',
            'target_id'   => '',
            'description' => "批量生成 {$count} 个邀请码",
            'detail'      => ['count' => $count, 'ttl' => $ttl, 'remark' => $remark],
        ]);

        return success(['codes' => $codes, 'count' => count($codes)], '生成成功');
    }

    /**
     * 删除邀请码
     * DELETE /admin/invite-codes/:id
     */
    public function delete(): Response
    {
        if (!$this->canManage()) {
            return error('权限不足', 403, null, 403);
        }

        $currentUser = $this->request->currentUser;
        $code = InviteCodeModel::find($this->routeId());
        if (!$code) {
            return error('邀请码不存在', 404, null, 404);
        }

        // 已使用的邀请码不允许删除（保留审计链）
        if ($code->status === 'used') {
            return error('已使用的邀请码不可删除', 400);
        }

        $codeValue = $code->code;
        $code->delete();

        AuditLogger::log('invite_code', 'delete', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'invite_code',
            'target_id'   => (string) $code->id,
            'description' => '删除邀请码：' . substr($codeValue, 0, 4) . '****',
        ]);

        return success(null, '已删除');
    }

    /**
     * 批量清理已过期且未使用的邀请码
     * POST /admin/invite-codes/cleanup
     */
    public function cleanup(): Response
    {
        if (!$this->canManage()) {
            return error('权限不足', 403, null, 403);
        }

        // 更新过期状态
        $now = date('Y-m-d H:i:s');
        $updated = InviteCodeModel::where('status', 'unused')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', $now)
            ->update(['status' => 'expired', 'update_time' => $now]);

        $currentUser = $this->request->currentUser;
        if ($updated > 0) {
            AuditLogger::log('invite_code', 'cleanup', [
                'user_id'     => $currentUser->id,
                'user_name'   => $currentUser->username,
                'target_type' => 'invite_code',
                'description' => "标记 {$updated} 个邀请码为已过期",
            ]);
        }

        return success(['updated' => $updated], '已更新 ' . $updated . ' 条');
    }

    // ------------------------------------------------------------------
    // 辅助方法
    // ------------------------------------------------------------------

    protected function canManage(): bool
    {
        $user = $this->request->currentUser;
        return $user && in_array($user->role, ['superadmin', 'admin'], true);
    }

    protected function routeId(): int
    {
        return (int) $this->request->route('id', 0);
    }

    protected function pageSize(): int
    {
        $size = (int) $this->request->get('pageSize', 20);
        return max(1, min(100, $size));
    }
}
