<?php
declare(strict_types=1);

namespace app\command;

use app\common\service\CleanupService;
use app\common\service\SettingService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 数据保留清理命令（P1/P2）
 *
 * 用法：
 *   php think xfrp:cleanup                     # 按系统设置保留期清理
 *   php think xfrp:cleanup --dry-run           # 仅统计不删除
 *   php think xfrp:cleanup --stats=14          # 临时指定统计明细保留天数
 *
 * 清理内容：
 *   - xfrp_node_stats   过期明细先聚合到 xfrp_node_stats_daily 再删除（保留可用率历史）
 *   - xfrp_jobs         已结束（completed/failed）且过期的任务
 *   - xfrp_audit_logs   过期审计日志
 *   - 孤儿日聚合数据（节点已删除）
 *
 * 建议加入 crontab 每日执行一次：
 *   30 3 * * *  cd /path/to/web && php think xfrp:cleanup
 *
 * 保留期设置（系统设置 / xfrp_settings，0 = 永久保留）：
 *   cleanup_stats_retention_days  默认 7
 *   cleanup_jobs_retention_days   默认 7
 *   cleanup_audit_retention_days  默认 90
 */
class XfrpCleanup extends Command
{
    use TracksSchedule;

    protected function configure()
    {
        $this->setName('xfrp:cleanup')
            ->setDescription('按保留期清理统计数据/异步任务/审计日志（明细先聚合到日表）')
            ->addOption('stats', null, Option::VALUE_OPTIONAL, '统计明细保留天数（覆盖设置，0=不清理）', null)
            ->addOption('jobs', null, Option::VALUE_OPTIONAL, '已结束任务保留天数（覆盖设置，0=不清理）', null)
            ->addOption('audit', null, Option::VALUE_OPTIONAL, '审计日志保留天数（覆盖设置，0=不清理）', null)
            ->addOption('dry-run', null, Option::VALUE_NONE, '仅统计待清理数量，不实际删除');
    }

    protected function runScheduled(Input $input, Output $output)
    {
        $dryRun = (bool) $input->getOption('dry-run');
        $setting = new SettingService();

        $statsDays = $input->getOption('stats') !== null
            ? max(0, (int) $input->getOption('stats'))
            : (int) $setting->get('cleanup_stats_retention_days', '7');
        $jobsDays = $input->getOption('jobs') !== null
            ? max(0, (int) $input->getOption('jobs'))
            : (int) $setting->get('cleanup_jobs_retention_days', '7');
        $auditDays = $input->getOption('audit') !== null
            ? max(0, (int) $input->getOption('audit'))
            : (int) $setting->get('cleanup_audit_retention_days', '90');

        $output->info('XFrp 数据清理' . ($dryRun ? '（dry-run，仅统计）' : ''));
        $output->info("保留期: 统计明细 {$statsDays} 天 / 已结束任务 {$jobsDays} 天 / 审计日志 {$auditDays} 天（0=永久保留）");

        $service = new CleanupService();

        // 1) 节点统计明细：聚合 + 删除
        $statsResult = $service->cleanupNodeStats($statsDays, $dryRun);
        if ($statsDays > 0) {
            $output->info(sprintf(
                '  节点统计: 边界 %s，新建 %d / 累加 %d 个节点日，%s %d 行明细',
                $statsResult['boundary'],
                $statsResult['aggregated_days'],
                $statsResult['merged_days'],
                $dryRun ? '待删除' : '已删除',
                $statsResult['pruned_stats']
            ));
        } else {
            $output->info('  节点统计: 保留期未启用（0=永久保留），跳过');
        }

        // 2) 已结束任务
        $jobs = $service->cleanupJobs($jobsDays, $dryRun);
        $output->info($jobsDays > 0
            ? sprintf('  异步任务: %s %d 行已结束任务', $dryRun ? '待删除' : '已删除', $jobs)
            : '  异步任务: 保留期未启用，跳过');

        // 3) 审计日志
        $audit = $service->cleanupAuditLogs($auditDays, $dryRun);
        $output->info($auditDays > 0
            ? sprintf('  审计日志: %s %d 行', $dryRun ? '待删除' : '已删除', $audit)
            : '  审计日志: 保留期未启用，跳过');

        [$probes, $attempts] = $service->cleanupDirectory($auditDays, $dryRun);
        $output->info(sprintf('  %s公共巡检样本 %d 行，通知记录 %d 行', $dryRun ? '待删除' : '已删除', $probes, $attempts));

        // 4) 孤儿日聚合（节点已删除）
        $orphan = $service->cleanupOrphanDaily($dryRun);
        $output->info(sprintf('  孤儿日聚合: %s %d 行', $dryRun ? '待删除' : '已删除', $orphan));

        if ($dryRun) {
            $output->info('dry-run 完成，未做任何修改');
        } else {
            $output->info('清理完成');
        }
        return 0;
    }
}
