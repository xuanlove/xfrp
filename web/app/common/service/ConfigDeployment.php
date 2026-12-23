<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\Node;
use app\common\model\NodeConfig;
use app\common\model\PublicNode;
use app\common\model\PublicNodeConfig;
use app\common\model\User;
use think\facade\Db;

final class ConfigDeployment
{
    private const STARTUP_REJECTED = '新配置启动失败，节点已恢复上一份可用配置';

    /** @return array{version: int, config: array, rejected_version: ?int} */
    public static function publishedConfig(Node|PublicNode $node): array
    {
        $version = (int) $node->config_version;
        $snapshot = ['version' => $version, 'config' => (array) $node->full_config_json, 'rejected_version' => null];
        if ($version <= 0) {
            return $snapshot;
        }

        $history = $node instanceof PublicNode ? PublicNodeConfig::class : NodeConfig::class;
        $attempt = $history::where('node_id', $node->id)->where('version', $version)
            ->field('apply_status,error_message')->order('id', 'desc')->find();
        if (!$attempt || $attempt->apply_status !== 'failed' || $attempt->error_message !== self::STARTUP_REJECTED) {
            return $snapshot;
        }

        $previous = $history::where('node_id', $node->id)->where('version', '<', $version)
            ->whereIn('apply_status', ['applied', 'rolled_back'])->order('version', 'desc')->order('id', 'desc')->find();
        return [
            'version' => (int) ($previous->version ?? 0),
            'config' => $previous ? json_decode((string) $previous->config_json, true, 512, JSON_THROW_ON_ERROR) : [],
            'rejected_version' => $version,
        ];
    }

    public static function status(Node|PublicNode $node): array
    {
        $history = $node instanceof PublicNode ? PublicNodeConfig::class : NodeConfig::class;
        return Db::transaction(function () use ($node, $history): array {
            $current = $node::findOrFail($node->id);
            $version = (int) $current->config_version;
            // Private nodes start with a seed snapshot. Public nodes start at version zero.
            $attempts = $history::where('node_id', $node->id);
            if ($node instanceof Node) {
                $attempts->where('version', '>', 1);
            }
            $latest = (clone $attempts)->field('version,apply_status,operator_name,create_time,applied_at,error_message')
                ->order('version', 'desc')->order('id', 'desc')->find();
            $confirmed = $attempts->where('version', '<=', $version)->whereIn('apply_status', ['applied', 'rolled_back'])
                ->whereNotNull('applied_at')->field('version,applied_at')->order('version', 'desc')->order('id', 'desc')->find();
            $published = self::publishedConfig($current);

            return [
                'platform_version' => $version > 0 ? $version : null,
                'published_version' => $published['version'] ?: null,
                'rejected_version' => $published['rejected_version'],
                'confirmed_version' => $confirmed ? (int) $confirmed->version : null,
                'confirmed_at' => $confirmed->applied_at ?? null,
                'last_heartbeat_at' => $current->last_heartbeat_at,
                'last_check_at' => $current->last_check_at,
                'latest' => $latest ? [
                    'version' => (int) $latest->version,
                    'status' => $latest->apply_status,
                    'operator' => $latest->operator_name,
                    'created_at' => $latest->create_time,
                    'has_error' => (string) $latest->error_message !== '',
                ] : null,
            ];
        });
    }

