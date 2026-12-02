<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\PublicNode as PublicNodeModel;
use think\facade\Db;
use think\facade\Log;

/**
 * 公共节点可用性监控服务
 *
 * 职责：
 *  - 周期巡检公共节点目录（xfrp_public_nodes），按 frp_type 区分检测深度：
 *    xfrp 节点：TCP + Dashboard API（可填充 proxy_count / traffic_in / traffic_out）
 *    frp 节点：仅 TCP 端口探测
 *  - 连续失败判定（防抖动）：连续 N 次 offline 才标记离线
 *  - 状态映射：healthy/degraded → online，down → offline，unknown → unknown
 *  - 状态变更 Webhook 通知（复用 notify_webhook 配置）
 *
 * 与 NodeMonitorService 的差异：
 *  - 不写统计快照表（公共节点为轻量目录，状态与计数直接更新到行）
 *  - 状态词汇不同（online/offline vs healthy/degraded/down）
 *  - 按 frp_type 区分检测深度（官方 frp 节点无 API 凭据，仅 TCP 探测）
 *
 * 供 xfrp:public-node-monitor 命令、异步任务、管理接口共用。
 */
class PublicNodeMonitorService
{
    /**
     * 单节点检测（含连续失败判定、状态更新、变更通知）
     * @return array {id, name, frp_type, status, raw_status, old_status, check_failures, changed, tcp, api, frp_verified, proxy_count, traffic_in, traffic_out}
     */
    public function checkNode(PublicNodeModel $node, ?array $monitorConfig = null): array
    {
        $config = $monitorConfig ?? (new SettingService())->getMonitorConfig();
        $checker = new NodeHealthChecker();

        // NodeHealthChecker::checkNode 期望 api_password_encrypted 字段
        // 公共节点表使用 api_password（已加密存储），需映射
        // 注意：必须用 getData() 而非 toArray()——api_password 在模型 $hidden 中，toArray() 会过滤掉
        $nodeArray = $node->getData();
        if (!empty($nodeArray['api_password'])) {
            $nodeArray['api_password_encrypted'] = $nodeArray['api_password'];
        }
        // frp_type 已含在 nodeArray 中：
        //   frp  节点：配置了 api_base_url 时调用官方 Dashboard API /api/serverinfo
        //              获取代理数/流量/vhost 端口；未配置时仅 TCP 探测
        //   xfrp 节点：调用 XFrp Admin API /api/v2/system/info

        $result   = $checker->checkNode($nodeArray, public: true);
        $raw      = $result['status'];              // healthy/degraded/down/unknown
        $old      = (string) $node->status;         // online/offline/unknown
        $failures = (int) ($node->check_failures ?? 0);

        // 状态映射：checker 词汇 → public_nodes 词汇
        $rawMapped = $this->mapStatus($raw);

        $newStatus = $old;
        $changed   = false;

        if ($rawMapped === 'offline') {
            // 连续失败累计，达到阈值才真正标记离线（防抖动）
            $failures++;
            if ($failures >= $config['failure_threshold'] && $old !== 'offline') {
                $newStatus = 'offline';
                $changed   = true;
            } elseif ($old === 'offline') {
                $newStatus = 'offline';
            }
        } elseif ($rawMapped === 'online') {
            // 曾被判离线且本次恢复 -> 通知恢复
            if ($old === 'offline') {
                $changed = true;
            }
            $newStatus = 'online';
            $failures  = 0;
        }
        // rawMapped === unknown：保持原状态，不计数

        $updateData = [
            'status'         => $newStatus,
            'last_check_at'  => date('Y-m-d H:i:s'),
            'check_failures' => $failures,
        ];

        // API 成功时填充 proxy_count / traffic / vhost 端口（仅在有新数据时更新，离线时保留上次值）
        $serverInfo = $result['server_info'] ?? [];
        $proxyCount = null;
        $trafficIn  = null;
        $trafficOut = null;
        if (!empty($serverInfo)) {
            $proxyCount          = $this->calcProxyCount($serverInfo);
            $trafficIn           = (int) ($serverInfo['totalTrafficIn'] ?? 0);
            $trafficOut          = (int) ($serverInfo['totalTrafficOut'] ?? 0);
            $updateData['proxy_count'] = $proxyCount;
            $updateData['traffic_in']  = $trafficIn;
            $updateData['traffic_out'] = $trafficOut;
            // vhost HTTP/HTTPS 端口（0=未启用，来源于 frps Dashboard API）
            $updateData['vhost_http_port']  = (int) ($serverInfo['vhostHTTPPort'] ?? 0);
            $updateData['vhost_https_port'] = (int) ($serverInfo['vhostHTTPSPort'] ?? 0);
        }

        // 状态更新 + 统计字段填充放同一事务：保证状态与 proxy_count / traffic
        // 快照的一致性（任一步失败整体回滚，下轮检测重新判定）。
        Db::transaction(function () use ($node, $updateData) {
            $node->save($updateData);
        });

        // 状态变更通知（只通知上下线；unknown 首检不告警）
        if ($changed && $config['notify_enabled'] && $old !== 'unknown') {
            $this->notifyStatusChange($node, $old, $newStatus);
        }

        return [
            'id'             => (int) $node->id,
            'name'           => (string) $node->name,
            'frp_type'       => (string) ($node->frp_type ?? 'frp'),
            'status'         => $newStatus,
            'raw_status'     => $raw,
            'old_status'     => $old,
            'check_failures' => $failures,
            'changed'        => $changed,
            'tcp'            => $result['tcp'],
            'api'            => [
                'ok'          => $result['api']['ok'] ?? false,
                'response_ms' => $result['api']['response_ms'] ?? 0,
                'error'       => $result['api']['error'] ?? '',
            ],
            'frp_verified'   => (bool) ($result['frp_verified'] ?? false),
            'frp_check'      => $result['frp_check'] ?? null,
            'proxy_count'    => $proxyCount,
            'traffic_in'     => $trafficIn,
            'traffic_out'    => $trafficOut,
            'vhost_http_port'  => (int) ($updateData['vhost_http_port'] ?? 0),
            'vhost_https_port' => (int) ($updateData['vhost_https_port'] ?? 0),
        ];
    }

