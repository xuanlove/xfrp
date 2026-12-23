<?php
declare(strict_types=1);

namespace app\common\service;

/**
 * 节点健康检测器
 *
 * 检测层次：
 *  1. TCP 端口探测（fsockopen）：仅判断端口是否可达，无法区分端口上运行的是什么服务。
 *  2. Dashboard API 探测（curl /api/v2/system/info）：frp 专有接口，响应含 version/bindPort 等特有字段。
 *  3. frp 特定性验证（判断端口上运行的实际是否为 frp）：
 *     - 方式一 bindPort 交叉校验（最可靠）：拿 Dashboard 报告的 bindPort 与节点配置的 server_port 比对。
 *     - 方式二 frp 协议探针（启发式，Dashboard 不可用时补充）：向端口发 HTTP 探测，
 *       frp 绑定端口走私有协议不会回 HTTP；若回 HTTP 则说明端口上跑的是 Web 服务（非 frp）。
 */
class NodeHealthChecker
{
    /**
     * TCP 端口探测
     * @param string $host    主机
     * @param int    $port    端口
     * @param float  $timeout 超时秒数
     * @return array {ok: bool, latency_ms: int}
     */
    public function checkTcp(string $host, int $port, float $timeout = 3.0, bool $public = false): array
    {
        $start = microtime(true);
        $errno = 0;
        $errstr = '';

        try {
            $address = $public ? PublicNodeEndpoint::resolve($host) : $host;
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'latency_ms' => 0, 'invalid_target' => true];
        }
        $fp = @fsockopen(self::socketAddress($address), $port, $errno, $errstr, $timeout);
        if ($fp === false) {
            return ['ok' => false, 'latency_ms' => 0];
        }

