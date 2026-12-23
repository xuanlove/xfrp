"""Validate XFrp lifecycle operations in disposable schemas on a local MySQL service."""

from concurrent.futures import ThreadPoolExecutor
import gzip
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import tempfile

WEB = Path(__file__).resolve().parents[1]

INSTALL = r"""
$mysql = [
    'host' => '127.0.0.1', 'port' => getenv('XFRP_TEST_MYSQL_PORT'),
    'name' => getenv('XFRP_TEST_MYSQL_SCHEMA'), 'user' => 'root',
    'pass' => getenv('XFRP_TEST_MYSQL_PASSWORD'), 'charset' => 'utf8mb4',
];
$schema = DB_DIR . '/install.sql';
$original = file_get_contents($schema);
file_put_contents($schema, $original . "\nINSERT INTO xfrp_missing_fixture VALUES (1);\n");
try {
    try {
        installDatabase('mysql', $mysql, 'fixture-admin', 'FixtureAdmin09');
        throw new LogicException('installer accepted invalid fixture SQL');
    } catch (PDOException $error) {
        $pdo = new PDO("mysql:host=127.0.0.1;port={$mysql['port']};dbname={$mysql['name']}", 'root', $mysql['pass']);
        if ((int) $pdo->query('SELECT COUNT(*) FROM xfrp_users')->fetchColumn() !== 0) {
            throw new LogicException('installation left partially initialized account data', 0, $error);
        }
    }
} finally {
    file_put_contents($schema, $original);
}
$result = installDatabase('mysql', $mysql, 'fixture-admin', 'FixtureAdmin09');
$retry = installDatabase('mysql', $mysql, 'fixture-admin', 'FixtureAdmin09');
if ($result['tables'] < 10 || !$retry['resumed'] || $result['id'] !== $retry['id']) {
    throw new LogicException('installation did not recover the same MySQL schema');
}
atomicInstallFile(ENV_FILE, buildEnvFile('mysql', $mysql, str_repeat('j', 32), str_repeat('e', 32), 'fixture-token'));
echo "MySQL installation interruption and retry passed\n";
"""

WORKER = r"""<?php
declare(strict_types=1);
require __DIR__ . '/vendor/autoload.php';

use app\common\model\Node;
use app\common\model\User;
use app\common\job\NodeHealthCheckBatch;
use app\common\service\ConfigDeployment;
use app\common\service\FrpsApiClient;
use app\common\service\JobService;

$app = new \think\App(__DIR__);
\think\Container::setInstance($app);
$app->initialize();

switch ($argv[1]) {
    case 'seed':
        JobService::push(NodeHealthCheckBatch::type(), []);
        Node::create([
            'name' => 'fixture-node', 'server_addr' => 'localhost',
            'api_base_url' => 'http://127.0.0.1', 'api_password_encrypted' => '',
            'node_token_encrypted' => '', 'config_version' => 1,
            'full_config_json' => ['maxPortsPerClient' => 2],
        ]);
        break;
    case 'claim':
        echo (new JobService())->reserve()?->id ?? 'none';
        break;
    case 'recheck':
        $controller = new \app\admin\controller\Job($app);
        $request = (new \think\Request())->withRoute(['id' => 1])->withPost(['node_id' => 1]);
        $request->currentUser = User::where('username', 'fixture-admin')->findOrFail();
        (new \ReflectionProperty($controller, 'request'))->setValue($controller, $request);
        $result = $controller->recheck()->getData()['data'];
        echo $result['job_id'];
        break;
    case 'filter':
        $controller = new \app\admin\controller\Job($app);
        $request = (new \think\Request())->withGet(['node_id' => 1]);
        $request->currentUser = User::where('username', 'fixture-admin')->findOrFail();
        (new \ReflectionProperty($controller, 'request'))->setValue($controller, $request);
        echo $controller->index()->getData()['data']['total'];
        break;
    case 'deploy':
        $node = Node::where('name', 'fixture-node')->findOrFail();
        $operator = User::where('username', 'fixture-admin')->findOrFail();
        $client = new class('http://127.0.0.1', '', '') extends FrpsApiClient {
            public function updateAdminConfig(array $config, string $adminSecret, int $version = 0): array
            {
                return ['data' => ['version' => $version, 'applied_version' => $version, 'reload' => ['applied' => true]]];
            }
        };
        try {
            $result = (new ConfigDeployment())->deploy(
                $node, $operator, '127.0.0.1', $client, '', ['maxPortsPerClient' => 3], baseVersion: 1
            );
            echo $result['version'];
        } catch (\DomainException $error) {
            echo 'conflict';
        }
        break;
}
"""


