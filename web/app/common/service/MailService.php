<?php
declare(strict_types=1);

namespace app\common\service;

/**
 * 邮件发送服务
 * 基于 curl 的 SMTP 客户端实现，支持 ssl（465）/ tls（587 STARTTLS）/ none（25 明文）三种加密方式。
 * 不依赖 PHPMailer 等第三方库，跨平台可用（Windows / Linux）。
 */
class MailService
{
    /**
     * 发送 HTML 邮件
     * @param array  $config  SMTP 配置（来自 SettingService::getNotifyConfig()）
     * @param string $to      收件人邮箱
     * @param string $subject 主题
     * @param string $htmlBody HTML 正文
     */
    public function send(array $config, string $to, string $subject, string $htmlBody): void
    {
        if ($config['smtp_host'] === '' || $config['smtp_from_email'] === '') {
            throw new \RuntimeException('SMTP 配置不完整，请先填写服务器地址与发件人邮箱');
        }
        if ($to === '') {
            throw new \RuntimeException('收件人邮箱为空');
        }

        $from     = $config['smtp_from_email'];
        $fromName = $config['smtp_from_name'] !== '' ? $config['smtp_from_name'] : $from;

        $message = $this->buildMessage($from, $fromName, $to, $subject, $htmlBody);

        // 加密方式 -> 协议与 curl 的 USE_SSL
        $scheme = 'smtp';
        $useSsl = CURLUSESSL_NONE;
        if ($config['smtp_encryption'] === 'ssl') {
            $scheme = 'smtps';
            $useSsl = CURLUSESSL_ALL;
        } elseif ($config['smtp_encryption'] === 'tls') {
            $scheme = 'smtp';
            $useSsl = CURLUSESSL_TRY;
        }

        $url = "{$scheme}://{$config['smtp_host']}:{$config['smtp_port']}";

        // 将完整邮件写入临时文件，供 curl 以 upload 方式发送
        $tmp = tmpfile();
        if ($tmp === false) {
            throw new \RuntimeException('无法创建临时文件');
        }
        fwrite($tmp, $message);
        rewind($tmp);

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER  => true,
            CURLOPT_MAIL_FROM       => "<{$from}>",
            CURLOPT_MAIL_RCPT       => ["<{$to}>"],
            CURLOPT_UPLOAD          => true,
            CURLOPT_READDATA        => $tmp,
            CURLOPT_USE_SSL         => $useSsl,
            CURLOPT_TIMEOUT         => 30,
            CURLOPT_CONNECTTIMEOUT  => 10,
        ] + HttpClientSecurity::tlsOptions());

        if ($config['smtp_username'] !== '') {
            curl_setopt($ch, CURLOPT_USERNAME, $config['smtp_username']);
            curl_setopt($ch, CURLOPT_PASSWORD, $config['smtp_password']);
        }

        $result = curl_exec($ch);
        $err    = curl_error($ch);
        $code   = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        if (PHP_MAJOR_VERSION < 8) {
            curl_close($ch);
        }
        fclose($tmp);

        if ($result === false) {
            throw new \RuntimeException('邮件发送失败：' . $err, $code);
        }
    }

    /**
     * 构建 RFC 邮件报文（headers + 空行 + base64 正文）
     */
    protected function buildMessage(string $from, string $fromName, string $to, string $subject, string $htmlBody): string
    {
        $fromHeader = $fromName !== '' && $fromName !== $from
            ? $this->encodeHeader($fromName) . " <{$from}>"
            : "<{$from}>";

        $lines = [
            'From: ' . $fromHeader,
            'To: <' . $to . '>',
            'Subject: ' . $this->encodeHeader($subject),
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'Content-Transfer-Encoding: base64',
            '',
            chunk_split(base64_encode($htmlBody), 76, "\r\n"),
        ];

        return implode("\r\n", $lines);
    }

    /**
     * 邮件头编码：纯 ASCII 原样返回，含非 ASCII 字符时做 MIME base64 编码
     */
    protected function encodeHeader(string $text): string
    {
        if ($text === '') {
            return '';
        }
        if (preg_match('/^[\x20-\x7E]+$/', $text)) {
            return $text;
        }
        return '=?UTF-8?B?' . base64_encode($text) . '?=';
    }
}
