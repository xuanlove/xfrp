<?php
// +----------------------------------------------------------------------
// | XFrp api frps 节点上报接口
// +----------------------------------------------------------------------

namespace app\api\controller;

use app\BaseController;
use app\common\model\Node;
use app\common\model\NodeStat;
use app\common\service\ConfigDeployment;
use app\common\service\FrpsApiClient;
use think\facade\Db;
use app\common\model\PublicNode as PublicNodeModel;

/**
 * frps 节点上报接口
 * - register      frps 启动注册（状态置为 unknown，由后续心跳/巡检推进到 healthy）
 * - heartbeat     周期心跳上报（响应含 latest_version，供 frps 检测配置漂移）
 * - configPull    frps 拉取最新服务端配置（按 config_version 落后时触发）
 * - offline       frps 卸载/停止前上报下线
 *
 * 鉴权由 NodeTokenAuth 中间件完成，控制器内通过 $this->request->currentNode 读取节点
 */
class NodeReport extends BaseController
{
    /**
     * 心跳快照节流阈值（秒）：同一节点在该时间内重复心跳只更新 last_heartbeat_at
     */
    protected int $heartbeatThrottleSeconds = 60;

    public function checkDashboard()
    {
        $node = $this->request->currentNode;
        if (!$node instanceof Node && !$node instanceof PublicNodeModel) {
            return error('节点上下文缺失', 401, null, 401);
        }

        try {
            $client = $node instanceof PublicNodeModel
                ? FrpsApiClient::fromPublicNode($node)
                : FrpsApiClient::fromNode($node);
            $result = $client->getServerInfo()['data'] ?? [];
            if (!is_string($result['version'] ?? null)) {
                return error('Dashboard 返回了无效的节点信息', 502, null, 502);
            }
        } catch (\Throwable $e) {
            return error('后台无法连接或认证 Dashboard', 502, null, 502);
        }
        return success(['ok' => true]);
    }

    /**
     * frps 启动注册
     * POST /api/nodes/register
     * body: {node_name, frps_version, server_info: {...}}
     */
    public function register()
    {
        $node = $this->request->currentNode;
        if ($node instanceof PublicNodeModel) {
            return $this->registerPublicNode($node);
        }
        if (!$node instanceof Node) {
            return error('节点上下文缺失', 401, null, 401);
        }

        $data      = $this->request->param();
        ConfigDeployment::confirm(
            $node,
            (int) ($data['applied_config_version'] ?? 0),
            (int) ($data['persisted_config_version'] ?? 0),
            (int) ($data['rejected_config_version'] ?? 0)
        );
        $serverInfo = is_array($data['server_info'] ?? null) ? $data['server_info'] : [];
        $frpsVersion = (string) ($data['frps_version'] ?? ($serverInfo['frps_version'] ?? ''));
        $now = date('Y-m-d H:i:s');

        // 更新节点基础信息
        $node->save([
            'frps_version'      => $frpsVersion,
            'status'            => 'unknown',
            'last_heartbeat_at' => $now,
        ]);

        // 写入一条统计快照
        $this->writeStatSnapshot($node, $serverInfo);

        return success([
            'ok'              => true,
            'config_version'  => ConfigDeployment::publishedConfig($node)['version'],
            'dashboard_token' => (string) ($node->dashboard_token ?? ''),
        ]);
    }

