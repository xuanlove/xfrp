<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\Setting as SettingModel;

/**
 * 系统设置服务
 * 基于 key-value 表，支持类型转换、默认值、内存缓存
 *
 * 内置键：
 *   - register_mode: closed / open / invite
 *   - captcha_login: 0 / 1
 *   - captcha_register: 0 / 1
 *   - totp_login: 0 / 1
 *   - register_default_role: viewer / operator / admin / superadmin
 *   - site_title / site_url / site_icp / site_description / site_copyright: 网站信息
 *   - site_favicon: 网站 favicon 图标路径
 *   - download_base_url: xfrps 发布包下载基础 URL（公开安装脚本使用）
 *   - ai_audit_enabled / ai_provider / ai_base_url / ai_api_key / ai_model: AI 审核配置
 */
class SettingService
{
    /** 默认值（数据库未初始化时回退） */
    protected const DEFAULTS = [
        'register_mode'         => 'closed',
        'captcha_login'         => '0',
        'captcha_register'      => '0',
        'totp_login'            => '0',
        'register_default_role' => 'viewer',
        'site_title'            => '',
        'site_url'              => '',
        'site_icp'              => '',
        'site_description'      => '',
        'site_copyright'        => '',
        'site_favicon'          => '',
        'download_base_url'     => '',
        'ai_audit_enabled'      => '0',
        'ai_provider'           => 'openai',
        'ai_base_url'           => '',
        'ai_api_key'            => '',
        'ai_model'              => '',
        'ai_auto_apply'         => '0',
        'ai_auto_approve'       => '1',
        'ai_auto_approve_risk'  => 'low',
        'ai_auto_reject'        => '1',
        'ai_auto_reject_risk'   => 'high',
        'ai_temperature'        => '0.1',
        'notify_email_enabled'  => '0',
        'smtp_host'             => '',
        'smtp_port'             => '465',
        'smtp_username'         => '',
        'smtp_password'         => '',
        'smtp_from_email'       => '',
        'smtp_from_name'        => '',
        'smtp_encryption'       => 'ssl',
        'notify_webhook_enabled'=> '0',
        'notify_webhook_url'    => '',
        'monitor_enabled'       => '0',
        'monitor_interval_minutes' => '5',
        'monitor_failure_threshold' => '3',
        'monitor_notify_enabled' => '1',
        // 数据保留（xfrp:cleanup，0 = 永久保留）
        'cleanup_stats_retention_days' => '7',
        'cleanup_jobs_retention_days'  => '7',
        'cleanup_audit_retention_days' => '90',
        // admin_secret 回退过渡期截止时间（Y-m-d H:i:s，空 = 永不截止）
        // 截止后未设置独立 admin_secret 的旧节点不再回退用 node_token 签名
        'admin_secret_fallback_deadline' => '',
        // 出站 HTTPS TLS 校验豁免（自签名证书过渡）：默认 '0' 强制校验
        'tls_insecure_allow' => '0',
        // 自定义 CA 证书包路径（空 = 系统默认）
        'tls_ca_bundle' => '',
    ];

    /** 允许公开查询的键（无需登录即可读取，如登录页/注册页需要的开关与网站信息） */
    protected const PUBLIC_KEYS = [
        'register_mode',
        'captcha_login',
        'captcha_register',
        'totp_login',
        'site_title',
        'site_url',
        'site_icp',
        'site_description',
        'site_copyright',
        'site_favicon',
        'download_base_url',
    ];

