<?php
declare(strict_types=1);

namespace app\common\job;

use app\common\model\Job as JobModel;
use app\common\service\JobService;
use app\common\service\TokenRefreshService;

/**
 * Dashboard Token 自动刷新批量任务
 * payload: {only_due?: bool}
 * 运行中通过 JobService::progress 实时写入进度，供前端轮询。
 *
 * 覆盖两类节点：
 *  - 自营节点（xfrp_nodes）：刷新后由 frps 心跳热加载
 *  - 公共节点（xfrp_public_nodes，仅 xfrp）：刷新后经前台目录/API 对外发布
 *
 * 仅刷新启用自动刷新（token_refresh_hours > 0）的到期节点。
 * 不触发 config_version 变更——Token 走心跳通道下发，独立于 config-pull。
 */
class DashboardTokenRefreshBatch implements JobHandler
{
    public static function type(): string
    {
        return 'dashboard_token_refresh_batch';
    }

    public function handle(array $payload, JobModel $job): array
    {
        $onlyDue = !empty($payload['only_due']);
        $service = new TokenRefreshService();
        $onProgress = function (array $summary) use ($job) {
            JobService::progress($job, $summary);
        };

        $nodesSummary  = $service->refreshDueNodes($onlyDue, $onProgress);
        $publicSummary = $service->refreshDuePublicNodes($onlyDue, $onProgress);

        return [
            'total'     => $nodesSummary['total'] + $publicSummary['total'],
            'refreshed' => $nodesSummary['refreshed'] + $publicSummary['refreshed'],
            'skipped'   => $nodesSummary['skipped'] + $publicSummary['skipped'],
            'items'     => array_merge($nodesSummary['items'], $publicSummary['items']),
        ];
    }
}
