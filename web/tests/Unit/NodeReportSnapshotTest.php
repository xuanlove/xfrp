<?php

declare(strict_types=1);

namespace Tests\Unit;

use app\api\controller\NodeReport;
use app\common\model\Node;
use app\common\model\NodeStat;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use think\facade\Db;

/**
 * NodeReport::writeStatSnapshot 字段映射回归测试（HB-1）
 *
 * server_info 存在两种真实形态，快照 4 个字段须同时兼容：
 *   1. frps 心跳/注册上报：扁平结构（subdomainHost 小写 d / maxPoolCount /
 *      heartbeatTimeout / tlsForce 均在顶层）
 *   2. frps v2 API 归一化：嵌套结构（subDomainHost 大写 D /
 *      transport.maxPoolCount / transport.heartbeatTimeout / transport.tls.force）
 *
 * 写入使用哨兵 node_id 并在 tearDown 清理，不污染业务数据。
 */
final class NodeReportSnapshotTest extends TestCase
{
    /** 哨兵节点 ID（不属于任何真实节点，测试后清理） */
    private const SENTINEL_NODE_ID = 999999;

    /** HB-1 修复前的心跳实测 payload（E2E 报告 raw_server_info 原样取证） */
    private const FLAT_HEARTBEAT_PAYLOAD = [
        'version'               => '0.70.1',
        'bindPort'              => 7000,
        'vhostHTTPPort'         => 8080,
        'vhostHTTPSPort'        => 0,
        'tcpmuxHTTPConnectPort' => 0,
        'kcpBindPort'           => 0,
        'quicBindPort'          => 0,
        'subdomainHost'         => 'hb-e2e.local',
        'maxPoolCount'          => 5,
        'maxPortsPerClient'     => 0,
        'heartbeatTimeout'      => -1,
        'tlsForce'              => false,
        'totalTrafficIn'        => 1024,
        'totalTrafficOut'       => 2048,
        'curConns'              => 3,
        'clientCounts'          => 2,
        'proxyTypeCounts'       => ['tcp' => 2],
    ];

    protected function setUp(): void
    {
        Db::name('node_stats')->where('node_id', self::SENTINEL_NODE_ID)->delete();
    }

    protected function tearDown(): void
    {
        Db::name('node_stats')->where('node_id', self::SENTINEL_NODE_ID)->delete();
    }

    /**
     * 走正常 ORM 构造的 Node 替身（跳过表结构查询），仅携带 writeStatSnapshot
     * 所需的 id / status / frps_version 属性（构造数组经 initializeData 注入）。
     */
    private function makeFakeNode(): Node
    {
        return new class ([
            'id'           => self::SENTINEL_NODE_ID,
            'status'       => 'unknown',
            'frps_version' => '',
        ]) extends Node {
            protected function getFields(?string $field = null)
            {
                $schema = array_merge($this->getOption('schema', []), $this->getOption('type', []));
                return $field ? ($schema[$field] ?? null) : $schema;
            }

            public function getQuery()
            {
                throw new \RuntimeException('fake node: db query not supported');
            }
        };
    }

    /**
     * 反射调用受保护的 writeStatSnapshot 并返回落库行
     */
    private function writeSnapshot(array $serverInfo, array $extra = []): array
    {
        $controller = new NodeReport(app());
        $method = new ReflectionMethod(NodeReport::class, 'writeStatSnapshot');
        $method->invoke($controller, $this->makeFakeNode(), $serverInfo, $extra);

        $row = Db::name('node_stats')
            ->where('node_id', self::SENTINEL_NODE_ID)
            ->order('id', 'desc')
            ->find();
        $this->assertNotNull($row, '快照未落库');
        return $row;
    }

    /**
     * HB-1 主回归：frps 心跳扁平 payload 的 4 个历史失真字段
     */
    public function testFlatHeartbeatPayloadFieldsMapped(): void
    {
        $row = $this->writeSnapshot(self::FLAT_HEARTBEAT_PAYLOAD, [
            'clients_count' => 2, 'proxies_count' => 2,
            'traffic_in' => 1024, 'traffic_out' => 2048,
            'proxy_type_counts' => ['tcp' => 2],
        ]);

        // 修复前：subdomain_host='' / max_pool_count=0 / heartbeat_timeout=0
        $this->assertSame('hb-e2e.local', $row['subdomain_host'], 'HB-1: 心跳 subdomainHost(小写d) 丢失');
        $this->assertSame(5, (int) $row['max_pool_count'], 'HB-1: 心跳扁平 maxPoolCount 恒为 0');
        $this->assertSame(-1, (int) $row['heartbeat_timeout'], 'HB-1: 心跳扁平 heartbeatTimeout 恒为 0');

        // 原本即正确的字段不回归
        $this->assertSame('0.70.1', $row['frps_version']);
        $this->assertSame(7000, (int) $row['bind_port']);
        $this->assertSame(8080, (int) $row['vhost_http_port']);
    }

    public function testFlatHeartbeatTlsForceMapped(): void
    {
        // tlsForce=true（心跳形态）：修复前恒为 0
        $payload = array_merge(self::FLAT_HEARTBEAT_PAYLOAD, ['tlsForce' => true]);
        $row = $this->writeSnapshot($payload);
        $this->assertSame(1, (int) $row['tls_force'], 'HB-1: 心跳扁平 tlsForce 未映射');
    }

    /**
     * frps v2 API 嵌套形态（巡检/归一化路径）不受影响
     */
    public function testNestedV2ApiPayloadStillMapped(): void
    {
        $row = $this->writeSnapshot([
            'version'       => '0.70.1',
            'bindPort'      => 7000,
            'subDomainHost' => 'v2.example.com',   // 大写 D（Go ServerConfig JSON tag）
            'transport'     => [
                'maxPoolCount'     => 8,
                'heartbeatTimeout' => 90,
                'tls'              => ['force' => true],
            ],
        ]);

        $this->assertSame('v2.example.com', $row['subdomain_host']);
        $this->assertSame(8, (int) $row['max_pool_count']);
        $this->assertSame(90, (int) $row['heartbeat_timeout']);
        $this->assertSame(1, (int) $row['tls_force']);
    }

    /**
     * 空对象 payload 不报错、字段取默认值（健壮性）
     */
    public function testEmptyPayloadSafe(): void
    {
        $row = $this->writeSnapshot([]);
        $this->assertSame('', $row['subdomain_host']);
        $this->assertSame(0, (int) $row['max_pool_count']);
        $this->assertSame(0, (int) $row['tls_force']);
    }

    /**
     * 伪造的嵌套 transport 非数组时不触发类型错误（transport='oops'）
     */
    public function testMalformedTransportSafe(): void
    {
        $row = $this->writeSnapshot([
            'subdomainHost' => 'x.local',
            'transport'     => 'oops',
            'maxPoolCount'  => 3,
        ]);
        $this->assertSame('x.local', $row['subdomain_host']);
        $this->assertSame(3, (int) $row['max_pool_count'], 'transport 非数组时应回退扁平字段');
    }
}
