<?php
declare(strict_types=1);

namespace Tests\Unit;

use app\common\model\PublicNode;
use app\common\service\{DirectoryQuality, NodeHealthChecker, PublicNodeMonitorService, PublicReview};
use PHPUnit\Framework\TestCase;
use think\facade\Db;

final class DirectoryTest extends TestCase
{
    protected function setUp(): void
    {
        Db::startTrans();
    }

    protected function tearDown(): void
    {
        Db::rollback();
    }

    public function testDebounceAndRawResultsAreIndependent(): void
    {
        $node = PublicReview::create(['name'=>'debounce', 'audit_status'=>'approved', 'server_addr'=>'relay.example.org']);
        $monitor = new class extends PublicNodeMonitorService {
            protected function checker(): NodeHealthChecker
            {
                return new class extends NodeHealthChecker {
                    public function checkNode($node, bool $public = false): array
                    {
                        if (!$public) {
                            throw new \RuntimeException('public target check required');
                        }
                        static $states = ['healthy','down','unknown','down','down','degraded'];
                        $raw = array_shift($states);
                        return ['status'=>$raw, 'tcp'=>['ok'=>in_array($raw, ['healthy','degraded'])]];
                    }
                };
            }
        };
        $config = ['enabled'=>true, 'interval_minutes'=>5, 'failure_threshold'=>3, 'notify_enabled'=>true];
        foreach (['online','online','online','online','offline','online'] as $expected) {
            $item = $monitor->checkNode(PublicNode::find($node->id), $config);
            self::assertSame($expected, $item['status']);
        }
        $events = Db::name('notification_attempts')->where('node_id', $node->id)
            ->where('event_type','public_node_status_change')->count();
        self::assertSame(2, $events);
        $daily = (new DirectoryQuality(time(), $config))->forNodes([$node])[$node->id]['day'];
        self::assertSame(5, $daily['samples']);
        self::assertSame(2, $daily['passed']);
        self::assertEquals(40, $daily['reachability']);
        self::assertSame(1, $daily['covered']);
    }

    public function testOnlyAcceptedTargetReplacesHistory(): void
    {
        $node = PublicReview::create(['name'=>'replace-addr', 'audit_status'=>'approved',
            'server_addr'=>'relay.example.org', 'token'=>'do-not-echo', 'public_fields'=>15]);
        DirectoryQuality::record($node, 'healthy', time());
        PublicReview::submit($node, ['server_addr'=>'next.example.org'], 1);
        $pending = PublicNode::find($node->id);
        self::assertSame('relay.example.org', $pending->server_addr);
        self::assertSame('next.example.org', PublicReview::candidate($pending)->server_addr);
        PublicReview::advice($pending, ['ai'=>['approve'=>false,'reason'=>'verify address','raw'=>'do-not-echo']]);
        $history = PublicReview::history($pending, true);
        self::assertStringNotContainsString('do-not-echo', json_encode($history));
        self::assertSame('verify address', $history[0]['ai']['reason']);
        self::assertArrayNotHasKey('ai', PublicReview::history($pending, false)[0]);
        PublicReview::decide($pending, 2, 'approved', 'manual approval', 1, 'reviewer');
        $approved = PublicNode::find($node->id);
        self::assertSame('next.example.org', $approved->server_addr);
        self::assertSame(0, $approved->public_fields);
        self::assertSame(0, Db::name('public_probes')->where('node_id',$node->id)->count());
        self::assertSame('reviewer', PublicReview::history($approved,true)[0]['reviewer']);
    }
}
