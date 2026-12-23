<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\{Node, PublicNode, User};
use DomainException;
use think\facade\{Db, Env};

final class NotificationLog
{
    public static function status(Node|PublicNode $node, string $from, string $to): void
    {
        $data = [
            'id' => (int) $node->id, 'name' => $node->name, 'tag' => $node->tag,
            'region' => (string) $node->region, 'addr' => $node->server_addr . ':' . $node->server_port,
        ];
        if ($node instanceof PublicNode) {
            $data['frp_type'] = $node->frp_type ?? 'frp';
        }
        self::enqueue([
            'event' => $node instanceof PublicNode ? 'public_node_status_change' : 'node_status_change',
            'node' => $data, 'old_status' => $from, 'new_status' => $to, 'occurred_at' => date('Y-m-d H:i:s'),
        ]);
    }

    public static function review(PublicNode $node, string $result, string $remark, string $actor): string
    {
        return self::enqueue([
            'event' => 'node_audit_result', 'result' => $result, 'remark' => $remark,
            'audited_at' => date('Y-m-d H:i:s'),
            'node' => [
                'id' => (int) $node->id, 'name' => $node->name, 'frp_type' => $node->frp_type ?? 'frp',
                'region' => (string) $node->region, 'country' => (string) $node->country,
                'server_addr' => $node->server_addr, 'server_port' => (int) $node->server_port,
            ],
        ], (string) $node->submitter_email, $actor);
    }

    public static function test(User $actor, string $channel): string
    {
        $config = (new SettingService())->getNotifyConfig();
        if (!in_array($channel, ['webhook','email'], true) || !$config[$channel . '_enabled']) {
            throw new DomainException('请先保存并启用此渠道');
        }
        if ($channel === 'email' && !filter_var($actor->email, FILTER_VALIDATE_EMAIL)) {
            throw new DomainException('请先在当前管理员账户中设置测试邮箱');
        }
        return self::enqueue(['event' => 'notification_test', 'occurred_at' => date('Y-m-d H:i:s')],
            (string) $actor->email, $actor->username, $channel);
    }

