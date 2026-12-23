<?php

namespace app\common\model;

use think\Model;
use think\model\concern\SoftDelete;

/**
 * 公共节点目录模型
 */
class PublicNode extends Model
{
    use SoftDelete;

    // 表名（自动加前缀 xfrp_）
    protected $name = 'public_nodes';

    // 自动写入时间戳
    protected $autoWriteTimestamp = 'datetime';

    // 软删除字段
    protected $deleteTime = 'delete_time';

    // 字段类型转换
    protected $type = [
        'review_seq' => 'integer',
        'review_pending' => 'integer',
        'public_fields' => 'integer',
        'server_port'   => 'integer',
        'is_free'       => 'integer',
        'audited_by'    => 'integer',
        'proxy_count'   => 'integer',
        'traffic_in'    => 'integer',
        'traffic_out'   => 'integer',
        'sort'          => 'integer',
        'is_visible'    => 'integer',
        'check_failures'=> 'integer',
        'submitter_id'  => 'integer',
        'token_refresh_hours' => 'integer',
        'vhost_http_port'  => 'integer',
        'vhost_https_port' => 'integer',
        'config_version'   => 'integer',
        'full_config_json' => 'json',
    ];

    // 序列化时自动隐藏敏感字段（token、api密码、节点令牌、Admin密钥、Dashboard Token）
    // 注意：submitter_contact 不在此隐藏，管理员审核需要查看；前台接口通过 publicFields 白名单脱敏
    // dashboard_token 仅在前台 publicNodeData / featured 显式组装时返回（免密登录业务需要），默认 toArray 不外泄
    protected $hidden = ['token', 'api_password', 'node_token', 'admin_secret', 'dashboard_token', 'full_config_json'];

    // 序列化时附加的虚拟字段（访问器计算得出）
    protected $append = ['tag_text', 'source_text', 'audit_status_text', 'status_text', 'frp_type_text', 'has_token', 'has_api_password', 'has_node_token', 'has_admin_secret', 'has_dashboard_token'];

    /**
     * 标签中文文本
     */
    public function getTagTextAttr($value, $data)
    {
        $map = [
            'official' => '官方',
            'public'   => '公共',
        ];
        $tag = $data['tag'] ?? '';
        return $map[$tag] ?? $tag;
    }

    /**
     * 来源中文文本
     */
    public function getSourceTextAttr($value, $data)
    {
        $map = [
            'manual' => '手动录入',
            'submit' => '社区提交',
        ];
        $source = $data['source'] ?? '';
        return $map[$source] ?? $source;
    }

    /**
     * 审核状态中文文本
     */
    public function getAuditStatusTextAttr($value, $data)
    {
        $map = [
            'pending'  => '待审核',
            'approved' => '已通过',
            'rejected' => '已拒绝',
        ];
        $status = $data['audit_status'] ?? '';
        return $map[$status] ?? $status;
    }

    /**
     * 检测状态中文文本
     */
    public function getStatusTextAttr($value, $data)
    {
        $map = [
            'online'  => '在线',
            'offline' => '离线',
            'unknown' => '未知',
        ];
        $status = $data['status'] ?? '';
        return $map[$status] ?? $status;
    }

    /**
     * frp 类型中文文本
     */
    public function getFrpTypeTextAttr($value, $data)
    {
        $map = [
            'frp'  => '官方 frp',
            'xfrp' => 'XFrp',
        ];
        $type = $data['frp_type'] ?? '';
        return $map[$type] ?? $type;
    }

    /**
     * 是否配置了 token（脱敏标记）
     */
    public function getHasTokenAttr($value, $data)
    {
        return !empty($data['token']);
    }

    /**
     * 是否配置了 API 密码（脱敏标记）
     */
    public function getHasApiPasswordAttr($value, $data)
    {
        return !empty($data['api_password']);
    }

    /**
     * 是否配置了节点令牌（脱敏标记）
     */
    public function getHasNodeTokenAttr($value, $data)
    {
        return !empty($data['node_token']);
    }

    /**
     * 是否配置了 Admin 密钥（脱敏标记）
     */
    public function getHasAdminSecretAttr($value, $data)
    {
        return !empty($data['admin_secret']);
    }

    /**
     * 是否配置了 Dashboard Token（明文发布，非脱敏字段，仅作标记）
     */
    public function getHasDashboardTokenAttr($value, $data)
    {
        return !empty($data['dashboard_token']);
    }

    /**
     * 查询范围 - 仅前台可见
     */
    public function scopeVisible($query)
    {
        return $query->where('is_visible', 1);
    }

    /**
     * 查询范围 - 已审核通过
     */
    public function scopeApproved($query)
    {
        return $query->where('audit_status', 'approved');
    }

    /**
     * 查询范围 - 官方节点
     */
    public function scopeOfficial($query)
    {
        return $query->where('tag', 'official');
    }

    /**
     * 查询范围 - 公共节点（按 tag 过滤）
     */
    public function scopePublicTag($query)
    {
        return $query->where('tag', 'public');
    }

    /**
     * 生成 32 字符随机节点 token（16 字节随机数转十六进制）
     * 用于 xfrp 公共节点心跳上报鉴权（X-Public-Node-Token）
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