    /** 全部允许的键（用于写入校验） */
    protected const ALLOWED_KEYS = [
        'register_mode',
        'captcha_login',
        'captcha_register',
        'totp_login',
        'register_default_role',
        'site_title',
        'site_url',
        'site_icp',
        'site_description',
        'site_copyright',
        'site_favicon',
        'download_base_url',
        'ai_audit_enabled',
        'ai_provider',
        'ai_base_url',
        'ai_api_key',
        'ai_model',
        'ai_auto_apply',
        'ai_auto_approve',
        'ai_auto_approve_risk',
        'ai_auto_reject',
        'ai_auto_reject_risk',
        'ai_temperature',
        'notify_email_enabled',
        'smtp_host',
        'smtp_port',
        'smtp_username',
        'smtp_password',
        'smtp_from_email',
        'smtp_from_name',
        'smtp_encryption',
        'notify_webhook_enabled',
        'notify_webhook_url',
        'monitor_enabled',
        'monitor_interval_minutes',
        'monitor_failure_threshold',
        'monitor_notify_enabled',
        'cleanup_stats_retention_days',
        'cleanup_jobs_retention_days',
        'cleanup_audit_retention_days',
        'admin_secret_fallback_deadline',
        'tls_insecure_allow',
        'tls_ca_bundle',
    ];

    /** 允许的注册模式值 */
    protected const ALLOWED_REGISTER_MODES = ['closed', 'open', 'invite'];

    /** 允许的新用户默认角色 */
    protected const ALLOWED_REGISTER_ROLES = ['viewer', 'operator'];

    /** 允许的 AI 服务提供商 */
    protected const ALLOWED_AI_PROVIDERS = ['openai', 'anthropic'];

    /** 内存缓存 */
    protected static array $cache = [];

    /** 是否已加载全部 */
    protected static bool $loaded = false;

    /**
     * 获取单个设置值（原始字符串）
     */
    public function get(string $key, ?string $default = null): string
    {
        $this->ensureLoaded();
        if (array_key_exists($key, self::$cache)) {
            return (string) self::$cache[$key];
        }
        if ($default !== null) {
            return $default;
        }
        return self::DEFAULTS[$key] ?? '';
    }

    /**
     * 获取布尔型设置
     */
    public function getBool(string $key): bool
    {
        $value = $this->get($key);
        return $value === '1' || $value === 'true' || $value === 'on';
    }

    /**
     * 获取公开设置（前端登录/注册页可读取）
     */
    public function getPublic(): array
    {
        $this->ensureLoaded();
        $result = [];
        foreach (self::PUBLIC_KEYS as $key) {
            $result[$key] = (string) (self::$cache[$key] ?? self::DEFAULTS[$key] ?? '');
        }
        return $result;
    }

    /**
     * 获取全部设置（管理端使用）
     */
    public function all(): array
    {
        $this->ensureLoaded();
        $result = [];
        foreach (self::ALLOWED_KEYS as $key) {
            $result[$key] = (string) (self::$cache[$key] ?? self::DEFAULTS[$key] ?? '');
        }
        return $result;
    }

    /**
     * 获取 AI 审核配置（api_key 已解密，供 AI 调用使用）
     */
    public function getAiConfig(): array
    {
        $apiKey = $this->get('ai_api_key');
        $decrypted = '';
        if ($apiKey !== '') {
            try {
                $decrypted = Encryptor::instance()->decrypt($apiKey);
            } catch (\Throwable $e) {
                $decrypted = '';
            }
        }
        return [
            'enabled'     => $this->getBool('ai_audit_enabled'),
            'provider'    => $this->get('ai_provider', 'openai'),
            'base_url'    => $this->get('ai_base_url'),
            'api_key'     => $decrypted,
            'model'       => $this->get('ai_model'),
            'temperature' => (float) $this->get('ai_temperature', '0.1'),
        ];
    }

    /**
     * 获取 AI 自动审核策略
     */
    public function getAiStrategy(): array
    {
        return [
            'auto_apply'        => $this->getBool('ai_auto_apply'),
            'auto_approve'      => $this->getBool('ai_auto_approve'),
            'auto_approve_risk' => $this->get('ai_auto_approve_risk', 'low'),
            'auto_reject'       => $this->getBool('ai_auto_reject'),
            'auto_reject_risk'  => $this->get('ai_auto_reject_risk', 'high'),
        ];
    }

