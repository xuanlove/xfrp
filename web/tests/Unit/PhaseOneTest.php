<?php
declare(strict_types=1);

namespace Tests\Unit;

use app\admin\controller\Job as Jobs;
use app\api\controller\{PublicNode as DirectoryApi, FrpcConfig};
use app\command\{XfrpInstall, XfrpKeyRotate, XfrpNodeMonitor};
use app\common\model\Job;
use app\common\service\{Encryptor, JobService, JobView, Operations, PublicFields};
use PHPUnit\Framework\TestCase;
use think\console\{Input, Output};
use think\facade\Db;

final class PhaseOneTest extends TestCase
{
    protected function setUp(): void
    {
        Db::startTrans();
    }

    protected function tearDown(): void
    {
        Db::rollback();
    }

    private function controller(string $class, string $role = 'admin', int $id = 0, array $post = [], array $get = [])
    {
        $controller = new $class(app());
        $request = (new \think\Request())->withGet($get)->withPost($post)->withRoute(['id' => $id]);
        $request->currentUser = (object) ['id' => 1, 'role' => $role, 'username' => 'qa'];
        (new \ReflectionProperty($controller, 'request'))->setValue($controller, $request);
        return $controller;
    }

    public function testWorkerScheduleAndRealDirectoryCheck(): void
    {
        self::assertSame('', Operations::runtimeProbe(runtime_path()));
        self::assertNotSame('', Operations::runtimeProbe(__FILE__));
        Db::name('ops_signals')->where('signal_key', 'worker')->delete();
        self::assertSame('unknown', Operations::worker()['state']);
        Operations::record('worker', ['at' => time() - 3600]);
        self::assertSame('stale', Operations::worker()['state']);
        Operations::record('worker', []);
        JobService::push('node_health_check_batch', [], 3600);
        $report = $this->controller(Jobs::class)->operations()->getData()['data'];
        self::assertSame('ok', $report['worker']['state']);
        self::assertSame(0, $report['worker']['due']);
        self::assertTrue($report['migration']);
        self::assertSame(403, $this->controller(Jobs::class, 'viewer')->operations()->getCode());
        self::assertSame(0, (new XfrpNodeMonitor())->run(new Input([]), new Output('buffer')));
        self::assertSame(0, Operations::signal('cron:node-monitor')['exit']);
        self::assertSame('disabled', Operations::schedules()[0]['state']);
        Operations::record('cron:token-refresh', ['start' => time() - 640, 'exit' => 0, 'end' => time() - 639]);
        self::assertSame('stale', Operations::schedules()[2]['state']);
        Operations::record('cron:token-refresh', ['start' => time(), 'exit' => 1, 'end' => time()]);
        self::assertSame('failed', Operations::schedules()[2]['state']);
    }

    public function testHeartbeatDoesNotEraseFailedReturnPathAndSavedIsNotApplied(): void
    {
        $id = Db::name('nodes')->insertGetId([
            'name' => 'heartbeat-fixture', 'server_addr' => 'fixture.invalid', 'api_base_url' => 'https://fixture.invalid',
            'api_password_encrypted' => '', 'node_token_encrypted' => '', 'status' => 'down',
            'config_version' => 4, 'last_heartbeat_at' => '2000-01-01 00:00:00',
        ]);
        $admin = $this->controller(\app\admin\controller\Node::class, 'admin', $id);
        self::assertTrue($admin->read()->getData()['data']['heartbeat_stale']);
        Operations::check($id, [
            'status' => 'degraded', 'tcp' => ['ok' => true], 'api' => ['ok' => false, 'error' => 'HTTP 401'],
        ]);
        $reporter = $this->controller(\app\api\controller\NodeReport::class, 'admin', 0, [
            'persisted_config_version' => 4, 'applied_config_version' => 3,
        ]);
        $request = (new \ReflectionProperty($reporter, 'request'))->getValue($reporter);
        $request->withServer(['REQUEST_METHOD' => 'POST']);
        $request->currentNode = \app\common\model\Node::findOrFail($id);
        self::assertSame(200, $reporter->heartbeat()->getCode());
        $data = $admin->read()->getData()['data'];
        self::assertFalse($data['heartbeat_stale']);
        self::assertSame('down', $data['status']);
        self::assertSame(4, $data['reported_versions']['saved']);
        self::assertSame(3, $data['reported_versions']['applied']);
        self::assertStringContainsString('认证失败', $data['last_probe']['detail']);
        $viewer = $this->controller(\app\admin\controller\Node::class, 'viewer', $id)->read()->getData()['data'];
        self::assertArrayNotHasKey('last_probe', $viewer);
        self::assertArrayNotHasKey('install_command', $viewer);
    }