    /**
     * 周期心跳上报
     * POST /api/nodes/heartbeat
     * body: {server_info, clients_count, proxies_count, traffic_in, traffic_out, proxy_type_counts}
     *
     * 节流：同一节点 60s 内重复心跳只更新 last_heartbeat_at，不写新快照
     */
    public function heartbeat()
    {
        $node = $this->request->currentNode;
        if ($node instanceof PublicNodeModel) {
            return $this->heartbeatPublicNode($node);
        }
        if (!$node instanceof Node) {
            return error('节点上下文缺失', 401, null, 401);
        }

        $data       = $this->request->param();
        ConfigDeployment::confirm(
            $node,
            (int) ($data['applied_config_version'] ?? 0),
            (int) ($data['persisted_config_version'] ?? 0),
            (int) ($data['rejected_config_version'] ?? 0)
        );
        $serverInfo = is_array($data['server_info'] ?? null) ? $data['server_info'] : [];
        $frpsVersion = (string) ($data['frps_version'] ?? ($serverInfo['frps_version'] ?? ''));

        $now = date('Y-m-d H:i:s');

        // 心跳仅证明 frps 上报模块存活，bindPort/Dashboard 可用性由巡检
        // （NodeMonitorService 的 TCP + API 探测 + 连续失败防抖）判定。
        // 此前无条件置 healthy 会绕过巡检防抖：frps 存活但端口异常时，
        // 30s 心跳反复拉回 healthy，与巡检判定的 down 互相覆盖，导致
        // 状态抖动、以生效状态记录的可用率统计失真。
        $updateData = [
            'last_heartbeat_at' => $now,
        ];
        if ($frpsVersion !== '') {
            $updateData['frps_version'] = $frpsVersion;
        }
        Db::transaction(function () use ($node, $updateData, $now, $serverInfo, $data): void {
            $node->save($updateData);
            $recentSnapshot = NodeStat::where('node_id', $node->id)
                ->where('snapshot_at', '>', date('Y-m-d H:i:s', strtotime($now) - $this->heartbeatThrottleSeconds))
                ->find();
            if ($recentSnapshot === null) {
                $this->writeStatSnapshot($node, $serverInfo, [
                    'clients_count' => $data['clients_count'] ?? null,
                    'proxies_count' => $data['proxies_count'] ?? null,
                    'traffic_in' => $data['traffic_in'] ?? null,
                    'traffic_out' => $data['traffic_out'] ?? null,
                    'proxy_type_counts' => $data['proxy_type_counts'] ?? null,
                ]);
            }
        });

        return success([
            'ok'              => true,
            'latest_version'  => ConfigDeployment::publishedConfig($node)['version'],
            'dashboard_token' => (string) ($node->dashboard_token ?? ''),
        ]);
    }

    /**
     * frps 拉取最新服务端配置
     * GET /api/nodes/config-pull
     *
     * frps 检测到平台版本领先时调用。若节点已回退，返回上一个可发布的快照。
     */
    public function configPull()
    {
        $node = $this->request->currentNode;
        if (!$node instanceof Node && !$node instanceof PublicNodeModel) {
            return error('节点上下文缺失', 401, null, 401);
        }

        $published = ConfigDeployment::publishedConfig($node);
        if ($published['config'] === []) {
            return error('节点配置为空，请先在后台下发配置', 404, null, 404);
        }

        return success([
            'config_version' => $published['version'],
            'config'         => $published['config'],
        ]);
    }

    /**
     * frps 卸载/停止前上报下线
     * POST /api/nodes/offline
     *
     * install.sh --uninstall 在停止 systemd 服务前调用此接口，将节点状态
     * 置为 offline，避免后台残留 healthy 状态误导用户。
     */
    public function offline()
    {
        $node = $this->request->currentNode;
        if ($node instanceof PublicNodeModel) {
            return $this->offlinePublicNode($node);
        }
        if (!$node instanceof Node) {
            return error('节点上下文缺失', 401, null, 401);
        }

        $node->save([
            'status'            => 'offline',
            'last_heartbeat_at' => date('Y-m-d H:i:s'),
        ]);

        return success(['ok' => true]);
    }

    // ------------------------------------------------------------------
    // 公共节点（xfrp_public_nodes）心跳处理
    // 公共节点为轻量目录：不写统计快照表，状态与计数直接更新到行。
    // 状态词汇为 online/offline/unknown（区别于自营节点的 healthy/down）。
    // ------------------------------------------------------------------

