<?php
// +----------------------------------------------------------------------
// | XFrp 管理后台 - Web 安装向导
// +----------------------------------------------------------------------
// | 功能：
// |   1. 环境检测（PHP 版本、扩展、目录权限）
// |   2. 数据库安装（默认 SQLite，可选 MySQL）
// |   3. 基本配置（JWT 密钥、加密密钥等自动生成）
// |   4. 安全设置（lock 文件、安装后不可重复安装）
// +----------------------------------------------------------------------
// | 访问：http://your-host/install.php
// | 安装完成后请删除本文件！
// +----------------------------------------------------------------------

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Shanghai');

// 路径定义
define('WEB_ROOT', dirname(__DIR__));
define('DB_DIR', WEB_ROOT . '/database');
define('ENV_FILE', WEB_ROOT . '/.env');
define('LOCK_FILE', DB_DIR . '/.installed.lock');

// ============================================================
// 安装检测：已安装则拒绝访问（GET 返回提示页，POST 返回 JSON 错误）
// ============================================================
if (is_file(LOCK_FILE)) {
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['code' => 1, 'msg' => '系统已安装，如需重新安装请删除 database/.installed.lock 文件', 'data' => null], JSON_UNESCAPED_UNICODE);
        exit;
    }
    http_response_code(403);
    $lockData = json_decode(file_get_contents(LOCK_FILE) ?: '{}', true) ?: [];
    renderInstalledPage($lockData);
    exit;
}

// ============================================================
// 处理安装请求
// ============================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    try {
        $result = handleInstall();
        echo json_encode(['code' => 0, 'msg' => '安装成功', 'data' => $result], JSON_UNESCAPED_UNICODE);
    } catch (\Throwable $e) {
        echo json_encode(['code' => 1, 'msg' => $e->getMessage(), 'data' => null], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

// ============================================================
// 显示安装页面
// ============================================================
renderInstallPage();
exit;

// ============================================================
// 核心安装逻辑
// ============================================================

/**
 * 处理安装请求
 */
function handleInstall(): array
{
    $lock = @fopen(DB_DIR . '/.installing.lock', 'c+b');
    if ($lock === false) {
        throw new \RuntimeException('无法获取安装锁');
    }
    try {
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            throw new \RuntimeException('安装正在进行');
        }
        return installWithLock();
    } finally {
        fclose($lock);
    }
}

function installWithLock(): array
{
    // 1. 再次检查 lock 文件（防止并发安装）
    if (is_file(LOCK_FILE)) {
        throw new \RuntimeException('系统已安装，如需重新安装请删除 database/.installed.lock 文件');
    }

    // 2. 获取并校验输入
    $input = json_decode(file_get_contents('php://input') ?: '{}', true) ?: [];
    if (empty($input)) {
        $input = $_POST;
    }

    $setupToken = (string) (getenv('XFRP_INSTALL_TOKEN') ?: '');
    $directLoopback = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true)
        && !isset($_SERVER['HTTP_X_FORWARDED_FOR']) && !isset($_SERVER['HTTP_FORWARDED']);
    if ($setupToken !== '' ? !hash_equals($setupToken, (string) ($input['install_token'] ?? '')) : !$directLoopback) {
        throw new \RuntimeException('请通过本机访问安装向导，或为远程安装配置正确的安装令牌');
    }

    $driver   = strtolower((string)($input['db_driver'] ?? 'sqlite'));
    $adminUser = trim((string)($input['admin_user'] ?? 'admin'));
    $adminPass = (string)($input['admin_pass'] ?? '');

    // 校验管理员账户
    if ($adminUser === '' || strlen($adminUser) < 3) {
        throw new \RuntimeException('管理员用户名至少 3 个字符');
    }
    if (strlen($adminPass) < 8 || strlen($adminPass) > 72
        || !preg_match('/[A-Z]/', $adminPass) || !preg_match('/[a-z]/', $adminPass)
        || !preg_match('/[0-9]/', $adminPass)) {
        throw new \RuntimeException('管理员密码须为 8–72 字节，并包含大写字母、小写字母和数字');
    }

    // 校验数据库驱动
    if (!in_array($driver, ['sqlite', 'mysql'], true)) {
        throw new \RuntimeException('不支持的数据库驱动：' . $driver);
    }

    // 3. 环境检测
    $envCheck = checkEnvironment($driver);
    foreach (array_merge($envCheck['requirements'], $envCheck['writable']) as $item) {
        if (!$item['ok']) {
            throw new \RuntimeException('环境检测失败：' . $item['name'] . ' 不满足要求');
        }
    }

    // 4. 生成安全密钥
    $jwtSecret       = generateRandomKey(48);
    $encryptKey      = generateRandomKey(32);
    $nodeToken       = generateRandomKey(32);

    // 5. 写入 .env 配置
    $mysqlConfig = [];
    if ($driver === 'mysql') {
        $mysqlConfig = [
            'host'    => trim((string)($input['mysql_host'] ?? '127.0.0.1')),
            'port'    => trim((string)($input['mysql_port'] ?? '3306')),
            'name'    => trim((string)($input['mysql_name'] ?? 'xfrp')),
            'user'    => trim((string)($input['mysql_user'] ?? 'root')),
            'pass'    => (string)($input['mysql_pass'] ?? ''),
            'charset' => 'utf8mb4',
        ];
        if (!preg_match('/^[A-Za-z0-9_.:\\[\\]-]+$/D', $mysqlConfig['host'])
            || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $mysqlConfig['name'])
            || filter_var($mysqlConfig['port'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]) === false
            || $mysqlConfig['user'] === '') {
            throw new \RuntimeException('MySQL 配置不完整：请填写主机、数据库名、用户名');
        }
    }

    $environment = buildEnvFile($driver, $mysqlConfig, $jwtSecret, $encryptKey, $nodeToken);
    $dbResult = installDatabase($driver, $mysqlConfig, $adminUser, $adminPass);
    if (!$dbResult['resumed'] || !isInstalledEnvironment($dbResult['id'])) {
        atomicInstallFile(ENV_FILE, $environment . "\nXFRP_INSTALL_ID = " . $dbResult['id'] . "\n");
    }
    createLockFile($driver, $adminUser);
    @unlink($dbResult['state_path']);

    return [
        'driver'      => $driver,
        'admin_user'  => $adminUser,
        'tables'      => $dbResult['tables'],
    ];
}

