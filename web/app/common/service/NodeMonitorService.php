<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\Node as NodeModel;
use app\common\model\NodeStat as NodeStatModel;
use app\common\model\NodeStatsDaily as NodeStatsDailyModel;
use think\facade\Db;
use think\facade\Log;

/**
 * 节点可用性监控服务
 *
 * 职责：
 *  - 周期巡检全部 frps 节点（TCP + Dashboard API），更新状态与统计快照
 *  - 连续失败判定（防瞬时抖动误报）：连续 N 次 down 才标记离线
 *  - 状态变更 Webhook 通知（复用 notify_webhook 配置）
 *  - 基于统计快照计算可用率（uptime）
 *
 * 供 xfrp:node-monitor 命令、异步任务（node_health_check_batch）、管理接口共用。
 */
class NodeMonitorService
{
    /** 可用率统计时间窗口（秒） */
    public const TIME_RANGES = [
        '1h'  => 3600,
        '24h' => 86400,
        '7d'  => 604800,
        '30d' => 2592000,
    ];

    /**
     * 单节点检测（含连续失败判定、快照写入、状态变更通知）
     * @return array {id, name, status, raw_status, check_failures, changed, tcp, api}
     */
    public function checkNode(NodeModel $node, ?array $monitorConfig = null): array
    {
        $config   = $monitorConfig ?? (new SettingService())->getMonitorConfig();
        $checker  = new NodeHealthChecker();
        $result   = $checker->checkNode($node);
        Operations::check((int) $node->id, $result);
        $raw      = $result['status'];              // 本次检测原始状态
        $old      = (string) $node->status;         // 当前生效状态
        $failures = (int) ($node->check_failures ?? 0);

        $newStatus = $old;
        $changed   = false;

        if ($raw === 'down') {
            // 连续失败累计，达到阈值才真正标记离线（防抖动）
            $failures++;
            if ($failures >= $config['failure_threshold'] && $old !== 'down') {
                $newStatus = 'down';
                $changed   = true;
            } elseif ($old === 'down') {
                $newStatus = 'down';
            }
        } elseif ($raw === 'healthy' || $raw === 'degraded') {
            // 曾被判离线且本次恢复 -> 通知恢复
            if ($old === 'down') {
                $changed = true;
            }
            $newStatus = $raw;
            $failures  = 0;
        }
        // raw === unknown（未配置连接信息）：保持原状态，不计数

        // 状态更新 + 快照写入放同一事务：避免出现「节点已标记离线但快照仍记在线」
        // 的中间态（任一步失败整体回滚，下轮检测重新判定）。
        Db::transaction(function () use ($node, $newStatus, $failures, $result) {
            $node->save([
                'status'         => $newStatus,
                'last_check_at'  => date('Y-m-d H:i:s'),
                'frps_version'   => (string) ($result['server_info']['version'] ?? $node->frps_version),
                'check_failures' => $failures,
            ]);

            // 写入统计快照（以生效状态记录，保证可用率与列表状态一致）
            $this->recordSnapshot($node, $result, $newStatus);
        });

        // 状态变更通知（healthy/degraded 之间的小变化不通知，只通知上下线；unknown 首检不告警）
        if ($changed && $config['notify_enabled'] && $old !== 'unknown') {
            $this->notifyStatusChange($node, $old, $newStatus);
        }

        return [
            'id'             => (int) $node->id,
            'name'           => (string) $node->name,
            'status'         => $newStatus,
            'raw_status'     => $raw,
            'old_status'     => $old,
            'check_failures' => $failures,
            'changed'        => $changed,
            'tcp'            => $result['tcp'],
            'api'            => ['ok' => $result['api']['ok'] ?? false, 'response_ms' => $result['api']['response_ms'] ?? 0, 'error' => $result['api']['error'] ?? ''],
            'frp_verified'   => (bool) ($result['frp_verified'] ?? false),
            'frp_check'      => $result['frp_check'] ?? ['method' => null, 'is_frp' => null, 'detail' => ''],
        ];
    }

