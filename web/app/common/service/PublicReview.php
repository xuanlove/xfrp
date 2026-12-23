<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\PublicNode;
use DomainException;
use think\facade\Db;

final class PublicReview
{
    // Snapshots deliberately exclude all tokens, dashboard login parameters and management credentials.
    public const FIELDS = ['name', 'region', 'country', 'server_addr', 'server_port', 'is_free', 'bandwidth_limit', 'description'];

    public static function snapshot(PublicNode $node): array
    {
        $out = [];
        foreach (self::FIELDS as $key) {
            $out[$key] = in_array($key, ['is_free','server_port'], true) ? (int) $node->$key : (string) $node->$key;
        }
        return $out;
    }

    public static function create(array $data): PublicNode
    {
        return Db::transaction(function () use ($data) {
            $pending = $data['audit_status'] === 'pending';
            $node = PublicNode::create($data + ['review_seq' => 1, 'review_pending' => (int) $pending]);
            $node = PublicNode::find($node->id);
            self::record($node, [], self::snapshot($node), 1, $data['audit_status']);
            return $node;
        });
    }

    public static function pending(PublicNode $node): bool
    {
        return $node->audit_status === 'pending' || (int) $node->review_pending === 1;
    }

    private static function record(PublicNode $node, array $before, array $after, int $seq, string $status): void
    {
        Db::name('public_revisions')->insert([
            'node_id' => $node->id, 'revision' => $seq, 'submitted_by' => $node->submitter_id,
            'submitted_at' => date('Y-m-d H:i:s'), 'status' => $status,
            'before_json' => json_encode($before, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'after_json' => json_encode($after, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    private static function row(PublicNode $node)
    {
        return Db::name('public_revisions')->where('node_id', $node->id)->where('revision', (int) $node->review_seq);
    }

    public static function history(PublicNode $node, bool $admin): array
    {
        $rows = Db::name('public_revisions')->where('node_id', $node->id)->order('revision','desc')->select()->toArray();
        foreach ($rows as &$r) {
            $r['before'] = json_decode($r['before_json'], true);
            $r['after'] = json_decode($r['after_json'], true);
            if ($admin) {
                $r['ai'] = json_decode((string) $r['ai_json'], true);
            } else {
                unset($r['reviewer'], $r['submitted_by']);
            }
            unset($r['before_json'], $r['after_json'], $r['ai_json']);
        }
        return $rows;
    }

    public static function candidate(PublicNode $node): PublicNode
    {
        $draft = $node->clone();
        if ((int) $node->review_pending) {
            $row = self::row($node)->where('status','pending')->find();
            if (!$row) {
                throw new DomainException('待审版本已变化，请刷新');
            }
            foreach (json_decode($row['after_json'], true, 512, JSON_THROW_ON_ERROR) as $k => $v) {
                $draft->$k = $v;
            }
        }
        return $draft;
    }

    public static function advice(PublicNode $node, array $result): void
    {
        if (!isset($result['ai']) || !self::pending($node)) {
            return;
        }
        $ai = array_intersect_key($result['ai'], array_flip(['approve', 'risk_level', 'reason']));
        self::row($node)->where('status', 'pending')->update(['ai_json' => json_encode($ai, JSON_THROW_ON_ERROR)]);
    }

    /** Serialize all edits with approvals and withdrawals. Re-read the row after acquiring the write lock. */
    private static function write(PublicNode $seen, callable $fn): mixed
    {
        return Db::transaction(function () use ($seen, $fn) {
            $table = Db::connect()->getConfig('prefix') . 'public_nodes';
            Db::execute("UPDATE {$table} SET review_seq=review_seq WHERE id=?", [$seen->id]);
            $node = PublicNode::find($seen->id);
            if (!$node || (int) $node->review_seq !== (int) $seen->review_seq
                || self::pending($seen) !== self::pending($node)
                || $node->audit_status !== $seen->audit_status || $node->submitter_id !== $seen->submitter_id
                || self::snapshot($node) !== self::snapshot($seen)) {
                throw new DomainException('节点或审核进度已变化，请刷新');
            }
            return $fn($node);
        });
    }

    public static function submit(PublicNode $seen, array $fields, int $version): int
    {
        if ($version !== (int) $seen->review_seq || self::pending($seen)) {
            throw new DomainException('已有待审版本或版本已变化，请刷新');
        }
        if (!$fields || array_diff(array_keys($fields), self::FIELDS)) {
            throw new DomainException('仅允许提交目录资料，不可修改管理信息或凭据');
        }
        $before = self::snapshot($seen);
        $after = array_replace($before, $fields);
        foreach (['name'=>100, 'server_addr'=>128, 'country'=>32, 'region'=>50, 'description'=>1000, 'bandwidth_limit'=>50] as $k=>$max) {
            if (!is_string($after[$k]) || mb_strlen($after[$k]) > $max) {
                throw new DomainException('资料格式错误或长度超出限制');
            }
            $after[$k] = trim($after[$k]);
        }
        if (!$after['name'] || !is_int($after['server_port']) || $after['server_port'] < 1 || $after['server_port'] > 65535
            || !in_array($after['is_free'], [0,1,true,false], true)) {
            throw new DomainException('请核对节点名称、端口和计费类型');
        }
        $after['is_free'] = (int) $after['is_free'];
        if ($after === $before && $seen->audit_status !== 'rejected') {
            throw new DomainException('请修改资料后再提交');
        }
        if ($after['server_addr'] !== $before['server_addr']) {
            PublicNodeEndpoint::validateHost($after['server_addr']);
        }
        return self::write($seen, function (PublicNode $node) use ($before, $after, $version) {
            if (PublicNode::where('name', $after['name'])->where('id', '<>', $node->id)->find()) {
                throw new DomainException('该节点名称已使用');
            }
            self::record($node, $before, $after, $version + 1, 'pending');
            $node->save(['review_seq' => $version + 1, 'review_pending' => 1]);
            return $version + 1;
        });
    }

    public static function resetTarget(PublicNode $node, array $data): array
    {
        if (($data['server_addr'] ?? $node->server_addr) !== $node->server_addr
            || (int) ($data['server_port'] ?? $node->server_port) !== (int) $node->server_port) {
            Db::name('public_probes')->where('node_id', $node->id)->delete();
            $data = array_replace($data, ['status'=>'unknown', 'last_check_at'=>null, 'check_failures'=>0,
                'proxy_count'=>0, 'traffic_in'=>0, 'traffic_out'=>0, 'vhost_http_port'=>0, 'vhost_https_port'=>0,
                'public_fields'=>0]);
        }
        return $data;
    }

    public static function edit(PublicNode $seen, array $data, string $actor): PublicNode
    {
        return self::write($seen, function (PublicNode $node) use ($data, $actor) {
            if (self::pending($node)) {
                if (isset($data['is_visible']) && !(int) $data['is_visible']) {
                    self::close($node, 'withdrawn', '停止公开，取消待审版本', $actor);
                    if ($node->audit_status === 'pending') {
                        $data['audit_status'] = 'rejected';
                        $data['audit_remark'] = '已撤回';
                    }
                    $data['review_pending'] = 0;
                } elseif (array_diff_key($data, ['public_fields'=>1])) {
                    throw new DomainException('请先完成审核或撤回待审版本');
                }
            }
            $node->save(self::resetTarget($node, $data));
            return $node;
        });
    }

    private static function close(PublicNode $node, string $status, string $remark, string $actor): void
    {
        if (!(int) $node->review_pending) {
            // A pending row imported from a pre-revision database.
            self::record($node, [], self::snapshot($node), (int) $node->review_seq, 'pending');
        }
        $changed = self::row($node)->where('status','pending')->update([
            'status'=>$status, 'remark'=>$remark, 'reviewer'=>$actor, 'decided_at'=>date('Y-m-d H:i:s'),
        ]);
        if ($changed !== 1) {
            throw new DomainException('版本已处理，请刷新');
        }
    }

    public static function decide(PublicNode $seen, int $version, string $status, string $remark, ?int $uid, string $actor): string
    {
        if (!self::pending($seen) || $version !== (int) $seen->review_seq) {
            throw new DomainException('待审版本已处理或已变化');
        }
        if (($status === 'rejected' && trim($remark) === '') || mb_strlen($remark) > 255) {
            throw new DomainException('驳回原因必填，审核备注最多 255 字');
        }
        return self::write($seen, function (PublicNode $node) use ($status, $remark, $uid, $actor) {
            $candidate = self::candidate($node);
            $data = ['review_pending' => 0];
            if ($status === 'approved') {
                $fields = self::snapshot($candidate);
                PublicNodeEndpoint::validateHost($fields['server_addr']);
                if (PublicNode::where('name', $fields['name'])->where('id', '<>', $node->id)->find()) {
                    throw new DomainException('同名节点已存在');
                }
                $data += self::resetTarget($node, $fields);
            }
            // A rejected amendment never changes the approved row or its visibility.
            if ($node->audit_status !== 'approved' || $status === 'approved') {
                $data += [
                    'audit_status' => $status, 'audit_remark' => $remark, 'audited_by' => $uid,
                    'audited_at' => date('Y-m-d H:i:s'),
                    'is_visible' => $node->audit_status === 'approved' ? $node->is_visible : (int) ($status === 'approved'),
                ];
            }
            self::close($node, $status, $remark, $actor);
            $node->save($data);
            return NotificationLog::review($candidate, $status, $remark, $actor);
        });
    }
}