    public function testTenNodeBatchAndUniqueTargetedRecheck(): void
    {
        $id = JobService::push('node_health_check_batch', ['secret' => 'HIDDEN_PAYLOAD']);
        $items = [];
        for ($i = 1; $i <= 10; ++$i) {
            $items[] = [
                'id' => $i, 'name' => "fixture-{$i}", 'status' => 'healthy', 'raw_status' => $i === 10 ? 'down' : 'healthy',
                'tcp' => ['ok' => $i !== 10], 'api' => ['error' => $i === 9 ? 'HTTP 401 HIDDEN_AUTH' : ''],
                'frp_verified' => $i !== 10,
            ];
        }
        Job::where('id', $id)->update(['status' => 'completed',
            'result' => json_encode(['total' => 10, 'checked' => 10, 'items' => $items]), 'error' => 'HIDDEN_ERROR']);
        $jobs = fn ($role, $target) => $this->controller(Jobs::class, $role, $id, ['node_id' => $target]);
        $detail = $jobs('operator', 0)->read()->getData()['data'];
        self::assertCount(10, $detail['result']['items']);
        self::assertSame(2, $detail['result']['problems']);
        self::assertStringContainsString('认证失败', $detail['result']['items'][8]['error']);
        self::assertStringNotContainsString('HIDDEN', json_encode($detail));
        self::assertArrayNotHasKey('payload', $detail);
        self::assertSame(403, $jobs('viewer', 10)->read()->getCode());
        self::assertSame(403, $jobs('viewer', 10)->recheck()->getCode());
        self::assertSame(409, $jobs('operator', 2)->recheck()->getCode());
        self::assertSame(409, $jobs('admin', 11)->recheck()->getCode());
        $child = $jobs('operator', 10)->recheck()->getData()['data'];
        self::assertFalse($child['existing']);
        $again = $jobs('operator', 10)->recheck()->getData()['data'];
        self::assertTrue($again['existing']);
        self::assertSame($child['job_id'], $again['job_id']);
        $job = Job::findOrFail($child['job_id']);
        self::assertSame(10, $job->payload['node_id']);
        self::assertSame($id, $job->payload['parent_id']);
        self::assertSame('node_recheck', $job->type);
        self::assertSame(1, $job->max_attempts);
        foreach ([1 => 1, 10 => 2, 11 => 0] as $node => $count) {
            $page = $this->controller(Jobs::class, 'operator', 0, [], ['node_id' => $node])->index()->getData()['data'];
            self::assertSame($count, $page['total']);
            self::assertStringNotContainsString('HIDDEN', json_encode($page));
        }
        self::assertSame(1, Db::name('audit_logs')->where('target_type', 'job')->where('target_id', $child['job_id'])->count());
    }

    public function testDeliveryIsIndependentOfCompletionAndNeverRetried(): void
    {
        $id = JobService::push('notify_audit_result', ['node_id' => 2, 'remark' => 'PRIVATE']);
        Job::where('id', $id)->update(['status' => 'completed', 'result' => '{"delivery":"uncertain","response":"PRIVATE"}']);
        $controller = $this->controller(Jobs::class, 'admin', $id, ['node_id' => 2]);
        $row = $controller->read()->getData()['data'];
        self::assertSame('uncertain', $row['result']['delivery']);
        self::assertStringNotContainsString('PRIVATE', json_encode($row));
        self::assertSame(409, $controller->recheck()->getCode());
        self::assertSame(403, $this->controller(Jobs::class, 'operator', $id)->read()->getCode());
        self::assertSame(403, $this->controller(Jobs::class, 'viewer')->index()->getCode());
        self::assertSame(0, $this->controller(Jobs::class, 'operator')->index()->getData()['data']['total']);
    }

