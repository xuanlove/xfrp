<?php
declare(strict_types=1);

namespace Tests\Unit;

use app\common\model\Node;
use app\common\service\Encryptor;
use app\common\service\NodeHealthChecker;
use PHPUnit\Framework\TestCase;

final class NodeHealthCheckerTest extends TestCase
{
    public function testPrivateNodeDashboardCheckUsesStoredCredentials(): void
    {
        $node = new Node([
            'server_addr' => '127.0.0.1',
            'server_port' => 7000,
            'api_base_url' => 'https://node.example.test',
            'api_user' => 'monitor',
            'api_password_encrypted' => Encryptor::instance()->encrypt('fixture-password'),
        ]);
        self::assertArrayNotHasKey('api_password_encrypted', $node->toArray());
        $checker = new class extends NodeHealthChecker {
            public function checkTcp(string $host, int $port, float $timeout = 3.0, bool $public = false): array
            {
                return ['ok' => true, 'latency_ms' => 2];
            }

            public function checkApi(string $apiBaseUrl, string $user, string $password, float $timeout = 3.0, string $apiPath = '/api/v2/system/info', bool $public = false): array
            {
                TestCase::assertSame('monitor', $user);
                TestCase::assertSame('fixture-password', $password);
                return ['ok' => true, 'response_ms' => 3, 'data' => ['version' => '0.70.1', 'config' => ['bindPort' => 7000]], 'error' => ''];
            }
        };

        $result = $checker->checkNode($node);
        self::assertSame('healthy', $result['status']);
        self::assertSame('dashboard_bindport', $result['frp_check']['method']);
    }
}