    /** Called inside the same transaction as the source event. No network I/O here. */
    private static function enqueue(array $data, ?string $email = null, string $actor = 'system', ?string $only = null): string
    {
        $config = (new SettingService())->getNotifyConfig();
        $event = bin2hex(random_bytes(16));
        foreach (['webhook', 'email'] as $channel) {
            if (($only && $only !== $channel) || ($channel === 'email' && $email === null)) {
                continue;
            }
            $payload = ['body' => $data];
            if ($channel === 'email') {
                $payload['email'] = trim($email);
            }
            $active = $config[$channel . '_enabled'];
            self::insert([
                'event_id' => $event, 'event_type' => $data['event'], 'channel' => $channel,
                'node_id' => (int) ($data['node']['id'] ?? 0), 'attempt_no' => 1,
                'destination' => self::destination($channel, $config, $payload),
                'payload_json' => $active ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) : '{}',
            ], $actor, $active);
        }
        return $event;
    }

    private static function destination(string $channel, array $config, array $payload): string
    {
        return hash('sha256', $channel === 'webhook' ? $config['webhook_url'] : ($payload['email'] ?? ''));
    }

    private static function insert(array $fields, string $actor, bool $active): void
    {
        $id = Db::name('notification_attempts')->insertGetId($fields + [
            'operator_name' => $actor, 'created_at' => date('Y-m-d H:i:s'),
            'state' => $active ? 'queued' : 'skipped', 'detail' => $active ? '等待处理' : '渠道未启用',
        ]);
        if ($active) {
            $job = JobService::push('notification_delivery', ['attempt_id' => (int) $id, 'node_id' => $fields['node_id'], 'operator_name' => $actor]);
            Db::name('notification_attempts')->where('id', $id)->update(['job_id' => $job]);
        }
    }

    public static function resend(int $id, User $actor): void
    {
        $table = Db::connect()->getConfig('prefix') . 'notification_attempts';
        Db::execute("UPDATE {$table} SET attempt_no=attempt_no WHERE id=?", [$id]);
        $row = Db::name('notification_attempts')->where('id', $id)->find();
        if (!$row || !in_array($row['state'], ['rejected','uncertain'], true)
            || ($row['state'] === 'uncertain' && !$row['finished_at'] && time() - $row['started_at'] < 90)) {
            throw new DomainException('请核对投递状态，当前不能补发');
        }
        $n = Db::name('notification_attempts')->where('event_id', $row['event_id'])
            ->where('channel', $row['channel'])->max('attempt_no');
        if ((int) $n !== (int) $row['attempt_no']) {
            throw new DomainException('已存在后续投递，请刷新');
        }
        $fields = array_intersect_key($row, array_flip(['event_id','event_type','node_id','channel','destination','payload_json']));
        $fields['attempt_no'] = (int) $n + 1;
        self::insert($fields, $actor->username, true);
        Db::name('notification_attempts')->where('id', $id)->update(['payload_json'=>'{}']);
    }

    public static function signed(): bool
    {
        return (string) Env::get('XFRP_WEBHOOK_SECRET', '') !== '';
    }

    /** Stable event ID across retries. The in-flight state is durable BEFORE doing I/O. */
    public static function deliver(int $id, int $job): array
    {
        $row = Db::name('notification_attempts')->where('id', $id)->where('job_id', $job)->find();
        if (!$row) {
            return ['delivery' => 'skipped'];
        }
        $claim = Db::name('notification_attempts')->where('id', $id)->where('state', 'queued')->update([
            'state' => 'uncertain', 'started_at' => time(), 'detail' => '已开始投递，尚无回执',
        ]);
        if ($claim !== 1) {
            return ['delivery' => $row['state'], 'event_id' => $row['event_id']];
        }
        try {
            SettingService::flushCache();
            $config = (new SettingService())->getNotifyConfig();
            $payload = json_decode($row['payload_json'], true, 512, JSON_THROW_ON_ERROR);
            $channel = $row['channel'];
            if (!$config[$channel . '_enabled'] || $row['destination'] !== self::destination($channel, $config, $payload)) {
                [$state, $detail] = ['rejected', '渠道关闭或目标已变化，未发送'];
            } elseif ($channel === 'email') {
                [$state, $detail] = self::email($config, $payload, $row['event_id']);
            } else {
                [$state, $detail] = self::webhook($config['webhook_url'], $payload['body'], $row['event_id']);
            }
        } catch (\Throwable $e) {
            [$state, $detail] = ['uncertain', '未获得可靠回执，请先核对接收端'];
        }
        Db::name('notification_attempts')->where('id', $id)->update([
            'state' => $state, 'detail' => $detail, 'finished_at' => date('Y-m-d H:i:s'),
            'payload_json' => $state === 'accepted' ? '{}' : $row['payload_json'],
        ]);
        return ['delivery' => $state, 'event_id' => $row['event_id'], 'channel' => $row['channel']];
    }

    private static function email(array $config, array $payload, string $event): array
    {
        $data = $payload['body'];
        if (!filter_var($payload['email'], FILTER_VALIDATE_EMAIL) || !$config['smtp_host']
            || !filter_var($config['smtp_from_email'], FILTER_VALIDATE_EMAIL)) {
            return ['rejected', '邮箱或 SMTP 配置不完整，未发送'];
        }
        $title = $data['event'] === 'notification_test' ? '测试投递' :
            ($data['result'] === 'approved' ? '公共节点审核通过' : '公共节点审核未通过');
        $content = htmlspecialchars(($data['node']['name'] ?? '') . ' ' . ($data['remark'] ?? ''), ENT_QUOTES, 'UTF-8');
        try {
            (new MailService())->send($config, $payload['email'], "XFrp $title", "<h2>$title</h2><p>$content</p><p>事件 $event</p>");
            return ['accepted', 'SMTP 已接受，不代表已到达收件箱'];
        } catch (\RuntimeException $e) {
            if ($e->getCode() >= 400 && $e->getCode() < 600) {
                return ['rejected', 'SMTP ' . $e->getCode()];
            }
            return ['uncertain', 'SMTP 未确认接收'];
        }
    }

    private static function webhook(string $url, array $data, string $event): array
    {
        if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http','https'], true)) {
            return ['rejected', '未设置有效的 HTTP(S) 地址'];
        }
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $headers = ['Content-Type: application/json', 'X-XFrp-Event-ID: ' . $event];
        if (self::signed()) {
            $ts = time();
            $headers[] = 'X-XFrp-Timestamp: ' . $ts;
            $headers[] = 'X-XFrp-Signature: sha256=' . hash_hmac('sha256', "$ts.$event.$body",
                (string) Env::get('XFRP_WEBHOOK_SECRET'));
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_WRITEFUNCTION => static fn($ch, $s) => strlen($s),
            CURLOPT_FOLLOWLOCATION => false, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 3,
        ] + HttpClientSecurity::tlsOptions());
        $sent = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        if ($sent === false || !$code) {
            return ['uncertain', '未取得完整 HTTP 回执'];
        }
        return [$code >= 200 && $code < 300 ? 'accepted' : 'rejected', "HTTP $code"];
    }
}