    public function testKeyRotationPreservesDashboardLoginsAndReencryptsConnectionTokens(): void
    {
        $base = ['name' => 'rotation', 'server_addr' => 'fixture.invalid', 'server_port' => 7099];
        $cipher = Encryptor::instance()->encrypt('connection-secret');
        $managed = Db::name('nodes')->insertGetId($base + [
            'api_base_url' => '', 'api_password_encrypted' => '', 'node_token_encrypted' => $cipher,
            'dashboard_token' => 'managed-login',
        ]);
        $public = Db::name('public_nodes')->insertGetId($base + [
            'token' => $cipher, 'dashboard_token' => 'public-login',
            'delete_time' => '2026-01-01 00:00:00',
        ]);
        $command = new class extends XfrpKeyRotate {
            protected function rootPath(): string
            {
                return runtime_path();
            }
        };
        $env = runtime_path() . '.env';
        $newKey = bin2hex(random_bytes(32));
        file_put_contents($env, 'ENCRYPT_KEY = ' . \think\facade\Env::get('ENCRYPT_KEY') . "\n");
        try {
            self::assertSame(0, $command->run(new Input(['--yes', '--key=' . $newKey]), new Output('buffer')));
            self::assertStringContainsString('ENCRYPT_KEY = ' . $newKey, file_get_contents($env));
            $node = Db::name('nodes')->where('id', $managed)->find();
            $entry = Db::name('public_nodes')->where('id', $public)->find();
            self::assertSame('managed-login', $node['dashboard_token']);
            self::assertSame('public-login', $entry['dashboard_token']);
            foreach ([$node['node_token_encrypted'], $entry['token']] as $rotated) {
                self::assertNotSame($cipher, $rotated);
                self::assertSame('connection-secret', Encryptor::decryptWith($rotated, $newKey));
            }
        } finally {
            unlink($env);
        }
    }

    public function testDirectoryEnforcesEachFieldAndAnonymousConfiguration(): void
    {
        $base = [
            'name' => 'directory-fixture', 'server_addr' => 'fixture.invalid', 'server_port' => 7098,
            'dashboard_url' => 'https://panel.invalid/?token=HIDDEN', 'dashboard_token' => 'LOGIN',
        ];
        $id = Db::name('public_nodes')->insertGetId($base + [
            'token' => Encryptor::instance()->encrypt('CONNECT'), 'vhost_http_port' => 8080,
        ]);
        $featured = Db::name('nodes')->insertGetId($base + [
            'tag' => 'official', 'is_public' => 1, 'api_base_url' => '', 'api_password_encrypted' => '',
            'node_token_encrypted' => '', 'full_config_json' => '{"auth":{"token":"CONNECT"}}',
        ]);
        $api = $this->controller(DirectoryApi::class);
        $fetch = $this->controller(FrpcConfig::class);
        foreach ([0, 1, 3, 4, 12, 15, 10, 0] as $bits) {
            Db::name('public_nodes')->where('id', $id)->update(['public_fields' => $bits]);
            Db::name('nodes')->where('id', $featured)->update(['public_fields' => $bits]);
            $item = $api->detail($id)->getData()['data'];
            $top = $api->featured()->getData()['data'][0];
            $list = $api->list()->getData()['data']['items'];
            $listed = array_column($list, null, 'id')[$id];
            self::assertSame($item, $listed);
            $expected = PublicFields::normalize($bits);
            self::assertSame(($expected & 1) ? 'fixture.invalid' : '', $item['server_addr']);
            self::assertSame(($expected & 1) ? 8080 : 0, $item['vhost_http_port']);
            self::assertSame(($expected & 2) ? 'CONNECT' : '', $item['token']);
            self::assertSame(($expected & 4) ? 'https://panel.invalid/' : '', $item['dashboard_url']);
            self::assertSame(($expected & 8) ? 'LOGIN' : '', $item['dashboard_token']);
            self::assertSame($item['server_addr'], $top['connect']['server_addr']);
            self::assertSame($item['token'], $top['connect']['token']);
            self::assertSame($item['dashboard_token'], $top['dashboard_token']);
            self::assertSame(($expected & 1) ? 200 : 401, $fetch->fetch($featured)->getCode());
            self::assertStringNotContainsString('CONNECT', $fetch->fetch($featured)->getContent());
        }
        Db::name('nodes')->where('id', $featured)->update(['is_public' => 0, 'public_fields' => 15]);
        self::assertSame(401, $fetch->fetch($featured)->getCode());
        Db::name('public_nodes')->where('id', $id)->update(['audit_status' => 'pending', 'public_fields' => 15]);
        self::assertSame(404, $api->detail($id)->getCode());
        self::assertSame('', PublicFields::dashboard('https://account:secret@panel.invalid/'));
        self::assertSame(0, PublicFields::normalize(10));
    }

