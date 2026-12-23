<?php
declare(strict_types=1);

namespace app\command;

use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;
use think\facade\Env;
use think\facade\Db;

/**
 * XFrp 数据库初始化命令
 *
 * 用法：
 *   php think xfrp:install              # 按 .env 中 DB_DRIVER 初始化
 *   php think xfrp:install --driver=mysql   # 强制使用 MySQL
 *   php think xfrp:install --driver=sqlite  # 强制使用 SQLite
 *   php think xfrp:install --force          # 跳过已存在表检查，强制重建
 *   php think xfrp:install --upgrade        # 安全升级：仅补充缺失字段/表，不重建、不丢数据
 *   php think xfrp:install --upgrade --preview-public  # 只读核对公开范围
 *
 * 说明：
 *   - MySQL 模式：读取 database/install.sql，需要数据库已创建且 .env 配置正确
 *   - SQLite 模式：读取 database/install.sqlite.sql，自动创建数据库文件
 */
class XfrpInstall extends Command
{
    protected function configure()
    {
        $this->setName('xfrp:install')
            ->setDescription('初始化 XFrp 数据库（支持 MySQL / SQLite）')
            ->addOption('driver', 'd', Option::VALUE_OPTIONAL, '数据库驱动（mysql/sqlite），默认读取 .env', '')
            ->addOption('force', 'f', Option::VALUE_NONE, '强制重建（DROP 已存在的表）')
            ->addOption('preview-public', null, Option::VALUE_NONE, '仅预览升级对公开范围的影响，与 --upgrade 一起使用')
            ->addOption('upgrade', 'u', Option::VALUE_NONE, '安全升级：仅补充缺失字段/表，不重建、不丢失数据');
    }