    /**
     * 批量检测全部节点
     * @param bool $onlyDue 仅检测到期节点（last_check_at 距今超过监控间隔）
     * @return array {total, checked, skipped, healthy, degraded, down, unknown, changed, items}
     */
    public function checkAllNodes(bool $onlyDue = false, ?callable $onProgress = null, ?array $monitorConfig = null): array
    {
        $config = $monitorConfig ?? (new SettingService())->getMonitorConfig();
        $nodes  = NodeModel::order('id', 'asc')->select();

        $summary = [
            'total'    => count($nodes),
            'checked'  => 0,
            'skipped'  => 0,
            'healthy'  => 0,
            'degraded' => 0,
            'down'     => 0,
            'unknown'  => 0,
            'changed'  => 0,
            'items'    => [],
        ];

        $now        = time();
        $intervalS  = $config['interval_minutes'] * 60;

        foreach ($nodes as $node) {
            // 到期过滤：未超过监控间隔的跳过
            if ($onlyDue && !empty($node->last_check_at)) {
                $lastAt = strtotime((string) $node->last_check_at);
                if ($lastAt !== false && ($now - $lastAt) < $intervalS) {
                    $summary['skipped']++;
                    continue;
                }
            }

            $item = $this->checkNode($node, $config);

            if (isset($summary[$item['status']])) {
                $summary[$item['status']]++;
            }
            if ($item['changed']) {
                $summary['changed']++;
            }
            $summary['checked']++;
            $summary['items'][] = $item;

            if ($onProgress !== null) {
                $onProgress($summary, $item);
            }
        }

        return $summary;
    }

    /**
     * 单节点可用率
     * 数据来源：保留期内的明细（xfrp_node_stats）+ 超过保留期的日聚合
     * （xfrp_node_stats_daily，由 xfrp:cleanup 生成）合并计算，
     * 保证 30d 等长窗口在明细清理后仍有完整历史。
     * @return array {node_id, time_range, since, total_checks, up_checks, down_checks, uptime_percent, avg_tcp_latency_ms, avg_api_response_ms}
     */
    public function uptime(int $nodeId, string $timeRange = '24h'): array
    {
        $seconds = self::TIME_RANGES[$timeRange] ?? 86400;
        $since   = date('Y-m-d H:i:s', time() - $seconds);

        $detail = $this->aggregateDetailRange([['node_id', '=', $nodeId]], $since);

        // 日聚合：stat_date >= since 所在日期。明细与日聚合天然不相交
        // （cleanup 只聚合并删除保留边界之前的行），可直接相加。
        $daily = $this->aggregateDailyRange([['node_id', '=', $nodeId]], date('Y-m-d', time() - $seconds));

        $total = $detail['total_checks'] + $daily['total_checks'];
        $up    = $detail['up_checks'] + $daily['up_checks'];
        $sumTcp = $detail['sum_tcp_latency'] + $daily['sum_tcp_latency'];
        $sumApi = $detail['sum_api_latency'] + $daily['sum_api_latency'];

        return [
            'node_id'            => $nodeId,
            'time_range'         => $timeRange,
            'since'              => $since,
            'total_checks'       => $total,
            'up_checks'          => $up,
            'down_checks'        => $total - $up,
            'uptime_percent'     => $total > 0 ? round($up / $total * 100, 2) : null,
            'avg_tcp_latency_ms' => $total > 0 ? (int) round($sumTcp / $total) : null,
            'avg_api_response_ms'=> $total > 0 ? (int) round($sumApi / $total) : null,
        ];
    }