/**
 * 环境检测
 */
function checkEnvironment(?string $driver = null): array
{
    $requirements = [
        [
            'name'    => 'PHP 版本 >= 8.0',
            'ok'      => version_compare(PHP_VERSION, '8.0.0', '>='),
            'current' => 'PHP ' . PHP_VERSION,
        ],
        [
            'name'    => 'PDO 扩展',
            'ok'      => extension_loaded('pdo'),
            'current' => extension_loaded('pdo') ? '已安装' : '未安装',
        ],
        [
            'name'    => $driver === null ? '至少一种数据库 PDO 驱动' : "PDO {$driver} 驱动",
            'ok'      => $driver === null
                ? extension_loaded('pdo_sqlite') || extension_loaded('pdo_mysql')
                : extension_loaded('pdo_' . $driver),
            'current' => implode(' / ', array_filter([
                extension_loaded('pdo_sqlite') ? 'SQLite' : null,
                extension_loaded('pdo_mysql') ? 'MySQL' : null,
            ])) ?: '未安装',
        ],
        [
            'name'    => 'OpenSSL 扩展',
            'ok'      => extension_loaded('openssl'),
            'current' => extension_loaded('openssl') ? '已安装' : '未安装',
        ],
        [
            'name'    => 'JSON 扩展',
            'ok'      => extension_loaded('json'),
            'current' => extension_loaded('json') ? '已安装' : '未安装',
        ],
        [
            'name'    => 'cURL 扩展',
            'ok'      => extension_loaded('curl'),
            'current' => extension_loaded('curl') ? '已安装' : '未安装',
        ],
    ];

    // 可选扩展
    $optional = [
        [
            'name'    => 'PDO_MySQL 扩展（可选，使用 MySQL 时需要）',
            'ok'      => extension_loaded('pdo_mysql'),
            'current' => extension_loaded('pdo_mysql') ? '已安装' : '未安装',
        ],
        [
            'name'    => 'mbstring 扩展（可选，建议安装）',
            'ok'      => extension_loaded('mbstring'),
            'current' => extension_loaded('mbstring') ? '已安装' : '未安装',
        ],
        [
            'name'    => 'Redis 扩展（可选，缓存用）',
            'ok'      => extension_loaded('redis'),
            'current' => extension_loaded('redis') ? '已安装' : '未安装',
        ],
    ];

    // 目录权限检测
    $paths = [
        'database/' => DB_DIR,
        '.env'      => ENV_FILE,
        'runtime/'  => WEB_ROOT . '/runtime',
    ];

    $writable = [];
    foreach ($paths as $label => $path) {
        // 文件不存在时检查目录是否可写
        if (!file_exists($path)) {
            $parentDir = dirname($path);
            $ok = is_writable($parentDir);
        } else {
            $ok = is_writable($path);
        }
        $writable[] = [
            'name'    => $label . ' 可写',
            'ok'      => $ok,
            'current' => $ok ? '可写' : '不可写',
        ];
    }

    // 确保 runtime 目录存在
    if (!is_dir(WEB_ROOT . '/runtime')) {
        @mkdir(WEB_ROOT . '/runtime', 0755, true);
    }
    if (!is_dir(DB_DIR)) {
        @mkdir(DB_DIR, 0755, true);
    }

    $allOk = true;
    foreach (array_merge($requirements, $writable) as $item) {
        if (!$item['ok']) {
            $allOk = false;
            break;
        }
    }

    return [
        'ok'           => $allOk,
        'requirements' => $requirements,
        'optional'     => $optional,
        'writable'     => $writable,
    ];
}