    public function testOperatorCannotRecheckPublicBatchAndWorkerOnlyChecksOneTarget(): void
    {
        $target = Db::name('public_nodes')->insertGetId(['name' => 'target', 'server_addr' => '127.0.0.1']);
        $other = Db::name('public_nodes')->insertGetId(['name' => 'untouched', 'server_addr' => '127.0.0.1']);
        $parent = JobService::push('public_node_health_check_batch');
        $result = ['items' => [['id' => $target, 'raw_status' => 'down'], ['id' => $other, 'raw_status' => 'down']]];
        Job::where('id', $parent)->update(['status' => 'completed', 'result' => json_encode($result)]);
        $post = ['node_id' => $target];
        self::assertSame(403, $this->controller(Jobs::class, 'operator', $parent, $post)->recheck()->getCode());
        $child = $this->controller(Jobs::class, 'admin', $parent, $post)->recheck()->getData()['data']['job_id'];
        $report = (new JobService())->runNext();
        self::assertSame($child, $report['id']);
        self::assertSame('completed', $report['status'], $report['error'] ?? '');
        self::assertSame(1, $report['result']['checked']);
        self::assertSame($target, $report['result']['items'][0]['id']);
        self::assertNull(Db::name('public_nodes')->where('id', $other)->value('last_check_at'));
        self::assertNotNull(Db::name('public_nodes')->where('id', $target)->value('last_check_at'));
    }

    public function testPublicationRequiresAdminAndAppliesToSignedInReaders(): void
    {
        $adminApi = \app\admin\controller\PublicNode::class;
        $id = Db::name('public_nodes')->insertGetId([
            'name' => 'owner-fixture', 'server_addr' => 'test.invalid', 'submitter_id' => 1,
            'api_base_url' => 'https://admin.invalid', 'dashboard_url' => 'https://dashboard.invalid',
        ]);
        $reader = $this->controller($adminApi, 'viewer', $id);
        $readerRequest = (new \ReflectionProperty($reader, 'request'))->getValue($reader);
        $readerRequest->currentUser = (object) ['id' => 2, 'role' => 'viewer'];
        $row = $reader->read()->getData()['data'];
        self::assertSame('', $row['server_addr']);
        self::assertArrayNotHasKey('api_base_url', $row);
        self::assertSame('', array_column($reader->index()->getData()['data']['items'], null, 'id')[$id]['dashboard_url']);
        $attempt = ['public_fields' => 15, 'is_visible' => 1, 'dashboard_token' => 'owner-token'];
        $owner = $this->controller($adminApi, 'viewer', $id, $attempt);
        self::assertSame('test.invalid', $owner->read()->getData()['data']['server_addr']);
        self::assertSame(200, $owner->update()->getCode());
        self::assertSame(0, Db::name('public_nodes')->where('id', $id)->value('public_fields'));
        self::assertSame('', Db::name('public_nodes')->where('id', $id)->value('dashboard_token'));
        self::assertSame(200, $this->controller($adminApi, 'admin', $id, $attempt)->update()->getCode());
        self::assertSame('test.invalid', $reader->read()->getData()['data']['server_addr']);
        self::assertSame(200, $this->controller($adminApi, 'admin', $id, ['public_fields' => 0])->update()->getCode());
        self::assertSame('', $reader->read()->getData()['data']['server_addr']);
    }