    /**
     * 公共节点注册（xfrp 公共节点首次上报）
     */
    protected function registerPublicNode(PublicNodeModel $node)
    {
        $data        = $this->request->param();
        ConfigDeployment::confirm(
            $node,
            (int) ($data['applied_config_version'] ?? 0),
            (int) ($data['persisted_config_version'] ?? 0),
            (int) ($data['rejected_config_version'] ?? 0)
        );
        $serverInfo  = is_array($data['server_info'] ?? null) ? $data['server_info'] : [];
        $frpsVersion = (string) ($data['frps_version'] ?? ($serverInfo['frps_version'] ?? ''));

        $update = [
            'frps_version'      => $frpsVersion,
            'status'            => 'unknown',
            'last_heartbeat_at' => date('Y-m-d H:i:s'),
        ];
        $update = array_merge($update, $this->publicNodeStats($serverInfo));
        $node->save($update);

        return success([
            'ok'              => true,
            'config_version'  => ConfigDeployment::publishedConfig($node)['version'],
            'dashboard_token' => (string) ($node->dashboard_token ?? ''),
        ]);
    }

    /**
     * 公共节点周期心跳上报
     * 直接更新状态与计数到行，不写快照表（轻量目录）。
     */
    protected function heartbeatPublicNode(PublicNodeModel $node)
    {
        $data        = $this->request->param();
        ConfigDeployment::confirm(
            $node,
            (int) ($data['applied_config_version'] ?? 0),
            (int) ($data['persisted_config_version'] ?? 0),
            (int) ($data['rejected_config_version'] ?? 0)
        );
        $serverInfo  = is_array($data['server_info'] ?? null) ? $data['server_info'] : [];
        $frpsVersion = (string) ($data['frps_version'] ?? ($serverInfo['frps_version'] ?? ''));

        // 心跳仅证明 frps 上报模块存活，连通性由巡检
        // （PublicNodeMonitorService 的 TCP + API 探测 + 连续失败防抖）判定。
        // 此前无条件置 online 会绕过巡检防抖：frps 存活但端口异常时，
        // 心跳反复拉回 online，与巡检判定的 offline 互相覆盖，导致状态抖动。
        // stats（proxy_count/traffic/vhost端口）仍由心跳实时更新——公共节点为
        // 轻量目录不写快照表，心跳上报的 server_info 是 stats 重要来源。
        $update = [
            'last_heartbeat_at' => date('Y-m-d H:i:s'),
        ];
        if ($frpsVersion !== '') {
            $update['frps_version'] = $frpsVersion;
        }
        $update = array_merge($update, $this->publicNodeStats($serverInfo));
        $node->save($update);

        return success([
            'ok'              => true,
            'latest_version'  => ConfigDeployment::publishedConfig($node)['version'],
            'dashboard_token' => (string) ($node->dashboard_token ?? ''),
        ]);
    }

    /**
     * 公共节点下线上报
     */
    protected function offlinePublicNode(PublicNodeModel $node)
    {
        $node->save([
            'status'            => 'offline',
            'last_heartbeat_at' => date('Y-m-d H:i:s'),
        ]);

        return success(['ok' => true]);
    }

    /**
     * 从 server_info 提取公共节点行级统计字段
     * （代理数 / 流量 / vhost 端口），兼容驼峰与下划线字段名。
     */
    protected function publicNodeStats(array $serverInfo): array
    {
        $proxyTypeCounts = $serverInfo['proxyTypeCounts'] ?? $serverInfo['proxyTypeCount'] ?? [];
        if (!is_array($proxyTypeCounts)) {
            $proxyTypeCounts = [];
        }
        $proxyCount = 0;
        foreach ($proxyTypeCounts as $n) {
            if (is_numeric($n)) {
                $proxyCount += (int) $n;
            }
        }

        return [
            'proxy_count'      => $proxyCount,
            'traffic_in'       => (int) ($serverInfo['totalTrafficIn'] ?? $serverInfo['total_traffic_in'] ?? 0),
            'traffic_out'      => (int) ($serverInfo['totalTrafficOut'] ?? $serverInfo['total_traffic_out'] ?? 0),
            'vhost_http_port'  => (int) ($serverInfo['vhostHTTPPort'] ?? $serverInfo['vhost_http_port'] ?? 0),
            'vhost_https_port' => (int) ($serverInfo['vhostHTTPSPort'] ?? $serverInfo['vhost_https_port'] ?? 0),
        ];
    }