/**
 * 生成随机密钥
 */
function generateRandomKey(int $length = 32): string
{
    return bin2hex(random_bytes($length));
}

/**
 * 写入 .env 文件
 */
function buildEnvFile(string $driver, array $mysqlConfig, string $jwtSecret, string $encryptKey, string $nodeToken): string
{
    $lines = [
        'APP_DEBUG = true',
        'APP_TRACE = false',
        'DEFAULT_TRACE = false',
        '',
        '# 数据库配置（支持 MySQL / SQLite 双数据库）',
        '# DB_DRIVER: mysql / sqlite',
        "DB_DRIVER = {$driver}",
        '',
    ];

    if ($driver === 'mysql') {
        $lines[] = '# MySQL 连接配置';
        $lines[] = "DB_TYPE = mysql";
        $lines[] = "DB_HOST = {$mysqlConfig['host']}";
        $lines[] = "DB_NAME = {$mysqlConfig['name']}";
        $lines[] = 'DB_USER = ' . encodeInstallIniValue($mysqlConfig['user']);
        $lines[] = 'DB_PASS = ' . encodeInstallIniValue($mysqlConfig['pass']);
        $lines[] = "DB_PORT = {$mysqlConfig['port']}";
        $lines[] = "DB_CHARSET = {$mysqlConfig['charset']}";
        $lines[] = "DB_PREFIX = xfrp_";
        $lines[] = '';
        $lines[] = '# SQLite 数据库文件路径（备用）';
        $lines[] = 'SQLITE_PATH = database/xfrp.sqlite';
    } else {
        $lines[] = '# MySQL 连接配置（备用）';
        $lines[] = 'DB_TYPE = mysql';
        $lines[] = 'DB_HOST = 127.0.0.1';
        $lines[] = 'DB_NAME = xfrp';
        $lines[] = 'DB_USER = root';
        $lines[] = 'DB_PASS = ';
        $lines[] = 'DB_PORT = 3306';
        $lines[] = 'DB_CHARSET = utf8mb4';
        $lines[] = 'DB_PREFIX = xfrp_';
        $lines[] = '';
        $lines[] = '# SQLite 数据库文件路径';
        $lines[] = 'SQLITE_PATH = database/xfrp.sqlite';
    }

    $lines = array_merge($lines, [
        '',
        '# Redis 缓存',
        'REDIS_HOST = 127.0.0.1',
        'REDIS_PORT = 6379',
        'REDIS_PASSWORD = ',
        '',
        '# JWT 配置（安装时自动生成）',
        "JWT_SECRET = {$jwtSecret}",
        'JWT_TTL = 7200',
        'JWT_REFRESH_TTL = 604800',
        '',
        '# 加密密钥（AES-256-GCM，安装时自动生成）',
        "ENCRYPT_KEY = {$encryptKey}",
        '',
        '# 节点上报鉴权默认 token（安装时自动生成）',
        "NODE_DEFAULT_TOKEN = {$nodeToken}",
        '',
        '# 默认语言',
        'DEFAULT_LANG = zh-cn',
        '',
    ]);

    return implode("\n", $lines);
}

function encodeInstallIniValue(string $value): string
{
    $encoded = '"' . $value . '"';
    $parsed = @parse_ini_string("value = {$encoded}\n", false, INI_SCANNER_RAW);
    if (strpbrk($value, "\r\n\0") !== false || $parsed !== ['value' => $value]) {
        throw new \RuntimeException('MySQL 用户名或密码包含 .env 无法保存的字符');
    }
    return $encoded;
}

function isInstalledEnvironment(string $installId): bool
{
    $environment = is_file(ENV_FILE) ? @parse_ini_file(ENV_FILE, false, INI_SCANNER_RAW) : false;
    return ($environment['XFRP_INSTALL_ID'] ?? null) === $installId;
}

function atomicInstallFile(string $path, string $content, int $mode = 0600): void
{
    $directory = dirname($path);
    $temporary = tempnam($directory, '.xfrp-install-');
    if ($temporary === false) {
        throw new \RuntimeException('无法创建安装临时文件');
    }
    try {
        if (realpath(dirname($temporary)) !== realpath($directory)
            || file_put_contents($temporary, $content) !== strlen($content)
            || (PHP_OS_FAMILY !== 'Windows' && !chmod($temporary, $mode))
            || !rename($temporary, $path)) {
            throw new \RuntimeException('写入安装配置失败，请检查文件权限');
        }
    } finally {
        if (is_file($temporary)) {
            @unlink($temporary);
        }
    }
}

