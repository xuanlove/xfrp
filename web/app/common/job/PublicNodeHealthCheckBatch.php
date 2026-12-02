<?php
declare(strict_types=1);

namespace app\common\job;

use app\common\model\Job as JobModel;
use app\common\service\JobService;
use app\common\service\PublicNodeMonitorService;
use app\common\service\SettingService;

/**
 * 公共节点健康巡检批量任务
 * payload: {only_due?: bool, force?: bool}
 * 运行中通过 JobService::progress 实时写入进度，供前端轮询。
 *
 * 与 NodeHealthCheckBatch 的差异：
 *  - 调用 PublicNodeMonitorService（按 frp_type 区分检测深度）
 *  - 状态词汇为 online/offline/unknown
 */
class PublicNodeHealthCheckBatch implements JobHandler
{
    public static function type(): string
    {
        return 'public_node_health_check_batch';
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

        return (new PublicNodeMonitorService())->checkAllPublicNodes($onlyDue, function (array $summary) use ($job) {
            JobService::progress($job, $summary);
        }, $config);
    }
}
