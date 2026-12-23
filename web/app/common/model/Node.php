<?php

namespace app\common\model;

use think\Model;
use think\model\concern\SoftDelete;

/**
 * frps 节点模型
 */
class Node extends Model
{
    use SoftDelete;

    // 表名（自动加前缀 xfrp_）
    protected $name = 'nodes';

    // 自动写入时间戳
    protected $autoWriteTimestamp = 'datetime';

    // 软删除字段
    protected $deleteTime = 'delete_time';

    // 字段类型转换
    protected $type = [
        'public_fields' => 'integer',
        'server_port'        => 'integer',
        'config_version'     => 'integer',
        'owner_id'           => 'integer',
        'is_free'            => 'integer',
        'is_public'          => 'integer',
        'token_refresh_hours'=> 'integer',
        'full_config_json'   => 'json',
    ];

    protected $hidden = ['api_password_encrypted', 'node_token_encrypted', 'admin_secret_encrypted', 'full_config_json'];

    /**
     * 标签中文文本
     */
    public function getTagTextAttr($value, $data)
    {
        $map = [
            'official' => '官方',
            'public'   => '公共',
            'private'  => '自建',
        ];
        $tag = $data['tag'] ?? '';
        return $map[$tag] ?? $tag;
    }

    /**
     * 综合状态中文文本
     */
    public function getStatusTextAttr($value, $data)
    {
        $map = [
            'healthy'  => '健康',
            'degraded' => '降级',
            'down'     => '离线',
            'unknown'  => '未知',
        ];
        $status = $data['status'] ?? '';
        return $map[$status] ?? $status;
    }

    /**
     * 关联节点统计快照
     */
    public function stats()
    {
        return $this->hasMany(NodeStat::class, 'node_id', 'id');
    }

    /**
     * 关联节点配置版本历史
     */
    public function configs()
    {
        return $this->hasMany(NodeConfig::class, 'node_id', 'id');
    }

    /**
     * 关联拥有者用户
     */
    public function owner()
    {
        return $this->belongsTo(User::class, 'owner_id', 'id');
    }

    /**
     * 生成 32 字符随机节点 token（16 字节随机数转十六进制）
     * 用于 frps 心跳上报鉴权（X-Node-Token）
     */
    public static function genNodeToken(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * 生成 64 字符随机 Admin API 签名密钥（32 字节随机数转十六进制）
     * 用于后台调用 frps Admin API 时的 HMAC-SHA256 签名，与 node_token 独立
     */
    public static function genAdminSecret(): string
    {
        return bin2hex(random_bytes(32));
    }
}