/**
 * 安装数据库
 */
function installDatabase(string $driver, array $mysqlConfig, string $adminUser, string $adminPass): array
{
    $sqlite = $driver === 'sqlite';
    $databasePath = DB_DIR . '/xfrp.sqlite';
    $sqlPath = DB_DIR . ($sqlite ? '/install.sqlite.sql' : '/install.sql');
    $sql = file_get_contents($sqlPath);
    if ($sql === false) {
        throw new \RuntimeException('读取初始化 SQL 脚本失败');
    }

    // The recovery record belongs to this schema and user. A different install
    // target must pass the empty-schema guard on its own.
    $target = $sqlite ? [$databasePath] : [$mysqlConfig['host'], $mysqlConfig['port'], $mysqlConfig['name']];
    $statePath = DB_DIR . '/.install-state-' . hash('sha256', json_encode([$driver, $target], JSON_THROW_ON_ERROR));
    $state = is_file($statePath) ? json_decode((string) file_get_contents($statePath), true, 512, JSON_THROW_ON_ERROR) : null;
    if ($state !== null && ($state['user'] ?? null) !== $adminUser) {
        throw new \RuntimeException('请使用上次初始化时的管理员用户名继续安装');
    }

    if ($sqlite) {
        $pdo = new \PDO('sqlite:' . $databasePath);
        $tables = "SELECT name FROM sqlite_master WHERE type='table' AND substr(name, 1, 5) = 'xfrp_'";
    } else {
        $dsn = "mysql:host={$mysqlConfig['host']};port={$mysqlConfig['port']};dbname={$mysqlConfig['name']};charset={$mysqlConfig['charset']}";
        $pdo = new \PDO($dsn, $mysqlConfig['user'], $mysqlConfig['pass']);
        $tables = "SELECT TABLE_NAME FROM information_schema.tables WHERE table_schema = DATABASE() AND substr(TABLE_NAME, 1, 5) = 'xfrp_'";
    }
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $existingTables = $pdo->query($tables)->fetchAll(\PDO::FETCH_COLUMN);
    if ($state === null) {
        if ($existingTables !== []) {
            throw new \RuntimeException('XFrp 数据库已初始化，请使用空数据库或通过命令行升级');
        }
        $state = ['id' => bin2hex(random_bytes(16)), 'user' => $adminUser];
        atomicInstallFile($statePath, json_encode($state, JSON_THROW_ON_ERROR));
    }

    if (in_array('xfrp_users', $existingTables, true)) {
        $find = $pdo->prepare("SELECT password FROM xfrp_users WHERE username = ? AND role = 'superadmin'");
        $find->execute([$adminUser]);
        $hash = $find->fetchColumn();
        $find->closeCursor();
        if (is_string($hash) && $hash !== '!uninitialized') {
            if (!password_verify($adminPass, $hash)) {
                throw new \RuntimeException('请使用上次初始化时的管理员密码继续安装');
            }
            return ['tables' => count($existingTables), 'resumed' => true, 'id' => $state['id'], 'state_path' => $statePath];
        }
    }

    $statements = splitSql($sql, $driver);
    if ($sqlite) {
        $pdo->exec('PRAGMA foreign_keys = OFF');
    } else {
        // MySQL DDL commits implicitly. Replay only idempotent schema statements
        // and run all fixture inserts and admin initialization in one transaction.
        foreach ($statements as $key => $statement) {
            if (!preg_match('/^INSERT\s/i', $statement)) {
                $pdo->exec($statement);
                unset($statements[$key]);
            }
        }
    }
    $pdo->beginTransaction();
    try {
        foreach ($statements as $statement) {
            $pdo->exec($statement);
        }
        $initialize = $pdo->prepare("UPDATE xfrp_users SET username = ?, password = ? WHERE username = 'admin' AND password = '!uninitialized'");
        $initialize->execute([$adminUser, password_hash($adminPass, PASSWORD_BCRYPT)]);
        if ($initialize->rowCount() !== 1) {
            throw new \RuntimeException('初始化管理员账号失败');
        }
        if ($sqlite && $pdo->query('PRAGMA foreign_key_check')->fetchColumn() !== false) {
            throw new \RuntimeException('SQLite 初始化产生了无效的外键');
        }
        $tableCount = count($pdo->query($tables)->fetchAll(\PDO::FETCH_COLUMN));
        $pdo->commit();
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    return ['tables' => $tableCount, 'resumed' => false, 'id' => $state['id'], 'state_path' => $statePath];
}

/**
 * 分割 SQL 脚本
 */
function splitSql(string $sql, string $driver): array
{
    $lines = explode("\n", $sql);
    $cleaned = [];
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '#')) {
            continue;
        }
            $cleaned[] = $line;
    }
    $sql = implode("\n", $cleaned);
    $statements = array_filter(array_map('trim', explode(';', $sql)));
    return array_filter($statements, static function (string $statement) use ($driver): bool {
        // The DSN selects the target database. A web setup only creates tables
        // in that schema and is safe to resume after a partial initialization.
        if (preg_match('/^(?:DROP TABLE|USE|CREATE DATABASE)\b/i', $statement)) {
            return false;
        }
        return $driver !== 'sqlite' || preg_match('/^(?:PRAGMA|SET)\b/i', $statement) !== 1;
    });
}

