<?php
declare(strict_types=1);

namespace app\command;

use app\common\service\Operations;
use think\console\Input;
use think\console\Output;

trait TracksSchedule
{
    protected function execute(Input $input, Output $output)
    {
        // 同步排障和清理预览不充当定时任务成功的证据。
        if ($input->hasParameterOption('--now') || $input->hasParameterOption('--dry-run')) {
            return $this->runScheduled($input, $output);
        }
        $key = 'cron:' . substr($this->getName(), strlen('xfrp:'));
        $entry = ['start' => time(), 'success' => Operations::signal($key)['success'] ?? null];
        Operations::record($key, $entry);
        $exit = 1;
        try {
            $exit = (int) $this->runScheduled($input, $output);
            return $exit;
        } finally {
            if ($exit === 0) {
                $entry['success'] = time();
            }
            Operations::record($key, $entry + ['end' => time(), 'exit' => $exit]);
        }
    }
}
