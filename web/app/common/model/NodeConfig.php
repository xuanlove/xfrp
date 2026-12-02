<?php

namespace app\common\model;

use think\Model;

/**
 * 节点配置版本历史模型
 */
class NodeConfig extends Model
{
    // 表名（自动加前缀 xfrp_）
    protected $name = 'node_configs';

    // 自动写入时间戳（仅 create_time，无 update_time）
    protected $autoWriteTimestamp = 'datetime';
    protected $updateTime = false;

    // 字段类型转换
    protected $type = [
        'node_id'     => 'integer',
        'version'     => 'integer',
        'operator_id' => 'integer',
    ];

    /**
     * 应用状态中文文本
     */
    public function getApplyStatusTextAttr($value, $data)
    {
        $map = [
            'pending'     => '待应用',
            'applied'     => '已应用',
            'failed'      => '失败',
            'rolled_back' => '已回滚',
        ];
        $status = $data['apply_status'] ?? '';
        return $map[$status] ?? $status;
    }

    /**
     * 关联节点
     */
    public function node()
    {
        return $this->belongsTo(Node::class, 'node_id', 'id');
    }

    /**
     * 关联操作者用户
     */
    public function operator()
    {
        return $this->belongsTo(User::class, 'operator_id', 'id');
    }
}
