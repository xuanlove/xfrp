<?php
declare(strict_types=1);

namespace app\common\job;

use app\common\model\Job as JobModel;
use app\common\service\JobService;
use app\common\service\NodeMonitorService;
use app\common\service\SettingService;

/**
 * 节点健康巡检批量任务
 * payload: {only_due?: bool, operator_id?: int, operator_name?: string}
 * 运行中通过 JobService::progress 实时写入进度，供前端轮询。
 */
class NodeHealthCheckBatch implements JobHandler
{
    public static function type(): string
    {
        return 'node_health_check_batch';
    }

    public function handle(array $payload, JobModel $job): array
    {
        $config = (new SettingService())->getMonitorConfig();
        if (!$config['enabled'] && empty($payload['force'])) {
            return [
                'total'   => 0,
                'checked' => 0,
                'message' => '节点监控未开启（monitor_enabled=0），任务跳过（手动触发可传 force=1）',
            ];
        }

        $onlyDue = !empty($payload['only_due']);

        return (new NodeMonitorService())->checkAllNodes($onlyDue, function (array $summary) use ($job) {
            JobService::progress($job, $summary);
        }, $config);
    }
}