    /**
     * 写入一条节点统计快照
     *
     * server_info 存在两种形态，字段读取须同时兼容：
     *   1. frps 心跳/注册上报（xfrpReporter xfrpServerInfo）：扁平结构 ——
     *      subdomainHost（小写 d）/ maxPoolCount / heartbeatTimeout / tlsForce / version
     *   2. frps v2 API（/api/v2/system/info 归一化后）：嵌套结构 ——
     *      subDomainHost（大写 D，Go ServerConfig JSON tag）/ transport.maxPoolCount /
     *      transport.heartbeatTimeout / transport.tls.force / version
     *
     * @param Node   $node       节点模型
     * @param array  $serverInfo server_info 原始数据
     * @param array  $extra      心跳附加上报字段（clients_count/traffic_in 等）
     */
    protected function writeStatSnapshot(Node $node, array $serverInfo, array $extra = []): NodeStat
    {
        $transport = is_array($serverInfo['transport'] ?? null) ? $serverInfo['transport'] : [];
        $tls       = is_array($transport['tls'] ?? null) ? $transport['tls'] : [];

        $proxyTypeCounts = $extra['proxy_type_counts'] ?? ($serverInfo['proxyTypeCounts'] ?? []);
        if (!is_array($proxyTypeCounts)) {
            $proxyTypeCounts = [];
        }

        return NodeStat::create([
            'node_id'                  => (int) $node->id,
            'snapshot_at'              => date('Y-m-d H:i:s'),
            'frps_version'             => (string) ($serverInfo['frps_version'] ?? $serverInfo['version'] ?? $node->frps_version ?? ''),
            'bind_port'                => (int) ($serverInfo['bindPort'] ?? $serverInfo['bind_port'] ?? 0),
            'vhost_http_port'          => (int) ($serverInfo['vhostHTTPPort'] ?? $serverInfo['vhost_http_port'] ?? 0),
            'vhost_https_port'         => (int) ($serverInfo['vhostHTTPSPort'] ?? $serverInfo['vhost_https_port'] ?? 0),
            'kcp_bind_port'            => (int) ($serverInfo['kcpBindPort'] ?? $serverInfo['kcp_bind_port'] ?? 0),
            'quic_bind_port'           => (int) ($serverInfo['quicBindPort'] ?? $serverInfo['quic_bind_port'] ?? 0),
            'tcpmux_http_connect_port' => (int) ($serverInfo['tcpmuxHTTPConnectPort'] ?? 0),
            // 心跳形态为 subdomainHost（小写 d），v2 API 归一化形态为 subDomainHost（大写 D）
            'subdomain_host'           => (string) ($serverInfo['subdomainHost'] ?? $serverInfo['subDomainHost'] ?? $serverInfo['sub_domain'] ?? ''),
            // 心跳形态为顶层扁平字段，v2 API 形态位于 transport 嵌套段
            'max_pool_count'           => (int) ($transport['maxPoolCount'] ?? $serverInfo['maxPoolCount'] ?? 0),
            'max_ports_per_client'     => (int) ($serverInfo['maxPortsPerClient'] ?? $serverInfo['max_ports_per_client'] ?? 0),
            'heartbeat_timeout'        => (int) ($transport['heartbeatTimeout'] ?? $serverInfo['heartbeatTimeout'] ?? 0),
            'tls_force'                => (!empty($tls['force']) || !empty($serverInfo['tlsForce'])) ? 1 : 0,
            'total_traffic_in'         => (int) ($extra['traffic_in'] ?? $serverInfo['totalTrafficIn'] ?? $serverInfo['total_traffic_in'] ?? 0),
            'total_traffic_out'        => (int) ($extra['traffic_out'] ?? $serverInfo['totalTrafficOut'] ?? $serverInfo['total_traffic_out'] ?? 0),
            'cur_conns'                => (int) ($serverInfo['curConns'] ?? $serverInfo['cur_conns'] ?? 0),
            'client_counts'            => (int) ($extra['clients_count'] ?? $serverInfo['clientCounts'] ?? $serverInfo['client_counts'] ?? 0),
            'proxy_type_counts'        => $proxyTypeCounts,
            'status'                   => (string) ($node->status ?? 'unknown'),
            'raw_server_info'          => json_encode($serverInfo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }
}
