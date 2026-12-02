<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\PublicNode as PublicNodeModel;

/**
 * 审核结果通知服务
 * 根据系统设置，在公共节点审核通过/拒绝后向提交者发送通知：
 *   - 邮件通知（SMTP）
 *   - Webhook 通知（POST JSON 到配置的地址）
 * 两种方式可分别开启。
 */
class NotifyService
{
    /**
     * 通知审核结果
     * @param string $result approved / rejected
     * @return array {email: ?array, webhook: ?array}
     */
    public function notifyAuditResult(PublicNodeModel $node, string $result, string $remark = ''): array
    {
        $setting = new SettingService();
        $config  = $setting->getNotifyConfig();

        $report = ['email' => null, 'webhook' => null];

        if ($config['email_enabled']) {
            $report['email'] = $this->sendEmail($node, $config, $result, $remark);
        }
        if ($config['webhook_enabled']) {
            $report['webhook'] = $this->sendWebhook($node, $config, $result, $remark);
        }

        return $report;
    }

    /**
     * 发送邮件通知
     */
    protected function sendEmail(PublicNodeModel $node, array $config, string $result, string $remark): array
    {
        $to = trim((string) ($node->submitter_email ?? ''));
        if ($to === '') {
            return ['ok' => false, 'error' => '提交者未填写邮箱'];
        }

        $subject = $result === 'approved' ? '您的公共节点审核已通过' : '您的公共节点审核未通过';
        try {
            (new MailService())->send($config, $to, $subject, $this->emailHtml($node, $result, $remark));
            return ['ok' => true];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * 发送 Webhook 通知
     */
    protected function sendWebhook(PublicNodeModel $node, array $config, string $result, string $remark): array
    {
        $url = $config['webhook_url'];
        if ($url === '') {
            return ['ok' => false, 'error' => 'Webhook 地址为空'];
        }

        $payload = [
            'event'      => 'node_audit_result',
            'result'     => $result,
            'remark'     => $remark,
            'audited_at' => date('Y-m-d H:i:s'),
            'node'       => [
                'id'          => $node->id,
                'name'        => $node->name,
                'frp_type'    => $node->frp_type ?? 'frp',
                'region'      => (string) $node->region,
                'country'     => (string) $node->country,
                'server_addr' => (string) $node->server_addr,
                'server_port' => (int) $node->server_port,
            ],
        ];

        try {
            $raw = $this->httpPostJson($url, $payload);
            return ['ok' => true, 'response' => mb_substr($raw, 0, 200)];
        } catch (\Throwable $e) {
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * 通用 JSON POST
     */
    protected function httpPostJson(string $url, array $data, int $timeout = 15): string
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $body,
            CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
        ] + HttpClientSecurity::tlsOptions());

        $raw      = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err      = curl_error($ch);
        if (PHP_MAJOR_VERSION < 8) {
            curl_close($ch);
        }

        if ($raw === false) {
            throw new \RuntimeException('Webhook 请求失败：' . $err);
        }
        if ($httpCode >= 400) {
            throw new \RuntimeException('Webhook 返回 HTTP ' . $httpCode . '：' . mb_substr((string) $raw, 0, 200));
        }
        return (string) $raw;
    }

    /**
     * 邮件正文
     */
    protected function emailHtml(PublicNodeModel $node, string $result, string $remark): string
    {
        $resultText = $result === 'approved' ? '通过' : '未通过';
        $resultColor = $result === 'approved' ? '#67c23a' : '#f56c6c';

        $remarkHtml = $remark !== ''
            ? '<p><strong>审核意见：</strong>' . htmlspecialchars($remark, ENT_QUOTES, 'UTF-8') . '</p>'
            : '';

        $name = htmlspecialchars((string) $node->name, ENT_QUOTES, 'UTF-8');
        $addr = htmlspecialchars((string) $node->server_addr, ENT_QUOTES, 'UTF-8') . ':' . (int) $node->server_port;

        return '<div style="font-family:Arial,Helvetica,sans-serif;max-width:560px;margin:0 auto;padding:24px;color:#303133;line-height:1.7;">'
            . '<h2 style="margin:0 0 16px;font-size:18px;">节点审核结果</h2>'
            . '<p>您提交的公共节点 <strong>' . $name . '</strong> 审核<strong style="color:' . $resultColor . ';">' . $resultText . '</strong>。</p>'
            . '<p><strong>节点地址：</strong>' . $addr . '</p>'
            . $remarkHtml
            . '<p style="margin-top:24px;font-size:12px;color:#909399;">此邮件由系统自动发送，请勿直接回复。</p>'
            . '</div>';
    }
}