    /**
     * 批量检测全部已审核通过的公共节点
     * @param bool $onlyDue 仅检测到期节点（last_check_at 距今超过监控间隔）
     * @return array {total, checked, skipped, online, offline, unknown, changed, items}
     */
    public function checkAllPublicNodes(bool $onlyDue = false, ?callable $onProgress = null, ?array $monitorConfig = null): array
    {
        $config = $monitorConfig ?? (new SettingService())->getMonitorConfig();
        // 仅检测已审核通过的节点（pending/rejected 不巡检）
        $nodes = PublicNodeModel::where('audit_status', 'approved')->order('id', 'asc')->select();

        $summary = [
            'total'   => count($nodes),
            'checked' => 0,
            'skipped' => 0,
            'online'  => 0,
            'offline' => 0,
            'unknown' => 0,
            'changed' => 0,
            'items'   => [],
        ];

        $now       = time();
        $intervalS = $config['interval_minutes'] * 60;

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
     * 状态词汇映射：NodeHealthChecker 词汇 → public_nodes 词汇
     * healthy/degraded → online，down → offline，unknown → unknown
     */
    protected function mapStatus(string $raw): string
    {
        return match ($raw) {
            'healthy', 'degraded' => 'online',
            'down'                => 'offline',
            default               => 'unknown',
        };
    }

    /**
     * 从 server_info 计算 proxy_count（聚合各类型代理数）
     */
    protected function calcProxyCount(array $serverInfo): int
    {
        $proxyTypeCount = $serverInfo['proxyTypeCount'] ?? [];
        if (is_array($proxyTypeCount) && !empty($proxyTypeCount)) {
            return (int) array_sum($proxyTypeCount);
        }
        return 0;
    }

    /**
     * 状态变更 Webhook 通知（上下线告警）
     * 复用 notify_webhook 配置；通知失败不影响监控流程。
     */
    protected function notifyStatusChange(PublicNodeModel $node, string $oldStatus, string $newStatus): void
    {
        try {
            $config = (new SettingService())->getNotifyConfig();
            if (!$config['webhook_enabled'] || $config['webhook_url'] === '') {
                return;
            }

            $payload = json_encode([
                'event'       => 'public_node_status_change',
                'node'        => [
                    'id'       => (int) $node->id,
                    'name'     => (string) $node->name,
                    'tag'      => (string) $node->tag,
                    'region'   => (string) ($node->region ?? ''),
                    'addr'     => (string) $node->server_addr . ':' . (string) $node->server_port,
                    'frp_type' => (string) ($node->frp_type ?? 'frp'),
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
                    '公共节点 Webhook 通知失败（node=%s %s→%s）：HTTP %d，%s',
                    (string) $node->name,
                    $oldStatus,
                    $newStatus,
                    $httpCode,
                    $err ?: '响应异常'
                ));
            }
        } catch (\Throwable $e) {
            // 通知失败不影响监控主流程，但必须留痕可查
            Log::error('公共节点 Webhook 通知异常：' . $e->getMessage());
        }
    }
}
