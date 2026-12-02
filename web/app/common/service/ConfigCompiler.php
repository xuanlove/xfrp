<?php
declare(strict_types=1);

namespace app\common\service;

/**
 * frps ServerConfig JSON/TOML 转换与校验
 * 配置结构参照 Go 结构体 v1.ServerConfig（JSON 字段使用驼峰命名）
 * 仅处理 common 段，不涉及 proxies/visitors
 */
class ConfigCompiler
{
    /**
     * 将 ServerConfig JSON 数组转为 TOML 文本
     * 嵌套对象使用 [section] / [section.sub] 表头，数组使用行内或 [[表]] 表示
     * @param array $json ServerConfig JSON 数组
     * @return string TOML 文本
     */
    public function jsonToToml(array $json): string
    {
        $lines = [];
        $this->writeSection($json, '', $lines);
        return implode("\n", $lines) . "\n";
    }

    /**
     * 将 TOML 文本反向解析为 ServerConfig JSON 数组
     * 简单解析器，支持：[section]、[[arrayTable]]、key = value、行内数组
     * @param string $toml TOML 文本
     * @return array 配置数组
     */
    public function tomlToJson(string $toml): array
    {
        $root       = [];
        $arrayPaths = []; // 记录哪些路径是数组表 [[...]]
        $current    = &$root;
        $currentKey = '';

        $lines = preg_split('/\r\n|\r|\n/', $toml);
        foreach ($lines as $line) {
            $line = trim($line);
            // 跳过空行与注释
            if ($line === '' || $line[0] === '#') {
                continue;
            }

            // 数组表头 [[section]]
            if (preg_match('/^\[\[(.+)\]\]$/', $line, $m)) {
                $path = trim($m[1]);
                $this->ensureArrayTable($root, $path, $arrayPaths);
                unset($current);
                $current    = &$this->resolveArrayTableRef($root, $path);
                $currentKey = $path;
                continue;
            }

            // 表头 [section]
            if (preg_match('/^\[(.+)\]$/', $line, $m)) {
                $path = trim($m[1]);
                $this->ensureTable($root, $path);
                unset($current);
                $current    = &$this->resolveTableRef($root, $path);
                $currentKey = $path;
                continue;
            }

            // key = value
            if (preg_match('/^([A-Za-z0-9_]+)\s*=\s*(.*)$/', $line, $m)) {
                $key   = $m[1];
                $value = $this->parseValue($m[2]);
                $current[$key] = $value;
            }
        }
        unset($current);

        return $root;
    }

    /**
     * 根据节点 ServerConfig 生成 frpc ClientCommonConfig 数组（仅 common 段）
     * @param array $serverConfig 节点 ServerConfig JSON
     * @param array $options      选项：server_addr/server_port/include_token
     * @return array
     */
    public function frpcCommonFromServer(array $serverConfig, array $options = []): array
    {
        $includeToken = (bool) ($options['include_token'] ?? false);

        // serverAddr 优先取 options（节点 server_addr），其次取配置
        $serverAddr = $options['server_addr']
            ?? $serverConfig['serverAddr']
            ?? '';

        // serverPort 优先取 options（节点 server_port），其次取 bindPort
        $serverPort = $options['server_port']
            ?? $serverConfig['serverPort']
            ?? $serverConfig['bindPort']
            ?? 0;

        $auth       = $serverConfig['auth'] ?? [];
        $transport  = $serverConfig['transport'] ?? [];
        $authToken  = $auth['token'] ?? '';

        return [
            'serverAddr' => (string) $serverAddr,
            'serverPort' => (int) $serverPort,
            'auth'       => [
                'method' => $auth['method'] ?? 'token',
                // 脱敏：未显式要求包含 token 时返回占位符
                'token'  => $includeToken || $authToken === '' ? (string) $authToken : '[PROTECTED]',
            ],
            'transport' => [
                'tls' => [
                    // 服务端允许 TLS 时也默认启用并验证证书。
                    'enable' => true,
                ],
                'protocol' => 'tcp',
                'tcpMux'   => $transport['tcpMux'] ?? true,
            ],
        ];
    }

