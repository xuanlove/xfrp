<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\User as UserModel;
use app\common\service\AuditLogger;
use think\Response;

/**
 * 用户管理控制器
 * 仅 superadmin/admin 可写；admin 不可管理 superadmin 用户
 */
class User extends BaseController
{
    /**
     * 用户列表
     * GET /admin/users
     * 仅 superadmin/admin 可访问
     */
    public function index(): Response
    {
        if (!$this->canManageUsers()) {
            return error('权限不足', 403, null, 403);
        }

        $query = UserModel::order('id', 'desc');

        $keyword = (string) $this->request->get('keyword', '');
        if ($keyword !== '') {
            $query->where('username|email|nickname', 'like', '%' . $keyword . '%');
        }

        $role = (string) $this->request->get('role', '');
        if ($role !== '') {
            $query->where('role', $role);
        }

        $status = $this->request->get('status', '');
        if ($status !== '' && $status !== null) {
            $query->where('status', (int) $status);
        }

        $pageSize = $this->pageSize();
        return paginate($query->paginate($pageSize));
    }

    /**
     * 创建用户
     * POST /admin/users
     */
    public function create(): Response
    {
        if (!$this->canManageUsers()) {
            return error('权限不足', 403, null, 403);
        }

        $currentUser = $this->request->currentUser;

        $data = $this->request->only([
            'username', 'password', 'email', 'nickname', 'avatar', 'role', 'status',
        ], 'post');

        if (empty($data['username']) || empty($data['password'])) {
            return error('用户名和密码不能为空', 400);
        }
        if (mb_strlen((string) $data['password']) < 6) {
            return error('密码长度不能少于6位', 400);
        }

        // admin 不可创建 superadmin
        $role = (string) ($data['role'] ?? 'viewer');
        if ($currentUser->role === 'admin' && $role === 'superadmin') {
            return error('权限不足，不能创建超级管理员', 403, null, 403);
        }

        if (UserModel::where('username', $data['username'])->find()) {
            return error('用户名已存在', 400);
        }

        $data['role']   = $role;
        $data['status'] = isset($data['status']) ? (int) $data['status'] : 1;

        $user = new UserModel();
        $user->save($data);

        AuditLogger::log('user', 'create', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'user',
            'target_id'   => (string) $user->id,
            'description' => '创建用户：' . $user->username,
            'detail'      => ['username' => $user->username, 'role' => $user->role],
        ]);

        return success(['id' => $user->id], '创建成功');
    }

    /**
     * 用户详情
     * GET /admin/users/:id
     * 仅 superadmin/admin 可访问
     */
    public function read(): Response
    {
        if (!$this->canManageUsers()) {
            return error('权限不足', 403, null, 403);
        }

        $user = UserModel::find($this->routeId());
        if (!$user) {
            return error('用户不存在', 404, null, 404);
        }
        return success($this->userProfile($user));
    }

    /**
     * 更新用户
     * PUT /admin/users/:id
     */
    public function update(): Response
    {
        if (!$this->canManageUsers()) {
            return error('权限不足', 403, null, 403);
        }

        $currentUser = $this->request->currentUser;
        $user = UserModel::find($this->routeId());
        if (!$user) {
            return error('用户不存在', 404, null, 404);
        }

        // admin 不可管理 superadmin 用户
        if ($currentUser->role === 'admin' && $user->role === 'superadmin') {
            return error('权限不足，不能管理超级管理员', 403, null, 403);
        }

        $data = $this->request->only([
            'email', 'nickname', 'avatar', 'role', 'status', 'password',
        ], 'post');

        // 仅 superadmin 可改角色
        if (array_key_exists('role', $data)) {
            if ($currentUser->role !== 'superadmin') {
                unset($data['role']);
            } elseif ($user->id == $currentUser->id && $data['role'] !== 'superadmin') {
                // B3 修复：防止唯一超管自我降级导致系统失去管理入口。
                // 仅当系统中仍存在其他启用状态的 superadmin 时才允许自我降级。
                $otherSuperAdmins = UserModel::where('role', 'superadmin')
                    ->where('id', '<>', $currentUser->id)
                    ->where('status', 1)
                    ->count();
                if ((int) $otherSuperAdmins < 1) {
                    return error('系统至少需要保留一名超级管理员，不能降级自己的角色', 400);
                }
            }
        }

        // 密码为空则不更新
        if (empty($data['password'])) {
            unset($data['password']);
        } elseif (mb_strlen((string) $data['password']) < 6) {
            return error('密码长度不能少于6位', 400);
        }

        if (isset($data['status'])) {
            $data['status'] = (int) $data['status'];
        }
        // B3 修复（同族）：不可禁用自己（否则当前 token 立即失效，同样可能锁死管理入口）
        if (isset($data['status']) && (int) $data['status'] === 0 && $user->id == $currentUser->id) {
            return error('不能禁用当前登录用户', 400);
        }

        if (empty($data)) {
            return error('没有需要更新的字段', 400);
        }

        $user->save($data);

        AuditLogger::log('user', 'update', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'user',
            'target_id'   => (string) $user->id,
            'description' => '更新用户：' . $user->username,
            'detail'      => array_keys($data),
        ]);

        return success($this->userProfile($user), '更新成功');
    }

    /**
     * 删除用户（软处理：置 status=0 禁用，不删数据）
     * DELETE /admin/users/:id
     */
    public function delete(): Response
    {
        if (!$this->canManageUsers()) {
            return error('权限不足', 403, null, 403);
        }

        $currentUser = $this->request->currentUser;
        $user = UserModel::find($this->routeId());
        if (!$user) {
            return error('用户不存在', 404, null, 404);
        }

        // 不可删除自己
        if ($user->id == $currentUser->id) {
            return error('不能删除当前登录用户', 400);
        }

        // admin 不可管理 superadmin
        if ($currentUser->role === 'admin' && $user->role === 'superadmin') {
            return error('权限不足，不能管理超级管理员', 403, null, 403);
        }

        // 软删除：禁用账号
        $user->save(['status' => 0]);

        AuditLogger::log('user', 'delete', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'user',
            'target_id'   => (string) $user->id,
            'description' => '禁用用户：' . $user->username,
        ]);

        return success(null, '已禁用');
    }

    // ------------------------------------------------------------------
    // 辅助方法
    // ------------------------------------------------------------------

    /**
     * 是否有用户管理权限（superadmin / admin）
     */
    protected function canManageUsers(): bool
    {
        $user = $this->request->currentUser;
        return $user && in_array($user->role, ['superadmin', 'admin'], true);
    }

    /**
     * 从路由获取 id
     */
    protected function routeId(): int
    {
        return (int) $this->request->route('id', 0);
    }

    /**
     * 分页大小
     */
    protected function pageSize(): int
    {
        $size = (int) $this->request->get('pageSize', 20);
        return max(1, min(100, $size));
    }

    /**
     * 用户信息输出
     */
    protected function userProfile(UserModel $user): array
    {
        return [
            'id'            => $user->id,
            'username'      => $user->username,
            'email'         => $user->email,
            'nickname'      => $user->nickname,
            'avatar'        => $user->avatar,
            'role'          => $user->role,
            'role_text'     => $user->role_text,
            'status'        => (int) $user->status,
            'status_text'   => $user->status_text,
            'last_login_at' => $user->last_login_at,
            'last_login_ip' => $user->last_login_ip,
            'create_time'   => $user->create_time,
        ];
    }
}
