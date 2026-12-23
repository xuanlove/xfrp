<?php
declare(strict_types=1);

namespace app\common\service;

use think\facade\Db;

/** 只保留每项最新的运行证据，记录故障不能阻塞业务。 */
final class Operations
{
    private const INTERVALS = [
        'node-monitor' => 300, 'public-node-monitor' => 300,
        'token-refresh' => 300, 'ai-audit' => 600,
        'cleanup' => 86400, 'backup' => 86400,
    ];

    public static function record(string $key, array $data): void
    {
        try {
            $prefix = Db::connect()->getConfig('prefix');
            Db::execute("REPLACE INTO {$prefix}ops_signals (signal_key,value_json) VALUES (?,?)", [
                $key, json_encode($data + ['at' => time()], JSON_THROW_ON_ERROR),
            ]);
        } catch (\Throwable $e) {
            // 旧库升级期间，诊断页会单独提示缺失的迁移。
        }
    }

    public static function signal(string $key): array
    {
        try {
            $raw = Db::name('ops_signals')->where('signal_key', $key)->value('value_json');
            return json_decode((string) $raw, true) ?: [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    public static function runtimeProbe(string $dir): string
    {
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return '无法创建运行目录';
        }
        $name = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . '.probe-' . bin2hex(random_bytes(12));
        $handle = @fopen($name, 'xb');
        if (!$handle) {
            return '无法创建临时文件';
        }
        $value = random_bytes(16);
        $written = @fwrite($handle, $value);
        $closed = @fclose($handle);
        $read = @file_get_contents($name);
        $removed = @unlink($name);
        if (!$closed || $written !== strlen($value)) {
            return '写入临时文件失败';
        }
        if ($read !== $value) {
            return '读回校验失败';
        }
        return $removed ? '' : '删除临时文件失败';
    }

    public static function pulse(int $sleep = 3): void
    {
        static $last = 0;
        if (time() - $last >= 15) {
            self::record('worker', ['interval' => max(15, $sleep)]);
            $last = time();
        }
    }

    public static function worker(): array
    {
        $signal = self::signal('worker');
        $at = $signal['at'] ?? null;
        $limit = max(60, 3 * ($signal['interval'] ?? 15));
        $due = Db::name('jobs')->where('status', 'pending')->where(function ($q) {
            $q->whereNull('available_at')->whereOr('available_at', '<=', date('Y-m-d H:i:s'));
        });
        $first = (clone $due)->fieldRaw('MIN(COALESCE(available_at,create_time)) AS oldest')->find();
        $wait = !empty($first['oldest']) ? max(0, time() - strtotime($first['oldest'])) : 0;
        return [
            'at' => $at, 'limit' => $limit, 'due' => $due->count(), 'wait' => $wait,
            'state' => !$at ? 'unknown' : (time() - $at > $limit ? 'stale' : 'ok'),
            'stats' => JobService::stats(),
        ];
    }

    public static function schedules(): array
    {
        $settings = new SettingService();
        $monitor = $settings->getMonitorConfig();
        $rows = [];
        foreach (self::INTERVALS as $name => $seconds) {
            $entry = self::signal('cron:' . $name);
            $enabled = match ($name) {
                'node-monitor', 'public-node-monitor' => $monitor['enabled'],
                'ai-audit' => $settings->getAiStrategy()['auto_apply'],
                default => true,
            };
            $interval = max(60, (int) env('XFRP_CRON_' . strtoupper(str_replace('-', '_', $name)), $seconds));
            $state = match (true) {
                !$enabled => 'disabled',
                !$entry => 'unknown',
                time() - $entry['start'] > $interval * 2 => 'stale',
                !isset($entry['end']) => 'running',
                $entry['exit'] !== 0 => 'failed',
                default => 'ok',
            };
            $rows[] = compact('name', 'interval', 'state') + $entry;
        }
        return $rows;
    }

    public static function overview(): array
    {
        $driver = (string) config('database.default');
        $missing = array_values(array_filter(['pdo', 'pdo_' . $driver, 'curl', 'openssl', 'mbstring', 'json'],
            static fn ($ext) => !extension_loaded($ext)));
        $migration = true;
        try {
            foreach (['ops_signals' => 'value_json', 'jobs' => 'recheck_key', 'nodes' => 'public_fields',
                'public_nodes' => 'public_fields'] as $table => $field) {
                Db::name($table)->field($field)->limit(1)->select();
            }
        } catch (\Throwable $e) {
            $migration = false;
        }
        return [
            'now' => time(), 'php' => PHP_VERSION, 'missing' => $missing,
            'database' => $driver, 'migration' => $migration, 'runtime' => self::runtimeProbe(runtime_path()),
            'cli' => self::signal('doctor') ?: null, 'worker' => self::worker(), 'schedules' => self::schedules(),
        ];
    }

    public static function diagnosis(array $r): string
    {
        if (($r['raw_status'] ?? $r['status'] ?? 'unknown') === 'unknown') {
            return '未能确认节点状态';
        }
        if (empty($r['tcp']['ok'])) {
            return 'TCP 不可达，请核对地址、端口与网络';
        }
        $error = (string) ($r['api']['error'] ?? '');
        if ($error !== '') {
            return match (true) {
                preg_match('/HTTP (401|403)\b/', $error) === 1 => 'Dashboard 认证失败，请核对管理凭据',
                str_contains($error, 'HTTP 404') => 'Dashboard 路径或节点类型不匹配',
                preg_match('/certificate|ssl|tls/i', $error) === 1 => 'Dashboard TLS 校验失败，请核对证书与域名',
                default => 'Dashboard 回访失败，请检查管理地址和网络',
            };
        }
        if (($r['frp_check']['method'] ?? '') === 'dashboard_bindport' && empty($r['frp_verified'])) {
            return 'Dashboard 报告的 bindPort 与配置不一致';
        }
        return !empty($r['frp_verified']) ? '' : 'TCP 可达，未确认 frp 服务';
    }

    public static function check(int $id, array $result): void
    {
        self::record('check:' . $id, [
            'tcp' => (bool) $result['tcp']['ok'], 'api' => (bool) $result['api']['ok'],
            'detail' => self::diagnosis($result), 'verified' => (bool) ($result['frp_verified'] ?? false),
        ]);
    }
}