    /**
     * 需重启 frps 进程才能生效的字段（修改后需自动重启）
     * vhostHTTPPort / vhostHTTPSPort / sshTunnelGateway.bindPort 是启动时
     * 绑定的监听端口，运行时 ApplyConfig 仅改内存配置，重新绑定需重启进程。
     * 支持点路径嵌套字段（如 sshTunnelGateway.bindPort）。
     */
    public const RESTART_REQUIRED_FIELDS = [
        'vhostHTTPPort', 'vhostHTTPSPort',
        'sshTunnelGateway.bindPort',
    ];

    /**
     * 校验配置是否包含被禁止修改的字段
     * 注：vhostHTTPPort / vhostHTTPSPort / subDomainHost / sshTunnelGateway.bindPort
     * 已放开，允许通过 HTTP 接口修改
     * （vhostHTTPPort / vhostHTTPSPort / sshTunnelGateway.bindPort 修改后需重启
     * frps 生效，见 RESTART_REQUIRED_FIELDS）。
     * @param array $config 待校验配置
     * @return array {ok: bool, forbidden: string[]}
     */
    public function validateWhitelist(array $config): array
    {
        $forbiddenTop = [
            'bindAddr', 'bindPort', 'kcpBindPort', 'quicBindPort',
            'tcpmuxHTTPConnectPort',
            'proxyBindAddr',
        ];

        $found = [];
        foreach ($forbiddenTop as $field) {
            if (array_key_exists($field, $config)) {
                $found[] = $field;
            }
        }

        return [
            'ok'        => empty($found),
            'forbidden' => $found,
        ];
    }

    /**
     * 规范化 allowPorts 字段为 frps 期望的 PortsRange 数组格式。
     * frps 端 ServerConfig.AllowPorts 类型为 []types.PortsRange（JSON：
     * [{"start":1000,"end":2000},{"single":3000}]），前端以字符串形式
     * （"1000-2000,3000,4000-5000"）编辑，空字符串/空数组会触发 frps
     * 解码错误（cannot unmarshal string into Go struct field ...）。
     * 本方法：
     *  - 缺失/空串/空数组 → 移除字段（frps omitempty）
     *  - 字符串 → 按 frps NewPortsRangeSliceFromString 相同规则解析
     *  - 数组（目标格式或字符串数组）→ 校验并规范化
     * @param array $config 配置（引用修改）
     * @return array 错误信息列表（空 = 无错误）
     */
    public function normalizeAllowPorts(array &$config): array
    {
        if (!array_key_exists('allowPorts', $config)) {
            return [];
        }

        $value = $config['allowPorts'];
        $errors = [];

        // 空值：移除字段，避免下发空串/空数组导致 frps 解码失败
        if ($value === null || $value === '' || $value === []) {
            unset($config['allowPorts']);
            return [];
        }

        if (is_string($value)) {
            $parsed = $this->parseAllowPortsString($value, $errors);
            if (!empty($errors)) {
                return $errors;
            }
            if (empty($parsed)) {
                unset($config['allowPorts']);
            } else {
                $config['allowPorts'] = $parsed;
            }
            return $errors;
        }

        if (is_array($value)) {
            $normalized = [];
            foreach ($value as $item) {
                // 数组元素可能是字符串（"1000-2000"）或目标格式关联数组
                if (is_string($item)) {
                    $parsed = $this->parseAllowPortsString($item, $errors);
                    if (!empty($errors)) {
                        return $errors;
                    }
                    $normalized = array_merge($normalized, $parsed);
                    continue;
                }
                if (!is_array($item)) {
                    $errors[] = 'allowPorts 元素格式非法（应为端口范围对象或字符串）';
                    return $errors;
                }
                if (array_key_exists('single', $item)) {
                    $single = $this->readPort($item['single']);
                    if ($single === null) {
                        $errors[] = "allowPorts 端口须为 1-65535 的整数";
                        return $errors;
                    }
                    $normalized[] = ['single' => $single];
                } elseif (array_key_exists('start', $item)) {
                    $start = $this->readPort($item['start'] ?? null);
                    $end   = $this->readPort($item['end'] ?? null);
                    if ($start === null || $end === null || $start > $end) {
                        $errors[] = "allowPorts 端口范围须为 1-65535 的整数且 start≤end";
                        return $errors;
                    }
                    $normalized[] = ['start' => $start, 'end' => $end];
                } else {
                    $errors[] = 'allowPorts 元素缺少 start/end 或 single';
                    return $errors;
                }
            }
            if (empty($normalized)) {
                unset($config['allowPorts']);
            } else {
                $config['allowPorts'] = $normalized;
            }
            return $errors;
        }

        $errors[] = 'allowPorts 必须是端口范围字符串（如 1000-2000,3000）或数组';
        return $errors;
    }