    /**
     * 获取审核通知配置（邮件密码已解密）
     */
    public function getNotifyConfig(): array
    {
        $smtpPassword = $this->get('smtp_password');
        $decrypted = '';
        if ($smtpPassword !== '') {
            try {
                $decrypted = Encryptor::instance()->decrypt($smtpPassword);
            } catch (\Throwable $e) {
                $decrypted = '';
            }
        }
        return [
            'email_enabled'   => $this->getBool('notify_email_enabled'),
            'smtp_host'       => $this->get('smtp_host'),
            'smtp_port'       => (int) $this->get('smtp_port', '465'),
            'smtp_username'   => $this->get('smtp_username'),
            'smtp_password'   => $decrypted,
            'smtp_from_email' => $this->get('smtp_from_email'),
            'smtp_from_name'  => $this->get('smtp_from_name'),
            'smtp_encryption' => $this->get('smtp_encryption', 'ssl'),
            'webhook_enabled' => $this->getBool('notify_webhook_enabled'),
            'webhook_url'     => $this->get('notify_webhook_url'),
        ];
    }

    /**
     * 获取节点可用性监控配置
     */
    public function getMonitorConfig(): array
    {
        return [
            'enabled'           => $this->getBool('monitor_enabled'),
            'interval_minutes'  => max(1, (int) $this->get('monitor_interval_minutes', '5')),
            'failure_threshold' => max(1, (int) $this->get('monitor_failure_threshold', '3')),
            'notify_enabled'    => $this->getBool('monitor_notify_enabled'),
        ];
    }

    /**
     * 批量更新设置
     * @param array $values key => value
     * @return array 更新后的全部设置
     * @throws \InvalidArgumentException 非法键或值
     */
    public function update(array $values): array
    {
        $this->ensureLoaded();
        $now = date('Y-m-d H:i:s');

        foreach ($values as $key => $value) {
            if (!in_array($key, self::ALLOWED_KEYS, true)) {
                throw new \InvalidArgumentException("不支持的设置项: {$key}");
            }
            $value = $this->normalize($key, (string) $value);
            $this->upsert($key, $value, $now);
            self::$cache[$key] = $value;
        }

        return $this->all();
    }

