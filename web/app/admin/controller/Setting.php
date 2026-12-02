<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\AiAuditService;
use app\common\service\AuditLogger;
use app\common\service\SettingService;
use think\Response;

/**
 * 系统设置控制器
 * 仅 superadmin 可访问
 * - 查询全部设置
 * - 批量更新设置
 */
class Setting extends BaseController
{
    /**
     * 查询全部系统设置
     * GET /admin/settings
     */
    public function index(): Response
    {
        if (!$this->canManage()) {
            return error('权限不足', 403, null, 403);
        }

        $setting = new SettingService();
        $values = $setting->all();

        // 附带描述信息（前端用于展示）
        $descriptions = [
            'register_mode'         => '注册模式: closed=关闭 / open=开放注册 / invite=邀请注册',
            'captcha_login'         => '登录是否开启验证码: 0=关 1=开',
            'captcha_register'      => '注册是否开启验证码: 0=关 1=开',
            'totp_login'            => '是否开启登录2FA验证(TOTP): 0=关 1=开(用户已绑定时校验)',
            'register_default_role' => '新注册用户默认角色',
            'site_title'            => '网站标题',
            'site_url'              => '网站地址',
            'site_icp'              => 'ICP 备案号（可选）',
            'site_description'      => '网站描述（可选）',
            'site_copyright'        => '版权信息（可选）',
            'site_favicon'          => '网站 favicon 图标路径',
            'download_base_url'     => 'xfrps 发布包下载基础 URL（公开安装脚本使用，如 https://domain/release）',
            'ai_audit_enabled'      => '是否开启 AI 审核: 0=关 1=开',
            'ai_provider'           => 'AI 服务提供商: openai / anthropic',
            'ai_base_url'           => 'AI API 基础地址',
            'ai_api_key'            => 'AI API 密钥（加密存储，不返回明文）',
            'ai_model'              => 'AI 模型名称',
            'ai_auto_apply'         => '是否允许 AI 自动应用审核结论（通过/拒绝直接改变节点状态）',
            'ai_auto_approve'       => '是否允许 AI 自动通过审核',
            'ai_auto_approve_risk'  => '自动通过的风险等级上限：low/medium/high',
            'ai_auto_reject'        => '是否允许 AI 自动拒绝审核',
            'ai_auto_reject_risk'   => '自动拒绝的风险等级下限：low/medium/high',
            'ai_temperature'        => 'AI 模型温度（0~2，越小越稳定）',
            'notify_email_enabled'  => '是否开启审核结果邮件通知',
            'smtp_host'             => 'SMTP 服务器地址',
            'smtp_port'             => 'SMTP 端口（465/587/25）',
            'smtp_username'         => 'SMTP 登录用户名',
            'smtp_password'         => 'SMTP 登录密码（加密存储，不返回明文）',
            'smtp_from_email'       => '发件人邮箱',
            'smtp_from_name'        => '发件人名称',
            'smtp_encryption'       => 'SMTP 加密方式：ssl/tls/none',
            'notify_webhook_enabled'=> '是否开启审核结果 Webhook 通知',
            'notify_webhook_url'    => 'Webhook 通知地址（审核结果将 POST 到该地址）',
        ];

        $list = [];
        foreach ($values as $key => $value) {
            $item = [
                'key'         => $key,
                'value'       => $value,
                'description' => $descriptions[$key] ?? '',
            ];
            // api_key / smtp_password 加密存储，不返回明文/密文，仅标记是否已配置
            if ($key === 'ai_api_key') {
                $item['value'] = '';
                $item['has_ai_api_key'] = $value !== '';
            }
            if ($key === 'smtp_password') {
                $item['value'] = '';
                $item['has_smtp_password'] = $value !== '';
            }
            $list[] = $item;
        }

        return success($list);
    }

    /**
     * 批量更新系统设置
     * PUT /admin/settings
     * 字段：register_mode, captcha_login, captcha_register, totp_login, register_default_role
     */
    public function update(): Response
    {
        if (!$this->canManage()) {
            return error('权限不足', 403, null, 403);
        }

        $data = $this->request->only([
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
        ], 'post');

        // 仅保留实际提交的字段
        $data = array_filter($data, function ($v) {
            return $v !== null;
        });

        // api_key / smtp_password 留空表示不修改（保留原值）
        if (array_key_exists('ai_api_key', $data) && $data['ai_api_key'] === '') {
            unset($data['ai_api_key']);
        }
        if (array_key_exists('smtp_password', $data) && $data['smtp_password'] === '') {
            unset($data['smtp_password']);
        }

        if (empty($data)) {
            return error('没有需要更新的设置', 400);
        }

        $setting = new SettingService();
        try {
            $values = $setting->update($data);
        } catch (\InvalidArgumentException $e) {
            return error($e->getMessage(), 400);
        }

        $currentUser = $this->request->currentUser;
        AuditLogger::log('system', 'update', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'setting',
            'description' => '更新系统设置',
            'detail'      => array_keys($data),
        ]);