def main():
    port = int(os.environ["XFRP_TEST_MYSQL_PORT"])
    password = os.environ["XFRP_TEST_MYSQL_PASSWORD"]
    schema = "xfrp_ci_" + secrets.token_hex(8)
    restored = schema + "_restore"
    env = dict(os.environ, MYSQL_PWD=password, XFRP_TEST_MYSQL_SCHEMA=schema)
    client = ["mysql", "--host=127.0.0.1", f"--port={port}", "--user=root", "--batch", "--skip-column-names"]

    def sql(query, database=None):
        args = [*client, *(["--database=" + database] if database else []), "--execute", query]
        return subprocess.check_output(args, env=env, text=True).strip()

    schemas = []
    try:
        for name in (schema, restored):
            sql(f"CREATE DATABASE {name} CHARACTER SET utf8mb4")
            schemas.append(name)
        with tempfile.TemporaryDirectory(prefix="xfrp-mysql-") as directory:
            site = Path(directory)
            for name in ("app", "config", "vendor", "extend"):
                shutil.copytree(WEB / name, site / name)
            (site / "database").mkdir()
            for name in ("install.sql", "install.sqlite.sql"):
                shutil.copy2(WEB / "database" / name, site / "database" / name)
            shutil.copy2(WEB / "think", site / "think")
            functions = (WEB / "public/install.php").read_text(encoding="utf-8")
            start, end = functions.index("function checkEnvironment("), functions.index("function renderInstalledPage(")
            (site / "install-fixture.php").write_text(
                "<?php\ndefine('DB_DIR', __DIR__ . '/database');\n"
                "define('ENV_FILE', __DIR__ . '/.env');\n" + functions[start:end] + INSTALL, encoding="utf-8",
            )
            (site / "worker-fixture.php").write_text(WORKER, encoding="utf-8")

            def php(*args):
                completed = subprocess.run(
                    ["php", *args], cwd=site, env=env, text=True, stdout=subprocess.PIPE, stderr=subprocess.STDOUT
                )
                if completed.returncode:
                    output = completed.stdout.replace(password, "[redacted]") if password else completed.stdout
                    raise RuntimeError(f"php {' '.join(args)} failed ({completed.returncode}):\n{output}")
                return completed.stdout.strip()

            print(php("install-fixture.php"))
            sql("ALTER TABLE xfrp_users DROP COLUMN totp_secret", schema)
            sql("ALTER TABLE xfrp_nodes DROP COLUMN public_fields", schema)
            sql("ALTER TABLE xfrp_public_nodes DROP COLUMN public_fields", schema)
            sql("ALTER TABLE xfrp_jobs DROP INDEX idx_jobs_recheck, DROP COLUMN recheck_key", schema)
            sql("DROP TABLE xfrp_ops_signals", schema)
            sql("INSERT INTO xfrp_public_nodes(name, server_addr, submitter_id, dashboard_token) "
                "SELECT 'preview-example', 'example.invalid', id, 'preview-private-token' FROM xfrp_users", schema)
            preview = php("think", "xfrp:install", "--upgrade", "--preview-public")
            assert "preview-example" in preview and "提交者 #" in preview
            assert "example.invalid" not in preview and "preview-private-token" not in preview
            assert not sql("SHOW COLUMNS FROM xfrp_public_nodes LIKE 'public_fields'", schema)
            assert not sql("SHOW TABLES LIKE 'xfrp_ops_signals'", schema)
            print("MySQL read-only publication preview and redaction passed")
            for _ in range(2):
                php("think", "xfrp:install", "--upgrade")
            assert sql("SELECT public_fields FROM xfrp_public_nodes WHERE name='preview-example'", schema) == "15"
            assert sql("SHOW COLUMNS FROM xfrp_users LIKE 'totp_secret'", schema).startswith("totp_secret\t")
            assert sql("SELECT username FROM xfrp_users", schema) == "fixture-admin"
            print("MySQL repeated upgrade and account preservation passed")
            php("worker-fixture.php", "seed")

            def compete(action):
                with ThreadPoolExecutor(max_workers=2) as workers:
                    return sorted(workers.map(lambda _: php("worker-fixture.php", action), range(2)))

            assert compete("claim") == ["1", "none"]
            sql("UPDATE xfrp_jobs SET reserved_at = '2000-01-01 00:00:00' WHERE id = 1", schema)
            assert compete("claim") == ["1", "none"]
            assert sql("SELECT attempts FROM xfrp_jobs WHERE id = 1", schema) == "2"
            assert compete("deploy") == ["2", "conflict"]
            assert sql("SELECT COUNT(*) FROM xfrp_node_configs WHERE version = 2", schema) == "1"
            print("MySQL worker lease and configuration version contention passed")

            # Reuse the isolated worker fixture. Competing requests must return a single child.
            sql("""UPDATE xfrp_jobs SET status='completed',
                result='{"items":[{"id":1,"raw_status":"down"}]}' WHERE id=1""", schema)
            children = compete("recheck")
            assert children[0].isdigit() and children[0] == children[1], children
            assert sql("SELECT COUNT(*) FROM xfrp_jobs WHERE recheck_key='1:1'", schema) == "1"
            assert php("worker-fixture.php", "filter") == "2"
            php("think", "xfrp:node-monitor")
            assert sql("SELECT COUNT(*) FROM xfrp_ops_signals WHERE signal_key='cron:node-monitor'", schema) == "1"
            print("MySQL concurrent recheck, target filtering and scheduling evidence passed")

            php("think", "xfrp:backup")
            copies = list((site / "runtime/backups").glob("*.sql.gz"))
            assert len(copies) == 1, copies
            with gzip.open(copies[0], "rb") as dump:
                subprocess.run([*client, "--database=" + restored], input=dump.read(), env=env, check=True)
            assert sql("SELECT username FROM xfrp_users", restored) == "fixture-admin"
            config = sql("SELECT full_config_json FROM xfrp_nodes WHERE name = 'fixture-node'", restored)
            assert json.loads(config)["maxPortsPerClient"] == 3
            print("MySQL backup restore and retained data passed")
    finally:
        for name in reversed(schemas):
            sql(f"DROP DATABASE {name}")


if __name__ == "__main__":
    main()