    /**
     * 校验并规范化设置值
     */
    protected function normalize(string $key, string $value): string
    {
        switch ($key) {
            case 'register_mode':
                $value = strtolower($value);
                if (!in_array($value, self::ALLOWED_REGISTER_MODES, true)) {
                    throw new \InvalidArgumentException('注册模式必须为 closed/open/invite');
                }
                return $value;

            case 'captcha_login':
            case 'captcha_register':
            case 'totp_login':
                return in_array($value, ['1', 'true', 'on'], true) ? '1' : '0';

            case 'register_default_role':
                $value = strtolower($value);
                if (!in_array($value, self::ALLOWED_REGISTER_ROLES, true)) {
                    throw new \InvalidArgumentException('新注册用户默认角色仅允许 viewer/operator');
                }
                return $value;

            case 'site_title':
            case 'site_url':
            case 'site_icp':
            case 'site_description':
            case 'site_copyright':
            case 'site_favicon':
            case 'download_base_url':
                return trim($value);

            case 'ai_audit_enabled':
                return in_array($value, ['1', 'true', 'on'], true) ? '1' : '0';

            case 'ai_provider':
                $value = strtolower($value);
                if (!in_array($value, self::ALLOWED_AI_PROVIDERS, true)) {
                    throw new \InvalidArgumentException('AI 服务提供商仅支持 openai/anthropic');
                }
                return $value;

            case 'ai_base_url':
            case 'ai_model':
                return trim($value);

            case 'ai_api_key':
            case 'smtp_password':
                $value = trim($value);
                return $value !== '' ? Encryptor::instance()->encrypt($value) : '';

            case 'ai_auto_apply':
            case 'ai_auto_approve':
            case 'ai_auto_reject':
            case 'notify_email_enabled':
            case 'notify_webhook_enabled':
            case 'monitor_enabled':
            case 'monitor_notify_enabled':
                return in_array($value, ['1', 'true', 'on'], true) ? '1' : '0';

            case 'monitor_interval_minutes':
                $minutes = (int) $value;
                if ($minutes < 1 || $minutes > 1440) {
                    throw new \InvalidArgumentException('监控间隔范围为 1~1440 分钟');
                }
                return (string) $minutes;

            case 'monitor_failure_threshold':
                $threshold = (int) $value;
                if ($threshold < 1 || $threshold > 10) {
                    throw new \InvalidArgumentException('失败判定阈值范围为 1~10 次');
                }
                return (string) $threshold;

            case 'cleanup_stats_retention_days':
            case 'cleanup_jobs_retention_days':
            case 'cleanup_audit_retention_days':
                $days = (int) $value;
                if ($days < 0 || $days > 3650) {
                    throw new \InvalidArgumentException('保留天数范围为 0~3650（0=永久保留）');
                }
                return (string) $days;

            case 'ai_auto_approve_risk':
            case 'ai_auto_reject_risk':
                $value = strtolower($value);
                if (!in_array($value, ['low', 'medium', 'high'], true)) {
                    throw new \InvalidArgumentException('风险等级仅支持 low/medium/high');
                }
                return $value;

            case 'ai_temperature':
                if (!is_numeric($value)) {
                    throw new \InvalidArgumentException('模型温度必须为数字');
                }
                $temp = (float) $value;
                if ($temp < 0 || $temp > 2) {
                    throw new \InvalidArgumentException('模型温度范围为 0~2');
                }
                return (string) $temp;

            case 'smtp_host':
            case 'smtp_username':
            case 'smtp_from_email':
            case 'smtp_from_name':
            case 'notify_webhook_url':
                return trim($value);

            case 'smtp_port':
                if (!ctype_digit((string) $value) || (int) $value < 1 || (int) $value > 65535) {
                    throw new \InvalidArgumentException('SMTP 端口必须为 1~65535 的整数');
                }
                return (string) (int) $value;

            case 'smtp_encryption':
                $value = strtolower($value);
                if (!in_array($value, ['ssl', 'tls', 'none'], true)) {
                    throw new \InvalidArgumentException('SMTP 加密方式仅支持 ssl/tls/none');
                }
                return $value;

            case 'admin_secret_fallback_deadline':
                $value = trim($value);
                if ($value === '') {
                    return '';
                }
                $ts = strtotime($value);
                if ($ts === false || date('Y-m-d H:i:s', $ts) !== $value) {
                    throw new \InvalidArgumentException('admin_secret 回退截止时间格式必须为 Y-m-d H:i:s');
                }
                return $value;

            default:
                return $value;
        }
    }

    /**
     * 写入或更新单条设置
     */
    protected function upsert(string $key, string $value, string $now): void
    {
        $row = SettingModel::where('key', $key)->find();
        if ($row) {
            $row->save([
                'value'       => $value,
                'update_time' => $now,
            ]);
        } else {
            SettingModel::create([
                'key'         => $key,
                'value'       => $value,
                'update_time' => $now,
            ]);
        }
    }

    /**
     * 加载全部设置到内存缓存
     */
    protected function ensureLoaded(): void
    {
        if (self::$loaded) {
            return;
        }
        $rows = SettingModel::field('key,value')->select();
        foreach ($rows as $row) {
            self::$cache[$row['key']] = (string) $row['value'];
        }
        self::$loaded = true;
    }

    /**
     * 清除内存缓存（测试/特殊场景使用）
     */
    public static function flushCache(): void
    {
        self::$cache = [];
        self::$loaded = false;
    }
}
