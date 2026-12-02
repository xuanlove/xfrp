<?php

namespace app\common\model;

use think\Model;

/**
 * 节点统计快照模型
 */
class NodeStat extends Model
{
    // 表名（自动加前缀 xfrp_）
    protected $name = 'node_stats';

    // 自动写入时间戳（仅 create_time，无 update_time）
    protected $autoWriteTimestamp = 'datetime';
    protected $updateTime = false;

    // 字段类型转换
    // proxy_type_counts 为 JSON 对象字段（数据库列为 TEXT）。
    // 必须显式声明为 array：数据库 schema 会自动推断 TEXT 为 string，
    // 写入数组时触发 "Array to string conversion"。array 类型在读写时
    // 自动完成 json_encode / json_decode，无需额外的 $json 声明。
    protected $type = [
        'proxy_type_counts'        => 'array',
        'node_id'                  => 'integer',
        'bind_port'                => 'integer',
        'vhost_http_port'          => 'integer',
        'vhost_https_port'         => 'integer',
        'kcp_bind_port'            => 'integer',
        'quic_bind_port'           => 'integer',
        'tcpmux_http_connect_port' => 'integer',
        'max_pool_count'           => 'integer',
        'max_ports_per_client'     => 'integer',
        'heartbeat_timeout'        => 'integer',
        'tls_force'                => 'integer',
        'total_traffic_in'         => 'integer',
        'total_traffic_out'        => 'integer',
        'cur_conns'                => 'integer',
        'client_counts'            => 'integer',
        'tcp_latency_ms'           => 'integer',
        'api_response_ms'          => 'integer',
    ];

    // 业务主时间字段：snapshot_at（快照时间），create_time 为入库时间
    // 按时间查询时优先使用 snapshot_at

    /**
     * 关联节点
     */
    public function node()
    {
        return $this->belongsTo(Node::class, 'node_id', 'id');
    }
}
