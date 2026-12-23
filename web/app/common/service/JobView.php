<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\Job;

/** 所有前端轮询统一使用白名单，禁止返回原始任务参数、外部响应或异常栈。 */
final class JobView
{
    public const CHECKS = ['node_health_check_batch', 'public_node_health_check_batch', 'node_recheck', 'public_node_recheck'];
    public const OPERATOR = ['node_health_check_batch', 'node_recheck'];

    public static function failed(array $item): bool
    {
        return ($item['raw_status'] ?? '') === 'down'
            || (!empty($item['tcp']['ok']) && !empty($item['api']['error']))
            || (($item['frp_check']['is_frp'] ?? null) === false);
    }

    public static function present(Job $job, bool $details = true): array
    {
        $row = array_intersect_key($job->toArray(), array_flip([
            'id', 'type', 'queue', 'attempts', 'max_attempts', 'status', 'status_text',
            'create_time', 'update_time', 'reserved_at', 'finished_at', 'available_at',
        ]));
        $payload = $job->payload;
        $row['operator'] = $payload['operator_name'] ?? (!empty($payload['force']) ? '手动触发' : '系统');
        $row['node_id'] = (int) ($payload['node_id'] ?? 0);
        $row['parent_id'] = (int) ($payload['parent_id'] ?? 0);
        $row['error'] = $job->error ? self::reason((string) $job->error) : null;
        $raw = $job->result ?? [];
        $result = [];
        foreach (['total', 'checked', 'skipped', 'approved', 'rejected', 'refreshed', 'failed',
            'healthy', 'degraded', 'down', 'unknown', 'online', 'offline', 'changed'] as $key) {
            if (isset($raw[$key])) {
                $result[$key] = (int) $raw[$key];
            }
        }
        if (!empty($raw['message'])) {
            $result['message'] = '自动功能未开启或没有可执行的目标，请核对设置';
        }
        if ($job->type === 'notification_delivery' && isset($raw['delivery'])) {
            $result['delivery'] = $raw['delivery'];
            $result['event_id'] = $raw['event_id'] ?? null;
            $result['channel'] = $raw['channel'] ?? null;
        }
        if ($job->type === 'notify_audit_result') {
            $state = $raw['delivery'] ?? '';
            $result['delivery'] = match (true) {
                $state === 'uncertain' || ($state === 'started' && $job->status !== 'processing') => 'uncertain',
                $state === 'started' => 'started',
                !empty($raw['skipped']) => 'skipped',
                default => null,
            };
            foreach (['email', 'webhook'] as $channel) {
                if (isset($raw[$channel]['ok'])) {
                    $result[$channel] = (bool) $raw[$channel]['ok'];
                }
            }
        }
        if ($job->type === 'public_node_auto_audit' && $raw) {
            $result['status'] = $raw['status'] ?? 'unknown';
            $raw['items'] = [['id' => $row['node_id']] + $raw];
        }
        if (isset($raw['items'])) {
            $result['processed'] = count($raw['items']);
            $check = in_array($job->type, self::CHECKS, true);
            if ($check) {
                $result['problems'] = count(array_filter($raw['items'], [self::class, 'failed']));
            }
            if ($details) {
                $result['items'] = [];
                foreach ($raw['items'] as $item) {
                    $entry = array_intersect_key($item, array_flip(['id', 'name', 'status', 'raw_status', 'action', 'refreshed_at']));
                    $entry['error'] = $check ? Operations::diagnosis($item)
                        : (!empty($item['error']) ? self::reason((string) $item['error']) : null);
                    $entry['recheck'] = $check && $job->status === 'completed' && self::failed($item);
                    $result['items'][] = $entry;
                }
            }
        }
        $row['result'] = $result ?: null;
        return $row;
    }

    private static function reason(string $error): string
    {
        return match (true) {
            str_contains($error, '租约') => '任务租约过期，请检查 Worker',
            str_contains($error, '超时') => '执行超时，请检查目标服务',
            str_contains($error, '权限') => '执行权限发生变更',
            str_contains($error, '节点不存在') => '节点不存在或不可用',
            default => '执行异常，请按任务编号查询服务日志',
        };
    }
}