        // 清除内存缓存，确保其他请求立即生效
        SettingService::flushCache();

        return success($values, '保存成功');
    }

    /**
     * 上传网站 favicon
     * POST /admin/settings/favicon  form-data: file
     */
    public function favicon(): Response
    {
        if (!$this->canManage()) {
            return error('权限不足', 403, null, 403);
        }

        $file = $this->request->file('file');
        if (!$file) {
            return error('请选择要上传的图标文件', 400);
        }

        if ($file->getSize() > 1024 * 1024) {
            return error('图标文件不能超过 1MB', 400);
        }

        $contents = file_get_contents($file->getPathname());
        $size = $contents === false ? false : @getimagesizefromstring($contents);
        if ($size === false || !in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)
            || $size[0] > 512 || $size[1] > 512) {
            return error('图标须为不超过 512 × 512 的 PNG、JPEG 或 WebP 图片', 400);
        }
        $image = @imagecreatefromstring($contents);
        if ($image === false) {
            return error('无法解析图标', 400);
        }

        $setting = new SettingService();
        $dir = public_path() . 'static' . DIRECTORY_SEPARATOR . 'favicon';
        $filename = 'favicon_' . date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '.png';
        if ((!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir))
            || !imagesavealpha($image, true) || !@imagepng($image, $dir . DIRECTORY_SEPARATOR . $filename)) {
            return error('保存图标失败', 500, null, 500);
        }

        $url = '/static/favicon/' . $filename;

        // 删除旧 favicon 文件，再更新设置
        $this->deleteFaviconFile($setting->get('site_favicon'));
        $setting->update(['site_favicon' => $url]);

        $currentUser = $this->request->currentUser;
        AuditLogger::log('system', 'update', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'setting',
            'description' => '上传网站 favicon',
            'detail'      => ['url' => $url],
        ]);

        return success(['url' => $url], '上传成功');
    }

    /**
     * 移除网站 favicon（恢复默认）
     * DELETE /admin/settings/favicon
     */
    public function removeFavicon(): Response
    {
        if (!$this->canManage()) {
            return error('权限不足', 403, null, 403);
        }

        $setting = new SettingService();
        $this->deleteFaviconFile($setting->get('site_favicon'));
        $setting->update(['site_favicon' => '']);

        $currentUser = $this->request->currentUser;
        AuditLogger::log('system', 'update', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'setting',
            'description' => '移除网站 favicon',
        ]);

        return success(null, '已移除');
    }

    /**
     * 测试 AI 接口连接
     * POST /admin/settings/ai-test
     * 优先使用前端提交的临时配置，未填写的字段回退到已保存配置
     */
    public function aiTest(): Response
    {
        if (!$this->canManage()) {
            return error('权限不足', 403, null, 403);
        }

        $data = $this->request->only([
            'ai_provider',
            'ai_base_url',
            'ai_api_key',
            'ai_model',
        ], 'post');

        $setting = new SettingService();
        $saved = $setting->getAiConfig();

        $config = [
            'provider' => trim((string) ($data['ai_provider'] ?? '')) !== ''
                ? (string) $data['ai_provider']
                : $saved['provider'],
            'base_url' => trim((string) ($data['ai_base_url'] ?? '')) !== ''
                ? (string) $data['ai_base_url']
                : $saved['base_url'],
            'api_key'  => trim((string) ($data['ai_api_key'] ?? '')) !== ''
                ? (string) $data['ai_api_key']
                : $saved['api_key'],
            'model'    => trim((string) ($data['ai_model'] ?? '')) !== ''
                ? (string) $data['ai_model']
                : $saved['model'],
        ];

        if ($config['base_url'] === '' || $config['api_key'] === '' || $config['model'] === '') {
            return error('AI 配置不完整，请先填写 API 基础地址、密钥与模型', 400);
        }

        $service = new AiAuditService();
        $result = $service->testConnection($config);

        return success($result, $result['ok'] ? '连接成功' : '连接失败');
    }

    // ------------------------------------------------------------------
    // 辅助方法
    // ------------------------------------------------------------------

    /**
     * 仅 superadmin 可管理设置
     */
    protected function canManage(): bool
    {
        $user = $this->request->currentUser;
        return $user && $user->role === 'superadmin';
    }

    /**
     * 删除 favicon 物理文件（仅限 /static/favicon/ 目录内的文件，防路径穿越）
     */
    protected function deleteFaviconFile(string $url): void
    {
        if ($url === '' || !str_starts_with($url, '/static/favicon/')) {
            return;
        }
        $path = public_path() . ltrim($url, '/');
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
