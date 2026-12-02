<?php
namespace app;

// 应用请求对象类
//
// S7（IP 信任链）：
// 默认仅信任 REMOTE_ADDR（安全默认值——直接对外或单层 Nginx+PHP-FPM
// 部署下即为真实客户端 IP）。当部署在多层代理（CDN / LB）之后时，
// 通过 .env 配置 TRUSTED_PROXIES（逗号分隔 IP 或 CIDR），仅当
// REMOTE_ADDR 命中受信代理时才解析 X-Forwarded-For，且从右向左
// 取第一个不属于受信代理的 IP 作为客户端 IP。
//
// 不沿用框架 proxyServerIp 机制的原因：其取 X-Forwarded-For 的
// 最左值，该值可由客户端伪造（客户端自带头，代理追加在右侧），
// 会绕过按 IP 的登录锁定 / 提交限速。
class Request extends \think\Request
{
    /** 受信代理列表缓存（IP 或 CIDR，来自 TRUSTED_PROXIES） */
    protected static ?array $trustedProxies = null;

    /**
     * 客户端 IP（受信代理感知）
     *
     * 解析规则：
     * 1. REMOTE_ADDR 不在 TRUSTED_PROXIES 内 → 直接返回 REMOTE_ADDR
     *    （未配置受信代理时恒走此分支，行为与安全默认一致）
     * 2. REMOTE_ADDR 受信 → 逐个检查 X-Forwarded-For（自右向左，
     *    跳过仍属受信代理的条目），返回第一个非受信 IP
     * 3. 头缺失 / 全部条目非法或均为受信代理 → 返回 REMOTE_ADDR
     */
    public function ip(): string
    {
        $remoteAddr = (string) $this->server('REMOTE_ADDR', '');
        $trusted = $this->trustedProxies();

        // 未配置受信代理，或来源不是受信代理：REMOTE_ADDR 即客户端 IP
        if ($trusted === [] || !$this->ipInProxies($remoteAddr, $trusted)) {
            return $this->normalizeIp($remoteAddr);
        }

        $forwarded = (string) $this->server('HTTP_X_FORWARDED_FOR', '');
        if ($forwarded !== '') {
            // 自右向左：最右侧由最近的受信代理追加，最可信；
            // 跳过仍属受信代理的条目（多级代理场景），取第一个外部 IP
            $hops = array_reverse(array_map('trim', explode(',', $forwarded)));
            foreach ($hops as $hop) {
                // 兼容 RFC 7239 无值与 unknown 标记
                if ($hop === '' || $hop === 'unknown' || strcasecmp($hop, 'unknown') === 0) {
                    continue;
                }
                if (!$this->isValidIP($hop)) {
                    continue;
                }
                if ($this->ipInProxies($hop, $trusted)) {
                    continue;
                }
                return $hop;
            }
        }

        return $this->normalizeIp($remoteAddr);
    }

    /**
     * 读取并缓存 TRUSTED_PROXIES 配置
     * @return string[] IP / CIDR 列表，未配置返回空数组
     */
    protected function trustedProxies(): array
    {
        if (self::$trustedProxies === null) {
            $raw = (string) env('TRUSTED_PROXIES', '');
            self::$trustedProxies = array_values(array_filter(array_map(
                'trim',
                explode(',', $raw)
            ), fn ($v) => $v !== ''));
        }
        return self::$trustedProxies;
    }

    /**
     * IP 是否命中受信代理列表（支持 CIDR）
     */
    protected function ipInProxies(string $ip, array $proxies): bool
    {
        if (!$this->isValidIP($ip)) {
            return false;
        }
        foreach ($proxies as $proxy) {
            $parts = explode('/', $proxy, 2);
            $proxyIp = trim($parts[0]);
            if ($proxyIp === $ip) {
                return true;
            }
            // CIDR 匹配（同族才可比）
            if (count($parts) === 2 && $this->isValidIP($proxyIp)) {
                $ipBin = $this->ip2bin($ip);
                $proxyBin = $this->ip2bin($proxyIp);
                if ($ipBin === null || $proxyBin === null || strlen($ipBin) !== strlen($proxyBin)) {
                    continue;
                }
                $prefix = (int) $parts[1];
                if ($prefix > 0 && $prefix <= strlen($ipBin) * 4
                    && strncmp($ipBin, $proxyBin, $prefix) === 0) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * 归一化非法 IP（与框架行为一致，避免下游空串）
     */
    protected function normalizeIp(string $ip): string
    {
        return $this->isValidIP($ip) ? $ip : '0.0.0.0';
    }
}
