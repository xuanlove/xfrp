<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\{Node, NodeConfig};
use DomainException;
use think\facade\Db;

/** Read-only checks. Never return raw Dashboard responses, secrets or proxy configs. */
final class RolloutChecks
{
    public static function ports(mixed $value): array
    {
        if (!is_string($value) || trim($value) === '' || strlen($value) > 512) {
            throw new DomainException('请输入允许端口范围，最长 512 字节');
        }
        $patch = ['allowPorts' => $value];
        $compiler = new ConfigCompiler();
        if ($compiler->normalizeAllowPorts($patch) || empty($patch['allowPorts'])
            || !$compiler->validateWhitelist($patch)['ok'] || !$compiler->validatePortRange($patch)['ok']) {
            throw new DomainException('仅支持 1–65535 的端口或范围，用英文逗号分隔');
        }
        return $patch['allowPorts'];
    }

    public static function identity(Node $node): string
    {
        return hash('sha256', json_encode([
            $node->id, $node->server_addr, $node->server_port, $node->api_base_url, $node->api_user,
            $node->getOrigin('api_password_encrypted'), $node->getOrigin('admin_secret_encrypted'), $node->getOrigin('node_token_encrypted'),
            self::probe((int) $node->id),
        ], JSON_THROW_ON_ERROR));
    }

    private static function probe(int $id): ?array
    {
        $probes = config('rollout.probes', []);
        if (!array_key_exists($id, $probes)) {
            return null;
        }
        $probe = $probes[$id];
        if (!is_string($probe['name'] ?? null) || !is_int($probe['port'] ?? null)
            || $probe['name'] === '' || $probe['port'] < 1 || $probe['port'] > 65535) {
            throw new DomainException('受控隧道配置有误');
        }
        return $probe;
    }

    private static function allowed(int $port, array $ranges): bool
    {
        foreach ($ranges as $r) {
            if (($r['single'] ?? 0) === $port || ($port >= ($r['start'] ?? 65536) && $port <= ($r['end'] ?? 0))) {
                return true;
            }
        }
        return !$ranges;
    }

    /** An incomplete or changing inventory is not proof that a range is safe. */
    private static function inventory(FrpsApiClient $api, array $ranges, ?array $probe): array
    {
        $affected = $seen = [];
        $found = false;
        $total = null;
        for ($page = 1; ; $page++) {
            $data = $api->getProxies(['status' => 'online', 'page' => $page, 'pageSize' => 200])['data'];
            $total ??= $data['total'] ?? null;
            if (!is_int($total) || $total < 0 || $total > 2000 || ($data['total'] ?? null) !== $total
                || ($data['page'] ?? null) !== $page || !is_array($data['items'] ?? null)
                || count($data['items']) !== min(200, $total - count($seen))) {
                throw new DomainException('在线代理清单不完整或发生变化');
            }
            foreach ($data['items'] as $row) {
                $name = $row['name'] ?? '';
                $type = $row['spec']['type'] ?? '';
                if (!is_string($name) || $name === '' || isset($seen[$name])
                    || ($row['status']['phase'] ?? '') !== 'online'
                    || !in_array($type, ['tcp','udp','http','https','tcpmux','stcp','sudp','xtcp'], true)) {
                    throw new DomainException('在线代理信息不完整');
                }
                $seen[$name] = true;
                if ($type !== 'tcp' && $type !== 'udp') {
                    continue;
                }
                $port = $row['spec'][$type]['remotePort'] ?? null;
                if (!is_int($port) || $port < 1 || $port > 65535) {
                    throw new DomainException('无法确定代理的实际映射端口');
                }
                if (!self::allowed($port, $ranges)) {
                    $affected[] = ['name' => $name, 'type' => $type, 'port' => $port];
                }
                if ($probe && $type === 'tcp' && $name === $probe['name'] && $port === $probe['port']) {
                    $found = true;
                }
            }
            if (count($seen) === $total) {
                break;
            }
        }
        if ($probe && !$found) {
            throw new DomainException('指定的受控 TCP 代理未在线或端口不符');
        }
        return [$total, $affected];
    }

    public static function endpoint(Node $node): array
    {
        $encrypted = (string) $node->getOrigin('admin_secret_encrypted');
        if ($encrypted === '') {
            throw new DomainException('需使用独立管理密钥的自营 XFrp 节点');
        }
        $secret = Encryptor::instance()->decrypt($encrypted);
        if ($secret === '') {
            throw new DomainException('缺少管理凭据');
        }
        return [FrpsApiClient::fromNode($node)->setTimeout(4), $secret];
    }

    private static function snapshot(Node $node, FrpsApiClient $client, string $secret): array
    {
        $snapshot = $client->getAdminConfig($secret)['data'];
        $cfg = $snapshot['config'] ?? [];
        $report = $cfg['xfrpReport'] ?? [];
        if (($report['nodeType'] ?? '') !== 'private' || ($report['enable'] ?? false) !== true
            || ($report['nodeId'] ?? null) !== (int) $node->id
            || !is_int($snapshot['version'] ?? null) || !is_int($snapshot['applied_version'] ?? null)
            || !is_bool($snapshot['restart_required'] ?? null)) {
            throw new DomainException('节点身份不符或不支持 XFrp 管理和版本确认');
        }
        return $snapshot;
    }

