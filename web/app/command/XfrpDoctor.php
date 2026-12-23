<?php
declare(strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use app\common\service\Operations;
use think\facade\Env;

/**
 * 环境自检命令（O1）
 *
 * 用法：
 *   php think xfrp:doctor
 *
 * 检查项：
 *   1. PHP 版本与必需扩展（pdo/pdo_mysql 或 pdo_sqlite/openssl/mbstring/json/curl/gd）
 *   2. 关键密钥配置（JWT_SECRET / ENCRYPT_KEY 非默认值）
 *   3. APP_DEBUG 生产告警
 *   4. 安装锁与数据库连通性、核心表存在性
 *   5. runtime 目录可写
 *   6. Redis：未配置时对多实例部署给出文件状态警告
 *      （登录锁定 / 限速 / 验证码 / JWT 黑名单文件回退均为单实例实现，
 *       多 Web 实例必须配置 Redis，否则状态互不可见）
 *   7. Queue Worker 运行状态（存活心跳与积压时间）
 *   8. 定时任务配置建议（node_monitor 最近活动推断）
 *
 * 退出码：0 = 全部通过（含警告）；1 = 存在错误项
 */
class XfrpDoctor extends Command
{
    /** @var int 错误计数 */
    protected int $errors = 0;

    protected function configure()
    {
        $this->setName('xfrp:doctor')
            ->setDescription('环境自检：PHP 扩展/密钥/数据库/Redis/文件状态依赖/Worker 状态')
            ->addOption('skip-db', null, Option::VALUE_NONE, '跳过数据库相关检查（DB 未安装时）');
    }

    protected function execute(Input $input, Output $output)
    {
        $output->info('XFrp 环境自检');
        $output->writeln('');

        $this->checkPhp($output);
        $this->checkSecrets($output);
        $runtime = $this->checkRuntime($output);
        $this->checkRedis($output);

        if (!$input->getOption('skip-db')) {
            $this->checkDatabase($output);
            Operations::record('doctor', ['runtime' => $runtime, 'php' => PHP_VERSION]);
            $this->checkQueueWorker($output);
            $this->checkCron($output);
        } else {
            $output->writeln('[SKIP] 数据库相关检查（--skip-db）');
        }

        $output->writeln('');
        if ($this->errors > 0) {
            $output->error("自检完成：发现 {$this->errors} 个错误，请修复后重试");
            return 1;
        }
        $output->info('自检完成：未发现错误');
        return 0;
    }

    protected function checkPhp(Output $output): void
    {
        $output->writeln('[PHP]');
        $ver = PHP_VERSION;
        if (version_compare($ver, '8.0.0', '>=')) {
            $output->writeln("  [OK] PHP 版本 {$ver}");
        } else {
            $this->fail($output, "PHP 版本过低（{$ver}，需要 >= 8.0）");
        }

        $extensions = ['pdo', 'openssl', 'mbstring', 'json', 'curl'];
        $driver = strtolower((string) Env::get('DB_DRIVER', 'mysql'));
        if ($driver === 'sqlite') {
            $extensions[] = 'pdo_sqlite';
        } else {
            $extensions[] = 'pdo_mysql';
        }
        foreach ($extensions as $ext) {
            if (extension_loaded($ext)) {
                $output->writeln("  [OK] 扩展 {$ext}");
            } else {
                $this->fail($output, "缺少扩展 {$ext}（php.ini 中启用）");
            }
        }
        // gd 可选（图形验证码需要）
        if (extension_loaded('gd')) {
            $output->writeln('  [OK] 扩展 gd（图形验证码可用）');
        } else {
            $output->writeln('  [WARN] 未安装 gd 扩展：开启图形验证码功能前需安装');
        }
        $output->writeln('');
    }

    protected function checkSecrets(Output $output): void
    {
        $output->writeln('[密钥配置]');
        $jwtSecret = (string) Env::get('JWT_SECRET', '');
        $encryptKey = (string) Env::get('ENCRYPT_KEY', '');

        if ($jwtSecret === '') {
            $this->fail($output, 'JWT_SECRET 未配置');
        } elseif (str_contains($jwtSecret, 'please-change')) {
            $this->fail($output, 'JWT_SECRET 仍为示例默认值，必须修改');
        } else {
            $output->writeln('  [OK] JWT_SECRET 已配置（' . strlen($jwtSecret) . ' 字符）');
        }

        if ($encryptKey === '') {
            $this->fail($output, 'ENCRYPT_KEY 未配置');
        } elseif (str_contains($encryptKey, 'please-change')) {
            $this->fail($output, 'ENCRYPT_KEY 仍为示例默认值，必须修改');
        } else {
            $output->writeln('  [OK] ENCRYPT_KEY 已配置（' . strlen($encryptKey) . ' 字符）');
        }

        if (Env::get('APP_DEBUG', false)) {
            $output->writeln('  [WARN] APP_DEBUG=true：生产环境必须关闭');
        } else {
            $output->writeln('  [OK] APP_DEBUG 已关闭');
        }
        $output->writeln('');
    }

    protected function checkRuntime(Output $output): string
    {
        $output->writeln('[运行时目录]');
        $error = Operations::runtimeProbe(runtime_path());
        if ($error === '') {
            $output->writeln('  [OK] runtime 临时文件创建、写入、读回和删除正常');
        } else {
            $this->fail($output, 'runtime ' . $error . '，请检查权限');
        }
        return $error;
    }

    protected function checkRedis(Output $output): void
    {
        $output->writeln('[Redis / 多实例部署]');
        $host = (string) Env::get('REDIS_HOST', '127.0.0.1');
        $port = (int) Env::get('REDIS_PORT', 6379);
        $configured = (string) Env::get('REDIS_HOST', '') !== '';

        if (!$configured) {
            $output->writeln('  [WARN] 未配置 Redis（REDIS_HOST 为空）');
            $output->writeln('        以下功能使用本地文件实现，仅支持单 Web 实例部署：');
            $output->writeln('        - 登录失败锁定 / TOTP 失败锁定（runtime/login_fail_*.json）');
            $output->writeln('        - 写接口限速（runtime/ratelimit/）');
            $output->writeln('        - 图形验证码（runtime/captcha/）');
            $output->writeln('        - JWT 黑名单文件回退（runtime/jwt_blacklist.json）');
            $output->writeln('        多实例 / 负载均衡部署必须配置 Redis，否则各实例状态互不可见');
            return;
        }

        if (!extension_loaded('redis') && !class_exists('\Predis\Client')) {
            $this->fail($output, '已配置 Redis 但缺少 redis 扩展或 predis 包');
            return;
        }

        try {
            $start = microtime(true);
            $client = new \Predis\Client([
                'scheme' => 'tcp',
                'host'   => $host,
                'port'   => $port,
                'password' => (string) Env::get('REDIS_PASSWORD', '') ?: null,
            ]);
            $client->ping();
            $ms = (int) round((microtime(true) - $start) * 1000);
            $output->writeln("  [OK] Redis 连接正常（{$host}:{$port}, {$ms}ms）");
            $cacheDriver = (string) Env::get('CACHE_DRIVER', 'file');
            if ($cacheDriver !== 'redis') {
                $output->writeln('  [WARN] Redis 可用但 CACHE_DRIVER 不是 redis，缓存仍走文件');
            }
        } catch (\Throwable $e) {
            $this->fail($output, "Redis 连接失败（{$host}:{$port}）: " . $e->getMessage());
        }
        $output->writeln('');
    }

    protected function checkDatabase(Output $output): void
    {
        $output->writeln('[数据库]');
        $lock = dirname(__DIR__, 2) . '/database/.installed.lock';
        if (!is_file($lock)) {
            $output->writeln('  [WARN] 安装锁不存在：尚未执行安装（install.php / xfrp:install）');
        } else {
            $output->writeln('  [OK] 安装锁存在（已安装）');
        }

        try {
            $start = microtime(true);
            Db::query('SELECT 1');
            $ms = (int) round((microtime(true) - $start) * 1000);
            $driver = strtolower((string) Env::get('DB_DRIVER', 'mysql'));
            $output->writeln("  [OK] 数据库连接正常（{$driver}, {$ms}ms）");
        } catch (\Throwable $e) {
            $this->fail($output, '数据库连接失败: ' . $e->getMessage());
            $output->writeln('');
            return;
        }

        // 核心表检查
        $prefix = Db::connect()->getConfig('prefix');
        $tables = ['users', 'nodes', 'node_stats', 'node_configs', 'public_nodes', 'settings', 'audit_logs', 'jobs', 'node_stats_daily', 'ops_signals'];
        $missing = [];
        foreach ($tables as $t) {
            try {
                Db::query("SELECT 1 FROM {$prefix}{$t} LIMIT 1");
            } catch (\Throwable $e) {
                $missing[] = $prefix . $t;
            }
        }
        if ($missing === []) {
            $output->writeln('  [OK] 核心表全部存在');
        } else {
            $this->fail($output, '缺失表: ' . implode(', ', $missing) . '（执行 php think xfrp:install --upgrade 补齐）');
        }
        $output->writeln('');
    }

    protected function checkQueueWorker(Output $output): void
    {
        $output->writeln('[异步 Queue Worker]');
        try {
            $w = Operations::worker();
            $message = match ($w['state']) {
                'ok' => '[OK] 最近收到常驻 Worker 心跳',
                'stale' => '[WARN] 心跳过期，请核对长任务与进程守护状态',
                default => '[INFO] 尚无常驻 Worker 心跳',
            };
            $output->writeln("  {$message}，到期待执行 {$w['due']}，最长等待 {$w['wait']} 秒，超期租约 {$w['stats']['lease_expired']}");
        } catch (\Throwable $e) {
            $output->writeln('  [SKIP] 请检查数据库与迁移状态');
        }
    }

    protected function checkCron(Output $output): void
    {
        $output->writeln('[定时任务]');
        try {
            foreach (Operations::schedules() as $row) {
                $output->writeln("  xfrp:{$row['name']} {$row['state']}，预期间隔 {$row['interval']} 秒");
            }
        } catch (\Throwable $e) {
            $output->writeln('  [SKIP] 无法读取定时执行记录，请核对数据库连接');
        }
    }

    protected function fail(Output $output, string $message): void
    {
        $this->errors++;
        $output->writeln("  [FAIL] {$message}");
    }
}