    /**
     * 全部节点可用率总览（按可用率升序，问题节点排前）
     * 同 uptime()：明细 + 日聚合合并。
     * @return array {time_range, since, nodes: [{node_id, name, tag, status, uptime, ...}], average_uptime}
     */
    public function uptimeSummary(string $timeRange = '24h'): array
    {
        $seconds = self::TIME_RANGES[$timeRange] ?? 86400;
        $since   = date('Y-m-d H:i:s', time() - $seconds);

        // 明细聚合（按节点）
        $rows = NodeStatModel::where('snapshot_at', '>=', $since)
            ->where('status', '<>', 'unknown')
            ->field('node_id,
                COUNT(*) AS total_checks,
                SUM(CASE WHEN status IN (\'healthy\', \'degraded\') THEN 1 ELSE 0 END) AS up_checks,
                SUM(tcp_latency_ms) AS sum_tcp_latency,
                SUM(api_response_ms) AS sum_api_latency')
            ->group('node_id')
            ->select()
            ->toArray();
        $statsByNode = [];
        foreach ($rows as $row) {
            $statsByNode[(int) $row['node_id']] = $row;
        }

        // 日聚合（按节点），与明细按 node_id 合并相加
        $dailyRows = NodeStatsDailyModel::where('stat_date', '>=', date('Y-m-d', time() - $seconds))
            ->field('node_id,
                SUM(total_checks) AS total_checks,
                SUM(up_checks) AS up_checks,
                SUM(sum_tcp_latency) AS sum_tcp_latency,
                SUM(sum_api_latency) AS sum_api_latency')
            ->group('node_id')
            ->select()
            ->toArray();
        foreach ($dailyRows as $row) {
            $nid = (int) $row['node_id'];
            if (isset($statsByNode[$nid])) {
                $statsByNode[$nid]['total_checks']   = (int) $statsByNode[$nid]['total_checks'] + (int) $row['total_checks'];
                $statsByNode[$nid]['up_checks']      = (int) $statsByNode[$nid]['up_checks'] + (int) $row['up_checks'];
                $statsByNode[$nid]['sum_tcp_latency'] = (int) ($statsByNode[$nid]['sum_tcp_latency'] ?? 0) + (int) $row['sum_tcp_latency'];
                $statsByNode[$nid]['sum_api_latency'] = (int) ($statsByNode[$nid]['sum_api_latency'] ?? 0) + (int) $row['sum_api_latency'];
            } else {
                $statsByNode[$nid] = $row;
            }
        }

        $nodes   = NodeModel::order('id', 'asc')->select();
        $result  = [];
        $sumRate = 0;
        $hasRate = 0;

        foreach ($nodes as $node) {
            $stat  = $statsByNode[(int) $node->id] ?? null;
            $total = $stat ? (int) $stat['total_checks'] : 0;
            $up    = $stat ? (int) $stat['up_checks'] : 0;
            $rate  = $total > 0 ? round($up / $total * 100, 2) : null;

            $result[] = [
                'node_id'            => (int) $node->id,
                'name'               => (string) $node->name,
                'tag'                => (string) $node->tag,
                'region'             => (string) ($node->region ?? ''),
                'status'             => (string) $node->status,
                'total_checks'       => $total,
                'up_checks'          => $up,
                'down_checks'        => $total - $up,
                'uptime_percent'     => $rate,
                'avg_tcp_latency_ms' => $total > 0 ? (int) round((int) $stat['sum_tcp_latency'] / $total) : null,
                'avg_api_response_ms'=> $total > 0 ? (int) round((int) $stat['sum_api_latency'] / $total) : null,
                'last_check_at'      => $node->last_check_at,
            ];

            if ($rate !== null) {
                $sumRate += $rate;
                $hasRate++;
            }
        }

        // 可用率低的排前面（无数据的排最后）
        usort($result, function ($a, $b) {
            $ra = $a['uptime_percent'];
            $rb = $b['uptime_percent'];
            if ($ra === null && $rb === null) return 0;
            if ($ra === null) return 1;
            if ($rb === null) return -1;
            return $ra <=> $rb;
        });

        return [
            'time_range'     => $timeRange,
            'since'          => $since,
            'average_uptime' => $hasRate > 0 ? round($sumRate / $hasRate, 2) : null,
            'nodes'          => $result,
        ];
    }

    /**
     * 聚合保留期内明细（uptime 单节点查询用）
     * @param array  $where 查询条件（[['node_id','=',N]]）
     * @param string $since 起始时间
     * @return array {total_checks, up_checks, sum_tcp_latency, sum_api_latency}
     */
    protected function aggregateDetailRange(array $where, string $since): array
    {
        $query = NodeStatModel::where('snapshot_at', '>=', $since)
            ->where('status', '<>', 'unknown');
        foreach ($where as $cond) {
            $query = $query->where(...$cond);
        }
        $row = $query->field('COUNT(*) AS total_checks,
                SUM(CASE WHEN status IN (\'healthy\', \'degraded\') THEN 1 ELSE 0 END) AS up_checks,
                SUM(tcp_latency_ms) AS sum_tcp_latency,
                SUM(api_response_ms) AS sum_api_latency')
            ->find();

        return [
            'total_checks'    => (int) ($row['total_checks'] ?? 0),
            'up_checks'       => (int) ($row['up_checks'] ?? 0),
            'sum_tcp_latency' => (int) ($row['sum_tcp_latency'] ?? 0),
            'sum_api_latency' => (int) ($row['sum_api_latency'] ?? 0),
        ];
    }

    /**
     * 聚合日聚合表（uptime 单节点查询用）
     * @param array  $where 查询条件
     * @param string $sinceDate 起始日期（Y-m-d）
     * @return array {total_checks, up_checks, sum_tcp_latency, sum_api_latency}
     */
    protected function aggregateDailyRange(array $where, string $sinceDate): array
    {
        $query = NodeStatsDailyModel::where('stat_date', '>=', $sinceDate);
        foreach ($where as $cond) {
            $query = $query->where(...$cond);
        }
        $row = $query->field('
                COALESCE(SUM(total_checks), 0) AS total_checks,
                COALESCE(SUM(up_checks), 0) AS up_checks,
                COALESCE(SUM(sum_tcp_latency), 0) AS sum_tcp_latency,
                COALESCE(SUM(sum_api_latency), 0) AS sum_api_latency')
            ->find();

        return [
            'total_checks'    => (int) ($row['total_checks'] ?? 0),
            'up_checks'       => (int) ($row['up_checks'] ?? 0),
            'sum_tcp_latency' => (int) ($row['sum_tcp_latency'] ?? 0),
            'sum_api_latency' => (int) ($row['sum_api_latency'] ?? 0),
        ];
    }

    /**
     * 写入节点统计快照
     */
    protected function recordSnapshot(NodeModel $node, array $result, string $effectiveStatus): void
    {
        $serverInfo = $result['server_info'] ?? [];
        $api        = $result['api'] ?? [];
        $transport  = $serverInfo['transport'] ?? [];
        $tls        = $transport['tls'] ?? [];

        NodeStatModel::create([
            'node_id'                  => $node->id,
            'snapshot_at'              => date('Y-m-d H:i:s'),
            'frps_version'             => (string) ($serverInfo['version'] ?? ''),
            'bind_port'                => (int) ($serverInfo['bindPort'] ?? 0),
            'vhost_http_port'          => (int) ($serverInfo['vhostHTTPPort'] ?? 0),
            'vhost_https_port'         => (int) ($serverInfo['vhostHTTPSPort'] ?? 0),
            'kcp_bind_port'            => (int) ($serverInfo['kcpBindPort'] ?? 0),
            'quic_bind_port'           => (int) ($serverInfo['quicBindPort'] ?? 0),
            'tcpmux_http_connect_port' => (int) ($serverInfo['tcpmuxHTTPConnectPort'] ?? 0),
            'subdomain_host'           => (string) ($serverInfo['subDomainHost'] ?? ''),
            'max_pool_count'           => (int) ($transport['maxPoolCount'] ?? 0),
            'max_ports_per_client'     => (int) ($serverInfo['maxPortsPerClient'] ?? 0),
            'heartbeat_timeout'        => (int) ($transport['heartbeatTimeout'] ?? 0),
            'tls_force'                => (int) ($tls['force'] ?? 0),
            'total_traffic_in'         => (int) ($serverInfo['totalTrafficIn'] ?? 0),
            'total_traffic_out'        => (int) ($serverInfo['totalTrafficOut'] ?? 0),
            'cur_conns'                => (int) ($serverInfo['curConns'] ?? 0),
            'client_counts'            => (int) ($serverInfo['clientCounts'] ?? 0),
            'proxy_type_counts'        => json_encode($serverInfo['proxyTypeCount'] ?? [], JSON_UNESCAPED_UNICODE),
            'tcp_latency_ms'           => (int) ($result['tcp']['latency_ms'] ?? 0),
            'api_response_ms'          => (int) ($api['response_ms'] ?? 0),
            'status'                   => $effectiveStatus,
            'raw_server_info'          => json_encode($serverInfo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    /**
     * 状态变更 Webhook 通知（上下线告警）
     * 复用 notify_webhook 配置；通知失败不影响监控流程。
     */
    protected function notifyStatusChange(NodeModel $node, string $oldStatus, string $newStatus): void
    {
        try {
            $config = (new SettingService())->getNotifyConfig();
            if (!$config['webhook_enabled'] || $config['webhook_url'] === '') {
                return;
            }

            $payload = json_encode([
                'event'       => 'node_status_change',
                'node'        => [
                    'id'       => (int) $node->id,
                    'name'     => (string) $node->name,
                    'tag'      => (string) $node->tag,
                    'region'   => (string) ($node->region ?? ''),
                    'addr'     => (string) $node->server_addr . ':' . (string) $node->server_port,
                ],
                'old_status'  => $oldStatus,
                'new_status'  => $newStatus,
                'occurred_at' => date('Y-m-d H:i:s'),
            ], JSON_UNESCAPED_UNICODE);

            $ch = curl_init($config['webhook_url']);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                CURLOPT_TIMEOUT        => 5,
                CURLOPT_CONNECTTIMEOUT => 3,
            ] + HttpClientSecurity::tlsOptions());
            $raw      = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err      = curl_error($ch);
            if (PHP_MAJOR_VERSION < 8) {
                curl_close($ch);
            }
            if ($raw === false || $httpCode >= 400) {
                Log::error(sprintf(
                    '监控 Webhook 通知失败（node=%s %s→%s）：HTTP %d，%s',
                    (string) $node->name,
                    $oldStatus,
                    $newStatus,
                    $httpCode,
                    $err ?: '响应异常'
                ));
            }
        } catch (\Throwable $e) {
            // 通知失败不影响监控主流程，但必须留痕可查
            Log::error('监控 Webhook 通知异常：' . $e->getMessage());
        }
    }
}
