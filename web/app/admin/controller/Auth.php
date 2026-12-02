<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\User as UserModel;
use app\common\service\AuditLogger;
use app\common\service\AuthCookie;
use app\common\service\CaptchaService;
use app\common\service\Encryptor;
use app\common\service\JwtService;
use app\common\service\RateLimiter;
use app\common\service\SettingService;
use app\common\service\TotpService;
use think\Response;

/**
 * 认证控制器
 * 管理后台登录、登出、当前用户信息、修改密码
 * 含：图形验证码校验、2FA TOTP 登录两步流程、2FA 绑定/解绑
 */
class Auth extends BaseController
{
    /** 2FA 预认证令牌有效期（秒） */
    protected const TOTP_PREAUTH_TTL = 300;

    /**
     * 登录（第一步：账号密码 + 可选验证码）
     * POST /admin/auth/login
     * 若系统开启 totp_login 且用户已绑定 2FA，返回 requires_totp=true 及 totp_token
     */
    public function login(): Response
    {
        $username = (string) $this->request->post('username', '');
        $password = (string) $this->request->post('password', '');

        if ($username === '' || $password === '') {
            return error('用户名和密码不能为空', 400);
        }

        $setting  = new SettingService();
        $captcha  = new CaptchaService();

        // 验证码校验（若开启）
        if ($setting->getBool('captcha_login')) {
            $captchaKey  = (string) $this->request->post('captcha_key', '');
            $captchaCode = (string) $this->request->post('captcha_code', '');
            if ($captchaKey === '' || $captchaCode === '') {
                return error('请输入验证码', 400);
            }
            if (!$captcha->verify($captchaKey, $captchaCode)) {
                return error('验证码错误或已失效', 400);
            }
        }

        $rateLimitKey = 'login_' . $this->request->ip() . '_' . strtolower($username);
        if (!RateLimiter::allow($rateLimitKey, 5, 900)) {
            return error('登录失败次数过多，请稍后再试', 429, null, 429);
        }

        $user = UserModel::where('username', $username)->find();
        if (!$user || !$user->verifyPassword($password)) {
            AuditLogger::loginFailed($username);
            return error('用户名或密码错误', 400);
        }

        if ((int) $user->status !== 1) {
            AuditLogger::loginFailed($username, '账号已被禁用');
            return error('账号已被禁用', 403, null, 403);
        }

        // 2FA 校验：系统开启 + 用户已绑定 -> 返回预认证令牌
        if ($setting->getBool('totp_login') && (int) $user->totp_enabled === 1 && $user->totp_secret !== '') {
            $jwt = new JwtService();
            $totpToken = $jwt->issueTotpChallenge($user, self::TOTP_PREAUTH_TTL);
            RateLimiter::clear($rateLimitKey);

            return success([
                'requires_totp' => true,
                'totp_token'    => $totpToken,
                'expires_in'    => self::TOTP_PREAUTH_TTL,
            ], '请输入两步验证码');
        }

        // 直接签发 JWT（B2 修复：先清除失败计数，避免历史失败次数残留
        // 导致下次仅一次输错即触发锁定）
        RateLimiter::clear($rateLimitKey);

        return $this->doLogin($user);
    }

