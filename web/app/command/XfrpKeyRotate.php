<?php
declare(strict_types=1);

namespace app\command;

use app\common\service\Encryptor;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Db;
use think\facade\Env;

/**
 * ENCRYPT_KEY 密钥轮换命令（O4）
 *
 * 背景：ENCRYPT_KEY 用于 AES-256-GCM 加密所有敏感字段（节点 token /
 * API 密码 / admin_secret / 用户 TOTP 密钥 / 设置中的 AI key / SMTP 密码）。
 * 密钥一旦泄露只能整体轮换，此前无任何轮换手段。
 *
 * 用法：
 *   php think xfrp:key-rotate                 # 交互终端弹出确认（默认随机新密钥）
 *   php think xfrp:key-rotate --key=NEW_KEY   # 指定新密钥
 *   php think xfrp:key-rotate --yes           # 非交互环境（CI/计划任务）显式确认
 *   php think xfrp:key-rotate --dry-run       # 仅统计待重加密字段数
 *
 * 三阶段流程（保证任一阶段崩溃后所有数据仍可解密、可直接重跑恢复）：
 *   阶段 1（预写 .env）：ENCRYPT_KEY 保持旧值，ENCRYPT_KEY_LEGACY 前置新密钥。
 *          此后即使进程重启，旧密钥行（主密钥解开）与新密钥行（legacy 解开）都可读。
 *   阶段 2（重加密）：逐表逐行 旧密钥解密 → 新密钥加密 → 写回。
 *   阶段 3（切换 .env）：ENCRYPT_KEY=新值，ENCRYPT_KEY_LEGACY=旧值+原有 legacy
 *          （原有 legacy 保留，兜底解密失败被跳过的行）。
 *
 * 崩溃恢复：任意阶段中断后直接重跑——已重加密为「上一轮新密钥」的行经
 * legacy 回退解开并再次重加密；.env 的 legacy 列表始终覆盖全部在用密钥。
 *
 * 覆盖字段：
 *      - xfrp_nodes:            api_password_encrypted / node_token_encrypted / admin_secret_encrypted
 *      - xfrp_public_nodes:     token / api_password / node_token / admin_secret
 *      - xfrp_users:            totp_secret
 *      - xfrp_settings:         ai_api_key / smtp_password
 */
class XfrpKeyRotate extends Command
{
    /**
     * 需要重加密的目标：
     *   - columns 模式：fields 为表列名
     *   - keyvalue 模式：xfrp_settings 表，keys 为设置键，加密值在 value 列
     */
    protected const TARGETS = [
        // 两张表的 dashboard_token 均由 TokenRefreshService 直接写入，独立于 ENCRYPT_KEY。
        ['table' => 'nodes',        'type' => 'columns',  'fields' => ['api_password_encrypted', 'node_token_encrypted', 'admin_secret_encrypted']],
        ['table' => 'public_nodes', 'type' => 'columns',  'fields' => ['token', 'api_password', 'node_token', 'admin_secret']],
        ['table' => 'users',        'type' => 'columns',  'fields' => ['totp_secret']],
        ['table' => 'settings',     'type' => 'keyvalue', 'keys'   => ['ai_api_key', 'smtp_password']],
    ];

    protected function configure()
    {
        $this->setName('xfrp:key-rotate')
            ->setDescription('轮换 ENCRYPT_KEY：全量重加密敏感字段并原子更新 .env（非交互环境需 --yes）')
            ->addOption('key', null, Option::VALUE_OPTIONAL, '指定新密钥（默认随机生成 32 字节）', '')
            ->addOption('yes', 'y', Option::VALUE_NONE, '跳过交互确认（非交互环境必须显式传入）')
            ->addOption('dry-run', null, Option::VALUE_NONE, '仅统计待重加密字段，不做修改');
    }