    public function deploy(
        Node|PublicNode $node,
        User $operator,
        string $clientIp,
        FrpsApiClient $client,
        string $secret,
        array $config,
        ?int $rollbackVersion = null,
        ?int $baseVersion = null,
        ?\Closure $reserveRollout = null
    ): array {
        $history = $node instanceof PublicNode ? PublicNodeConfig::class : NodeConfig::class;
        $nodeClass = $node::class;
        $transaction = $reserveRollout === null ? static fn($fn) => Db::transaction($fn) : RolloutPlan::write(...);
        $attempt = $transaction(function () use ($node, $nodeClass, $history, $operator, $clientIp, $config, $rollbackVersion, $baseVersion, $reserveRollout) {
            self::lockNode($node);
            $current = $nodeClass::find($node->id);
            if (!$current || (int) $current->config_version !== ($baseVersion ?? (int) $node->config_version)) {
                throw new \DomainException('节点当前配置已更新，请刷新后重试');
            }

            $last = $history::where('node_id', $node->id)->order('version', 'desc')->order('id', 'desc')->find();
            if ($last && $last->apply_status === 'pending' && empty($last->applied_at)
                && strtotime((string) $last->create_time) > time() - 60) {
                throw new \DomainException('上一条配置正在下发或等待重启确认，请稍后重试');
            }

            $published = self::publishedConfig($current);
            $previous = $published['config'];
            unset($previous['xfrpConfigVersion'], $config['xfrpConfigVersion']);
            // Reserve the exact history entry and the rollout receipt in one transaction.
            // Rollbacks of a port range must not reset unrelated settings.
            $version = max((int) $current->config_version, (int) ($last->version ?? 0)) + 1;
            if ($reserveRollout !== null) {
                if (!$current instanceof Node || array_keys($config) !== ['allowPorts']
                    || $version !== $baseVersion + 1 || $published['version'] !== $baseVersion) {
                    throw new \DomainException('批量变更基准版本不一致');
                }
                $reserveRollout($current, $version);
            }
            $desired = self::mergeDesired($previous, $config, $rollbackVersion !== null && $reserveRollout === null);

            return $history::create([
                'node_id' => $node->id,
                'version' => $version,
                'config_json' => json_encode($desired, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'config_toml' => (new ConfigCompiler())->jsonToToml($desired),
                'operator_id' => $operator->id,
                'operator_name' => $operator->username,
                'client_ip' => $clientIp,
                'apply_status' => 'pending',
            ]);
        });

        $version = (int) $attempt->version;
        $config = json_decode((string) $attempt->config_json, true, 512, JSON_THROW_ON_ERROR);
        $status = 'failed';
        $warnings = [];
        $error = '';
        $restartRequested = false;
        try {
            $wire = $reserveRollout === null ? $config : ['allowPorts' => $config['allowPorts']];
            $result = $client->updateAdminConfig($wire, $secret, $version)['data'] ?? [];
            if ((int) ($result['version'] ?? 0) !== $version || ($result['reload']['applied'] ?? false) !== true) {
                throw new \RuntimeException('节点未确认配置版本');
            }
            $warnings = (array) ($result['reload']['warnings'] ?? []);
            $requiresRestart = (bool) ($result['reload']['restart_required'] ?? false);
            if (array_key_exists('applied_version', $result)) {
                $appliedVersion = (int) $result['applied_version'];
                if ($appliedVersion > $version || ($appliedVersion === $version) !== !$requiresRestart) {
                    throw new \RuntimeException('节点返回的生效版本与重启状态不一致');
                }
            }

            $transaction(function () use ($node, $nodeClass, $history, $attempt, $version, $config, $requiresRestart): void {
                self::lockNode($node);
                if ((int) $history::where('node_id', $node->id)->max('version') !== $version) {
                    throw new \DomainException('节点已有更新的配置下发记录');
                }
                $changed = $nodeClass::where('id', $node->id)->where('config_version', '<', $version)
                    ->update(['full_config_json' => $config, 'config_version' => $version]);
                if ($changed !== 1) {
                    $current = $nodeClass::find($node->id);
                    if (!$current || (int) $current->config_version !== $version) {
                        throw new \DomainException('节点已有更新的配置版本');
                    }
                }
                if (!$requiresRestart) {
                    $history::where('id', $attempt->id)->where('apply_status', 'pending')
                        ->update(['apply_status' => 'applied', 'applied_at' => date('Y-m-d H:i:s')]);
                }
            });

            $status = $requiresRestart ? 'pending' : 'applied';
            if ($requiresRestart && $reserveRollout === null) {
                $restartRequested = (bool) ($client->restartAdmin($secret)['data']['restarting'] ?? false);
                if (!$restartRequested) {
                    $error = '节点未确认已安排重启';
                }
            }
        } catch (\Throwable $e) {
            $error = $e->getMessage();
        }

        if ($error !== '') {
            $history::where('id', $attempt->id)->where('apply_status', 'pending')
                ->update(['apply_status' => $status, 'error_message' => $error]);
        }

        AuditLogger::log('config', 'deploy', [
            'user_id' => $operator->id,
            'user_name' => $operator->username,
            'target_type' => $node instanceof PublicNode ? 'public_node' : 'node',
            'target_id' => (string) $node->id,
            'description' => ($rollbackVersion === null ? '下发配置' : "回滚到 v{$rollbackVersion}") . "：{$node->name} v{$version}",
            'detail' => ['version' => $version, 'apply_status' => $status, 'from_version' => $rollbackVersion],
            'status' => $error === '' ? 'success' : 'failed',
            'error_message' => $error,
        ]);

        return [
            'version' => $version,
            'config_version' => $version,
            'apply_status' => $status,
            'config_toml' => (string) $attempt->config_toml,
            'restart_triggered' => $restartRequested,
            'restart_changed' => $status === 'pending' ? $warnings : [],
            'restart_error' => $status === 'pending' ? $error : '',
            'error' => $error,
        ];
    }

    private static function mergeDesired(array $previous, array $patch, bool $rollback): array
    {
        foreach ($patch as $key => $value) {
            if (is_array($value) && array_values($value) !== $value) {
                $patch[$key] = self::mergeDesired((array) ($previous[$key] ?? []), $value, $rollback);
            }
        }
        foreach (array_diff_key($previous, $patch) as $key => $value) {
            if (!$rollback) {
                $patch[$key] = $value;
            } elseif (is_array($value) && array_values($value) !== $value) {
                $patch[$key] = self::mergeDesired($value, [], true);
            } else {
                $patch[$key] = null;
            }
        }
        return $patch;
    }

    private static function lockNode(Node|PublicNode $node): void
    {
        // Acquires the per-node write lock on MySQL and the write lock on SQLite.
        Db::table($node->getTable())->where('id', $node->id)
            ->update(['config_version' => Db::raw('config_version')]);
    }

    public static function confirm(Node|PublicNode $node, int $appliedVersion, int $persistedVersion = 0, int $rejectedVersion = 0): void
    {
        if ($node instanceof Node) {
            Operations::record('versions:' . $node->id, ['saved' => $persistedVersion, 'applied' => $appliedVersion]);
        }
        // Older reporters only send the applied revision.
        $version = max($appliedVersion, $persistedVersion);
        $history = $node instanceof PublicNode ? PublicNodeConfig::class : NodeConfig::class;
        if ($rejectedVersion <= $version && ($version <= 0 || $version < (int) $node->config_version)) {
            return;
        }
        $nodeClass = $node::class;
        $changed = Db::transaction(function () use ($node, $nodeClass, $version, $history, $appliedVersion, $rejectedVersion): bool {
            self::lockNode($node);
            $current = $nodeClass::find($node->id);
            if (!$current) {
                return false;
            }
            if ($rejectedVersion > $version) {
                $history::where('node_id', $node->id)->where('version', $rejectedVersion)
                    ->where('apply_status', 'pending')->whereNull('applied_at')
                    ->update(['apply_status' => 'failed', 'error_message' => self::STARTUP_REJECTED]);
            }
            if ($version <= 0 || $version < (int) $current->config_version) {
                return false;
            }
            $latest = $history::where('node_id', $node->id)->order('version', 'desc')->order('id', 'desc')->find();
            if (!$latest || (int) $latest->version !== $version || !in_array($latest->apply_status, ['pending', 'failed'], true)) {
                return false;
            }
            // A delayed heartbeat for a rejected attempt must not publish it again.
            if ($latest->apply_status === 'failed' && $latest->error_message === self::STARTUP_REJECTED) {
                return false;
            }
            if ($version > (int) $current->config_version) {
                $config = json_decode((string) $latest->config_json, true, 512, JSON_THROW_ON_ERROR);
                $nodeClass::where('id', $node->id)->where('config_version', '<', $version)
                    ->update(['full_config_json' => $config, 'config_version' => $version]);
            }
            if ($appliedVersion === $version) {
                $history::where('id', $latest->id)->whereIn('apply_status', ['pending', 'failed'])
                    ->update(['apply_status' => 'applied', 'applied_at' => date('Y-m-d H:i:s'), 'error_message' => '']);
            } elseif ($latest->apply_status === 'failed') {
                $latest->save(['apply_status' => 'pending']);
            }
            return true;
        });
        if ($changed) {
            $node->refresh();
        }
    }
}
