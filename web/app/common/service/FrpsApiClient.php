<?php
declare(strict_types=1);

namespace app\common\service;

/**
 * frps Dashboard API 客户端
 * 使用原生 curl 调用 frps 管理 API
 * 普通查询接口使用 BasicAuth；管理写入接口需附加 X-Node-Token / X-Signature / X-Timestamp 头
 */
class FrpsApiClient
{
    /** API 基址 */
    private string $baseUrl;

    /** BasicAuth 用户名 */
    private string $user;

    /** BasicAuth 密码 */
    private string $password;

    /** 请求超时时间（秒） */
    private int $timeout = 10;
    private bool $publicEndpoint;

    /**
     * @param string $apiBaseUrl Dashboard API 基址，如 http://127.0.0.1:7500
     * @param string $user       BasicAuth 用户名
     * @param string $password   BasicAuth 密码
     */
    public function __construct(string $apiBaseUrl, string $user, string $password, bool $publicEndpoint = false)
    {
        $this->baseUrl = rtrim($apiBaseUrl, '/');
        $this->user    = $user;
        $this->password = $password;
        $this->publicEndpoint = $publicEndpoint;
    }

    /**
     * 从节点模型构造客户端（自动解密 api_password_encrypted）
     * @param array|object $node 节点模型（数组或含属性的对象）
     * @return static
     */
    public static function fromNode($node): static
    {
        $get = static fn (string $key) => is_array($node) ? ($node[$key] ?? '') : ($node->$key ?? '');
        $password = '';
        $encrypted = (string) $get('api_password_encrypted');
        if ($encrypted !== '') {
            try {
                $password = Encryptor::instance()->decrypt($encrypted);
            } catch (\Throwable $e) {
                $password = '';
            }
        }

        return new self((string) $get('api_base_url'), (string) $get('api_user'), $password);
    }

    /**
     * 从公共节点模型构造客户端（自动解密 api_password）
     * 公共节点敏感字段（api_password）位于模型 $hidden 中，toArray() 会剔除，
     * 因此需从原始属性（getOrigin）读取加密值后解密。
     * @param array|object $node 公共节点模型（数组或含属性的对象）
     * @return static
     */
    public static function fromPublicNode($node): static
    {
        $get = function (string $key) use ($node) {
            if (is_array($node)) {
                return $node[$key] ?? '';
            }
            if (is_object($node) && method_exists($node, 'getOrigin')) {
                $value = $node->getOrigin($key);
                return $value === null ? '' : $value;
            }
            return '';
        };

        $password = '';
        $encrypted = (string) $get('api_password');
        if ($encrypted !== '') {
            try {
                $password = Encryptor::instance()->decrypt($encrypted);
            } catch (\Throwable $e) {
                $password = '';
            }
        }

        return new self(
            (string) $get('api_base_url'),
            (string) $get('api_user'),
            $password,
            publicEndpoint: true
        );
    }

    /**
     * 获取 frps 系统信息
     * @return array
     */
    public function getServerInfo(): array
    {
        return $this->request('GET', '/api/v2/system/info');
    }

    /**
     * 获取客户端列表
     * @param array $query 查询参数
     * @return array
     */
    public function getClients(array $query = []): array
    {
        return $this->request('GET', '/api/v2/clients', ['query' => $query]);
    }

    /**
     * 获取客户端详情
     * @param string $key 客户端 key
     * @return array
     */
    public function getClientDetail(string $key): array
    {
        return $this->request('GET', '/api/v2/clients/' . urlencode($key));
    }

    /**
     * 获取代理列表
     * @param array $query 查询参数
     * @return array
     */
    public function getProxies(array $query = []): array
    {
        return $this->request('GET', '/api/v2/proxies', ['query' => $query]);
    }

    /**
     * 获取代理详情
     * @param string $name 代理名称
     * @return array
     */
    public function getProxyDetail(string $name): array
    {
        return $this->request('GET', '/api/v2/proxies/' . urlencode($name));
    }

    /**
     * 获取代理流量
     * @param string $name 代理名称
     * @return array
     */
    public function getProxyTraffic(string $name): array
    {
        return $this->request('GET', '/api/v2/proxies/' . urlencode($name) . '/traffic');
    }

    /**
     * 获取管理配置（需 admin secret 鉴权）
     * GET /api/v2/admin/config 无请求体，HMAC 签名基于空 body。
     * 请求携带一次性 X-Nonce（纳入签名），frps 端拒绝重放。
     * @param string $adminSecret Admin API 签名密钥
     * @return array
     */
    public function getAdminConfig(string $adminSecret): array
    {
        return $this->request('GET', '/api/v2/admin/config', ['admin_secret' => $adminSecret]);
    }

    /**
     * 更新管理配置（需 admin secret 鉴权）
     * @param array  $config      ServerConfig 配置数组
     * @param string $adminSecret Admin API 签名密钥（独立于 node_token）
     * @return array
     */
    public function updateAdminConfig(array $config, string $adminSecret, int $version = 0): array
    {
        // frps 期望请求体为 {config: {...}} 包装结构，签名基于包装后的 body
        return $this->request('PUT', '/api/v2/admin/config', $this->signedBody(['config' => $config, 'version' => $version], $adminSecret));
    }