    protected function execute(Input $input, Output $output)
    {
        $dryRun    = (bool) $input->getOption('dry-run');
        $assumeYes = (bool) $input->getOption('yes');

        $envFile = $this->rootPath() . '.env';
        if (!is_file($envFile)) {
            $output->error("未找到 .env 文件: {$envFile}");
            return 1;
        }

        // 当前密钥（运行中的 Env 已加载；确保非空）
        $oldKey = (string) Env::get('ENCRYPT_KEY', '');
        if ($oldKey === '') {
            $output->error('ENCRYPT_KEY 未配置，无法轮换');
            return 1;
        }

        // 新密钥
        $newKey = (string) $input->getOption('key');
        if ($newKey === '') {
            $newKey = bin2hex(random_bytes(32));
        }
        if (strlen($newKey) < 16) {
            $output->error('新密钥长度过短（至少 16 字符）');
            return 1;
        }
        if ($newKey === $oldKey) {
            $output->error('新密钥与当前密钥相同，无需轮换');
            return 1;
        }

        // 既有 legacy 列表（轮换全程保留，兜底未迁移行）
        $existingLegacy = array_filter(array_map('trim', explode(',', (string) Env::get('ENCRYPT_KEY_LEGACY', ''))));

        $output->info('ENCRYPT_KEY 轮换');
        $output->info('  旧密钥: ' . $this->maskKey($oldKey));
        $output->info('  新密钥: ' . $this->maskKey($newKey));
        if ($existingLegacy !== []) {
            $output->info('  既有 legacy 密钥: ' . count($existingLegacy) . ' 个（轮换后保留）');
        }

        $prefix = Db::connect()->getConfig('prefix');

        // dry-run：统计需要重加密的非空加密字段
        if ($dryRun) {
            $total = 0;
            foreach (self::TARGETS as $target) {
                $count = $this->countTargetRows($prefix, $target);
                $what = $target['type'] === 'keyvalue'
                    ? implode(', ', $target['keys'])
                    : implode(', ', $target['fields']);
                $output->info(sprintf('  %s%s: %d 行含加密字段（%s）', $prefix, $target['table'], $count, $what));
                $total += $count;
            }
            $output->info("dry-run 完成：共 {$total} 行待重加密，未做任何修改");
            return 0;
        }

        // 确认：--yes 显式确认 / 交互终端 y·N / 非交互且无 --yes 一律拒绝
        if (!$this->confirm($assumeYes, $output)) {
            $output->info('已取消');
            return 0;
        }

        // 并发互斥：两个轮换进程同时执行会交错重加密（各自 newKey 不同），
        // 产生「A 加密 → B 用 A 的行做旧值再加密」的数据混乱。进程内 flock 互斥。
        $runtime = runtime_path();
        // 备份恢复后可能没有运行目录。创建失败时复查，兼容另一进程刚创建目录的情况。
        if (!is_dir($runtime) && !@mkdir($runtime, 0750, true) && !is_dir($runtime)) {
            $output->error("无法创建运行目录 {$runtime}，请检查路径及父目录权限");
            return 1;
        }
        $lockFp = @fopen($runtime . 'key-rotate.lock', 'c');
        if ($lockFp === false) {
            $output->error("无法打开密钥轮换锁文件，请检查 {$runtime} 的写入权限及文件类型");
            return 1;
        }
        if (!flock($lockFp, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($lockFp);
            $output->error($wouldBlock
                ? '另一个密钥轮换进程正在运行，请勿并发执行'
                : '无法锁定密钥轮换文件，请检查文件系统是否支持文件锁');
            return 1;
        }

        try {
            return $this->runRotation($envFile, $oldKey, $newKey, $existingLegacy, $prefix, $output);
        } finally {
            flock($lockFp, LOCK_UN);
            fclose($lockFp);
        }
    }

    /**
     * 执行三阶段轮换（在互斥锁保护下调用）
     */
    protected function runRotation(string $envFile, string $oldKey, string $newKey, array $existingLegacy, string $prefix, Output $output): int
    {
        // ---- 阶段 1：预写 .env（主密钥不变，legacy 前置新密钥）----
        // 此后任何时刻崩溃/重启，已重加密（新密钥）与未重加密（旧密钥）的行都可解密
        $phase1Legacy = $this->mergeLegacyList($existingLegacy, [$newKey], $oldKey);
        if (!$this->writeEnv($envFile, $oldKey, $phase1Legacy)) {
            $output->error('.env 预写失败，轮换中止（数据库未做任何修改）');
            return 1;
        }
        $output->info('阶段 1/3：.env 已预写（新密钥进入 ENCRYPT_KEY_LEGACY，主密钥不变）');

        // ---- 阶段 2：全量重加密 ----
        $rotated = 0;
        $failed = 0;
        foreach (self::TARGETS as $target) {
            [$r, $f] = $this->rotateTarget($prefix, $target, $oldKey, $newKey, $output);
            $rotated += $r;
            $failed += $f;
        }
        $output->info("阶段 2/3：已重加密 {$rotated} 行");
        if ($failed > 0) {
            $output->error("仍有 {$failed} 行无法重加密，保留当前主密钥及全部兼容密钥");
            return 1;
        }

        // ---- 阶段 3：切换 .env（新密钥升主，旧密钥入 legacy）----
        $phase3Legacy = $this->mergeLegacyList($existingLegacy, [$oldKey], $newKey);
        if (!$this->writeEnv($envFile, $newKey, $phase3Legacy)) {
            $output->error('.env 切换失败，保留阶段 1 的配置以继续解密。请排查写入权限后重试。');
            return 1;
        }
        $output->info('阶段 3/3：.env 已切换（新密钥升主，旧密钥保留在 legacy）');

        $output->info('');
        $output->info('轮换完成！后续步骤：');
        $output->info('  1. 重启 Queue Worker: systemctl restart xfrp-queue-work（或你的守护方式）');
        $output->info('  2. 重载 PHP-FPM / 重启 Web 服务，使运行中的进程加载新密钥');
        $output->info('  3. 核验所有密文字段均能使用新主密钥解密后，再清理兼容密钥');
        return 0;
    }

    /**
     * 确认操作：
     *   - --yes 显式确认；
     *   - 交互终端（stdin 为 tty）弹出 y/N 提示；
     *   - 非交互环境（管道 / CI / 计划任务）且未传 --yes：一律拒绝。
     *
     * 历史缺陷：曾用 posix_isatty 判断——Windows 无此函数导致计划任务中
     * fgets(STDIN) 立即返回 false 被误拒；Linux 管道下反而自动放行破坏性
     * 操作。stream_isatty（PHP>=7.2）跨平台且方向正确。
     */
    protected function confirm(bool $assumeYes, Output $output): bool
    {
        if ($assumeYes) {
            return true;
        }
        if (!defined('STDIN') || !stream_isatty(STDIN)) {
            $output->error('非交互环境：密钥轮换为破坏性操作，请显式传入 --yes 确认');
            return false;
        }
        $output->writeln('此操作将重写数据库全部加密字段并分两步修改 .env，建议先执行 xfrp:backup。');
        $output->write('确认继续？[y/N] ');
        $answer = strtolower(trim((string) fgets(STDIN)));
        return $answer === 'y' || $answer === 'yes';
    }

    /**
     * 合并 legacy 密钥列表：prepend 前置、去重、排除主密钥（主密钥不必重复出现在 legacy）
     * @param string[] $existing 既有 legacy 列表
     * @param string[] $prepend  前置的新条目
     * @param string   $primary  当前主密钥（从结果中排除）
     */
    protected function mergeLegacyList(array $existing, array $prepend, string $primary): string
    {
        $all = array_values(array_unique(array_merge($prepend, $existing)));
        $all = array_values(array_filter($all, static fn (string $k): bool => $k !== '' && $k !== $primary));
        return implode(',', $all);
    }

    /**
     * 统计含非空加密字段的行数
     * @param array{table:string,type:string,fields?:array,keys?:array} $target
     */
    protected function countTargetRows(string $prefix, array $target): int
    {
        $table = $prefix . $target['table'];
        $query = Db::table($table);
        if ($target['type'] === 'keyvalue') {
            $query->where(function ($q) use ($target) {
                foreach ($target['keys'] as $k) {
                    $q->whereOr(function ($q2) use ($k) {
                        $q2->where('key', $k)->where('value', '<>', '');
                    });
                }
            });
        } else {
            $query->where(function ($q) use ($target) {
                foreach ($target['fields'] as $f) {
                    $q->whereOr($f, '<>', '');
                }
            });
        }
        return (int) $query->count();
    }

    /**
     * 重加密单个目标：旧密钥解密 → 新密钥加密 → 写回
     * @param array{table:string,type:string,fields?:array,keys?:array} $target
     * @return array {0: 成功行数, 1: 跳过行数}
     */
    protected function rotateTarget(string $prefix, array $target, string $oldKey, string $newKey, Output $output): array
    {
        $table = $prefix . $target['table'];
        $rotated = 0;
        $skipped = 0;

        // keyvalue 模式：加密值在 value 列，行为 key IN (...)
        if ($target['type'] === 'keyvalue') {
            $rows = Db::table($table)
                ->whereIn('key', $target['keys'])
                ->where('value', '<>', '')
                ->select();
            foreach ($rows as $row) {
                $cipher = (string) ($row['value'] ?? '');
                try {
                    $plain = Encryptor::decryptWith($cipher, $oldKey);
                } catch (\Throwable $e) {
                    try {
                        $plain = Encryptor::instance()->decrypt($cipher);
                    } catch (\Throwable $e2) {
                        $skipped++;
                        $output->warning(sprintf('  %s[%s] 解密失败，跳过（id=%s）', $table, (string) $row['key'], (string) ($row['id'] ?? '?')));
                        continue;
                    }
                }
                Db::table($table)->where('id', (int) $row['id'])
                    ->update(['value' => Encryptor::encryptWith($plain, $newKey)]);
                $rotated++;
            }
            return [$rotated, $skipped];
        }

        // columns 模式：逐行逐字段处理
        $fields = $target['fields'];
        $cond = [];
        foreach ($fields as $f) {
            $cond[] = [$f, '<>', ''];
        }
        $query = Db::table($table);
        $query->where(function ($q) use ($cond) {
            foreach ($cond as $c) {
                $q->whereOr(...$c);
            }
        });

        foreach ($query->select() as $row) {
            $update = [];
            $rowHasValue = false;
            foreach ($fields as $f) {
                $cipher = (string) ($row[$f] ?? '');
                if ($cipher === '') {
                    continue;
                }
                $rowHasValue = true;
                try {
                    $plain = Encryptor::decryptWith($cipher, $oldKey);
                } catch (\Throwable $e) {
                    // 旧密钥解不开：尝试当前实例（主密钥 + 全量 legacy）再解一次，
                    // 覆盖「上一轮轮换崩溃遗留的中间态密钥」场景
                    try {
                        $plain = Encryptor::instance()->decrypt($cipher);
                    } catch (\Throwable $e2) {
                        $skipped++;
                        $output->warning(sprintf('  %s.%s 解密失败，跳过（id=%s）', $table, $f, (string) ($row['id'] ?? '?')));
                        continue 2;
                    }
                }
                $update[$f] = Encryptor::encryptWith($plain, $newKey);
            }
            if ($rowHasValue && !empty($update)) {
                Db::table($table)->where('id', (int) $row['id'])->update($update);
                $rotated++;
            }
        }
        return [$rotated, $skipped];
    }

    /**
     * 原子更新 .env 的 ENCRYPT_KEY 与 ENCRYPT_KEY_LEGACY 两行
     * 使用临时文件 + rename 保证断电/崩溃不产生半截 .env。
     * @param string $encryptKey 主密钥明文
     * @param string $legacyKeys 逗号分隔的 legacy 密钥（空串则写空值）
     */
    protected function writeEnv(string $envFile, string $encryptKey, string $legacyKeys): bool
    {
        $lines = file($envFile, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return false;
        }

        $legacyLine = $legacyKeys === ''
            ? 'ENCRYPT_KEY_LEGACY ='
            : 'ENCRYPT_KEY_LEGACY = ' . $legacyKeys;

        $foundKey = false;
        $foundLegacy = false;
        foreach ($lines as &$line) {
            if (preg_match('/^\s*ENCRYPT_KEY\s*=/', $line)) {
                $line = 'ENCRYPT_KEY = ' . $encryptKey;
                $foundKey = true;
            } elseif (preg_match('/^\s*ENCRYPT_KEY_LEGACY\s*=/', $line)) {
                $line = $legacyLine;
                $foundLegacy = true;
            }
        }
        unset($line);

        if (!$foundKey) {
            $lines[] = 'ENCRYPT_KEY = ' . $encryptKey;
        }
        if (!$foundLegacy) {
            $lines[] = $legacyLine;
        }

        $content = implode("\n", $lines) . "\n";
        $tmp = $envFile . '.tmp-' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $content, LOCK_EX) === false) {
            return false;
        }
        // 临时文件含明文主密钥，收紧权限（Windows 上 chmod 忽略只读位，静默跳过）
        if (PHP_OS_FAMILY !== 'Windows') {
            @chmod($tmp, 0600);
        }
        if (!rename($tmp, $envFile)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    /**
     * 项目根目录（web/）
     */
    protected function rootPath(): string
    {
        return dirname(__DIR__, 2) . DIRECTORY_SEPARATOR;
    }

    /**
     * 密钥脱敏展示（前 4 后 4）
     */
    protected function maskKey(string $key): string
    {
        $len = strlen($key);
        if ($len <= 8) {
            return str_repeat('*', $len);
        }
        return substr($key, 0, 4) . str_repeat('*', min(24, $len - 8)) . substr($key, -4) . " ({$len} 字符)";
    }
}
