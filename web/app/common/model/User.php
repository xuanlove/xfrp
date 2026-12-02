<?php

namespace app\common\model;

use think\Model;

/**
 * 管理后台用户模型
 */
class User extends Model
{
    // 表名（自动加前缀 xfrp_）
    protected $name = 'users';

    // 自动写入时间戳
    protected $autoWriteTimestamp = 'datetime';

    // 隐藏字段（密码不对外暴露）
    protected $hidden = ['password'];

    // 字段类型转换
    protected $type = [
        'status'              => 'integer',
        'must_change_password' => 'integer',
        'totp_enabled'        => 'integer',
    ];

    /**
     * 密码修改器 - bcrypt 加密
     */
    public function setPasswordAttr($value)
    {
        if ($value === '' || $value === null) {
            return $value;
        }
        // 已是 bcrypt 哈希则不重复加密
        if (is_string($value) && strlen($value) === 60 && str_starts_with($value, '$2y$')) {
            return $value;
        }
        return password_hash($value, PASSWORD_BCRYPT);
    }

    /**
     * 校验明文密码是否正确
     */
    public function verifyPassword(string $plain): bool
    {
        if (empty($this->password) || empty($plain)) {
            return false;
        }
        return password_verify($plain, $this->password);
    }

    /**
     * 角色中文文本
     */
    public function getRoleTextAttr($value, $data)
    {
        $map = [
            'superadmin' => '超级管理员',
            'admin'      => '管理员',
            'operator'   => '操作员',
            'viewer'     => '只读',
        ];
        $role = $data['role'] ?? '';
        return $map[$role] ?? $role;
    }

    /**
     * 状态中文文本（0=禁用 1=启用）
     */
    public function getStatusTextAttr($value, $data)
    {
        $status = $data['status'] ?? null;
        return ((int) $status === 1) ? '启用' : '禁用';
    }

    /**
     * 关联审计日志
     */
    public function auditLogs()
    {
        return $this->hasMany(AuditLog::class, 'user_id', 'id');
    }
}
