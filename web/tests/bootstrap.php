<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

$root = dirname(__DIR__);
$directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'xfrp-unit-' . bin2hex(random_bytes(8));
if (!mkdir($directory, 0700)) {
    throw new RuntimeException('Cannot create temporary test directory');
}

$app = new \think\App($root);
$app->setEnvName('xfrp_unit_no_local_env')->setRuntimePath($directory . DIRECTORY_SEPARATOR);
\think\Container::setInstance($app);
$app->env->set([
    'DB_DRIVER' => 'sqlite',
    'ENCRYPT_KEY' => 'unit-test-encryption-key',
    'ENCRYPT_KEY_LEGACY' => 'unit-test-legacy-key-a,unit-test-legacy-key-b',
    'JWT_SECRET' => 'unit-test-signing-key-with-at-least-32-bytes',
]);
$app->initialize();

$database = $directory . DIRECTORY_SEPARATOR . 'unit.sqlite';
$app->config->set([
    'default' => 'sqlite',
    'connections' => ['sqlite' => array_replace($app->config->get('database.connections.sqlite'), ['database' => $database])],
], 'database');
$pdo = new PDO('sqlite:' . $database);
$pdo->exec(file_get_contents($root . '/database/install.sqlite.sql'));
unset($pdo);

register_shutdown_function(static function () use ($directory): void {
    foreach (glob($directory . DIRECTORY_SEPARATOR . 'unit.sqlite*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($directory);
});
date_default_timezone_set('Asia/Shanghai');