/**
 * 创建 lock 文件（安全设置：防止重复安装）
 */
function createLockFile(string $driver, string $adminUser): void
{
    $data = [
        'version'       => '1.0.0',
        'install_time'  => date('Y-m-d H:i:s'),
        'install_ip'    => $_SERVER['REMOTE_ADDR'] ?? 'cli',
        'driver'         => $driver,
        'admin_user'    => $adminUser,
        'php_version'   => PHP_VERSION,
    ];
    atomicInstallFile(LOCK_FILE, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 0444);
}

// ============================================================
// 页面渲染
// ============================================================

/**
 * 渲染已安装提示页面
 */
function renderInstalledPage(array $lockData): void
{
    $installTime = $lockData['install_time'] ?? '未知';
    $version     = $lockData['version'] ?? '未知';
    $driver      = $lockData['driver'] ?? '未知';
    $adminUser   = $lockData['admin_user'] ?? 'admin';
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>XFrp 已安装</title>
<style><?= getCommonCss() ?></style>
</head>
<body>
<div class="container">
    <div class="header">
        <h1>XFrp 管理后台</h1>
        <p class="subtitle">系统已安装</p>
    </div>
    <div class="card">
        <div class="icon-lock">🔒</div>
        <h2>系统已经安装过了</h2>
        <p class="warn">为安全起见，安装文件已被锁定，无法重复安装。</p>
        <div class="info-grid">
            <div class="info-item"><span>安装时间</span><strong><?= htmlspecialchars($installTime) ?></strong></div>
            <div class="info-item"><span>系统版本</span><strong>v<?= htmlspecialchars($version) ?></strong></div>
            <div class="info-item"><span>数据库</span><strong><?= htmlspecialchars(strtoupper($driver)) ?></strong></div>
            <div class="info-item"><span>管理员</span><strong><?= htmlspecialchars($adminUser) ?></strong></div>
        </div>
        <div class="actions">
            <a href="/admin/" class="btn btn-primary">进入管理后台</a>
            <a href="/" class="btn btn-default">访问前台</a>
        </div>
        <div class="tip">
            <strong>如需重新安装：</strong>
            <ol>
                <li>停止 Web 服务</li>
                <li>删除 <code>database/.installed.lock</code> 文件</li>
                <li>删除或清空数据库（SQLite 删除 <code>database/xfrp.sqlite</code>）</li>
                <li>重新访问 <code>/install.php</code></li>
            </ol>
        </div>
    </div>
</div>
</body>
</html>
    <?php
}

/**
 * 渲染安装页面
 */
