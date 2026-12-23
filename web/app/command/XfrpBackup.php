<?php
declare(strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use think\facade\Env;

/**
 * 数据库备份命令（O3）
 *
 * 用法：
 *   php think xfrp:backup                  # 备份到 runtime/backups/
 *   php think xfrp:backup --out=/data/bak  # 指定输出目录
 *   php think xfrp:backup --keep=7         # 备份后仅保留最近 7 份
 *   php think xfrp:backup --gzip           # 压缩备份文件（MySQL dump 默认开启）
 *
 * 驱动支持：
 *   - SQLite：优先 VACUUM INTO（在线一致性备份，3.27+），降级为文件复制
 *   - MySQL ：调用 mysqldump（--single-transaction 保证 InnoDB 一致性，
 *             不锁表），未找到 mysqldump 时报错并提示
 *
 * 建议加入 crontab 每日备份：
 *   0 4 * * *  cd /path/to/web && php think xfrp:backup --keep=7
 *
 * 注意：备份文件包含节点 token 等敏感数据（虽然密文存储），
 * 输出目录应设置严格权限（0700）并确保不在 Web 可访问路径。
 */
class XfrpBackup extends Command
{
    use TracksSchedule;

    protected function configure()
    {
        $this->setName('xfrp:backup')
            ->setDescription('备份数据库到 runtime/backups（SQLite: VACUUM INTO / MySQL: mysqldump）')
            ->addOption('out', null, Option::VALUE_OPTIONAL, '输出目录（默认 runtime/backups）', '')
            ->addOption('keep', null, Option::VALUE_OPTIONAL, '备份后保留最近 N 份（0=不清理）', 0)
            ->addOption('no-gzip', null, Option::VALUE_NONE, 'MySQL 备份不压缩（默认 gzip）');
    }

    protected function runScheduled(Input $input, Output $output)
    {
        $driver = strtolower((string) Env::get('DB_DRIVER', 'mysql'));
        $outDir = (string) $input->getOption('out');
        if ($outDir === '') {
            $outDir = runtime_path() . 'backups';
        }
        if (!is_dir($outDir) && !@mkdir($outDir, 0700, true)) {
            $output->error("无法创建备份目录: {$outDir}");
            return 1;
        }

        $ts = date('Ymd_His') . '_' . bin2hex(random_bytes(4));
        $keep = max(0, (int) $input->getOption('keep'));
        $noGzip = (bool) $input->getOption('no-gzip');

        $output->info("XFrp 数据库备份（驱动: {$driver}）");
        $output->info("输出目录: {$outDir}");

        if ($driver === 'sqlite') {
            $path = $this->backupSqlite($outDir, $ts, $output);
        } elseif ($driver === 'mysql') {
            $path = $this->backupMysql($outDir, $ts, !$noGzip, $output);
        } else {
            $output->error("不支持的数据库驱动: {$driver}");
            return 1;
        }

        if ($path === null) {
            return 1;
        }

        $size = filesize($path) ?: 0;
        $output->info(sprintf('备份完成: %s（%.2f MB）', $path, $size / 1048576));

        if ($keep > 0) {
            $pruned = $this->pruneOldBackups($outDir, $keep);
            if ($pruned > 0) {
                $output->info("已清理 {$pruned} 份旧备份（保留最近 {$keep} 份）");
            }
        }

        $output->info('提示: 备份包含加密的敏感字段，请将备份目录权限设为 0700 并定期转存异地。');
        return 0;
    }

    /**
     * SQLite 备份：优先 VACUUM INTO（在线一致性快照）
     */
    protected function backupSqlite(string $outDir, string $ts, Output $output): ?string
    {
        $db = Db::connect('sqlite');
        $sqlitePath = (string) $db->getConfig('database');
        if (!is_file($sqlitePath)) {
            $output->error("SQLite 数据库文件不存在: {$sqlitePath}");
            return null;
        }

        $target = $outDir . DIRECTORY_SEPARATOR . "xfrp_{$ts}.sqlite";

        $temporary = tempnam($outDir, '.xfrp-sqlite-');
        if ($temporary === false || realpath(dirname($temporary)) !== realpath($outDir)) {
            if ($temporary !== false) {
                @unlink($temporary);
            }
            $output->error('无法在备份目录创建临时快照');
            return null;
        }

        try {
            $db->execute("VACUUM INTO '" . str_replace("'", "''", $temporary) . "'");
            $snapshot = new \PDO('sqlite:' . $temporary);
            $check = $snapshot->query('PRAGMA quick_check');
            $valid = $check !== false && $check->fetchColumn() === 'ok';
            unset($check, $snapshot);
            if (!$valid || !rename($temporary, $target)) {
                throw new \RuntimeException('快照校验或发布失败');
            }
            return $target;
        } catch (\Throwable $e) {
            $output->error('生成一致性 SQLite 快照失败：' . $e->getMessage());
            return null;
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    /**
     * MySQL 备份：mysqldump --single-transaction（InnoDB 一致性，不锁表）
     */
    protected function backupMysql(string $outDir, string $ts, bool $gzip, Output $output): ?string
    {
        $host     = (string) Env::get('DB_HOST', '127.0.0.1');
        $port     = (string) Env::get('DB_PORT', '3306');
        $dbname   = (string) Env::get('DB_NAME', 'xfrp');
        $user     = (string) Env::get('DB_USER', 'root');
        $pass     = (string) Env::get('DB_PASS', '');
        $charset  = (string) Env::get('DB_CHARSET', 'utf8mb4');

        $mysqldump = $this->findBinary('mysqldump');
        if ($mysqldump === null) {
            $output->error('未找到 mysqldump 可执行文件（PATH 中），请安装 MySQL client 或将其加入 PATH');
            return null;
        }

        $useGzip = $gzip && function_exists('gzopen');
        if ($gzip && !$useGzip) {
            $output->warning('未启用 PHP zlib，本次备份将以未压缩 SQL 输出');
        }
        $outFile = $outDir . DIRECTORY_SEPARATOR . "xfrp_{$ts}.sql" . ($useGzip ? '.gz' : '');
        $temporary = tempnam($outDir, '.xfrp-dump-');
        if ($temporary === false || realpath(dirname($temporary)) !== realpath($outDir)) {
            if ($temporary !== false) {
                @unlink($temporary);
            }
            $output->error('无法在备份目录创建临时文件');
            return null;
        }

        $compressed = null;
        try {
            $command = [
                $mysqldump,
                '--host=' . $host,
                '--port=' . $port,
                '--user=' . $user,
                '--single-transaction',
                '--quick',
                '--routines',
                '--default-character-set=' . $charset,
                '--',
                $dbname,
            ];
            $env = getenv();
            $env['MYSQL_PWD'] = $pass;
            $process = proc_open($command, [1 => ['file', $temporary, 'wb'], 2 => ['pipe', 'w']], $pipes, null, $env);
            if (!is_resource($process)) {
                throw new \RuntimeException('无法启动 mysqldump 进程');
            }
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[2]);
            $exitCode = proc_close($process);
            clearstatcache(true, $temporary);
            if ($exitCode !== 0 || !filesize($temporary)) {
                throw new \RuntimeException("mysqldump 未生成完整备份（exit {$exitCode}）：" . trim($stderr));
            }

            $ready = $temporary;
            if ($useGzip) {
                $compressed = tempnam($outDir, '.xfrp-gzip-');
                if ($compressed === false || realpath(dirname($compressed)) !== realpath($outDir)) {
                    throw new \RuntimeException('无法创建 gzip 临时文件');
                }
                $this->compressBackup($temporary, $compressed);
                $ready = $compressed;
            }
            if (!rename($ready, $outFile)) {
                throw new \RuntimeException('发布备份文件失败');
            }
            return $outFile;
        } catch (\Throwable $e) {
            $output->error($e->getMessage());
            return null;
        } finally {
            foreach ([$temporary, $compressed] as $path) {
                if (is_string($path) && is_file($path)) {
                    @unlink($path);
                }
            }
        }
    }

    private function compressBackup(string $source, string $target): void
    {
        $input = fopen($source, 'rb');
        if ($input === false) {
            throw new \RuntimeException('无法读取 SQL 备份');
        }
        try {
            $output = gzopen($target, 'wb');
            if ($output === false) {
                throw new \RuntimeException('无法写入 gzip 备份');
            }
            try {
                while (!feof($input)) {
                    $chunk = fread($input, 65536);
                    if ($chunk === false || ($chunk !== '' && gzwrite($output, $chunk) !== strlen($chunk))) {
                        throw new \RuntimeException('gzip 备份写入失败');
                    }
                }
            } finally {
                $closed = gzclose($output);
            }
            if (!$closed) {
                throw new \RuntimeException('gzip 备份关闭失败');
            }
        } finally {
            fclose($input);
        }
    }

    /**
     * 清理旧备份（按文件名时间戳排序，保留最近 N 份）
     */
    protected function pruneOldBackups(string $outDir, int $keep): int
    {
        $files = array_filter(
            glob($outDir . DIRECTORY_SEPARATOR . 'xfrp_*') ?: [],
            static fn (string $path): bool => preg_match('/\.(sqlite|sql|sql\.gz)$/D', $path) === 1
        );
        sort($files);
        $pruned = 0;
        while (count($files) > $keep) {
            $oldest = array_shift($files);
            if ($oldest && @unlink($oldest)) {
                $pruned++;
                if (str_ends_with($oldest, '.sqlite')) {
                    foreach (['-wal', '-shm'] as $suffix) {
                        if (is_file($oldest . $suffix)) {
                            @unlink($oldest . $suffix);
                        }
                    }
                }
            }
        }
        return $pruned;
    }

    /**
     * 在 PATH 中查找可执行文件（Windows 检查 .exe/.bat/.cmd）
     */
    protected function findBinary(string $name): ?string
    {
        if (PHP_OS_FAMILY === 'Windows') {
            foreach (['.exe', ''] as $ext) {
                $where = shell_exec('where ' . escapeshellarg($name . $ext) . ' 2>NUL');
                if (!empty($where)) {
                    $line = trim(explode("\n", (string) $where)[0]);
                    if ($line !== '' && is_file($line)) {
                        return $line;
                    }
                }
            }
            return null;
        }
        $out = trim((string) shell_exec('command -v ' . escapeshellarg($name) . ' 2>/dev/null'));
        return ($out !== '' && is_file($out)) ? $out : null;
    }
}
