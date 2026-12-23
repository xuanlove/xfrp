<?php
declare(strict_types=1);

namespace app\command;

use app\common\job\PublicNodeHealthCheckBatch;
use app\common\service\JobService;
use app\common\service\PublicNodeMonitorService;
use app\common\service\SettingService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 公共节点可用性监控定时任务
 *
 * 用法：
 *   php think xfrp:public-node-monitor            # 入队巡检任务（由 xfrp:queue-work 消费，推荐）
 *   php think xfrp:public-node-monitor --now      # 同步立即执行（无需队列 worker）
 *   php think xfrp:public-node-monitor --now --all  # 忽略监控间隔，强制检测全部公共节点
 *
 * 建议通过系统计划任务按监控间隔周期调度（如每 5 分钟）：
 *   Linux crontab:    每隔 5 分钟执行 cd /path/to/web && php think xfrp:public-node-monitor
 *   Windows 任务计划:  program=php.exe arguments=think xfrp:public-node-monitor start-in=web目录
 *
 * 逻辑：仅检测已审核通过且到期的公共节点（距上次检测超过 monitor_interval_minutes），
 * 按 frp_type 区分检测深度（xfrp: TCP+API，frp: 仅 TCP），
 * 连续失败 monitor_failure_threshold 次才标记离线（防抖动），
 * 上下线状态变更通过 Webhook 通知。
 */
class XfrpPublicNodeMonitor extends Command
{
    use TracksSchedule;

    protected function configure()
    {
        $this->setName('xfrp:public-node-monitor')
            ->setDescription('公共节点可用性监控巡检（按 frp_type 区分检测深度，更新状态/计数，上下线 Webhook 告警）')
            ->addOption('now', null, Option::VALUE_NONE, '同步立即执行（不入队）')
            ->addOption('all', null, Option::VALUE_NONE, '忽略监控间隔，检测全部公共节点（配合 --now）');
    }

    protected function runScheduled(Input $input, Output $output)
    {
        $config = (new SettingService())->getMonitorConfig();

        if (!$config['enabled']) {
            $output->warning('节点监控未开启（monitor_enabled=0），退出。可在 系统设置-节点监控 中开启');
            return 0;
        }

        $output->info('公共节点可用性监控：'
            . '间隔=' . $config['interval_minutes'] . '分钟'
            . ' 失败阈值=' . $config['failure_threshold'] . '次'
            . ' 告警=' . ($config['notify_enabled'] ? '开' : '关'));

        // 默认：入队异步执行
        if (!$input->getOption('now')) {
            $jobId = JobService::push(PublicNodeHealthCheckBatch::type(), ['only_due' => true]);
            $output->info("巡检任务已入队（job #{$jobId}），由 xfrp:queue-work 消费执行");
            return 0;
        }

        // --now：同步执行
        $onlyDue = !$input->getOption('all');
        $summary = (new PublicNodeMonitorService())->checkAllPublicNodes($onlyDue, function (array $summary, array $item) use ($output) {
            $output->info("  公共节点 #{$item['id']} {$item['name']} [{$item['frp_type']}] -> {$item['status']}"
                . ($item['changed'] ? ' [状态变更]' : '')
                . ($item['status'] === 'offline' ? "（连续失败 {$item['check_failures']} 次）" : ''));
        }, $config);

        $output->info('');
        $output->info("完成: 检测 {$summary['checked']} / 跳过 {$summary['skipped']}（未到期）"
            . "，在线 {$summary['online']}，离线 {$summary['offline']}"
            . "，未知 {$summary['unknown']}，状态变更 {$summary['changed']}");

        return 0;
    }
}
