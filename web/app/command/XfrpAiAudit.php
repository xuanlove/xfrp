<?php
declare(strict_types=1);

namespace app\command;

use app\common\service\AutoAuditService;
use app\common\service\SettingService;
use think\console\Command;
use think\console\Input;
use think\console\Output;

/**
 * AI 自动审核定时任务
 *
 * 用法：
 *   php think xfrp:ai-audit
 *
 * 建议通过系统计划任务周期调度：
 *   - Linux crontab：  每 10 分钟执行一次，如：cd /path/to/web && php think xfrp:ai-audit
 *   - Windows 任务计划： program=php.exe  arguments=think xfrp:ai-audit  start-in=web 目录
 *
 * 逻辑：扫描所有待审核（pending）公共节点，依次执行技术检测 + AI 审核，
 * 依据系统设置中的自动审核策略（ai_auto_apply / 风险阈值）自动通过/拒绝，
 * 并通过邮件 / Webhook 通知提交者。
 *
 * 说明：批量耗时操作已支持异步任务化（xfrp:queue-work + public_node_auto_audit_batch），
 * 本命令保留同步执行路径，适合无队列 worker 的轻量部署。
 */
class XfrpAiAudit extends Command
{
    use TracksSchedule;

    protected function configure()
    {
        $this->setName('xfrp:ai-audit')
            ->setDescription('扫描待审核公共节点并执行 AI 自动审核（按策略自动通过/拒绝并通知提交者）');
    }

    protected function runScheduled(Input $input, Output $output)
    {
        $setting  = new SettingService();
        $strategy = $setting->getAiStrategy();

        $output->info('AI 自动审核开始');
        $output->info('策略: auto_apply=' . ($strategy['auto_apply'] ? '是' : '否')
            . ' approve_risk=' . $strategy['auto_approve_risk']
            . ' reject_risk=' . $strategy['auto_reject_risk']);

        if (!$strategy['auto_apply']) {
            $output->warning('自动审核未开启（ai_auto_apply=0），跳过执行');
            return 0;
        }

        $summary = (new AutoAuditService())->auditAllPending(null, 'system', function (array $summary, array $item) use ($output) {
            $output->info("  节点 #{$item['id']} {$item['name']} -> {$item['status']}"
                . ($item['error'] !== null ? '：' . $item['error'] : ''));
        });

        $output->info('');
        $output->info("完成: 共 {$summary['total']} 条，通过 {$summary['approved']}，拒绝 {$summary['rejected']}，跳过 {$summary['skipped']}，失败 {$summary['failed']}");

        return 0;
    }
}
