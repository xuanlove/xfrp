<?php

namespace app\common\model;

use think\Model;

/**
 * 审计日志模型
 */
class AuditLog extends Model
{
    // 表名（自动加前缀 xfrp_）
    protected $name = 'audit_logs';

    // 自动写入时间戳（仅 create_time，无 update_time）
    protected $autoWriteTimestamp = 'datetime';
    protected $updateTime = false;

    // JSON 字段
    protected $json = ['detail'];

    /**
     * 关联用户
     */
    public function user()
    {
        return $this->belongsTo(User::class, 'user_id', 'id');
    }

    /**
     * 快捷写入审计日志
     * 自动填充 client_ip、user_agent，create_time 由模型自动写入
     *
     * @param array $data 日志数据（user_id, user_name, category, action, target_type, target_id, description, detail, status, error_message 等）
     */
    public static function record(array $data): static
    {
        $request = request();

        $row = array_merge([
            'client_ip'  => $request ? $request->ip() : '',
            'user_agent' => $request ? $request->header('user-agent', '') : '',
        ], $data);

        return static::create($row);
    }
}