    /**
     * 2FA 登录第二步：校验 TOTP 验证码或恢复码并签发 JWT
     * POST /admin/auth/login/totp
     * 字段：totp_token, totp_code（6 位动态码或 XXXX-XXXX 恢复码）
     */
    public function loginTotp(): Response
    {
        $totpToken = (string) $this->request->post('totp_token', '');
        $totpCode  = (string) $this->request->post('totp_code', '');

        if ($totpToken === '' || $totpCode === '') {
            return error('令牌和验证码不能为空', 400);
        }

        $isRecoveryCode = !$this->looksLikeTotpCode($totpCode);
        if (!$isRecoveryCode && !preg_match('/^\d{6}$/', $totpCode)) {
            return error('验证码必须为 6 位数字或恢复码（XXXX-XXXX）', 400);
        }

        // 校验预认证令牌
        $jwt = new JwtService();
        try {
            $payload = $jwt->verifyTotpChallenge($totpToken);
        } catch (\Throwable $e) {
            return error('令牌已过期，请重新登录', 401, null, 401);
        }

        $userId = (int) ($payload->user_id ?? 0);
        $user = UserModel::find($userId);
        if (!$user || !$jwt->matchesCredentials($payload, $user)) {
            return error('用户不存在', 401, null, 401);
        }
        if ((int) $user->status !== 1) {
            return error('账号已被禁用', 403, null, 403);
        }
        if ((int) $user->totp_enabled !== 1 || $user->totp_secret === '') {
            return error('用户未启用 2FA', 400);
        }

        // 解密 TOTP 密钥并校验
        $totp = new TotpService();
        try {
            $secret = Encryptor::instance()->decrypt($user->totp_secret);
        } catch (\Throwable $e) {
            return error('2FA 配置异常，请联系管理员', 500, null, 500);
        }

        $rateLimitKey = 'totp_' . $userId;
        if (!RateLimiter::allow($rateLimitKey, 5, 900)) {
            return error('验证码错误次数过多，请稍后再试', 429, null, 429);
        }

        $recoveryJson = (string) ($user->recovery_codes ?? '');
        $remaining = $isRecoveryCode ? $totp->consumeRecoveryCode($recoveryJson, $totpCode) : null;
        if ($remaining === null && !$totp->verify($secret, $totpCode)) {
            AuditLogger::log('auth', 'totp_failed', [
                'user_id' => $user->id,
                'user_name' => $user->username,
                'description' => '2FA 验证失败',
                'status' => 'failed',
            ]);
            return error('验证码错误', 400);
        }
        if (!$jwt->consumeTotpChallenge($payload)) {
            return error('令牌已失效，请重新登录', 401, null, 401);
        }
        if ($remaining !== null) {
            $changed = UserModel::where('id', $user->id)
                ->where('recovery_codes', $recoveryJson)
                ->update(['recovery_codes' => $remaining]);
            if ($changed !== 1) {
                return error('恢复码已失效，请重新登录', 401, null, 401);
            }
            AuditLogger::log('auth', 'totp_recovery_used', [
                'user_id' => $user->id,
                'user_name' => $user->username,
                'description' => '使用恢复码完成 2FA 登录',
            ]);
        }

        RateLimiter::clear($rateLimitKey);
        return $this->doLogin($user);
    }

    /**
     * 签发 JWT 并更新登录信息
     * S5：JWT 同时写入 httpOnly Cookie（浏览器端不再依赖 localStorage
     * 存储明文 token，防 XSS 窃取）；响应体仍返回 token 供 API 客户端
     * 使用 Authorization 头（JwtAuth 两种来源均支持）。
     */
    protected function doLogin(UserModel $user): Response
    {
        $jwt = new JwtService();
        $token = $jwt->issueSession($user);

        $user->save([
            'last_login_at' => date('Y-m-d H:i:s'),
            'last_login_ip' => $this->request->ip(),
        ]);

        AuditLogger::loginSuccess($user);

        $response = success([
            'token'      => $token,
            'expires_in' => $jwt->getTtl(),
            'user'       => $this->userProfile($user),
        ], '登录成功');

        // 浏览器端登录态：httpOnly Cookie（SameSite=Lax，HTTPS 下加 Secure）
        return AuthCookie::set($response, $token, $jwt->getTtl());
    }

    /**
     * 退出登录
     * POST /admin/auth/logout
     * 将当前 token 的 jti 加入黑名单，前端清 token
     */
    public function logout(): Response
    {
        $user = $this->request->currentUser;
        if ($user) {
            AuditLogger::log('auth', 'logout', [
                'user_id'     => $user->id,
                'user_name'   => $user->username,
                'target_type' => 'user',
                'target_id'   => (string) $user->id,
                'description' => '用户退出登录',
            ]);
        }

        // 将当前 token 加入黑名单，强制下线
        $payload = $this->request->jwt_payload ?? null;
        if ($payload && !empty($payload->jti)) {
            $jwt = new JwtService();
            $jwt->revoke((string) $payload->jti, (int) ($payload->exp ?? time() + 7200));
        }

        // 清除登录 Cookie（httpOnly 无法由前端 JS 删除，须由服务端过期）
        return AuthCookie::clear(success(null, '已退出登录'));
    }

    /**
     * 当前用户信息
     * GET /admin/auth/profile
     */
    public function profile(): Response
    {
        return success($this->userProfile($this->request->currentUser));
    }

