<?php
declare(strict_types=1);

namespace app\command;

use app\common\service\JobService;
use think\console\Command;
use think\console\Input;
use think\console\input\Option;
use think\console\Output;

/**
 * 异步任务队列消费者
 *
 * 用法：
 *   php think xfrp:queue-work                  # 常驻运行
 *   php think xfrp:queue-work --once           # 处理一条任务后退出（适合 crontab 调度）
 *   php think xfrp:queue-work --max-jobs=100   # 最多处理 100 条后退出
 *   php think xfrp:queue-work --queue=default  # 仅消费指定队列
 *
 * 建议生产环境配合进程守护（systemd / supervisord / nssm）常驻运行，
 * 或以 --once 方式交由系统计划任务周期调度。
 */
class XfrpQueueWork extends Command
{
    protected function configure()
    {
        $this->setName('xfrp:queue-work')
            ->setDescription('处理异步任务队列（批量 AI 审核 / 通知等）')
            ->addOption('once', null, Option::VALUE_NONE, '处理一条任务后退出')
            ->addOption('queue', null, Option::VALUE_OPTIONAL, '仅消费指定队列', null)
            ->addOption('sleep', null, Option::VALUE_OPTIONAL, '队列空闲时休眠秒数', 3)
            ->addOption('max-jobs', null, Option::VALUE_OPTIONAL, '最多处理任务数（0=不限制）', 0)
            ->addOption('memory', null, Option::VALUE_OPTIONAL, '内存超限(MB)后退出重启', 128);
    }

    protected function execute(Input $input, Output $output)
    {
        $once     = $input->getOption('once');
        $queue    = $input->getOption('queue');
        $sleep    = max(1, (int) $input->getOption('sleep'));
        $maxJobs  = (int) $input->getOption('max-jobs');
        $memoryMb = max(64, (int) $input->getOption('memory'));

        $service = new JobService();

        $output->info('队列 worker 启动'
            . ($queue !== null ? "（队列: {$queue}）" : '（全部队列）')
            . ($once ? ' [单次模式]' : ''));

        $processed = 0;
        $idle      = 0;

        while (true) {
            if (!$once && (!$queue || $queue === 'default')) {
                \app\common\service\Operations::pulse($sleep);
            }
            $report = $service->runNext($queue);

            if ($report === null) {
                if ($once) {
                    $output->info('队列为空，退出');
                    return 0;
                }
                sleep($sleep);
                $idle++;

                // 内存超限保护：退出由守护进程拉起
                if (memory_get_usage(true) > $memoryMb * 1024 * 1024) {
                    $output->warning('内存超限，worker 退出（由守护进程重启）');
                    return 0;
                }
                continue;
            }

            $idle = 0;
            $processed++;

            $status = (string) $report['status'];
            $line   = "[#" . $report['id'] . '] ' . $report['type'] . ' -> ' . $status;
            if (isset($report['error'])) {
                $line .= '：' . mb_substr((string) $report['error'], 0, 200);
            }
            $status === 'failed' ? $output->error($line) : $output->info($line);

            if ($maxJobs > 0 && $processed >= $maxJobs) {
                $output->info("已处理 {$processed} 条任务，退出");
                return 0;
            }
            if ($once) {
                return 0;
            }
        }
    }
}