    private function readPort(mixed $value): ?int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            return null;
        }
        $port = (int) $value;
        return $port >= 1 && $port <= 65535 ? $port : null;
    }

    /**
     * 按 frps NewPortsRangeSliceFromString 相同规则解析端口范围字符串
     * 格式：1000-2000,3000,4000-5000
     * @param string $str
     * @param array  $errors 错误收集（引用）
     * @return array [{start,end}...|{single}...]
     */
    private function parseAllowPortsString(string $str, array &$errors): array
    {
        $str = trim($str);
        if ($str === '') {
            return [];
        }
        $out = [];
        foreach (explode(',', $str) as $seg) {
            $seg = trim($seg);
            if ($seg === '') {
                $errors[] = 'allowPorts 包含空端口项';
                return [];
            }
            if (str_contains($seg, '-')) {
                $parts = explode('-', $seg);
                if (count($parts) !== 2 || !ctype_digit(trim($parts[0])) || !ctype_digit(trim($parts[1]))) {
                    $errors[] = "allowPorts 端口范围格式非法：{$seg}（期望如 1000-2000）";
                    return [];
                }
                $start = (int) trim($parts[0]);
                $end   = (int) trim($parts[1]);
                if ($start < 1 || $end > 65535 || $start > $end) {
                    $errors[] = "allowPorts 端口范围非法：{$seg}（须在 1-65535 且 start≤end）";
                    return [];
                }
                $out[] = ['start' => $start, 'end' => $end];
            } else {
                if (!ctype_digit($seg)) {
                    $errors[] = "allowPorts 端口格式非法：{$seg}";
                    return [];
                }
                $p = (int) $seg;
                if ($p < 1 || $p > 65535) {
                    $errors[] = "allowPorts 端口非法：{$seg}（须在 1-65535）";
                    return [];
                }
                $out[] = ['single' => $p];
            }
        }
        return $out;
    }

    /**
     * 校验已放开字段的取值合法性（端口范围等）
     * 支持点路径嵌套字段（如 sshTunnelGateway.bindPort）。
     * @param array $config 待校验配置
     * @return array {ok: bool, errors: string[]}
     */
    public function validatePortRange(array $config): array
    {
        $errors = [];
        foreach (['vhostHTTPPort', 'vhostHTTPSPort', 'sshTunnelGateway.bindPort'] as $path) {
            $value = $this->getField($config, $path);
            if ($value === null) {
                continue;
            }
            $v = (int) $value;
            // 0 = 禁用/未提供；否则须在 1-65535 范围内
            if ($v < 0 || $v > 65535) {
                $errors[] = "{$path} 必须在 0-65535 范围内（0=禁用）";
            }
        }
        return [
            'ok'     => empty($errors),
            'errors' => $errors,
        ];
    }

    /**
     * 计算新旧配置中需要重启才能生效的字段变化
     * 支持点路径嵌套字段（如 sshTunnelGateway.bindPort）。
     * @param array $old 旧配置（可为空数组）
     * @param array $new 新配置
     * @return string[] 发生变化的需重启字段名
     */
    public function diffRestartRequired(array $old, array $new): array
    {
        $changed = [];
        foreach (self::RESTART_REQUIRED_FIELDS as $path) {
            $oldValue = $this->getField($old, $path);
            $newValue = $this->getField($new, $path);
            $oldValue = $oldValue === null ? 0 : (int) $oldValue;
            $newValue = $newValue === null ? 0 : (int) $newValue;
            if ($oldValue !== $newValue) {
                $changed[] = $path;
            }
        }
        return $changed;
    }

    /**
     * 读取配置中带点路径的字段值（如 sshTunnelGateway.bindPort）
     * @param array  $config 配置数组
     * @param string $path   点分隔路径
     * @return mixed 不存在返回 null
     */
    private function getField(array $config, string $path)
    {
        $current = $config;
        foreach (explode('.', $path) as $part) {
            if (!is_array($current) || !array_key_exists($part, $current)) {
                return null;
            }
            $current = $current[$part];
        }
        return $current;
    }

    /**
     * 返回默认 ServerConfig JSON
     * 参考 frp 默认值
     * @return array
     */
    public static function defaultServerConfig(): array
    {
        // 注意：bindAddr / bindPort / kcpBindPort / quicBindPort /
        // tcpmuxHTTPConnectPort / proxyBindAddr 等连接性相关字段仍由白名单
        // 禁止通过 HTTP 接口修改，不包含在默认配置中。
        // vhostHTTPPort / vhostHTTPSPort / subDomainHost / sshTunnelGateway.bindPort
        // 已放开（0=禁用/未提供），vhost 端口与 sshTunnelGateway.bindPort 修改后
        // 需重启生效。
        return [
            'vhostHTTPPort'   => 0,
            'vhostHTTPSPort'  => 0,
            'auth'     => [
                'method' => 'token',
                'token'  => '',
            ],
            'transport' => [
                'tcpMux'                  => true,
                'tcpMuxKeepaliveInterval' => 30,
                'tcpKeepalive'            => 7200,
                'maxPoolCount'            => 5,
                'heartbeatTimeout'        => -1,
            ],
            'vhostHTTPTimeout'                => 60,
            'detailedErrorsToClient'          => true,
            'userConnTimeout'                 => 10,
            'udpPacketSize'                   => 1500,
            'natholeAnalysisDataReserveHours' => 168,
        ];
    }

    // ------------------------------------------------------------------
    //  TOML 写入相关私有方法
    // ------------------------------------------------------------------

    /**
     * 递归写入一个配置段
     * @param array  $data   当前层数据
     * @param string $prefix 父级路径
     * @param array  $lines  输出行引用
     */
    private function writeSection(array $data, string $prefix, array &$lines): void
    {
        $tables = [];
        foreach ($data as $key => $value) {
            if ($value === null) {
                continue; // TOML has no null; omit reset keys from downloadable snapshots.
            }
            if (is_array($value)) {
                $maps = array_filter($value, fn ($item) => is_array($item) && $this->isAssoc($item));
                if ($this->isAssoc($value) || ($value !== [] && $maps === $value)) {
                    $tables[$key] = $value;
                    continue;
                }
            }
            $lines[] = $key . ' = ' . $this->formatValue($value);
        }

        foreach ($tables as $key => $value) {
            $section = $prefix === '' ? $key : $prefix . '.' . $key;
            if ($this->isAssoc($value)) {
                $lines[] = '';
                $lines[] = '[' . $section . ']';
                $this->writeSection($value, $section, $lines);
                continue;
            }
            foreach ($value as $item) {
                $lines[] = '';
                $lines[] = '[[' . $section . ']]';
                $this->writeSection($item, $section, $lines);
            }
        }
    }

    /**
     * 格式化标量或行内数组为 TOML 字符串
     * @param mixed $value
     * @return string
     */
    private function formatValue($value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_string($value)) {
            return $this->formatString($value);
        }
        if (is_array($value)) {
            // 行内数组（索引数组）
            $parts = [];
            foreach ($value as $v) {
                $parts[] = $this->formatValue($v);
            }
            return '[' . implode(', ', $parts) . ']';
        }
        if (is_null($value)) {
            return '""';
        }
        return $this->formatString((string) $value);
    }

    /**
     * 格式化字符串（带引号转义）
     */
    private function formatString(string $value): string
    {
        return '"' . addcslashes($value, "\"\\\n\r\t") . '"';
    }

    // ------------------------------------------------------------------
    //  TOML 解析相关私有方法
    // ------------------------------------------------------------------

    /**
     * 解析 TOML 值
     * @param string $raw
     * @return mixed
     */
    private function parseValue(string $raw)
    {
        $raw = trim($raw);
        // 移除行尾注释
        $raw = $this->stripInlineComment($raw);

        // 布尔
        if ($raw === 'true') {
            return true;
        }
        if ($raw === 'false') {
            return false;
        }

        // 行内数组
        if (preg_match('/^\[(.*)\]$/', $raw, $m)) {
            return $this->parseInlineArray($m[1]);
        }

        // 数字
        if (preg_match('/^-?\d+\.\d+$/', $raw)) {
            return (float) $raw;
        }
        if (preg_match('/^-?\d+$/', $raw)) {
            return (int) $raw;
        }

        // 字符串
        return $this->parseString($raw);
    }

    /**
     * 解析行内数组
     */
    private function parseInlineArray(string $body): array
    {
        $body = trim($body);
        if ($body === '') {
            return [];
        }
        $result = [];
        $len    = strlen($body);
        $i      = 0;
        while ($i < $len) {
            // 跳过空白与逗号
            while ($i < $len && (ctype_space($body[$i]) || $body[$i] === ',')) {
                $i++;
            }
            if ($i >= $len) {
                break;
            }
            if ($body[$i] === '"') {
                // 双引号字符串
                $j    = $i + 1;
                $part = '';
                while ($j < $len && $body[$j] !== '"') {
                    if ($body[$j] === '\\' && $j + 1 < $len) {
                        $part .= $body[$j + 1];
                        $j += 2;
                        continue;
                    }
                    $part .= $body[$j];
                    $j++;
                }
                $result[] = $part;
                $i        = $j + 1;
            } elseif ($body[$i] === "'") {
                // 单引号字符串
                $j    = $i + 1;
                $part = '';
                while ($j < $len && $body[$j] !== "'") {
                    $part .= $body[$j];
                    $j++;
                }
                $result[] = $part;
                $i        = $j + 1;
            } else {
                // 非字符串值，读取到逗号或结尾
                $j = $i;
                while ($j < $len && $body[$j] !== ',') {
                    $j++;
                }
                $result[] = $this->parseValue(substr($body, $i, $j - $i));
                $i        = $j;
            }
        }
        return $result;
    }

    /**
     * 解析字符串字面量
     */
    private function parseString(string $raw): string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return '';
        }
        // 双引号字符串
        if (strlen($raw) >= 2 && $raw[0] === '"' && substr($raw, -1) === '"') {
            return stripcslashes(substr($raw, 1, -1));
        }
        // 单引号字符串（字面量）
        if (strlen($raw) >= 2 && $raw[0] === "'" && substr($raw, -1) === "'") {
            return substr($raw, 1, -1);
        }
        return $raw;
    }

    /**
     * 移除行内注释（# 之后内容，但不影响字符串内 #）
     */
    private function stripInlineComment(string $raw): string
    {
        $inString = false;
        $quote    = '';
        $len      = strlen($raw);
        for ($i = 0; $i < $len; $i++) {
            $ch = $raw[$i];
            if ($inString) {
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    continue;
                }
                if ($ch === $quote) {
                    $inString = false;
                }
            } else {
                if ($ch === '"' || $ch === "'") {
                    $inString = true;
                    $quote    = $ch;
                } elseif ($ch === '#') {
                    return trim(substr($raw, 0, $i));
                }
            }
        }
        return $raw;
    }

    /**
     * 确保表头路径存在（关联数组）
     */
    private function ensureTable(array &$root, string $path): void
    {
        $parts  = explode('.', $path);
        $current = &$root;
        foreach ($parts as $part) {
            $part = trim($part);
            if (!isset($current[$part]) || !is_array($current[$part])) {
                $current[$part] = [];
            }
            $current = &$current[$part];
        }
        unset($current);
    }

    /**
     * 获取表头路径的引用
     */
    private function &resolveTableRef(array &$root, string $path): array
    {
        $parts  = explode('.', $path);
        $current = &$root;
        foreach ($parts as $part) {
            $part = trim($part);
            $current = &$current[$part];
        }
        return $current;
    }

    /**
     * 确保数组表路径存在（追加新元素）
     */
    private function ensureArrayTable(array &$root, string $path, array &$arrayPaths): void
    {
        $parts  = explode('.', $path);
        $last   = array_pop($parts);
        $current = &$root;
        foreach ($parts as $part) {
            $part = trim($part);
            if (!isset($current[$part])) {
                $current[$part] = [];
            }
            $current = &$current[$part];
        }
        if (!isset($current[$last]) || !is_array($current[$last])) {
            $current[$last] = [];
        }
        $current[$last][] = [];
        $arrayPaths[$path] = true;
        unset($current);
    }

    /**
     * 获取数组表最新元素的引用
     */
    private function &resolveArrayTableRef(array &$root, string $path): array
    {
        $parts  = explode('.', $path);
        $last   = array_pop($parts);
        $current = &$root;
        foreach ($parts as $part) {
            $part = trim($part);
            $current = &$current[$part];
        }
        $idx = count($current[$last]) - 1;
        return $current[$last][$idx];
    }

    /**
     * 判断是否为关联数组
     */
    private function isAssoc(array $arr): bool
    {
        if ($arr === []) {
            return false;
        }
        return array_keys($arr) !== range(0, count($arr) - 1);
    }
}