    protected function execute(Input $input, Output $output)
    {
        $driver  = $input->getOption('driver') ?: Env::get('DB_DRIVER', 'mysql');
        $force   = $input->getOption('force');
        $upgrade = $input->getOption('upgrade');
        $preview = $input->getOption('preview-public');
        $driver  = strtolower($driver);

        $output->info('XFrp 数据库初始化');
        $output->info("数据库驱动: {$driver}");
        if ($preview && (!$upgrade || $force)) {
            $output->error('--preview-public 必须配合 --upgrade 使用，不能与 --force 同用');
            return 1;
        }
        if ($preview) {
            $output->info('只读预览公开范围，不执行迁移');
        } elseif ($upgrade) {
            $output->info('模式: 安全升级（仅补充缺失字段/表，不重建、不丢失数据）');
        }

        if (!in_array($driver, ['mysql', 'sqlite'], true)) {
            $output->error("不支持的数据库驱动: {$driver}（仅支持 mysql / sqlite）");
            return 1;
        }

        // 在创建目录、SQLite 文件和执行任何安装语句之前返回。
        if ($preview) {
            try {
                if ($driver === 'sqlite') {
                    $path = dirname(__DIR__, 2) . '/' . Env::get('SQLITE_PATH', 'database/xfrp.sqlite');
                    if (!is_file($path)) {
                        $output->error('找不到现有 SQLite 数据库，未创建新文件');
                        return 1;
                    }
                    $options = PHP_VERSION_ID >= 80400
                        ? [\Pdo\Sqlite::ATTR_OPEN_FLAGS => \Pdo\Sqlite::OPEN_READONLY]
                        : [\PDO::SQLITE_ATTR_OPEN_FLAGS => \PDO::SQLITE_OPEN_READONLY];
                    $pdo = new \PDO('sqlite:' . $path, null, null, $options);
                } else {
                    $pdo = $this->getMysqlPdo();
                }
                $this->publicationPlan($pdo, $driver, $output);
                return 0;
            } catch (\Throwable $e) {
                $output->error('无法读取升级清单，请检查数据库连接、表前缀和旧表结构');
                return 1;
            }
        }

        $initialPassword = '';
        if (!$upgrade) {
            $initialPassword = (string) Env::get('XFRP_INITIAL_ADMIN_PASSWORD', getenv('XFRP_INITIAL_ADMIN_PASSWORD') ?: '');
            if (strlen($initialPassword) < 8 || strlen($initialPassword) > 72
                || !preg_match('/[A-Z]/', $initialPassword) || !preg_match('/[a-z]/', $initialPassword)
                || !preg_match('/[0-9]/', $initialPassword)) {
                $output->error('请通过环境变量 XFRP_INITIAL_ADMIN_PASSWORD 提供 8–72 字节的初始管理员密码，须包含大小写字母和数字');
                return 1;
            }
        }

        // 选择 SQL 脚本
        $sqlFile = dirname(__DIR__, 2) . '/database/install.sql';
        if ($driver === 'sqlite') {
            $sqlFile = dirname(__DIR__, 2) . '/database/install.sqlite.sql';
        }

        if (!is_file($sqlFile)) {
            $output->error("SQL 脚本不存在: {$sqlFile}");
            return 1;
        }
        $output->info("SQL 脚本: {$sqlFile}");

        // SQLite 模式：确保数据库文件目录存在
        if ($driver === 'sqlite') {
            $sqlitePath = dirname(__DIR__, 2) . '/' . Env::get('SQLITE_PATH', 'database/xfrp.sqlite');
            $dir = dirname($sqlitePath);
            if (!is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            // 若文件不存在，创建空文件让 PDO 连接时自动生成
            if (!is_file($sqlitePath)) {
                touch($sqlitePath);
            }
            $output->info("SQLite 文件: {$sqlitePath}");
        }

        // MySQL 模式：测试连接
        if ($driver === 'mysql') {
            try {
                $pdo = $this->getMysqlPdo();
                $output->info('MySQL 连接成功');
            } catch (\Throwable $e) {
                $output->error('MySQL 连接失败: ' . $e->getMessage());
                $output->error('请检查 .env 中 DB_HOST / DB_NAME / DB_USER / DB_PASS / DB_PORT 配置');
                return 1;
            }
        }

        // 获取 PDO 实例
        if ($driver === 'mysql') {
            $pdo = $this->getMysqlPdo();
        } else {
            $sqlitePath = dirname(__DIR__, 2) . '/' . Env::get('SQLITE_PATH', 'database/xfrp.sqlite');
            $pdo = new \PDO('sqlite:' . $sqlitePath);
        }
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        // upgrade 模式：跳过 install.sql 执行，仅做增量迁移与校验（不重建、不丢数据）
        if (!$upgrade) {
            if (!$force) {
                if ($driver === 'sqlite') {
                    $existing = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name='xfrp_users'");
                } else {
                    $existing = $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='xfrp_users'");
                }
                if ((int) $existing->fetchColumn() > 0) {
                    $output->error('XFrp 数据库已初始化，请使用 --upgrade 进行升级');
                    return 1;
                }
            }
            // 读取并执行 SQL
            $sql = file_get_contents($sqlFile);
            if ($sql === false) {
                $output->error("读取 SQL 脚本失败: {$sqlFile}");
                return 1;
            }

            // 预处理 SQL：去除注释、按分号分割
            $statements = $this->splitSql($sql, $driver);

            $executed = 0;
            $errors   = 0;

            foreach ($statements as $stmt) {
                $stmt = trim($stmt);
                if ($stmt === '') continue;
                try {
                    $pdo->exec($stmt);
                    $executed++;
                } catch (\Throwable $e) {
                    // 非 force 模式下，DROP TABLE 不存在等错误可忽略
                    $errMsg = $e->getMessage();
                    if (!$force && (
                        stripos($errMsg, 'no such table') !== false ||
                        stripos($errMsg, "doesn't exist") !== false ||
                        stripos($errMsg, 'Unknown table') !== false
                    )) {
                        continue;
                    }
                    $errors++;
                    $output->error("SQL 执行失败: {$errMsg}");
                    $output->error("语句: " . substr($stmt, 0, 200));
                }
            }

            $output->info("执行完成: {$executed} 条语句成功, {$errors} 条失败");
            if ($errors !== 0) {
                return 1;
            }
            $initializeAdmin = $pdo->prepare("UPDATE xfrp_users SET password = ?, status = 1 WHERE username = 'admin' AND password = '!uninitialized'");
            $initializeAdmin->execute([password_hash($initialPassword, PASSWORD_BCRYPT)]);
        }

        // 增量迁移：为旧版数据库补充新增字段（不影响已有数据）
        $this->migrate($pdo, $driver, $output);

        // 验证结果
        $this->verifyResult($pdo, $output);

        $output->info('');
        if ($upgrade) {
            $output->info('数据库升级完成！');
        } else {
            $output->info('初始化完成，请使用 admin 和安装时设置的密码登录。');
        }

        return 0;
    }

    /**
     * 获取 MySQL PDO 连接
     */
    private function getMysqlPdo(): \PDO
    {
        $host     = Env::get('DB_HOST', '127.0.0.1');
        $port     = Env::get('DB_PORT', '3306');
        $dbname   = Env::get('DB_NAME', 'xfrp');
        $user     = Env::get('DB_USER', 'root');
        $pass     = Env::get('DB_PASS', '');
        $charset  = Env::get('DB_CHARSET', 'utf8mb4');

        $dsn = "mysql:host={$host};port={$port};dbname={$dbname};charset={$charset}";
        $pdo = new \PDO($dsn, $user, $pass);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    /**
     * 分割 SQL 脚本为独立语句
     */
    private function splitSql(string $sql, string $driver): array
    {
        $lines    = explode("\n", $sql);
        $cleaned  = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            // 跳过注释行
            if ($trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '#')) {
                continue;
            }
            // SQLite 跳过 PRAGMA 语句外的 MySQL 特有语法
            if ($driver === 'sqlite') {
                // 跳过 MySQL 特有语句
                if (str_starts_with(strtoupper($trimmed), 'SET ')) continue;
                if (str_starts_with(strtoupper($trimmed), 'USE ')) continue;
                if (str_starts_with(strtoupper($trimmed), 'CREATE DATABASE')) continue;
            }
            $cleaned[] = $line;
        }

        $sql = implode("\n", $cleaned);

        // 简单按分号分割（XFrp 的 SQL 脚本没有含分号的字符串）
        $statements = array_filter(array_map('trim', explode(';', $sql)));

        return $statements;
    }

