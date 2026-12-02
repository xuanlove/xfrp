<?php
declare(strict_types=1);

namespace Tests\Unit;

use app\admin\controller\NodeConfig as NodeConfigController;
use app\admin\controller\PublicNodeConfig as PublicNodeConfigController;
use app\api\controller\NodeReport;
use app\common\model\Node;
use app\common\model\NodeConfig;
use app\common\model\PublicNode;
use app\common\model\PublicNodeConfig;
use app\common\model\User;
use app\common\service\ConfigDeployment;
use app\common\service\FrpsApiClient;
use PHPUnit\Framework\TestCase;
use think\facade\Db;

final class ConfigDeploymentTest extends TestCase
{
    public function testRetryAllocatesNewVersionAndRestartWaitsForConfirmation(): void
    {
        $operator = User::where('username', 'admin')->findOrFail();
        $node = Node::create([
            'name' => 'unit-' . bin2hex(random_bytes(6)),
            'server_addr' => 'localhost',
            'api_base_url' => 'http://127.0.0.1',
            'api_password_encrypted' => '',
            'node_token_encrypted' => '',
            'full_config_json' => ['auth' => ['token' => 'unit-fixture']],
            'config_version' => 1,
        ]);
        $client = new class('http://127.0.0.1', '', '') extends FrpsApiClient {
            public bool $shouldFail = true;
            public int $restartRequests = 0;

            public function updateAdminConfig(array $config, string $adminSecret, int $version = 0): array
            {
                if ($this->shouldFail) {
                    throw new \RuntimeException('test transport unavailable');
                }
                return ['data' => ['version' => $version, 'reload' => ['applied' => true, 'restart_required' => true]]];
            }

            public function restartAdmin(string $adminSecret): array
            {
                $this->restartRequests++;
                return ['data' => ['restarting' => true]];
            }
        };

        try {
            self::assertArrayNotHasKey('full_config_json', $node->toArray());
            NodeConfig::create([
                'node_id' => $node->id,
                'version' => 1,
                'config_json' => '{"auth":{"token":"unit-fixture"}}',
                'apply_status' => 'applied',
                'applied_at' => date('Y-m-d H:i:s'),
            ]);
            $initial = ConfigDeployment::status($node);
            self::assertSame(1, $initial['platform_version']);
            self::assertNull($initial['confirmed_version']);
            self::assertNull($initial['latest']);
            $service = new ConfigDeployment();
            $config = ['vhostHTTPPort' => 8080];
            $first = $service->deploy($node, $operator, '127.0.0.1', $client, '', $config);
            self::assertSame('failed', $first['apply_status']);
            self::assertSame(2, $first['version']);
            $failed = ConfigDeployment::status($node);
            self::assertSame(1, $failed['platform_version']);
            self::assertSame('failed', $failed['latest']['status']);
            self::assertTrue($failed['latest']['has_error']);
            self::assertStringNotContainsString('unit-fixture', json_encode($failed, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString('test transport unavailable', json_encode($failed, JSON_THROW_ON_ERROR));
            $client->shouldFail = false;
            $second = $service->deploy($node, $operator, '127.0.0.1', $client, '', $config);
            self::assertSame('pending', $second['apply_status']);
            self::assertSame(3, $second['version']);
            self::assertSame(1, $client->restartRequests);
            $current = Node::findOrFail($node->id);
            self::assertSame($config + ['auth' => ['token' => 'unit-fixture']], $current->full_config_json);
            ConfigDeployment::confirm($current, 2, 3);
            self::assertSame('pending', NodeConfig::where('node_id', $node->id)->where('version', 3)->findOrFail()->apply_status);
            $pending = ConfigDeployment::status($current);
            self::assertSame(3, $pending['platform_version']);
            self::assertSame('pending', $pending['latest']['status']);
            self::assertNull($pending['confirmed_version']);
            ConfigDeployment::confirm($current, 3);
            $record = NodeConfig::where('node_id', $node->id)->where('version', 3)->findOrFail();
            self::assertSame('applied', $record->apply_status);
            $applied = ConfigDeployment::status($current);
            self::assertSame(3, $applied['confirmed_version']);
            self::assertSame('applied', $applied['latest']['status']);
            self::assertNotEmpty($applied['confirmed_at']);
            $rollback = $service->deploy($current, $operator, '127.0.0.1', $client, '', ['auth' => ['token' => 'unit-fixture']], 1);
            self::assertSame('pending', $rollback['apply_status']);
            self::assertSame(4, $rollback['version']);
            self::assertSame(['auth' => ['token' => 'unit-fixture'], 'vhostHTTPPort' => null], Node::findOrFail($node->id)->full_config_json);
            self::assertStringNotContainsString('vhostHTTPPort', $rollback['config_toml']);
            $rollingBack = ConfigDeployment::status($current);
            self::assertSame(4, $rollingBack['platform_version']);
            self::assertSame(3, $rollingBack['confirmed_version']);
            self::assertSame('pending', $rollingBack['latest']['status']);
            ConfigDeployment::confirm(Node::findOrFail($node->id), 3, 3, 4);
            $restored = ConfigDeployment::status($current);
            self::assertSame('failed', $restored['latest']['status']);
            self::assertSame(3, $restored['confirmed_version']);
            self::assertSame(3, $restored['published_version']);
            self::assertSame(4, $restored['rejected_version']);
            $current = Node::findOrFail($node->id);
            ConfigDeployment::confirm($current, 4);
            self::assertSame(['vhostHTTPPort' => 8080, 'auth' => ['token' => 'unit-fixture']],
                ConfigDeployment::publishedConfig($current)['config']);

            try {
                $service->deploy(Node::findOrFail($node->id), $operator, '127.0.0.1', $client, '', ['vhostHTTPPort' => 8081], baseVersion: 3);
                self::fail('An editor on version 3 overwrote a subsequent revision');
            } catch (\DomainException $error) {
                self::assertStringContainsString('请刷新后重试', $error->getMessage());
            }
            self::assertSame(4, ConfigDeployment::status($current)['platform_version']);

            $next = $service->deploy($current, $operator, '127.0.0.1', $client, '', ['maxPortsPerClient' => 3], baseVersion: 4);
            self::assertSame(5, $next['version']);
            self::assertSame(8080, Node::findOrFail($node->id)->full_config_json['vhostHTTPPort']);
            ConfigDeployment::confirm(Node::findOrFail($node->id), 5);
            self::assertSame(5, ConfigDeployment::status($current)['confirmed_version']);

        } finally {
            Db::name('audit_logs')->where('target_type', 'node')->where('target_id', (string) $node->id)->delete();
            Db::name('node_configs')->where('node_id', $node->id)->delete();
            Db::name('nodes')->where('id', $node->id)->delete();
        }
    }

    public function testStatusKeepsNodeManagementPermissionsAndPublicHistorySeparate(): void
    {
        $app = app();
        $request = $app->request;
        $oldRoute = $request->route();
        $oldUser = $request->currentUser;
        $admin = User::where('username', 'admin')->findOrFail();
        $owner = new User(['id' => (int) $admin->id + 1, 'role' => 'viewer']);
        $visitor = new User(['id' => (int) $admin->id + 2, 'role' => 'viewer']);
        $node = PublicNode::create([
            'name' => 'public-unit-' . bin2hex(random_bytes(6)),
            'server_addr' => 'node.example.test',
            'frp_type' => 'xfrp',
            'submitter_id' => $owner->id,
            'config_version' => 3,
        ]);

        try {
            PublicNodeConfig::create([
                'node_id' => $node->id,
                'version' => 3,
                'config_json' => '{"auth":{"token":"public-fixture-secret"}}',
                'apply_status' => 'applied',
                'applied_at' => date('Y-m-d H:i:s'),
            ]);
            $request->withRoute(['id' => $node->id]);
            $request->currentUser = $visitor;
            self::assertSame(403, (new NodeConfigController($app))->status()->getCode());
            self::assertSame(403, (new PublicNodeConfigController($app))->status()->getCode());

            $request->currentUser = $owner;
            $response = (new PublicNodeConfigController($app))->status();
            self::assertSame(200, $response->getCode());
            $data = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];
            self::assertSame(3, $data['confirmed_version']);
            self::assertSame('applied', $data['latest']['status']);
            self::assertStringNotContainsString('public-fixture-secret', $response->getContent());

            $request->currentUser = $admin;
            self::assertSame(200, (new PublicNodeConfigController($app))->status()->getCode());
        } finally {
            $request->withRoute($oldRoute);
            $request->currentUser = $oldUser;
            Db::name('public_node_configs')->where('node_id', $node->id)->delete();
            Db::name('public_nodes')->where('id', $node->id)->delete();
        }
    }

    public function testPublicFirstDeploymentIsVisible(): void
    {
        $node = PublicNode::create(['name' => 'unit-first-deploy', 'server_addr' => 'node.example.test', 'frp_type' => 'xfrp']);
        $operator = User::where('username', 'admin')->findOrFail();
        $client = new class('http://127.0.0.1', '', '') extends FrpsApiClient {
            public function updateAdminConfig(array $config, string $adminSecret, int $version = 0): array
            {
                $restart = isset($config['vhostHTTPPort']);
                return ['data' => [
                    'version' => $version,
                    'applied_version' => $restart ? $version - 1 : $version,
                    'reload' => ['applied' => true, 'restart_required' => $restart],
                ]];
            }

            public function restartAdmin(string $adminSecret): array
            {
                return ['data' => ['restarting' => true]];
            }
        };
        try {
            $result = (new ConfigDeployment())->deploy($node, $operator, '127.0.0.1', $client, '', ['maxPortsPerClient' => 3], baseVersion: 0);
            self::assertSame(1, $result['version']);
            $status = ConfigDeployment::status($node);
            self::assertSame(1, $status['confirmed_version']);
            self::assertSame('applied', $status['latest']['status']);
            $service = new ConfigDeployment();
            $pending = $service->deploy(PublicNode::findOrFail($node->id), $operator, '127.0.0.1', $client, '',
                ['vhostHTTPPort' => 8088], baseVersion: 1);
            self::assertSame('pending', $pending['apply_status']);
            $current = PublicNode::findOrFail($node->id);
            ConfigDeployment::confirm($current, 1, 1, 2);
            $request = app()->request;
            $oldNode = $request->currentNode;
            try {
                $request->currentNode = $current;
                $response = (new NodeReport(app()))->configPull();
                $published = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR)['data'];
                self::assertSame(1, $published['config_version']);
                self::assertArrayNotHasKey('vhostHTTPPort', $published['config']);
            } finally {
                $request->currentNode = $oldNode;
            }
            $next = $service->deploy($current, $operator, '127.0.0.1', $client, '', ['maxPortsPerClient' => 4], baseVersion: 2);
            self::assertSame(3, $next['version']);
            self::assertSame('applied', $next['apply_status']);
            self::assertSame(['maxPortsPerClient' => 4], PublicNode::findOrFail($node->id)->full_config_json);
        } finally {
            Db::name('audit_logs')->where('target_type', 'public_node')->where('target_id', (string) $node->id)->delete();
            Db::name('public_node_configs')->where('node_id', $node->id)->delete();
            Db::name('public_nodes')->where('id', $node->id)->delete();
        }
    }
}