function renderInstallPage(): void
{
    $env = checkEnvironment();
    ?>
<!DOCTYPE html>
<html lang="zh-CN">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>XFrp 安装向导</title>
<style><?= getCommonCss() ?></style>
</head>
<body>
<div class="container">
    <div class="header">
        <h1>XFrp 管理后台安装</h1>
        <p class="subtitle">版本 1.0.0 · 安装向导</p>
    </div>

    <!-- 步骤指示器 -->
    <div class="steps">
        <div class="step active" id="step1-ind"><span class="step-num">1</span><span class="step-label">环境检测</span></div>
        <div class="step" id="step2-ind"><span class="step-num">2</span><span class="step-label">配置参数</span></div>
        <div class="step" id="step3-ind"><span class="step-num">3</span><span class="step-label">正在安装</span></div>
        <div class="step" id="step4-ind"><span class="step-num">4</span><span class="step-label">安装完成</span></div>
    </div>

    <!-- 步骤 1：环境检测 -->
    <div class="card" id="step1">
        <h2>环境检测</h2>
        <table class="check-table">
            <thead><tr><th>检查项</th><th>要求</th><th>当前</th><th>状态</th></tr></thead>
            <tbody>
            <?php foreach ($env['requirements'] as $item): ?>
                <tr class="<?= $item['ok'] ? 'ok' : 'fail' ?>">
                    <td><?= htmlspecialchars($item['name']) ?></td>
                    <td>满足</td>
                    <td><?= htmlspecialchars($item['current']) ?></td>
                    <td><?= $item['ok'] ? '✓ 通过' : '✗ 失败' ?></td>
                </tr>
            <?php endforeach; ?>
            <?php foreach ($env['writable'] as $item): ?>
                <tr class="<?= $item['ok'] ? 'ok' : 'fail' ?>">
                    <td><?= htmlspecialchars($item['name']) ?></td>
                    <td>可写</td>
                    <td><?= htmlspecialchars($item['current']) ?></td>
                    <td><?= $item['ok'] ? '✓ 通过' : '✗ 失败' ?></td>
                </tr>
            <?php endforeach; ?>
            <?php foreach ($env['optional'] as $item): ?>
                <tr class="info">
                    <td><?= htmlspecialchars($item['name']) ?></td>
                    <td>可选</td>
                    <td><?= htmlspecialchars($item['current']) ?></td>
                    <td><?= $item['ok'] ? '✓ 已装' : '○ 未装' ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <div class="actions">
            <button type="button" class="btn btn-primary" id="toStep2" <?= $env['ok'] ? '' : 'disabled' ?>>
                <?= $env['ok'] ? '下一步' : '环境检测未通过' ?>
            </button>
        </div>
    </div>

    <!-- 步骤 2：配置参数 -->
    <div class="card hidden" id="step2">
        <h2>配置参数</h2>
        <form id="installForm">
            <div class="form-section">
                <h3>数据库配置</h3>
                <div class="form-group">
                    <label>数据库类型</label>
                    <div class="radio-group">
                        <label><input type="radio" name="db_driver" value="sqlite" <?= extension_loaded('pdo_sqlite') ? 'checked' : 'disabled' ?>> SQLite（推荐本地开发，零配置）</label>
                        <label><input type="radio" name="db_driver" value="mysql" <?= !extension_loaded('pdo_mysql') ? 'disabled' : (!extension_loaded('pdo_sqlite') ? 'checked' : '') ?>> MySQL（推荐生产环境）</label>
                    </div>
                </div>

                <div id="mysql-config" class="<?= extension_loaded('pdo_sqlite') ? 'hidden' : '' ?>">
                    <div class="form-group">
                        <label>MySQL 主机</label>
                        <input type="text" name="mysql_host" value="127.0.0.1" placeholder="127.0.0.1">
                    </div>
                    <div class="form-group">
                        <label>端口</label>
                        <input type="text" name="mysql_port" value="3306" placeholder="3306">
                    </div>
                    <div class="form-group">
                        <label>数据库名</label>
                        <input type="text" name="mysql_name" value="xfrp" placeholder="xfrp">
                    </div>
                    <div class="form-group">
                        <label>用户名</label>
                        <input type="text" name="mysql_user" value="root" placeholder="root">
                    </div>
                    <div class="form-group">
                        <label>密码</label>
                        <input type="password" name="mysql_pass" value="" placeholder="留空则无密码">
                    </div>
                    <p class="tip-small">注：数据库需提前创建。脚本将自动建表并写入初始数据。</p>
                </div>
            </div>

            <div class="form-section">
                <h3>管理员账户</h3>
                <div class="form-group">
                    <label>管理员用户名</label>
                    <input type="text" name="admin_user" value="admin" placeholder="admin">
                </div>
                <div class="form-group">
                    <label>管理员密码</label>
                    <input type="password" name="admin_pass" autocomplete="new-password" minlength="8" maxlength="72" required>
                    <p class="tip-small">至少 8 位，包含大写字母、小写字母和数字</p>
                </div>
            </div>

            <div class="form-section">
                <h3>安全设置</h3>
                <?php if (getenv('XFRP_INSTALL_TOKEN')): ?>
                <div class="form-group">
                    <label>安装令牌</label>
                    <input type="password" name="install_token" autocomplete="off" required>
                </div>
                <?php endif; ?>
                <p class="tip-small">
                    以下密钥将在安装时自动随机生成，写入 .env 配置文件：<br>
                    · <code>JWT_SECRET</code> - JWT 签名密钥（48 字节）<br>
                    · <code>ENCRYPT_KEY</code> - AES-256-GCM 加密密钥（32 字节）<br>
                    · <code>NODE_DEFAULT_TOKEN</code> - 节点上报鉴权 token（32 字节）
                </p>
                <p class="tip-small warn-text">
                    安装完成后将创建 <code>database/.installed.lock</code> 锁文件，防止重复安装。
                </p>
            </div>

            <div class="actions">
                <button type="button" class="btn btn-default" id="backStep1">上一步</button>
                <button type="submit" class="btn btn-primary">开始安装</button>
            </div>
        </form>
    </div>

    <!-- 步骤 3：安装中 -->
    <div class="card hidden" id="step3">
        <h2>正在安装</h2>
        <div class="progress">
            <div class="progress-bar" id="progressBar"></div>
        </div>
        <div class="install-log" id="installLog">
            <p>正在执行安装，请稍候...</p>
        </div>
    </div>

    <!-- 步骤 4：安装完成 -->
    <div class="card hidden" id="step4">
        <h2>安装完成 🎉</h2>
        <div class="success-info" id="successInfo"></div>
        <div class="actions">
            <a href="/admin/" class="btn btn-primary">进入管理后台</a>
            <a href="/" class="btn btn-default">访问前台</a>
        </div>
        <div class="tip warn-text">
            <strong>安全提示：</strong>
            <ol>
                <li>请立即删除 <code>install.php</code> 文件，防止被恶意访问</li>
                <li>登录后台后请尽快修改默认密码</li>
                <li>生产环境建议将 <code>APP_DEBUG</code> 设为 <code>false</code></li>
            </ol>
        </div>
    </div>
</div>

<script>
// 数据库类型切换
document.querySelectorAll('input[name="db_driver"]').forEach(function(radio) {
    radio.addEventListener('change', function() {
        var mysqlConfig = document.getElementById('mysql-config');
        if (this.value === 'mysql') {
            mysqlConfig.classList.remove('hidden');
        } else {
            mysqlConfig.classList.add('hidden');
        }
    });
});

// 步骤切换
function showStep(num) {
    for (var i = 1; i <= 4; i++) {
        document.getElementById('step' + i).classList.add('hidden');
        document.getElementById('step' + i + '-ind').classList.remove('active');
    }
    document.getElementById('step' + num).classList.remove('hidden');
    document.getElementById('step' + num + '-ind').classList.add('active');
}

document.getElementById('toStep2').addEventListener('click', function() {
    showStep(2);
});

document.getElementById('backStep1').addEventListener('click', function() {
    showStep(1);
});

function escapeHtml(value) {
    var element = document.createElement('span');
    element.textContent = String(value);
    return element.innerHTML;
}

// 安装提交
document.getElementById('installForm').addEventListener('submit', function(e) {
    e.preventDefault();
    showStep(3);

    var formData = {};
    new FormData(this).forEach(function(value, key) {
        formData[key] = value;
    });

    var log = document.getElementById('installLog');
    var bar = document.getElementById('progressBar');
    log.innerHTML = '<p>▶ 正在写入 .env 配置文件...</p>';
    bar.style.width = '20%';

    setTimeout(function() {
        log.innerHTML += '<p>▶ 正在创建数据库表...</p>';
        bar.style.width = '50%';
    }, 300);

    setTimeout(function() {
        log.innerHTML += '<p>▶ 正在写入初始数据...</p>';
        bar.style.width = '80%';
    }, 600);

    fetch('/install.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(formData)
    })
    .then(function(r) { return r.json(); })
    .then(function(data) {
        bar.style.width = '100%';
        if (data.code === 0) {
            log.innerHTML += '<p style="color:#52c41a;">✓ 安装成功！</p>';
            var info = data.data;
            document.getElementById('successInfo').innerHTML =
                '<div class="info-grid">' +
                '<div class="info-item"><span>数据库</span><strong>' + info.driver.toUpperCase() + '</strong></div>' +
                '<div class="info-item"><span>数据表</span><strong>' + info.tables + ' 张</strong></div>' +
                '<div class="info-item"><span>管理员</span><strong>' + escapeHtml(info.admin_user) + '</strong></div>' +
                '</div>';
            setTimeout(function() { showStep(4); }, 800);
        } else {
            log.innerHTML += '<p style="color:#f5222d;">✗ 安装失败：' + escapeHtml(data.msg) + '</p>';
            log.innerHTML += '<p>请修复问题后刷新页面重试</p>';
        }
    })
    .catch(function(err) {
        log.innerHTML += '<p style="color:#f5222d;">✗ 请求失败：' + escapeHtml(err.message) + '</p>';
    });
});
</script>
</body>
</html>
    <?php
}

