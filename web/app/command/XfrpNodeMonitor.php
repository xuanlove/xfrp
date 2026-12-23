<?php
declare(strict_types=1);

namespace app\command;

use app\common\job\NodeHealthCheckBatch;
use app\common\service\JobService;
use app\common\service\NodeMonitorService;
use app\common\service\SettingService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 节点可用性监控定时任务
 *
 * 用法：
 *   php think xfrp:node-monitor            # 入队巡检任务（由 xfrp:queue-work 消费，推荐）
 *   php think xfrp:node-monitor --now      # 同步立即执行（无需队列 worker）
 *   php think xfrp:node-monitor --now --all  # 忽略监控间隔，强制检测全部节点
 *
 * 建议通过系统计划任务按监控间隔周期调度（如每 5 分钟）：
 *   Linux crontab:    每隔 5 分钟执行 cd /path/to/web && php think xfrp:node-monitor
 *   Windows 任务计划:  program=php.exe arguments=think xfrp:node-monitor start-in=web目录
 *
 * 逻辑：仅检测到期节点（距上次检测超过 monitor_interval_minutes），
 * 连续失败 monitor_failure_threshold 次才标记离线（防抖动），
 * 上下线状态变更通过 Webhook 通知，并写入统计快照用于可用率计算。
 */
class XfrpNodeMonitor extends Command
{
    use TracksSchedule;

    protected function configure()
    {
        $this->setName('xfrp:node-monitor')
            ->setDescription('节点可用性监控巡检（检测到期节点，更新状态/快照，上下线 Webhook 告警）')
            ->addOption('now', null, Option::VALUE_NONE, '同步立即执行（不入队）')
            ->addOption('all', null, Option::VALUE_NONE, '忽略监控间隔，检测全部节点（配合 --now）');
    }

    protected function runScheduled(Input $input, Output $output)
    {
        $config = (new SettingService())->getMonitorConfig();

        if (!$config['enabled']) {
            $output->warning('节点监控未开启（monitor_enabled=0），退出。可在 系统设置-节点监控 中开启');
            return 0;
        }

        $output->info('节点可用性监控：'
            . '间隔=' . $config['interval_minutes'] . '分钟'
            . ' 失败阈值=' . $config['failure_threshold'] . '次'
            . ' 告警=' . ($config['notify_enabled'] ? '开' : '关'));

        // 默认：入队异步执行
        if (!$input->getOption('now')) {
            $jobId = JobService::push(NodeHealthCheckBatch::type(), ['only_due' => true]);
            $output->info("巡检任务已入队（job #{$jobId}），由 xfrp:queue-work 消费执行");
            return 0;
        }

        // --now：同步执行
        $onlyDue = !$input->getOption('all');
        $summary = (new NodeMonitorService())->checkAllNodes($onlyDue, function (array $summary, array $item) use ($output) {
            $output->info("  节点 #{$item['id']} {$item['name']} -> {$item['status']}"
                . ($item['changed'] ? ' [状态变更]' : '')
                . ($item['status'] === 'down' ? "（连续失败 {$item['check_failures']} 次）" : ''));
        }, $config);

        $output->info('');
        $output->info("完成: 检测 {$summary['checked']} / 跳过 {$summary['skipped']}（未到期）"
            . "，健康 {$summary['healthy']}，降级 {$summary['degraded']}，离线 {$summary['down']}"
            . "，未知 {$summary['unknown']}，状态变更 {$summary['changed']}");

        return 0;
    }
}
