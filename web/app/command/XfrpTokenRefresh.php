<?php
declare(strict_types=1);

namespace app\command;

use app\common\job\DashboardTokenRefreshBatch;
use app\common\service\JobService;
use app\common\service\TokenRefreshService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * Dashboard Token 自动刷新定时任务
 *
 * 用法：
 *   php think xfrp:token-refresh            # 入队刷新任务（由 xfrp:queue-work 消费，推荐）
 *   php think xfrp:token-refresh --now      # 同步立即执行（无需队列 worker）
 *   php think xfrp:token-refresh --now --all  # 忽略到期判断，强制刷新全部启用节点
 *
 * 建议通过系统计划任务周期调度（如每 5 分钟）：
 *   Linux crontab:    每隔 5 分钟执行 cd /path/to/web && php think xfrp:token-refresh
 *   Windows 任务计划:  program=php.exe arguments=think xfrp:token-refresh start-in=web目录
 *
 * 逻辑：仅刷新 token_refresh_hours > 0 且到期的节点（距上次刷新超过 token_refresh_hours 小时），
 * 覆盖自营节点（xfrp_nodes，frps 心跳热加载）与公共节点（xfrp_public_nodes，前台/API 对外发布）。
 * 生成 32 位随机 Token（CSPRNG，大小写英文+数字），更新 DB 后由 frps 心跳拉取热加载。
 * 不写入 frps.toml 配置文件，不触发 config_version 变更。
 */
class XfrpTokenRefresh extends Command
{
    use TracksSchedule;

    protected function configure()
    {
        $this->setName('xfrp:token-refresh')
            ->setDescription('Dashboard Token 自动刷新（生成32位随机Token，更新DB，frps心跳热加载）')
            ->addOption('now', null, Option::VALUE_NONE, '同步立即执行（不入队）')
            ->addOption('all', null, Option::VALUE_NONE, '忽略到期判断，强制刷新全部启用自动刷新的节点');
    }

    protected function runScheduled(Input $input, Output $output)
    {
        $output->info('Dashboard Token 自动刷新任务启动');

        // 默认：入队异步执行
        if (!$input->getOption('now')) {
            $jobId = JobService::push(DashboardTokenRefreshBatch::type(), ['only_due' => true]);
            $output->info("刷新任务已入队（job #{$jobId}），由 xfrp:queue-work 消费执行");
            return 0;
        }

        // --now：同步执行（自营节点 + 公共节点）
        $onlyDue = !$input->getOption('all');
        $service = new TokenRefreshService();
        $printItem = function (array $item) use ($output) {
            $output->info("  节点 #{$item['id']} {$item['name']} Token 已刷新"
                . "（旧长度 {$item['old_token_len']} → 新长度 {$item['new_token_len']}）");
        };

        $nodesSummary = $service->refreshDueNodes($onlyDue, function (array $summary, array $item) use ($printItem) {
            $printItem($item);
        });
        $output->info("自营节点完成: 启用自动刷新 {$nodesSummary['total']} 个"
            . "，已刷新 {$nodesSummary['refreshed']}"
            . "，跳过 {$nodesSummary['skipped']}（未到期）");

        $publicSummary = $service->refreshDuePublicNodes($onlyDue, function (array $summary, array $item) use ($printItem) {
            $printItem($item);
        });
        $output->info("公共节点完成: 启用自动刷新 {$publicSummary['total']} 个"
            . "，已刷新 {$publicSummary['refreshed']}"
            . "，跳过 {$publicSummary['skipped']}（未到期）");

        return 0;
    }
}
