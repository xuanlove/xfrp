<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\PublicNode as PublicNodeModel;

/**
 * 公共节点共享服务
 * 抽取一键安装命令生成逻辑，供后台管理控制器与前台提交接口复用，
 * 保证社区提交的 xfrp 节点与后台录入节点获得一致的安装脚本。
 */
class PublicNodeService
{
    /**
     * 生成公共节点一键安装命令（仅 xfrp 类型）
     *
     * 复用站点 /install.sh，通过参数预填节点信息，并加 --public-node 标记，
     * 使 frps 心跳携带 X-Public-Node-Token / X-Public-Node-Id 头鉴权。
     *
     * @param PublicNodeModel $node           公共节点模型（敏感字段加密存储）
     * @param string          $fallbackDomain 当 site_url 未配置时的回退上报地址（含协议+域名）
     * @return string 多行 bash 命令（已用反斜杠续行）
     */
    public static function installCommand(PublicNodeModel $node, string $fallbackDomain = ''): string
    {
        $setting = new SettingService();
        $downloadBase = rtrim((string) $setting->get('download_base_url'), '/');

        // 管理后台地址（心跳上报目标）：优先 site_url，回退调用方传入的域名
        $siteUrl = rtrim((string) $setting->get('site_url'), '/');
        $reportUrl = $siteUrl !== '' ? $siteUrl : rtrim($fallbackDomain, '/');

        // 解密 frpc 连接认证 token（auth.token）
        $authToken = self::decryptField($node->token);

        // 解密心跳上报 token（X-Public-Node-Token）
        $nodeToken = self::decryptField($node->node_token);

        // 解密 Admin API 签名密钥（独立于 node_token），向后兼容回退 node_token。
        // S6：过渡期（admin_secret_fallback_deadline）截止后不再回退，
        // 安装命令不含 --admin-api，需补设 admin_secret 后重新生成。
        $adminApiEnabled = true;
        $adminSecret = self::decryptField($node->admin_secret);
        if ($adminSecret === '') {
            if (AdminSecretFallback::allowed()) {
                $adminSecret = $nodeToken;
            } else {
                $adminApiEnabled = false;
            }
        }

        // 解密 Dashboard 密码
        $apiPassword = self::decryptField($node->api_password);

        // 从 api_base_url 解析 Dashboard 端口（默认 7500）
        $apiPort = 7500;
        $parsed = parse_url((string) $node->api_base_url);
        if (is_array($parsed) && !empty($parsed['port'])) {
            $apiPort = (int) $parsed['port'];
        }

        $scriptUrl = $reportUrl . '/install.sh';

        $lines = ['curl -fsSL ' . self::shellQuote($scriptUrl) . ' | bash -s --'];
        if ($downloadBase !== '') {
            $lines[] = '  --download-base ' . self::shellQuote($downloadBase);
        }
        $lines[] = '  --bind-port ' . (int) $node->server_port;
        $lines[] = '  --tls-server-name ' . self::shellQuote(trim((string) $node->server_addr, '[]'));
        if (!empty($node->api_base_url)) {
            $lines[] = '  --dashboard-url ' . self::shellQuote((string) $node->api_base_url);
        }

        // auth.token（frpc 连接认证）
        if ($authToken !== '') {
            $lines[] = '  --token ' . self::shellQuote($authToken);
        }

        // Dashboard
        $lines[] = '  --dashboard';
        $lines[] = '  --dashboard-port ' . $apiPort;
        if (!empty($node->api_user)) {
            $lines[] = '  --dashboard-user ' . self::shellQuote((string) $node->api_user);
        }
        if ($apiPassword !== '') {
            $lines[] = '  --dashboard-pass ' . self::shellQuote($apiPassword);
        }
        if (!empty($node->dashboard_token)) {
            $lines[] = '  --dashboard-token ' . self::shellQuote((string) $node->dashboard_token);
        }

        // 心跳上报（公共节点）
        $lines[] = '  --report';
        $lines[] = '  --public-node';
        $lines[] = '  --report-url ' . self::shellQuote($reportUrl);
        $lines[] = '  --report-name ' . self::shellQuote((string) $node->name);
        if ($nodeToken !== '') {
            $lines[] = '  --report-token ' . self::shellQuote($nodeToken);
        }
        $lines[] = '  --report-id ' . (int) $node->id;

        // Admin API（供后台远程下发/回滚配置，签名密钥独立于心跳 token）
        if ($adminApiEnabled) {
            $lines[] = '  --admin-api';
            if ($adminSecret !== '') {
                $lines[] = '  --admin-token ' . self::shellQuote($adminSecret);
            }
        } else {
            $lines[] = '  # 警告：该节点未设置独立 admin_secret 且回退过渡期已截止，'
                . '本命令不启用 Admin API（远程配置下发不可用）。';
        }

        return implode(" \\\n", $lines);
    }

    /**
     * 解密公共节点敏感字段（加密存储，解密失败返回空串）
     * @param mixed $cipher 加密密文
     */
    protected static function decryptField($cipher): string
    {
        if (empty($cipher)) {
            return '';
        }
        try {
            return Encryptor::instance()->decrypt((string) $cipher);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * shell 单引号包裹（用于生成 bash 命令）
     */
    protected static function shellQuote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }
}
