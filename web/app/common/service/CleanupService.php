<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\Node as NodeModel;
use app\common\model\NodeStatsDaily as NodeStatsDailyModel;
use think\facade\Db;

/**
 * 数据保留清理服务
 *
 * 解决三张只增不减表的容量问题（P1/P2）：
 *  - xfrp_node_stats  ：超过保留期的明细先聚合到 xfrp_node_stats_daily（按节点+日累加），
 *                       再删除明细；可用率查询由 NodeMonitorService 自动合并日聚合数据
 *  - xfrp_jobs        ：删除已结束（completed/failed）且超过保留期的任务
 *  - xfrp_audit_logs  ：删除超过保留期的审计日志
 *
 * 保留期读取系统设置（cleanup_*_retention_days，0 = 永久保留），
 * 由 xfrp:cleanup 命令调用（建议 crontab 每日一次）。
 */
class CleanupService
{
    /**
     * 节点统计明细：聚合到日表后删除过期明细
     * @param int      $keepDays 保留天数（0 = 不清理）
     * @param bool     $dryRun   仅统计不删除
     * @return array {boundary, aggregated_days, pruned_stats}
     */
    public function cleanupNodeStats(int $keepDays, bool $dryRun = false): array
    {
        $result = [
            'boundary'        => '',
            'aggregated_days' => 0,
            'merged_days'     => 0,
            'pruned_stats'    => 0,
        ];
        if ($keepDays <= 0) {
            return $result;
        }

        $boundary = date('Y-m-d H:i:s', time() - $keepDays * 86400);
        $result['boundary'] = $boundary;
        $params = ['boundary' => $boundary];

        // 聚合 SQL（与 uptime 查询同口径：unknown 不计入聚合）
        // DATE() 同时兼容 MySQL 与 SQLite；unknown 行不聚合但删除时一并清理
        $aggregateSql = "SELECT node_id,
                    DATE(snapshot_at) AS stat_date,
                    COUNT(*) AS total_checks,
                    SUM(CASE WHEN status IN ('healthy','degraded') THEN 1 ELSE 0 END) AS up_checks,
                    SUM(tcp_latency_ms) AS sum_tcp,
                    SUM(api_response_ms) AS sum_api
             FROM " . $this->table('node_stats') . "
             WHERE snapshot_at < :boundary AND status <> 'unknown'
             GROUP BY node_id, DATE(snapshot_at)";
        $deleteSql = "DELETE FROM " . $this->table('node_stats') . " WHERE snapshot_at < :boundary";
        $countSql  = "SELECT COUNT(*) AS c FROM " . $this->table('node_stats') . " WHERE snapshot_at < :boundary";

        // dry-run：只统计（新建/累加/待删除三类数量），不产生任何写操作
        if ($dryRun) {
            foreach (Db::query($aggregateSql, $params) as $g) {
                $exists = NodeStatsDailyModel::where('node_id', (int) $g['node_id'])
                    ->where('stat_date', (string) $g['stat_date'])
                    ->count();
                $exists > 0 ? $result['merged_days']++ : $result['aggregated_days']++;
            }
            $result['pruned_stats'] = (int) (Db::query($countSql, $params)[0]['c'] ?? 0);
            return $result;
        }

        // 实际执行：聚合写入与明细删除置于同一事务——若在两步之间崩溃则
        // 整体回滚，下次重跑从原始明细重新聚合，避免「daily 已写入但明细
        // 未删」导致的重复累加（total_checks 翻倍、巡检统计虚高）。
        [$aggregatedDays, $mergedDays, $pruned] = Db::transaction(
            function () use ($aggregateSql, $deleteSql, $params) {
                $newDays = 0;
                $merged  = 0;

                foreach (Db::query($aggregateSql, $params) as $g) {
                    $nodeId  = (int) $g['node_id'];
                    $statDay = (string) $g['stat_date'];
                    $total   = (int) $g['total_checks'];
                    $up      = (int) $g['up_checks'];

                    $existing = NodeStatsDailyModel::where('node_id', $nodeId)
                        ->where('stat_date', $statDay)
                        ->find();
                    if ($existing) {
                        // 跨批次累加：边界日的前半段可能已聚合过
                        $existing->save([
                            'total_checks'    => (int) $existing->total_checks + $total,
                            'up_checks'       => (int) $existing->up_checks + $up,
                            'down_checks'     => (int) $existing->down_checks + ($total - $up),
                            'sum_tcp_latency' => (int) $existing->sum_tcp_latency + (int) $g['sum_tcp'],
                            'sum_api_latency' => (int) $existing->sum_api_latency + (int) $g['sum_api'],
                        ]);
                        $merged++;
                    } else {
                        NodeStatsDailyModel::create([
                            'node_id'         => $nodeId,
                            'stat_date'       => $statDay,
                            'total_checks'    => $total,
                            'up_checks'       => $up,
                            'down_checks'     => $total - $up,
                            'sum_tcp_latency' => (int) $g['sum_tcp'],
                            'sum_api_latency' => (int) $g['sum_api'],
                        ]);
                        $newDays++;
                    }
                }

                $pruned = Db::execute($deleteSql, $params);
                return [$newDays, $merged, max(0, (int) $pruned)];
            }
        );

        $result['aggregated_days'] = $aggregatedDays;
        $result['merged_days']     = $mergedDays;
        $result['pruned_stats']    = $pruned;
        return $result;
    }

