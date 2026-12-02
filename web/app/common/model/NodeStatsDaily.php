<?php

namespace app\common\model;

use think\Model;

/**
 * 节点统计日聚合模型
 *
 * xfrp:cleanup 将超过保留期的 xfrp_node_stats 明细按 节点+日期 聚合到本表，
 * 可用率查询（uptime / uptimeSummary）在明细不足时回退读取本表。
 * 计数与延迟以累加值（SUM）存储，avg = sum / total，支持跨批次精确合并。
 */
class NodeStatsDaily extends Model
{
    protected $name = 'node_stats_daily';

    protected $autoWriteTimestamp = false;

    protected $type = [
        'node_id'           => 'integer',
        'total_checks'      => 'integer',
        'up_checks'         => 'integer',
        'down_checks'       => 'integer',
        'sum_tcp_latency'   => 'integer',
        'sum_api_latency'   => 'integer',
    ];
}
