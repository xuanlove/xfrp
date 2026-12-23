<?php
declare(strict_types=1);

namespace app\common\service;

final class PublicNodeEndpoint
{
    /** Check literals at submission. Resolve and pin all DNS answers again before any network request. */
    public static function validateHost(string $host): void
    {
        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP) ? !self::isGlobalAddress($host)
            : !preg_match('/^(?=.{1,253}$)(?=.*[a-z])(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9\-]{0,61}[a-z0-9])?\.?$/iD', $host)) {
            throw new \DomainException('公共节点必须使用公网地址或完整域名');
        }
    }

    public static function resolve(string $host): string
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $addresses = [$host];
        } else {
            // A DNS name needs a letter and a domain component. This also excludes
            // alternate textual forms of IP addresses understood by socket libraries.
            if (!preg_match('/^(?=.{1,253}$)(?=.*[a-z])(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\.?$/iD', $host)) {
                throw new \InvalidArgumentException('公共节点必须使用公网 IP 或域名');
            }
            $records = @dns_get_record(rtrim($host, '.') . '.', DNS_A | DNS_AAAA);
            $addresses = array_values(array_filter(array_map(
                static fn (array $record) => $record['ip'] ?? $record['ipv6'] ?? null,
                $records ?: []
            )));
        }
        if ($addresses === []) {
            throw new \InvalidArgumentException('无法解析公共节点地址');
        }
        foreach ($addresses as $address) {
            if (!self::isGlobalAddress($address)) {
                throw new \InvalidArgumentException('公共节点连接目标必须是公网地址');
            }
        }
        return $addresses[0];
    }

    private static function isGlobalAddress(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }
        if (defined('FILTER_FLAG_GLOBAL_RANGE') && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) === false) {
            return false;
        }
        $raw = inet_pton($ip);
        if (strlen($raw) === 16) {
            // Global unicast only. Exclude protocol assignments, documentation
            // addresses and 6to4, including on PHP without GLOBAL_RANGE.
            return (ord($raw[0]) & 0xe0) === 0x20
                && !(ord($raw[0]) === 0x20 && ord($raw[1]) === 0x01 && ord($raw[2]) < 2)
                && !str_starts_with($raw, hex2bin('20010db8'))
                && !str_starts_with($raw, hex2bin('2002'))
                && !str_starts_with($raw, hex2bin('3fff'));
        }
        $first = ord($raw[0]);
        $second = ord($raw[1]);
        return $first < 224
            && !($first === 100 && $second >= 64 && $second <= 127)
            && !($first === 198 && ($second === 18 || $second === 19))
            && !in_array(substr($raw, 0, 3), array_map('hex2bin', ['c00000', 'c00002', 'c05863', 'c63364', 'cb0071']), true);
    }

    public static function curlOptions(string $url): array
    {
        if (preg_match('/[\x00-\x20\x7f\\\\]/', $url)) {
            throw new \InvalidArgumentException('公共节点 Dashboard 地址无效');
        }
        $parts = parse_url($url);
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = $parts['host'] ?? '';
        if (!in_array($scheme, ['http', 'https'], true) || $host === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new \InvalidArgumentException('公共节点 Dashboard 地址无效');
        }
        $ip = self::resolve($host);
        $options = [
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
        ];
        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) === false) {
            $port = $parts['port'] ?? ($scheme === 'https' ? 443 : 80);
            $address = str_contains($ip, ':') ? "[{$ip}]" : $ip;
            $options[CURLOPT_RESOLVE] = ["{$host}:{$port}:{$address}"];
        }
        return $options;
    }
}