    /**
     * 修改密码
     * PUT /admin/auth/password
     */
    public function changePassword(): Response
    {
        $user = $this->request->currentUser;
        $oldPassword = (string) $this->request->post('old_password', '');
        $newPassword = (string) $this->request->post('new_password', '');

        if ($oldPassword === '' || $newPassword === '') {
            return error('旧密码和新密码不能为空', 400);
        }
        if (mb_strlen($newPassword) < 8) {
            return error('新密码长度不能少于8位', 400);
        }
        // 复杂度：至少包含大小写字母和数字
        if (!preg_match('/[a-z]/', $newPassword) || !preg_match('/[A-Z]/', $newPassword) || !preg_match('/[0-9]/', $newPassword)) {
            return error('新密码必须包含大小写字母和数字', 400);
        }
        if (!$user->verifyPassword($oldPassword)) {
            return error('旧密码不正确', 400);
        }

        // setPasswordAttr 修改器会自动 bcrypt 加密；清除强制改密标记
        $user->save(['password' => $newPassword, 'must_change_password' => 0]);

        AuditLogger::log('auth', 'update', [
            'user_id'     => $user->id,
            'user_name'   => $user->username,
            'target_type' => 'user',
            'target_id'   => (string) $user->id,
            'description' => '修改登录密码',
        ]);

        // 修改密码后将当前 token 加入黑名单，强制重新登录
        $payload = $this->request->jwt_payload ?? null;
        if ($payload && !empty($payload->jti)) {
            $jwt = new JwtService();
            $jwt->revoke((string) $payload->jti, (int) ($payload->exp ?? time() + 7200));
        }

        // 清除登录 Cookie，强制重新登录
        return AuthCookie::clear(success(null, '密码修改成功，请重新登录'));
    }

    // ------------------------------------------------------------------
    // 2FA 绑定 / 解绑
    // ------------------------------------------------------------------

    /**
     * 生成 2FA 绑定信息（返回密钥与 otpauth URI）
     * GET /admin/auth/totp/setup
     * 密钥未持久化，需调用 totpConfirm 完成绑定
     */
    public function totpSetup(): Response
    {
        $user = $this->request->currentUser;
        if ((int) $user->totp_enabled === 1) {
            return error('已启用 2FA，如需重置请先解绑', 400);
        }

        $totp = new TotpService();
        $secret = $totp->generateSecret();
        $account = $user->email !== '' ? $user->email : $user->username;
        $uri = $totp->getOtpAuthUri($secret, $account);

        // 临时存储到 session 文件（5 分钟有效，未持久化到 DB）
        $tmpFile = $this->totpTmpFile((int) $user->id);
        file_put_contents($tmpFile, json_encode([
            'secret' => $secret,
            'exp'    => time() + self::TOTP_PREAUTH_TTL,
        ]), LOCK_EX);

        return success([
            'secret' => $secret,
            'uri'    => $uri,
            'account'=> $account,
        ], '请使用 Google/Microsoft Authenticator 扫描二维码');
    }

    /**
     * 确认绑定 2FA：校验首次验证码后持久化密钥
     * POST /admin/auth/totp/confirm
     * 字段：totp_code
     */
    public function totpConfirm(): Response
    {
        $user = $this->request->currentUser;
        $code = (string) $this->request->post('totp_code', '');
        if (!preg_match('/^\d{6}$/', $code)) {
            return error('验证码必须为 6 位数字', 400);
        }

        $tmpFile = $this->totpTmpFile((int) $user->id);
        if (!is_file($tmpFile)) {
            return error('请先获取 2FA 绑定信息', 400);
        }
        $data = json_decode((string) file_get_contents($tmpFile) ?: '', true);
        if (!is_array($data) || (int) ($data['exp'] ?? 0) < time()) {
            @unlink($tmpFile);
            return error('绑定信息已过期，请重新获取', 400);
        }
        $secret = (string) ($data['secret'] ?? '');

        $totp = new TotpService();
        if (!$totp->verify($secret, $code)) {
            return error('验证码错误，绑定失败', 400);
        }

        // 持久化：密钥 AES-256-GCM 加密存储；同时生成一次性恢复码
        // （SHA-256 哈希存储，明文仅本次返回，手机丢失时可用其登录）
        $encrypted = Encryptor::instance()->encrypt($secret);
        $recoveryCodes = $totp->generateRecoveryCodes();
        $recoveryHashes = array_map(
            static fn (string $c): string => $totp->hashRecoveryCode($c),
            $recoveryCodes
        );
        $user->save([
            'totp_secret'     => $encrypted,
            'totp_enabled'    => 1,
            'recovery_codes'  => json_encode($recoveryHashes),
        ]);
        @unlink($tmpFile);

        AuditLogger::log('auth', 'totp_enable', [
            'user_id'     => $user->id,
            'user_name'   => $user->username,
            'target_type' => 'user',
            'target_id'   => (string) $user->id,
            'description' => '启用 2FA 验证（生成 ' . count($recoveryCodes) . ' 个恢复码）',
        ]);

        return success([
            'recovery_codes' => $recoveryCodes,
        ], '2FA 绑定成功，请立即保存恢复码（仅显示一次）');
    }