    public function testUpgradePreservesExistingPublicScopeOnlyOnce(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $sql = file_get_contents(dirname(__DIR__, 2) . '/database/install.sqlite.sql');
        $sql = preg_replace('/^.*(?:public_fields|recheck_key|idx_jobs_recheck).*$/m', '', $sql);
        $pdo->exec($sql);
        $pdo->exec("INSERT INTO xfrp_public_nodes(name, server_addr, is_visible) VALUES ('hidden','fixture.invalid',0),('visible','fixture.invalid',1)");
        $pdo->exec("INSERT INTO xfrp_nodes(name, server_addr, api_base_url, api_password_encrypted, node_token_encrypted, is_public)
            VALUES ('published', 'fixture.invalid', '', '', '', 1)");
        $pdo->exec("INSERT INTO xfrp_nodes(name, tag, owner_id, server_addr, api_base_url, api_password_encrypted, node_token_encrypted)
            VALUES ('old-official', 'official', 42, 'fixture.invalid', '', '', '')");
        $pdo->exec("INSERT INTO xfrp_public_nodes(name, server_addr, token, delete_time) VALUES
            ('removed-entry', 'fixture.invalid', 'private-fixture', '2026-01-01 00:00:00')");
        $pdo->exec("UPDATE xfrp_public_nodes SET token='private-fixture' WHERE name='visible'");
        $preview = new \ReflectionMethod(XfrpInstall::class, 'publicationPlan');
        $out = new Output('buffer');
        $pdo->exec('PRAGMA query_only = ON');
        $preview->invoke(new XfrpInstall(), $pdo, 'sqlite', $out);
        $text = $out->fetch();
        foreach (['published', '"visible"', 'old-official', '所有者 #42', '停止匿名拉取'] as $expected) {
            self::assertStringContainsString($expected, $text);
        }
        foreach (['"hidden"', 'removed-entry', 'private-fixture', 'fixture.invalid'] as $excluded) {
            self::assertStringNotContainsString($excluded, $text);
        }
        $pdo->exec('PRAGMA query_only = OFF');
        $migrate = new \ReflectionMethod(XfrpInstall::class, 'migrate');
        $migrate->invoke(new XfrpInstall(), $pdo, 'sqlite', new Output('buffer'));
        self::assertSame(15, $pdo->query("SELECT public_fields FROM xfrp_nodes WHERE name='published'")->fetchColumn());
        self::assertSame(0, $pdo->query("SELECT public_fields FROM xfrp_nodes WHERE name='old-official'")->fetchColumn());
        self::assertSame(0, $pdo->query("SELECT public_fields FROM xfrp_public_nodes WHERE name='removed-entry'")->fetchColumn());
        self::assertSame(15, $pdo->query("SELECT public_fields FROM xfrp_public_nodes WHERE name='visible'")->fetchColumn());
        self::assertSame(0, $pdo->query("SELECT public_fields FROM xfrp_public_nodes WHERE name='hidden'")->fetchColumn());
        $pdo->exec('UPDATE xfrp_nodes SET public_fields=1');
        $migrate->invoke(new XfrpInstall(), $pdo, 'sqlite', new Output('buffer'));
        self::assertSame(1, $pdo->query('SELECT public_fields FROM xfrp_nodes')->fetchColumn());
    }
}
