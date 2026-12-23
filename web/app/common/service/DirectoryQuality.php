<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\PublicNode;
use think\facade\Db;

final class DirectoryQuality
{
    private int $step;
    private bool $enabled;

    public function __construct(private int $now, ?array $config = null)
    {
        $config ??= (new SettingService())->getMonitorConfig();
        $this->step = max(1, (int) $config['interval_minutes']) * 60;
        $this->enabled = (bool) $config['enabled'];
    }

    /** Coverage counts occupied intervals, not probes. Multiple manual probes cannot fill a missed interval. */
    private function aggregate(int $seconds, ?array $ids = null)
    {
        $age = "({$this->now} - checked_at) / {$this->step}";
        $slot = Db::connect()->getConfig('type') === 'sqlite' ? "CAST($age AS INTEGER)" : "FLOOR($age)";
        $q = Db::name('public_probes')->where('checked_at', '>', $this->now - $seconds)
            ->where('checked_at', '<=', $this->now)->group('node_id');
        if ($ids !== null) {
            $q->whereIn('node_id', $ids);
        }
        return [$q, "COUNT(DISTINCT $slot)", (int) ceil($seconds / $this->step)];
    }

    /** Apply before pagination so that totals, pages and badges agree. */
    public function filter($query): void
    {
        if (!$this->enabled) {
            $query->whereRaw('1=0');
            return;
        }
        [$q, $covered, $expected] = $this->aggregate(86400);
        $min = $this->now - 2 * $this->step;
        $sub = $q->field('node_id')->having("MAX(checked_at) >= $min AND COUNT(*) >= 3
            AND $covered * 100 >= $expected * 80 AND SUM(reachable) * 100 >= COUNT(*) * 90")->buildSql();
        $query->where('status', 'online')->where('check_failures', 0)->whereRaw("id IN $sub");
    }

    public function forNodes(array $nodes): array
    {
        if (!$nodes) {
            return [];
        }
        $ids = array_map(fn($n) => (int) $n->id, $nodes);
        $out = [];
        foreach (['day' => 86400, 'week' => 604800] as $key => $seconds) {
            [$q, $covered, $expected] = $this->aggregate($seconds, $ids);
            $rows = $q->fieldRaw("node_id,COUNT(*) AS samples,SUM(reachable) AS passed,
                MAX(checked_at) AS latest,$covered AS occupied")->select()->toArray();
            $stats = array_column($rows, null, 'node_id');
            foreach ($nodes as $node) {
                $id = (int) $node->id;
                $r = $stats[$id] ?? [];
                $n = (int) ($r['samples'] ?? 0);
                $ok = (int) ($r['passed'] ?? 0);
                $slots = (int) ($r['occupied'] ?? 0);
                $out[$id][$key] = [
                    'samples' => $n, 'passed' => $ok, 'expected' => $expected, 'covered' => $slots,
                    'reachability' => $n ? round(100 * $ok / $n, 2) : null,
                    'coverage' => round(100 * $slots / $expected, 2),
                ];
                if ($key === 'day') {
                    $out[$id]['state'] = match (true) {
                        !$this->enabled => 'disabled',
                        !$n && empty($node->last_check_at) => 'new',
                        !$n || (int) $r['latest'] < $this->now - 2 * $this->step => 'stale',
                        $node->status === 'offline' => 'offline',
                        $node->status !== 'online' || (int) $node->check_failures !== 0 => 'checking',
                        $n < 3 || $slots * 100 < $expected * 80 => 'sparse',
                        $ok * 100 < $n * 90 => 'unstable',
                        default => 'recent',
                    };
                    $out[$id]['interval_minutes'] = intdiv($this->step, 60);
                    $out[$id]['last_check_at'] = $node->last_check_at ?: null;
                }
            }
        }
        return $out;
    }

    public static function record(PublicNode $node, string $raw, int $at): void
    {
        $id = (int) $node->id;
        Db::name('public_probes')->where('node_id', $id)->where('checked_at', '<=', $at - 604800)->delete();
        if (in_array($raw, ['healthy', 'degraded', 'down'], true)) {
            Db::name('public_probes')->insert([
                'node_id' => $id, 'checked_at' => $at, 'sample_id' => bin2hex(random_bytes(8)),
                'reachable' => $raw === 'down' ? 0 : 1,
            ]);
        }
    }
}