    /**
     * 解绑 2FA：需验证当前 TOTP 验证码或密码
     * POST /admin/auth/totp/disable
     * 字段：totp_code 或 password
     */
    public function totpDisable(): Response
    {
        $user = $this->request->currentUser;
        if ((int) $user->totp_enabled !== 1) {
            return error('未启用 2FA', 400);
        }

        $code = (string) $this->request->post('totp_code', '');
        $password = (string) $this->request->post('password', '');

        if ($code === '' && $password === '') {
            return error('请输入验证码或登录密码', 400);
        }

        // 优先校验 TOTP 验证码
        if ($code !== '') {
            if (!preg_match('/^\d{6}$/', $code)) {
                return error('验证码必须为 6 位数字', 400);
            }
            try {
                $secret = Encryptor::instance()->decrypt((string) $user->totp_secret);
            } catch (\Throwable $e) {
                return error('2FA 配置异常', 500, null, 500);
            }
            $totp = new TotpService();
            if (!$totp->verify($secret, $code)) {
                return error('验证码错误', 400);
            }
        } else {
            // 密码校验
            if (!$user->verifyPassword($password)) {
                return error('密码不正确', 400);
            }
        }

        $user->save([
            'totp_secret'     => '',
            'totp_enabled'    => 0,
            'recovery_codes'  => null,
        ]);

        AuditLogger::log('auth', 'totp_disable', [
            'user_id'     => $user->id,
            'user_name'   => $user->username,
            'target_type' => 'user',
            'target_id'   => (string) $user->id,
            'description' => '解绑 2FA 验证',
        ]);

        // 解绑后将当前 token 加入黑名单，强制重新登录
        $payload = $this->request->jwt_payload ?? null;
        if ($payload && !empty($payload->jti)) {
            $jwt = new JwtService();
            $jwt->revoke((string) $payload->jti, (int) ($payload->exp ?? time() + 7200));
        }

        // 清除登录 Cookie，强制重新登录
        return AuthCookie::clear(success(null, '2FA 已解绑，请重新登录'));
    }

    // ------------------------------------------------------------------
    // 辅助方法
    // ------------------------------------------------------------------

    /**
     * 2FA 绑定临时信息文件路径
     */
    protected function totpTmpFile(int $userId): string
    {
        $dir = runtime_path() . 'totp_setup' . DIRECTORY_SEPARATOR;
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir . $userId . '.json';
    }

    /**
     * 判断输入是否为 6 位纯数字（TOTP 形态）；否则按恢复码形态处理
     */
    protected function looksLikeTotpCode(string $code): bool
    {
        return (bool) preg_match('/^\d{6}$/', $code);
    }

    /**
     * 用户信息输出（脱敏，不含密码）
     */
    protected function userProfile(UserModel $user): array
    {
        $recoveryLeft = 0;
        $recoveryJson = (string) ($user->recovery_codes ?? '');
        if ($recoveryJson !== '') {
            $decoded = json_decode($recoveryJson, true);
            if (is_array($decoded)) {
                $recoveryLeft = count($decoded);
            }
        }
        return [
            'id'            => $user->id,
            'username'      => $user->username,
            'email'         => $user->email,
            'nickname'      => $user->nickname,
            'avatar'        => $user->avatar,
            'role'          => $user->role,
            'role_text'     => $user->role_text,
            'status'        => (int) $user->status,
            'status_text'   => $user->status_text,
            'last_login_at' => $user->last_login_at,
            'last_login_ip' => $user->last_login_ip,
            'must_change_password' => (bool) $user->must_change_password,
            'totp_enabled'  => (int) $user->totp_enabled,
            'recovery_codes_remaining' => $recoveryLeft,
        ];
    }
}