        $latency = (int) round((microtime(true) - $start) * 1000);
        fclose($fp);
        return ['ok' => true, 'latency_ms' => $latency];
    }

    /**
     * API 探测
     *
     * 官方 frp 节点调用 Dashboard API /api/serverinfo（平铺响应结构），
     * XFrp 节点调用 /api/v2/system/info（嵌套响应结构 config.* / status.*）。
     *
     * @param string $apiBaseUrl API 基址（Dashboard 地址）
     * @param string $user       BasicAuth 用户名
     * @param string $password   BasicAuth 密码
     * @param float  $timeout    超时秒数
     * @param string $apiPath    API 路径（默认 XFrp v2 接口）
     * @return array {ok: bool, response_ms: int, data: array, error: string}
     */
    public function checkApi(string $apiBaseUrl, string $user, string $password, float $timeout = 3.0, string $apiPath = '/api/v2/system/info', bool $public = false): array
    {
        $url = rtrim($apiBaseUrl, '/') . $apiPath;
        try {
            $networkOptions = $public ? PublicNodeEndpoint::curlOptions($url) : [];
        } catch (\InvalidArgumentException $e) {
            return ['ok' => false, 'response_ms' => 0, 'data' => [], 'error' => $e->getMessage()];
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, $networkOptions + [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => $timeout,
            CURLOPT_HTTPAUTH       => CURLAUTH_BASIC,
            CURLOPT_USERPWD        => $user . ':' . $password,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 2,
        ] + HttpClientSecurity::tlsOptions());

        $start    = microtime(true);
        $raw      = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err      = curl_error($ch);
        // PHP 8.0+ cURL handle 自动垃圾回收，curl_close() 已废弃
        if (PHP_MAJOR_VERSION < 8) {
            curl_close($ch);
        }
        $responseMs = (int) round((microtime(true) - $start) * 1000);

        if ($raw === false) {
            return ['ok' => false, 'response_ms' => $responseMs, 'data' => [], 'error' => $err ?: 'curl 请求失败'];
        }
        if ($httpCode !== 200) {
            return ['ok' => false, 'response_ms' => $responseMs, 'data' => [], 'error' => 'HTTP ' . $httpCode];
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return ['ok' => false, 'response_ms' => $responseMs, 'data' => [], 'error' => '响应解析失败'];
        }
        // 解开 v2 envelope（XFrp /api/v2/system/info 返回 {code,msg,data}）：
        // 官方 frp /api/serverinfo 为平铺结构，不含 code/msg/data 键，不受影响。
        if (array_key_exists('code', $data)
            && array_key_exists('msg', $data)
            && array_key_exists('data', $data)) {
            $data = $data['data'];
            if (!is_array($data)) {
                $data = [];
            }
        }
        return ['ok' => true, 'response_ms' => $responseMs, 'data' => $data, 'error' => ''];
    }

    /**
     * frp 协议探针（启发式）
     *
     * 向 frp 绑定端口发送一个 HTTP 探测请求：frp 的绑定端口走私有二进制协议，
     * 不会返回有效 HTTP 响应；若端口返回 HTTP 响应则说明该端口上跑的是 Web 服务（非 frp 绑定端口）。
     *
     * 注意：此为启发式判定，作为 Dashboard 不可用时的补充手段，存在误判可能
     * （如端口上是其他非 HTTP 二进制协议服务也会被判为"符合 frp 特征"）。
     *
     * @param string $host    主机
     * @param int    $port    端口
     * @param float  $timeout 超时秒数
     * @return array {is_frp_port: bool|null, detail: string}
     *   is_frp_port: true=符合 frp 端口特征（无 HTTP 响应）；false=端口为 Web 服务；null=无法判定
     */
    public function checkFrpProtocol(string $host, int $port, float $timeout = 2.0, bool $public = false): array
    {
        $errno = 0;
        $errstr = '';
        try {
            $address = $public ? PublicNodeEndpoint::resolve($host) : $host;
        } catch (\InvalidArgumentException $e) {
            return ['is_frp_port' => null, 'detail' => $e->getMessage()];
        }
        $fp = @fsockopen(self::socketAddress($address), $port, $errno, $errstr, $timeout);
        if ($fp === false) {
            return ['is_frp_port' => null, 'detail' => '端口不可达：' . $errstr];
        }

        $sec = (int) $timeout;
        $usec = (int) round(($timeout - $sec) * 1000000);
        stream_set_timeout($fp, $sec, $usec);
        // 发送 HTTP 探测：frp 绑定端口不会以 HTTP 响应；Web 服务会回 HTTP
        $probe = "GET / HTTP/1.0\r\nHost: {$host}\r\n\r\n";
        @fwrite($fp, $probe);

        $response = '';
        while (!feof($fp)) {
            $chunk = @fread($fp, 1024);
            if ($chunk === false || $chunk === '') {
                break;
            }
            $response .= $chunk;
            if (strlen($response) >= 1024) {
                break;
            }
        }
        $meta = stream_get_meta_data($fp);
        fclose($fp);

        $timedOut = (bool) ($meta['timed_out'] ?? false);

        if ($response === '') {
            return [
                'is_frp_port' => true,
                'detail'      => $timedOut
                    ? '无响应且超时，符合 frp 绑定端口特征（不回 HTTP）'
                    : '无响应、连接关闭，符合 frp 绑定端口特征（不回 HTTP）',
            ];
        }

        if (preg_match('#^HTTP/\d(?:\.\d)?\s#i', $response)) {
            return [
                'is_frp_port' => false,
                'detail'      => '端口返回 HTTP 响应，非 frp 绑定端口（疑似 Web 服务）',
            ];
        }

        return [
            'is_frp_port' => null,
            'detail'      => '响应非 HTTP，无法确定是否为 frp（可能是其他二进制协议）',
        ];
    }

    /**
     * 归一化 Dashboard API 响应
     *
     * 官方 frp /api/serverinfo 返回平铺结构（bindPort/vhostHTTPPort/totalTrafficIn/...），
     * XFrp /api/v2/system/info 返回嵌套结构（config.bindPort + status.totalTrafficIn/...）。
     * 此方法将两种结构统一为平铺结构，供上层直接取用。
     */
    public function normalizeServerInfo(array $data): array
    {
        // XFrp v2 嵌套结构：提升 config.* 与 status.* 到顶层
        if (isset($data['config']) || isset($data['status'])) {
            $config = is_array($data['config'] ?? null) ? $data['config'] : [];
            $status = is_array($data['status'] ?? null) ? $data['status'] : [];
            return array_merge($data, $config, $status);
        }
        return $data;
    }

    /**
     * 综合检测节点
     *
     * 检测流程：
     *  1. TCP 探测 server_port 端口可达性
     *  2. TCP 可达时，若配置了 api_base_url，按 frp_type 调用对应 Dashboard API 并交叉校验 bindPort：
     *     - frp  节点：官方 Dashboard API /api/serverinfo
     *     - xfrp 节点：XFrp Admin API /api/v2/system/info
     *  3. 若 Dashboard 未确认 frp（不可用/未配置/响应非 frp），对 server_port 做 frp 协议探针
     *
     * @param array|object $node 节点模型
     * @return array {status, tcp, api, server_info, frp_verified, frp_check}
     *   status: healthy|degraded|down|unknown
     *   frp_verified: bool 是否确认 server_port 上运行的是 frp
     *   frp_check: {method: string|null, is_frp: bool|null, detail: string}
     *     method: dashboard_bindport|protocol_probe|null
     */
    public function checkNode($node, bool $public = false): array
    {
        if (!is_array($node)) {
            if (method_exists($node, 'getData')) {
                $node = $node->getData();
            } else {
                $node = method_exists($node, 'toArray') ? $node->toArray() : (array) $node;
            }
        }

        $serverAddr = (string) ($node['server_addr'] ?? '');
        $serverPort = (int) ($node['server_port'] ?? 0);
        $apiBaseUrl = (string) ($node['api_base_url'] ?? '');
        // frp_type：官方 frp 节点用 Dashboard API，XFrp 节点用 Admin API（默认 xfrp，与自营节点行为一致）
        $frpType    = (string) ($node['frp_type'] ?? 'xfrp');

        // 缺少 server_addr/server_port，无法检测
        if ($serverAddr === '' || $serverPort <= 0) {
            return [
                'status'       => 'unknown',
                'tcp'          => ['ok' => false, 'latency_ms' => 0],
                'api'          => ['ok' => false, 'response_ms' => 0, 'data' => [], 'error' => '节点未配置 server_addr/server_port'],
                'server_info'  => [],
                'frp_verified' => false,
                'frp_check'    => ['method' => null, 'is_frp' => null, 'detail' => '节点未配置连接信息'],
            ];
        }

        $tcp         = $this->checkTcp($serverAddr, $serverPort, public: $public);
        $api         = ['ok' => false, 'response_ms' => 0, 'data' => [], 'error' => ''];
        $serverInfo  = [];
        $frpVerified = false;
        $frpCheck    = ['method' => null, 'is_frp' => null, 'detail' => ''];

        if ($tcp['ok']) {
            // 方式一：Dashboard API + bindPort 交叉校验（最可靠，需配置 api_base_url）
            if ($apiBaseUrl !== '') {
                $password = '';
                if (!empty($node['api_password_encrypted'])) {
                    try {
                        $password = Encryptor::instance()->decrypt((string) $node['api_password_encrypted']);
                    } catch (\Throwable $e) {
                        $password = '';
                    }
                }

                // 官方 frp 节点调用 Dashboard API，XFrp 节点调用 Admin API
                $apiPath = $frpType === 'frp' ? '/api/serverinfo' : '/api/v2/system/info';
                $api = $this->checkApi($apiBaseUrl, (string) ($node['api_user'] ?? ''), $password, 3.0, $apiPath, $public);
                if ($api['ok'] && !empty($api['data'])) {
                    // 归一化：官方 frp 平铺结构与 XFrp 嵌套结构统一为平铺结构
                    $serverInfo = $this->normalizeServerInfo($api['data']);
                    $hasVersion = isset($serverInfo['version']);
                    $bindPort   = (int) ($serverInfo['bindPort'] ?? 0);

                    if ($hasVersion || $bindPort > 0) {
                        if ($bindPort > 0 && $bindPort !== $serverPort) {
                            // Dashboard 是 frp，但它报告的 bindPort 与节点配置的 server_port 不符
                            $frpVerified = false;
                            $frpCheck    = [
                                'method' => 'dashboard_bindport',
                                'is_frp' => false,
                                'detail' => "Dashboard 为 frp，但 bindPort={$bindPort} 与节点端口 {$serverPort} 不符",
                            ];
                        } else {
                            $frpVerified = true;
                            $frpCheck    = [
                                'method' => 'dashboard_bindport',
                                'is_frp' => true,
                                'detail' => $bindPort > 0
                                    ? "Dashboard 报告 bindPort={$bindPort} 与节点端口一致"
                                    : 'Dashboard 响应含 frp 特有字段（version）',
                            ];
                        }
                    }
                }
            }

            // 方式二：Dashboard 不可用/未配置/响应非 frp 时，对 server_port 做 frp 协议探针（启发式）
            // 仅在 Dashboard 未给出权威结论（frpCheck.method 仍为 null）时执行，避免覆盖 Dashboard 判定
            if (!$frpVerified && $frpCheck['method'] === null) {
                $probe    = $this->checkFrpProtocol($serverAddr, $serverPort, public: $public);
                $frpCheck = [
                    'method' => 'protocol_probe',
                    'is_frp' => $probe['is_frp_port'],
                    'detail' => $probe['detail'],
                ];
                $frpVerified = ($probe['is_frp_port'] === true);
            }
        }

        // 综合状态判定
        if (!$tcp['ok']) {
            $status = !empty($tcp['invalid_target']) ? 'unknown' : 'down';
        } elseif ($api['ok'] && $frpVerified) {
            $status = 'healthy';
        } else {
            // TCP 可达但：Dashboard bindPort 不符 / 端口为 Web 服务 / 无 Dashboard 且探针无法确认
            $status = 'degraded';
        }

        return [
            'status'       => $status,
            'tcp'          => $tcp,
            'api'          => $api,
            'server_info'  => $serverInfo,
            'frp_verified' => $frpVerified,
            'frp_check'    => $frpCheck,
        ];
    }
    private static function socketAddress(string $address): string
    {
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? "[{$address}]" : $address;
    }
}