    /** 预览与实际迁移使用同一份条件。只列出关联账号，不读取连接凭据。 */
    private function publicationPlan(\PDO $pdo, string $driver, Output $output): array
    {
        $prefix = (string) Env::get('DB_PREFIX', 'xfrp_');
        if (!preg_match('/^[A-Za-z0-9_]*$/D', $prefix)) {
            throw new \InvalidArgumentException('数据库表前缀无效');
        }
        $plan = [];
        foreach (['nodes' => 'owner_id', 'public_nodes' => 'submitter_id'] as $table => $account) {
            $name = $prefix . $table;
            $fields = $driver === 'sqlite'
                ? $pdo->query("PRAGMA table_info({$name})")->fetchAll(\PDO::FETCH_COLUMN, 1)
                : $pdo->query("SHOW COLUMNS FROM {$name}")->fetchAll(\PDO::FETCH_COLUMN);
            if (in_array('public_fields', $fields, true)) {
                $output->writeln("  {$name} 已设置字段权限，保留现有选择");
                continue;
            }
            $managed = $table === 'nodes';
            $active = in_array('delete_time', $fields, true) ? 'delete_time IS NULL' : '1=1';
            $visible = $managed ? (in_array('is_public', $fields, true) ? 'is_public=1' : '0=1')
                : "is_visible=1 AND audit_status='approved'";
            $plan[$name] = "{$active} AND {$visible}";
            $other = $managed ? "tag='official'" : '0=1';
            $who = in_array($account, $fields, true) ? $account : 'NULL';
            $query = $pdo->query("SELECT id, name, {$who} AS account_id, CASE WHEN {$visible} THEN 1 ELSE 0 END AS published
                FROM {$name} WHERE {$active} AND (({$visible}) OR ({$other})) ORDER BY id");
            while ($row = $query->fetch(\PDO::FETCH_ASSOC)) {
                $action = $row['published'] ? '保留原公开范围（地址、连接 Token、面板和免密入口）'
                    : '隐藏的 official 节点将停止匿名拉取配置，请改用节点认证或显式公开连接地址';
                $user = $row['account_id'] ? ($managed ? '所有者' : '提交者') . ' #' . (int) $row['account_id'] : '未关联账号';
                $label = json_encode($row['name'], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE);
                $output->writeln("  {$name} #{$row['id']} {$label} · {$user} · {$action}");
            }
        }
        if ($plan) {
            $output->writeln('  关联账号仅供联系。历史匿名访问无法关联到具体用户，请另行核对现有客户端。');
        }
        return $plan;
    }

    /**
     * 增量迁移：为旧版数据库补充新增字段
     * 检查 xfrp_users 表是否有 totp_secret/totp_enabled 字段，没有则添加
     * 检查 xfrp_public_nodes 表是否有 frp_type 等字段，没有则添加
     */
    private function migrate(\PDO $pdo, string $driver, Output $output): void
    {
        $migrated = 0;

        // ---- xfrp_users 表迁移 ----
        if ($driver === 'sqlite') {
            $stmt = $pdo->query("PRAGMA table_info(xfrp_users)");
            $columns = $stmt->fetchAll(\PDO::FETCH_COLUMN, 1);
        } else {
            $prefix = Env::get('DB_PREFIX', 'xfrp_');
            $dbname = Env::get('DB_NAME', 'xfrp');
            $stmt = $pdo->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = {$pdo->quote($dbname)} AND TABLE_NAME = {$pdo->quote($prefix . 'users')}");
            $columns = $stmt->fetchAll(\PDO::FETCH_COLUMN, 0);
        }
        $columns = array_map('strtolower', $columns);

        if (!in_array('totp_secret', $columns, true)) {
            $type = $driver === 'sqlite' ? 'TEXT' : "VARCHAR(512)";
            $pdo->exec("ALTER TABLE xfrp_users ADD COLUMN totp_secret {$type} DEFAULT ''");
            $output->info("  迁移: xfrp_users 新增 totp_secret 字段");
            $migrated++;
        }
        if (!in_array('totp_enabled', $columns, true)) {
            $type = $driver === 'sqlite' ? 'INTEGER' : 'TINYINT';
            $pdo->exec("ALTER TABLE xfrp_users ADD COLUMN totp_enabled {$type} NOT NULL DEFAULT 0");
            $output->info("  迁移: xfrp_users 新增 totp_enabled 字段");
            $migrated++;
        }

        // ---- xfrp_public_nodes 表迁移 ----
        if ($driver === 'sqlite') {
            $stmt = $pdo->query("PRAGMA table_info(xfrp_public_nodes)");
            $pColumns = $stmt->fetchAll(\PDO::FETCH_COLUMN, 1);
        } else {
            $prefix = Env::get('DB_PREFIX', 'xfrp_');
            $dbname = Env::get('DB_NAME', 'xfrp');
            $stmt = $pdo->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = {$pdo->quote($dbname)} AND TABLE_NAME = {$pdo->quote($prefix . 'public_nodes')}");
            $pColumns = $stmt->fetchAll(\PDO::FETCH_COLUMN, 0);
        }
        $pColumns = array_map('strtolower', $pColumns);

        $pNewFields = [
            'frp_type'    => $driver === 'sqlite' ? "TEXT NOT NULL DEFAULT 'frp'" : "VARCHAR(16) NOT NULL DEFAULT 'frp'",
            'api_base_url' => $driver === 'sqlite' ? "TEXT DEFAULT ''" : "VARCHAR(255) DEFAULT ''",
            'api_user'    => $driver === 'sqlite' ? "TEXT DEFAULT ''" : "VARCHAR(128) DEFAULT ''",
            'api_password' => $driver === 'sqlite' ? "TEXT DEFAULT ''" : "VARCHAR(255) DEFAULT ''",
            'node_token'  => $driver === 'sqlite' ? "TEXT DEFAULT ''" : "VARCHAR(255) DEFAULT ''",
            'admin_secret' => $driver === 'sqlite' ? "TEXT DEFAULT ''" : "VARCHAR(255) DEFAULT ''",
            'dashboard_token' => $driver === 'sqlite' ? "TEXT DEFAULT ''" : "VARCHAR(255) DEFAULT ''",
            'token_refresh_hours' => $driver === 'sqlite' ? 'INTEGER NOT NULL DEFAULT 0' : 'INT NOT NULL DEFAULT 0',
            'token_refreshed_at' => $driver === 'sqlite' ? 'TEXT DEFAULT NULL' : 'DATETIME DEFAULT NULL',
            'submitter_id' => $driver === 'sqlite' ? 'INTEGER DEFAULT NULL' : 'BIGINT UNSIGNED DEFAULT NULL',
            'submitter_email' => $driver === 'sqlite' ? "TEXT DEFAULT ''" : "VARCHAR(255) DEFAULT ''",
            'submitter_ip' => $driver === 'sqlite' ? "TEXT DEFAULT ''" : "VARCHAR(45) DEFAULT ''",
            'check_failures' => $driver === 'sqlite' ? 'INTEGER NOT NULL DEFAULT 0' : 'INT NOT NULL DEFAULT 0',
            'vhost_http_port' => $driver === 'sqlite' ? 'INTEGER NOT NULL DEFAULT 0' : 'INT NOT NULL DEFAULT 0',
            'vhost_https_port' => $driver === 'sqlite' ? 'INTEGER NOT NULL DEFAULT 0' : 'INT NOT NULL DEFAULT 0',
            'last_heartbeat_at' => $driver === 'sqlite' ? 'TEXT DEFAULT NULL' : 'DATETIME DEFAULT NULL',
            'frps_version' => $driver === 'sqlite' ? "TEXT DEFAULT ''" : "VARCHAR(64) DEFAULT ''",
            'full_config_json' => $driver === 'sqlite' ? 'TEXT DEFAULT NULL' : 'LONGTEXT DEFAULT NULL',
            'config_version' => $driver === 'sqlite' ? 'INTEGER NOT NULL DEFAULT 0' : 'INT NOT NULL DEFAULT 0',
        ];
        foreach ($pNewFields as $field => $typeDef) {
            if (!in_array($field, $pColumns, true)) {
                $pdo->exec("ALTER TABLE xfrp_public_nodes ADD COLUMN {$field} {$typeDef}");
                $output->info("  迁移: xfrp_public_nodes 新增 {$field} 字段");
                $migrated++;
            }
        }

        // submitter_id 外键约束：NULL 表示平台/无提交者，关联 xfrp_users.id
        try {
            if ($driver === 'sqlite') {
                $this->migrateSubmitterFkSqlite($pdo, $output);
            } else {
                $this->migrateSubmitterFkMysql($pdo, $output);
            }
        } catch (\Throwable $e) {
            $output->error('  迁移: submitter_id 外键约束添加失败：' . $e->getMessage());
        }

        // ---- xfrp_nodes 表迁移（节点可用性监控） ----
        if ($driver === 'sqlite') {
            $stmt = $pdo->query('PRAGMA table_info(xfrp_nodes)');
            $nColumns = $stmt->fetchAll(\PDO::FETCH_COLUMN, 1);
        } else {
            $prefix = Env::get('DB_PREFIX', 'xfrp_');
            $dbname = Env::get('DB_NAME', 'xfrp');
            $stmt = $pdo->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = {$pdo->quote($dbname)} AND TABLE_NAME = {$pdo->quote($prefix . 'nodes')}");
            $nColumns = $stmt->fetchAll(\PDO::FETCH_COLUMN, 0);
        }
        $nColumns = array_map('strtolower', $nColumns);
        if (!in_array('check_failures', $nColumns, true)) {
            $typeDef = $driver === 'sqlite' ? 'INTEGER NOT NULL DEFAULT 0' : 'INT NOT NULL DEFAULT 0';
            $nodesTable = $driver === 'sqlite' ? 'xfrp_nodes' : $prefix . 'nodes';
            $pdo->exec("ALTER TABLE {$nodesTable} ADD COLUMN check_failures {$typeDef}");
            $output->info('  迁移: xfrp_nodes 新增 check_failures 字段');
            $migrated++;
        }
        if (!in_array('is_public', $nColumns, true)) {
            $typeDef = $driver === 'sqlite' ? 'INTEGER NOT NULL DEFAULT 0' : 'TINYINT NOT NULL DEFAULT 0';
            $nodesTable = $driver === 'sqlite' ? 'xfrp_nodes' : $prefix . 'nodes';
            $pdo->exec("ALTER TABLE {$nodesTable} ADD COLUMN is_public {$typeDef}");
            $output->info('  迁移: xfrp_nodes 新增 is_public 字段');
            $migrated++;
        }
        if (!in_array('dashboard_token', $nColumns, true)) {
            $typeDef = $driver === 'sqlite' ? "TEXT DEFAULT ''" : "VARCHAR(255) DEFAULT ''";
            $nodesTable = $driver === 'sqlite' ? 'xfrp_nodes' : $prefix . 'nodes';
            $pdo->exec("ALTER TABLE {$nodesTable} ADD COLUMN dashboard_token {$typeDef}");
            $output->info('  迁移: xfrp_nodes 新增 dashboard_token 字段');
            $migrated++;
        }
        if (!in_array('token_refresh_hours', $nColumns, true)) {
            $typeDef = $driver === 'sqlite' ? 'INTEGER NOT NULL DEFAULT 0' : 'INT NOT NULL DEFAULT 0';
            $nodesTable = $driver === 'sqlite' ? 'xfrp_nodes' : $prefix . 'nodes';
            $pdo->exec("ALTER TABLE {$nodesTable} ADD COLUMN token_refresh_hours {$typeDef}");
            $output->info('  迁移: xfrp_nodes 新增 token_refresh_hours 字段');
            $migrated++;
        }
        if (!in_array('token_refreshed_at', $nColumns, true)) {
            $typeDef = $driver === 'sqlite' ? 'TEXT DEFAULT NULL' : 'DATETIME DEFAULT NULL';
            $nodesTable = $driver === 'sqlite' ? 'xfrp_nodes' : $prefix . 'nodes';
            $pdo->exec("ALTER TABLE {$nodesTable} ADD COLUMN token_refreshed_at {$typeDef}");
            $output->info('  迁移: xfrp_nodes 新增 token_refreshed_at 字段');
            $migrated++;
        }

        // ---- xfrp_node_stats_daily 表迁移（统计日聚合，xfrp:cleanup 使用）----
        $prefix = Env::get('DB_PREFIX', 'xfrp_');
        $dailyTable = $prefix . 'node_stats_daily';
        try {
            $pdo->query("SELECT 1 FROM {$dailyTable} LIMIT 1");
        } catch (\Throwable $e) {
            $autoInc = $driver === 'sqlite'
                ? 'INTEGER PRIMARY KEY AUTOINCREMENT'
                : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
            $int  = $driver === 'sqlite' ? 'INTEGER' : 'INT';
            $text = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(10)';
            $pdo->exec("CREATE TABLE IF NOT EXISTS {$dailyTable} (
                id {$autoInc},
                node_id {$int} NOT NULL,
                stat_date {$text} NOT NULL,
                total_checks {$int} NOT NULL DEFAULT 0,
                up_checks {$int} NOT NULL DEFAULT 0,
                down_checks {$int} NOT NULL DEFAULT 0,
                sum_tcp_latency {$int} NOT NULL DEFAULT 0,
                sum_api_latency {$int} NOT NULL DEFAULT 0
            )");
            $pdo->exec("CREATE UNIQUE INDEX idx_node_stats_daily_node_date ON {$dailyTable}(node_id, stat_date)");
            $output->info('  迁移: 创建 xfrp_node_stats_daily 统计日聚合表');
        }

        // ---- xfrp_users 表迁移：2FA 恢复码 ----
        if ($driver === 'sqlite') {
            $stmt = $pdo->query("PRAGMA table_info(xfrp_users)");
            $uColumns = $stmt->fetchAll(\PDO::FETCH_COLUMN, 1);
        } else {
            $dbname = Env::get('DB_NAME', 'xfrp');
            $stmt = $pdo->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = {$pdo->quote($dbname)} AND TABLE_NAME = {$pdo->quote($prefix . 'users')}");
            $uColumns = $stmt->fetchAll(\PDO::FETCH_COLUMN, 0);
        }
        $uColumns = array_map('strtolower', $uColumns);
        if (!in_array('recovery_codes', $uColumns, true)) {
            $typeDef = $driver === 'sqlite' ? 'TEXT DEFAULT NULL' : 'TEXT DEFAULT NULL';
            $pdo->exec("ALTER TABLE {$prefix}users ADD COLUMN recovery_codes {$typeDef}");
            $output->info('  迁移: xfrp_users 新增 recovery_codes 字段（2FA 恢复码）');
            $migrated++;
        }

        if ($migrated > 0) {
            $output->info("增量迁移完成: 新增 {$migrated} 个字段");
        }

        // ---- xfrp_jobs 表迁移（异步任务队列，旧库缺失时自动创建） ----
        $jobsTable  = $prefix . 'jobs';
        try {
            $pdo->query("SELECT 1 FROM {$jobsTable} LIMIT 1");
        } catch (\Throwable $e) {
            $autoInc = $driver === 'sqlite'
                ? 'INTEGER PRIMARY KEY AUTOINCREMENT'
                : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
            $text    = $driver === 'sqlite' ? 'TEXT' : 'TEXT';
            $int     = $driver === 'sqlite' ? 'INTEGER' : 'INT';
            $pdo->exec("CREATE TABLE IF NOT EXISTS {$jobsTable} (
                id {$autoInc},
                queue {$text} NOT NULL DEFAULT 'default',
                type {$text} NOT NULL,
                payload {$text} NOT NULL,
                status {$text} NOT NULL DEFAULT 'pending',
                attempts {$int} NOT NULL DEFAULT 0,
                max_attempts {$int} NOT NULL DEFAULT 3,
                result {$text},
                error {$text},
                available_at {$text} DEFAULT NULL,
                reserved_at {$text} DEFAULT NULL,
                finished_at {$text} DEFAULT NULL,
                create_time {$text} DEFAULT NULL,
                update_time {$text} DEFAULT NULL
            )");
            $pdo->exec("CREATE INDEX idx_jobs_queue_status ON {$jobsTable}(queue, status)");
            $pdo->exec("CREATE INDEX idx_jobs_status_available ON {$jobsTable}(status, available_at)");
            $output->info('  迁移: 创建 xfrp_jobs 异步任务队列表');
        }

        // 对旧库只在首次添加字段时保留当前已公开节点的授权。新节点默认仅列出目录。
        foreach ($this->publicationPlan($pdo, $driver, $output) as $name => $visible) {
            $pdo->exec("ALTER TABLE {$name} ADD COLUMN public_fields INTEGER NOT NULL DEFAULT 0");
            $pdo->exec("UPDATE {$name} SET public_fields=15 WHERE {$visible}");
        }
        $fields = $driver === 'sqlite'
            ? $pdo->query("PRAGMA table_info({$jobsTable})")->fetchAll(\PDO::FETCH_COLUMN, 1)
            : $pdo->query("SHOW COLUMNS FROM {$jobsTable}")->fetchAll(\PDO::FETCH_COLUMN);
        if (!in_array('recheck_key', $fields, true)) {
            $pdo->exec("ALTER TABLE {$jobsTable} ADD COLUMN recheck_key VARCHAR(64) DEFAULT NULL");
        }
        $indexes = $driver === 'sqlite'
            ? $pdo->query("PRAGMA index_list({$jobsTable})")->fetchAll(\PDO::FETCH_COLUMN, 1)
            : $pdo->query("SHOW INDEX FROM {$jobsTable}")->fetchAll(\PDO::FETCH_COLUMN, 2);
        if (!in_array('idx_jobs_recheck', $indexes, true)) {
            $pdo->exec("CREATE UNIQUE INDEX idx_jobs_recheck ON {$jobsTable}(recheck_key)");
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS {$prefix}ops_signals (
            signal_key VARCHAR(80) NOT NULL PRIMARY KEY, value_json TEXT NOT NULL
        )");

        $rolloutId = $driver === 'sqlite' ? 'INTEGER PRIMARY KEY AUTOINCREMENT' : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
        $publicTable = $prefix . 'public_nodes';
        $reviewFields = $driver === 'sqlite'
            ? $pdo->query("PRAGMA table_info({$publicTable})")->fetchAll(\PDO::FETCH_COLUMN, 1)
            : $pdo->query("SHOW COLUMNS FROM {$publicTable}")->fetchAll(\PDO::FETCH_COLUMN);
        foreach (['review_seq', 'review_pending'] as $field) {
            if (!in_array($field, $reviewFields, true)) {
                $pdo->exec("ALTER TABLE {$publicTable} ADD COLUMN {$field} INTEGER NOT NULL DEFAULT 0");
            }
        }
        $pdo->exec("CREATE TABLE IF NOT EXISTS {$prefix}public_probes (
          node_id BIGINT NOT NULL,
          checked_at BIGINT NOT NULL,
          sample_id CHAR(16) NOT NULL,
          reachable INTEGER NOT NULL,
          PRIMARY KEY (node_id, checked_at, sample_id)
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS {$prefix}public_revisions (
          node_id BIGINT NOT NULL,
          revision INTEGER NOT NULL,
          before_json TEXT NOT NULL,
          after_json TEXT NOT NULL,
          status VARCHAR(20) NOT NULL,
          submitted_by BIGINT,
          submitted_at VARCHAR(20) NOT NULL,
          ai_json TEXT,
          reviewer VARCHAR(100),
          decided_at VARCHAR(20),
          remark TEXT,
          PRIMARY KEY (node_id, revision)
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS {$prefix}notification_attempts (
          id {$rolloutId},
          event_id CHAR(32) NOT NULL,
          event_type VARCHAR(40) NOT NULL,
          node_id BIGINT NOT NULL,
          channel VARCHAR(16) NOT NULL,
          attempt_no INTEGER NOT NULL,
          destination CHAR(64) NOT NULL,
          payload_json TEXT NOT NULL,
          state VARCHAR(20) NOT NULL,
          detail VARCHAR(160) NOT NULL,
          created_at VARCHAR(20) NOT NULL,
          started_at BIGINT,
          finished_at VARCHAR(20),
          operator_name VARCHAR(100) NOT NULL,
          job_id BIGINT,
          UNIQUE (event_id, channel, attempt_no)
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS {$prefix}rollout_groups (
          id {$rolloutId},
          name VARCHAR(80) NOT NULL UNIQUE,
          node_ids TEXT NOT NULL
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS {$prefix}rollouts (
          id {$rolloutId},
          title VARCHAR(100) NOT NULL,
          author VARCHAR(100) NOT NULL,
          created_at VARCHAR(20) NOT NULL,
          state VARCHAR(24) NOT NULL,
          revision INTEGER NOT NULL,
          context_json TEXT NOT NULL
        )");
        $pdo->exec("CREATE TABLE IF NOT EXISTS {$prefix}rollout_nodes (
          plan_id BIGINT NOT NULL,
          node_id BIGINT NOT NULL,
          record_json LONGTEXT NOT NULL,
          PRIMARY KEY (plan_id, node_id)
        )");

        // ---- xfrp_public_node_configs 表迁移（公共节点配置历史，旧库缺失时自动创建） ----
        $pncTable = $prefix . 'public_node_configs';
        try {
            $pdo->query("SELECT 1 FROM {$pncTable} LIMIT 1");
        } catch (\Throwable $e) {
            $autoInc = $driver === 'sqlite'
                ? 'INTEGER PRIMARY KEY AUTOINCREMENT'
                : 'BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY';
            $text    = $driver === 'sqlite' ? 'TEXT' : 'LONGTEXT';
            $varchar = $driver === 'sqlite' ? 'TEXT' : 'VARCHAR(64)';
            $bigint  = $driver === 'sqlite' ? 'INTEGER' : 'BIGINT';
            $pdo->exec("CREATE TABLE IF NOT EXISTS {$pncTable} (
                id {$autoInc},
                node_id {$bigint} NOT NULL,
                version {$bigint} NOT NULL,
                config_json {$text} NOT NULL,
                config_toml {$text},
                operator_id {$bigint} DEFAULT NULL,
                operator_name {$varchar} DEFAULT '',
                client_ip {$varchar} DEFAULT '',
                apply_status {$varchar} DEFAULT 'pending',
                error_message {$text},
                applied_at {$text} DEFAULT NULL,
                create_time {$text} DEFAULT NULL
            )");
            $pdo->exec("CREATE INDEX idx_public_node_configs_version ON {$pncTable}(node_id, version)");
            $pdo->exec("CREATE INDEX idx_public_node_configs_apply ON {$pncTable}(apply_status)");
            $output->info('  迁移: 创建 xfrp_public_node_configs 配置历史表');
        }
    }

    /**
     * MySQL：为 xfrp_public_nodes.submitter_id 添加外键约束（关联 xfrp_users.id）
     * NULL 表示平台/无提交者，删除用户时节点归属自动置 NULL。
     */
    private function migrateSubmitterFkMysql(\PDO $pdo, Output $output): void
    {
        $prefix = Env::get('DB_PREFIX', 'xfrp_');
        $dbname = Env::get('DB_NAME', 'xfrp');
        $table  = $prefix . 'public_nodes';
        $users  = $prefix . 'users';

        // 外键已存在则跳过
        $stmt = $pdo->query(
            "SELECT COUNT(*) FROM INFORMATION_SCHEMA.TABLE_CONSTRAINTS "
            . "WHERE TABLE_SCHEMA = {$pdo->quote($dbname)} "
            . "AND TABLE_NAME = {$pdo->quote($table)} "
            . "AND CONSTRAINT_TYPE = 'FOREIGN KEY' "
            . "AND CONSTRAINT_NAME = 'fk_public_nodes_submitter'"
        );
        if ((int) $stmt->fetchColumn() > 0) {
            return;
        }

        // 确保 submitter_id 可空（旧版为 NOT NULL DEFAULT 0）
        $pdo->exec("ALTER TABLE {$table} MODIFY submitter_id BIGINT UNSIGNED DEFAULT NULL");

        // 数据修复：0 转 NULL（平台节点）
        $pdo->exec("UPDATE {$table} SET submitter_id = NULL WHERE submitter_id = 0");

        // 加外键
        $pdo->exec(
            "ALTER TABLE {$table} ADD CONSTRAINT fk_public_nodes_submitter "
            . "FOREIGN KEY (submitter_id) REFERENCES {$users}(id) ON DELETE SET NULL"
        );
        $output->info('  迁移: xfrp_public_nodes 添加 submitter_id 外键约束');
    }

    /**
     * SQLite：为 xfrp_public_nodes.submitter_id 添加外键约束（关联 xfrp_users.id）
     * SQLite 不支持 ALTER ADD CONSTRAINT，需重建表；列定义与 install.sqlite.sql 对齐。
     */
    private function migrateSubmitterFkSqlite(\PDO $pdo, Output $output): void
    {
        // 已有 submitter_id 外键则跳过
        $fkList = $pdo->query('PRAGMA foreign_key_list(xfrp_public_nodes)')->fetchAll(\PDO::FETCH_ASSOC);
        foreach ($fkList as $fk) {
            if (($fk['from'] ?? '') === 'submitter_id') {
                return;
            }
        }

        $pdo->exec('PRAGMA foreign_keys = OFF');
        $pdo->exec('BEGIN');
        try {
            $pdo->exec("CREATE TABLE xfrp_public_nodes_new (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                tag TEXT NOT NULL DEFAULT 'public',
                region TEXT DEFAULT '',
                country TEXT DEFAULT '',
                server_addr TEXT NOT NULL,
                server_port INTEGER NOT NULL DEFAULT 7000,
                dashboard_url TEXT DEFAULT '',
                token TEXT DEFAULT '',
                description TEXT,
                is_free INTEGER NOT NULL DEFAULT 1,
                bandwidth_limit TEXT DEFAULT '',
                frp_type TEXT NOT NULL DEFAULT 'frp',
                api_base_url TEXT DEFAULT '',
                api_user TEXT DEFAULT '',
                api_password TEXT DEFAULT '',
                node_token TEXT DEFAULT '',
                admin_secret TEXT DEFAULT '',
                dashboard_token TEXT DEFAULT '',
                token_refresh_hours INTEGER NOT NULL DEFAULT 0,
                token_refreshed_at TEXT DEFAULT NULL,
                full_config_json TEXT DEFAULT NULL,
                config_version INTEGER NOT NULL DEFAULT 0,
                source TEXT NOT NULL DEFAULT 'manual',
                submitter_id INTEGER DEFAULT NULL REFERENCES xfrp_users(id) ON DELETE SET NULL,
                submitter_name TEXT DEFAULT '',
                submitter_contact TEXT DEFAULT '',
                submitter_email TEXT DEFAULT '',
                submitter_ip TEXT DEFAULT '',
                audit_status TEXT NOT NULL DEFAULT 'approved',
                audit_remark TEXT DEFAULT '',
                audited_by INTEGER DEFAULT NULL,
                audited_at TEXT DEFAULT NULL,
                status TEXT NOT NULL DEFAULT 'unknown',
                last_check_at TEXT DEFAULT NULL,
                last_heartbeat_at TEXT DEFAULT NULL,
                frps_version TEXT DEFAULT '',
                check_failures INTEGER NOT NULL DEFAULT 0,
                proxy_count INTEGER DEFAULT 0,
                traffic_in INTEGER DEFAULT 0,
                traffic_out INTEGER DEFAULT 0,
                vhost_http_port INTEGER NOT NULL DEFAULT 0,
                vhost_https_port INTEGER NOT NULL DEFAULT 0,
                sort INTEGER NOT NULL DEFAULT 0,
                is_visible INTEGER NOT NULL DEFAULT 1,
                create_time TEXT DEFAULT NULL,
                update_time TEXT DEFAULT NULL,
                delete_time TEXT DEFAULT NULL
            )");

            $columns = 'id, name, tag, region, country, server_addr, server_port, dashboard_url, token,
                description, is_free, bandwidth_limit, frp_type, api_base_url, api_user,
                api_password, node_token, admin_secret, dashboard_token, token_refresh_hours,
                token_refreshed_at, full_config_json, config_version, source, submitter_id,
                submitter_name, submitter_contact, submitter_email, submitter_ip, audit_status,
                audit_remark, audited_by, audited_at, status, last_check_at, last_heartbeat_at,
                frps_version, check_failures, proxy_count, traffic_in, traffic_out,
                vhost_http_port, vhost_https_port, sort, is_visible, create_time, update_time, delete_time';

            $pdo->exec("INSERT INTO xfrp_public_nodes_new ({$columns})
                SELECT id, name, tag, region, country, server_addr, server_port, dashboard_url, token,
                description, is_free, bandwidth_limit, frp_type, api_base_url, api_user,
                api_password, node_token, admin_secret, dashboard_token, token_refresh_hours,
                token_refreshed_at, full_config_json, config_version, source,
                CASE WHEN submitter_id = 0 THEN NULL ELSE submitter_id END,
                submitter_name, submitter_contact, submitter_email, submitter_ip, audit_status,
                audit_remark, audited_by, audited_at, status, last_check_at, last_heartbeat_at,
                frps_version, check_failures, proxy_count, traffic_in, traffic_out,
                vhost_http_port, vhost_https_port, sort, is_visible, create_time, update_time, delete_time
                FROM xfrp_public_nodes");

            $pdo->exec('DROP TABLE xfrp_public_nodes');
            $pdo->exec('ALTER TABLE xfrp_public_nodes_new RENAME TO xfrp_public_nodes');

            $pdo->exec('CREATE INDEX idx_public_nodes_tag ON xfrp_public_nodes(tag)');
            $pdo->exec('CREATE INDEX idx_public_nodes_audit ON xfrp_public_nodes(audit_status)');
            $pdo->exec('CREATE INDEX idx_public_nodes_status ON xfrp_public_nodes(status)');
            $pdo->exec('CREATE INDEX idx_public_nodes_visible_sort ON xfrp_public_nodes(is_visible, sort)');

            $pdo->exec('COMMIT');
            $output->info('  迁移: xfrp_public_nodes 重建并添加 submitter_id 外键约束');
        } catch (\Throwable $e) {
            $pdo->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * 验证初始化结果
     */
    private function verifyResult(\PDO $pdo, Output $output): void
    {
        $tables = ['xfrp_users', 'xfrp_nodes', 'xfrp_node_stats', 'xfrp_node_configs', 'xfrp_public_nodes', 'xfrp_public_node_configs', 'xfrp_audit_logs', 'xfrp_invite_codes', 'xfrp_settings', 'xfrp_jobs', 'xfrp_node_stats_daily', 'xfrp_ops_signals', 'xfrp_rollouts', 'xfrp_rollout_groups', 'xfrp_rollout_nodes', 'xfrp_public_probes', 'xfrp_public_revisions', 'xfrp_notification_attempts'];

        $output->info('');
        $output->info('表结构验证：');
        foreach ($tables as $table) {
            try {
                $count = (int) $pdo->query("SELECT COUNT(*) FROM {$table}")->fetchColumn();
                $output->info("  {$table}: {$count} 行");
            } catch (\Throwable $e) {
                $output->error("  {$table}: 不存在或查询失败");
            }
        }
    }
}