/**
 * 公共 CSS
 */
function getCommonCss(): string
{
    return <<<'CSS'
* { margin: 0; padding: 0; box-sizing: border-box; }
body {
    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, "PingFang SC", "Microsoft YaHei", sans-serif;
    background: linear-gradient(135deg, #667eea 0%, #764ba2 100%);
    min-height: 100vh;
    color: #333;
    line-height: 1.6;
}
.container { max-width: 800px; margin: 40px auto; padding: 0 20px; }
.header { text-align: center; color: #fff; margin-bottom: 30px; }
.header h1 { font-size: 32px; font-weight: 600; margin-bottom: 8px; }
.subtitle { font-size: 14px; opacity: 0.9; }
.card {
    background: #fff;
    border-radius: 12px;
    padding: 32px;
    box-shadow: 0 8px 32px rgba(0,0,0,0.15);
    margin-bottom: 20px;
}
.card h2 { font-size: 22px; margin-bottom: 20px; color: #1a1a1a; }
.card h3 { font-size: 16px; margin: 20px 0 12px; color: #333; }
.steps {
    display: flex;
    justify-content: space-between;
    margin-bottom: 30px;
    background: #fff;
    border-radius: 12px;
    padding: 20px 32px;
    box-shadow: 0 8px 32px rgba(0,0,0,0.15);
}
.step { display: flex; align-items: center; gap: 8px; color: #999; }
.step.active { color: #667eea; font-weight: 600; }
.step-num {
    width: 28px; height: 28px;
    border-radius: 50%;
    background: #e0e0e0;
    color: #999;
    display: flex; align-items: center; justify-content: center;
    font-size: 14px; font-weight: 600;
}
.step.active .step-num { background: #667eea; color: #fff; }
.check-table { width: 100%; border-collapse: collapse; margin-bottom: 20px; }
.check-table th, .check-table td {
    padding: 10px 12px;
    text-align: left;
    border-bottom: 1px solid #f0f0f0;
    font-size: 14px;
}
.check-table th { background: #fafafa; color: #666; font-weight: 600; }
.check-table tr.ok td:last-child { color: #52c41a; font-weight: 600; }
.check-table tr.fail td:last-child { color: #f5222d; font-weight: 600; }
.check-table tr.info td:last-child { color: #999; }
.form-section {
    padding: 16px 0;
    border-bottom: 1px solid #f0f0f0;
}
.form-section:last-child { border-bottom: none; }
.form-group { margin-bottom: 14px; }
.form-group label {
    display: block;
    margin-bottom: 6px;
    font-weight: 500;
    color: #555;
    font-size: 14px;
}
.form-group input[type="text"],
.form-group input[type="password"] {
    width: 100%;
    padding: 8px 12px;
    border: 1px solid #d9d9d9;
    border-radius: 6px;
    font-size: 14px;
    transition: border-color 0.3s;
}
.form-group input:focus { border-color: #667eea; outline: none; }
.radio-group { display: flex; flex-direction: column; gap: 8px; }
.radio-group label { font-weight: normal; cursor: pointer; }
.actions {
    margin-top: 24px;
    display: flex;
    gap: 12px;
    justify-content: center;
}
.btn {
    display: inline-block;
    padding: 10px 28px;
    border: none;
    border-radius: 6px;
    font-size: 14px;
    font-weight: 500;
    cursor: pointer;
    text-decoration: none;
    transition: all 0.3s;
}
.btn-primary { background: #667eea; color: #fff; }
.btn-primary:hover { background: #5568d3; }
.btn-default { background: #f0f0f0; color: #333; }
.btn-default:hover { background: #e0e0e0; }
.btn:disabled { background: #d9d9d9; color: #999; cursor: not-allowed; }
.hidden { display: none; }
.icon-lock { font-size: 64px; text-align: center; margin-bottom: 16px; }
.warn-text { color: #fa8c16; }
.warn { color: #fa8c16; margin: 12px 0; }
.tip {
    margin-top: 20px;
    padding: 16px;
    background: #fffbe6;
    border: 1px solid #ffe58f;
    border-radius: 6px;
    font-size: 13px;
}
.tip-small {
    font-size: 13px;
    color: #999;
    margin-top: 4px;
}
.tip-small code { background: #f5f5f5; padding: 1px 6px; border-radius: 3px; }
.tip code { background: #f5f5f5; padding: 2px 6px; border-radius: 3px; }
.tip ol { margin: 8px 0 0 20px; }
.info-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 12px;
    margin: 20px 0;
}
.info-item {
    padding: 12px;
    background: #fafafa;
    border-radius: 6px;
}
.info-item span { display: block; font-size: 12px; color: #999; margin-bottom: 4px; }
.info-item strong { font-size: 16px; color: #333; }
.progress {
    height: 6px;
    background: #f0f0f0;
    border-radius: 3px;
    overflow: hidden;
    margin-bottom: 20px;
}
.progress-bar {
    height: 100%;
    background: #667eea;
    width: 0%;
    transition: width 0.3s;
}
.install-log {
    background: #1e1e1e;
    color: #dcdcdc;
    padding: 16px;
    border-radius: 6px;
    font-family: "Consolas", "Monaco", monospace;
    font-size: 13px;
    line-height: 1.8;
    min-height: 120px;
}
.success-info { margin: 20px 0; }
CSS;
}