    /**
     * 清理已结束的异步任务（completed / failed）
     * @param int  $keepDays 保留天数（0 = 不清理）
     * @param bool $dryRun   仅统计不删除
     * @return int 删除（或待删除）行数
     */
    public function cleanupJobs(int $keepDays, bool $dryRun = false): int
    {
        if ($keepDays <= 0) {
            return 0;
        }
        $boundary = date('Y-m-d H:i:s', time() - $keepDays * 86400);
        return $this->deleteByTime('jobs', 'finished_at', $boundary, $dryRun, "status IN ('completed','failed')");
    }

    public function cleanupDirectory(int $keepDays, bool $dryRun = false): array
    {
        $q = Db::name('public_probes')->where('checked_at', '<=', time() - 7 * 86400);
        $probes = (int) ($dryRun ? $q->count() : $q->delete());
        $attempts = $keepDays > 0 ? $this->deleteByTime('notification_attempts', 'created_at',
            date('Y-m-d H:i:s', time() - $keepDays * 86400), $dryRun, "state <> 'queued'") : 0;
        return [$probes, $attempts];
    }

    /**
     * 清理审计日志
     * @param int  $keepDays 保留天数（0 = 不清理）
     * @param bool $dryRun   仅统计不删除
     * @return int 删除（或待删除）行数
     */
    public function cleanupAuditLogs(int $keepDays, bool $dryRun = false): int
    {
        if ($keepDays <= 0) {
            return 0;
        }
        $boundary = date('Y-m-d H:i:s', time() - $keepDays * 86400);
        return $this->deleteByTime('audit_logs', 'create_time', $boundary, $dryRun, '');
    }

    /**
     * 清理已删除节点的孤儿日聚合数据（明细已随节点删除策略处理，
     * 日聚合表会残留 node_id 不存在的行）
     * @param bool $dryRun 仅统计不删除
     * @return int 删除（或待删除）行数
     */
    public function cleanupOrphanDaily(bool $dryRun = false): int
    {
        $daily = $this->table('node_stats_daily');
        $nodes = $this->table('nodes');

        $sql = "DELETE FROM {$daily} WHERE node_id NOT IN (SELECT id FROM {$nodes})";
        if ($dryRun) {
            $rows = Db::query(
                "SELECT COUNT(*) AS c FROM {$daily} WHERE node_id NOT IN (SELECT id FROM {$nodes})"
            );
            return (int) ($rows[0]['c'] ?? 0);
        }
        return max(0, (int) Db::execute($sql));
    }

    /**
     * 表名（带前缀）
     */
    protected function table(string $name): string
    {
        return Db::connect()->getConfig('prefix') . $name;
    }

    /**
     * 按时间字段删除过期行
     */
    protected function deleteByTime(string $table, string $timeField, string $boundary, bool $dryRun, string $extraWhere): int
    {
        $tbl = $this->table($table);
        $where = "{$timeField} IS NOT NULL AND {$timeField} < :boundary";
        $params = ['boundary' => $boundary];
        if ($extraWhere !== '') {
            $where .= " AND {$extraWhere}";
        }

        if ($dryRun) {
            $rows = Db::query("SELECT COUNT(*) AS c FROM {$tbl} WHERE {$where}", $params);
            return (int) ($rows[0]['c'] ?? 0);
        }
        return max(0, (int) Db::execute("DELETE FROM {$tbl} WHERE {$where}", $params));
    }
}