    /**
     * 重载配置（需 admin secret 鉴权）
     * @param string $adminSecret Admin API 签名密钥
     * @return array
     */
    public function reloadAdmin(string $adminSecret): array
    {
        return $this->request('POST', '/api/v2/admin/reload', $this->signedBody([], $adminSecret));
    }

    /**
     * 重启 frps 进程（需 admin secret 鉴权）
     * 用于 vhostHTTPPort/vhostHTTPSPort 等需重启才能生效的监听端口变更。
     * frps 端通过 re-exec 自重启：先持久化配置，再异步重启进程。
     * @param string $adminSecret Admin API 签名密钥
     * @return array
     */
    public function restartAdmin(string $adminSecret): array
    {
        return $this->request('POST', '/api/v2/admin/restart', $this->signedBody([], $adminSecret));
    }

    /**
     * 校验配置（需 admin secret 鉴权）
     * @param array  $config      ServerConfig 配置数组
     * @param string $adminSecret Admin API 签名密钥
     * @return array
     */
    public function validateConfig(array $config, string $adminSecret): array
    {
        // frps 期望请求体为 {config: {...}} 包装结构，签名基于包装后的 body
        return $this->request('POST', '/api/v2/admin/config/validate', $this->signedBody(['config' => $config], $adminSecret));
    }

    /**
     * 统一发送 HTTP 请求
     * @param string $method  HTTP 方法
     * @param string $path    路径（相对 baseUrl）
     * @param array  $options 选项：query/body/headers
     * @return array {code: int, data: mixed, raw: string}
     * @throws \RuntimeException 请求失败或 HTTP 非 200 时抛出
     */
    private function request(string $method, string $path, array $options = []): array
    {
        $url = $this->baseUrl . $path;
        if (!empty($options['query'])) {
            $url .= (strpos($url, '?') !== false ? '&' : '?') . http_build_query($options['query']);
        }

        if (isset($options['admin_secret']) && strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https'
            && !in_array(parse_url($url, PHP_URL_HOST), ['127.0.0.1', '[::1]', 'localhost'], true)) {
            throw new \RuntimeException('远程管理 API 必须使用 HTTPS');
        }
        $networkOptions = $this->publicEndpoint ? PublicNodeEndpoint::curlOptions($url) : [];
        $ch = curl_init($url);
        curl_setopt_array($ch, $networkOptions + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_CONNECTTIMEOUT => $this->timeout,
            CURLOPT_CUSTOMREQUEST  => strtoupper($method),
            CURLOPT_HTTPAUTH       => CURLAUTH_BASIC,
            CURLOPT_USERPWD        => $this->user . ':' . $this->password,
            CURLOPT_PROTOCOLS      => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
        ] + HttpClientSecurity::tlsOptions());

        if (!empty($options['body'])) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $options['body']);
        }

        $headers = ['Accept: application/json'];
        if (isset($options['admin_secret'])) {
            $parts = parse_url($url);
            $target = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
            $timestamp = (string) time();
            $nonce = bin2hex(random_bytes(16));
            $digest = hash('sha256', $options['body'] ?? '');
            $signed = implode("\n", ['xfrp-admin-v2', strtoupper($method), $target, $timestamp, $nonce, $digest]);
            $headers[] = 'X-Admin-Token: ' . $options['admin_secret'];
            $headers[] = 'X-Timestamp: ' . $timestamp;
            $headers[] = 'X-Nonce: ' . $nonce;
            $headers[] = 'X-Signature: ' . hash_hmac('sha256', $signed, $options['admin_secret']);
        }
        if (!empty($options['body'])) {
            $headers[] = 'Content-Type: application/json';
        }
        if (!empty($options['headers'])) {
            foreach ($options['headers'] as $k => $v) {
                $headers[] = $k . ': ' . $v;
            }
        }
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

        $raw      = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err      = curl_error($ch);
        // PHP 8.0+ cURL handle 自动垃圾回收，curl_close() 已废弃
        if (PHP_MAJOR_VERSION < 8) {
            curl_close($ch);
        }

        if ($raw === false) {
            throw new \RuntimeException('frps API 请求失败：' . $err);
        }
        if ($httpCode !== 200) {
            throw new \RuntimeException('frps API 响应异常：HTTP ' . $httpCode . '，' . $raw);
        }

        $data = json_decode($raw, true);
        // 解开 v2 envelope：{code, msg, data} → 返回内层 data，
        // 使返回的 'data' 与各调用方期望的业务数据一致。
        // v1 接口（如 /api/serverinfo）为平铺结构，不含 code/msg/data 键，不受影响。
        if (is_array($data)
            && array_key_exists('code', $data)
            && array_key_exists('msg', $data)
            && array_key_exists('data', $data)) {
            $data = $data['data'];
        }
        return [
            'code' => $httpCode,
            'data' => $data,
            'raw'  => $raw,
        ];
    }

    private function signedBody(array $config, string $adminSecret): array
    {
        return [
            'body' => json_encode($config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'admin_secret' => $adminSecret,
        ];
    }

    /**
     * 设置请求超时时间
     * @param int $timeout 秒
     * @return $this
     */
    public function setTimeout(int $timeout): static
    {
        $this->timeout = $timeout;
        return $this;
    }
}