    private static function heartbeat(Node $node, int $version, int $since = 0): bool
    {
        $signal = Operations::signal('versions:' . $node->id);
        // A scalar value() leaves an SQLite reader open. Release it before
        // contacting the remote server or an incoming heartbeat can block.
        Db::connect()->free();
        $minimum = max($since, time() - 120);
        return (int) ($signal['at'] ?? 0) >= $minimum && strtotime((string) $node->last_heartbeat_at) >= $minimum
            && ($signal['saved'] ?? null) === $version && ($signal['applied'] ?? null) === $version;
    }

    public static function check(Node $node, array &$item, array $ports, int $base): void
    {
        if ($base < 1 || (int) $node->config_version !== $base
            || (int) NodeConfig::where('node_id', $node->id)->max('version') !== $base
            || ConfigDeployment::publishedConfig($node)['version'] !== $base) {
            throw new DomainException('平台版本冲突或有其他待确认记录');
        }
        if (self::identity($node) !== $item['identity']) {
            throw new DomainException('节点身份、凭据或测试隧道已变更');
        }
        [$client, $secret] = self::endpoint($node);
        $snap = self::snapshot($node, $client, $secret);
        if ($snap['version'] !== $base || $snap['applied_version'] !== $base || $snap['restart_required']) {
            throw new DomainException('运行版本与基准不一致或正在等待重启');
        }
        if (!self::heartbeat($node, $base)) {
            throw new DomainException('缺少 120 秒内与基准版本一致的心跳');
        }
        $live = $snap['config']['allowPorts'] ?? [];
        $old = ['allowPorts' => $node->full_config_json['allowPorts'] ?? []];
        if ((new ConfigCompiler())->normalizeAllowPorts($old) || ($old['allowPorts'] ?? []) != $live) {
            throw new DomainException('运行端口与平台配置不一致');
        }
        if (!isset($item['before'])) {
            $item['before'] = $live;
        } elseif (($item['direction'] === 'apply' ? $item['before'] : $item['after']) != $live) {
            throw new DomainException('端口配置与预检不一致');
        }
        $probe = self::probe((int) $node->id);
        $item['probe'] = $probe ? 'echo' : 'manual';
        $item['restart'] = false;
        [$item['online'], $item['affected']] = self::inventory($client, $ports, $probe);
        if ($item['affected']) {
            throw new DomainException('端口范围会排除现有代理');
        }
        if (($client->validateConfig(['allowPorts' => $ports], $secret)['data']['valid'] ?? false) !== true) {
            throw new DomainException('节点拒绝端口配置校验');
        }
    }

    /** A receipt is conclusive only after the agent reports that exact version. */
    public static function verify(Node $node, array $item): string
    {
        $version = $item['receipt'];
        if (self::identity($node) !== $item['identity'] || (int) $node->config_version > $version
            || (int) NodeConfig::where('node_id', $node->id)->max('version') !== $version) {
            throw new DomainException('节点或版本已变更，请人工核实');
        }
        Db::connect()->free();
        [$api, $secret] = self::endpoint($node);
        $snap = self::snapshot($node, $api, $secret);
        if ($snap['version'] > $version || $snap['applied_version'] > $version) {
            throw new DomainException('节点已应用后续版本');
        }
        $latest = NodeConfig::where('node_id', $node->id)->where('version', $version)->find();
        if ((int) $node->config_version !== $version || $snap['version'] !== $version
            || $snap['applied_version'] !== $version || $snap['restart_required']
            || !$latest || $latest->apply_status !== 'applied'
            || !self::heartbeat($node, $version, $item['sent_at'])) {
            return 'waiting';
        }
        $ports = $item['direction'] === 'apply' ? $item['after'] : $item['before'];
        if (($snap['config']['allowPorts'] ?? []) != $ports) {
            throw new DomainException('运行端口与本次目标不一致');
        }
        $probe = self::probe((int) $node->id);
        if (!$probe) {
            return 'manual';
        }
        self::inventory($api, $ports, $probe);
        return self::echoProbe((string) $node->server_addr, $probe['port']) ? 'passed' : 'failed';
    }

    private static function echoProbe(string $host, int $port): bool
    {
        if (!filter_var($host, FILTER_VALIDATE_IP) && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)) {
            return false;
        }
        $host = str_contains($host, ':') ? "[{$host}]" : $host;
        $socket = @stream_socket_client("tcp://{$host}:{$port}", $errno, $error, 3);
        if (!$socket) {
            return false;
        }
        try {
            stream_set_timeout($socket, 3);
            $challenge = 'xfrp-' . bin2hex(random_bytes(16)) . "\n";
            return fwrite($socket, $challenge) === strlen($challenge) && fgets($socket, 64) === $challenge;
        } finally {
            fclose($socket);
        }
    }
}
