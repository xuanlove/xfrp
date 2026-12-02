<?php
declare(strict_types=1);

namespace app\api\controller;

use app\BaseController;
use app\common\model\InviteCode as InviteCodeModel;
use app\common\model\User as UserModel;
use app\common\service\AuditLogger;
use app\common\service\CaptchaService;
use app\common\service\SettingService;
use think\facade\Db;
use think\Response;

/**
 * 前台认证接口（公开，无需登录）
 * - captcha   生成图形验证码
 * - settings  公开系统设置（注册页/登录页所需开关）
 * - register  用户注册（按 register_mode 开关：closed/open/invite）
 */
class Auth extends BaseController
{
    /**
     * 生成图形验证码
     * GET /api/auth/captcha
     * 返回 { key, img }，img 为 base64 data URI
     */
    public function captcha(): Response
    {
        try {
            $captcha = new CaptchaService();
            $data = $captcha->generate();
        } catch (\Throwable $e) {
            return error('验证码服务不可用：' . $e->getMessage(), 500, null, 500);
        }
        return success($data);
    }

    /**
     * 公开系统设置（前端登录/注册页用于控制 UI）
     * GET /api/auth/settings
     */
    public function settings(): Response
    {
        $setting = new SettingService();
        return success($setting->getPublic());
    }

    /**
     * 用户注册
     * POST /api/auth/register
     * 字段：username, password, email?, nickname?, captcha_key, captcha_code, invite_code?
     */
    public function register(): Response
    {
        $setting = new SettingService();
        $mode = $setting->get('register_mode');

        // 1. 注册模式校验
        if ($mode === 'closed') {
            return error('系统已关闭注册', 403, null, 403);
        }

        $username = (string) $this->request->post('username', '');
        $password = (string) $this->request->post('password', '');
        $email    = (string) $this->request->post('email', '');
        $nickname = (string) $this->request->post('nickname', '');
        $captchaKey  = (string) $this->request->post('captcha_key', '');
        $captchaCode = (string) $this->request->post('captcha_code', '');
        $inviteCode  = (string) $this->request->post('invite_code', '');

        // 2. 基础字段校验
        if ($username === '' || $password === '') {
            return error('用户名和密码不能为空', 400);
        }
        // 用户名格式：3-32 位字母数字下划线
        if (!preg_match('/^[A-Za-z0-9_]{3,32}$/', $username)) {
            return error('用户名仅支持 3-32 位字母数字下划线', 400);
        }
        // 密码强度：≥8 位，含大小写字母和数字
        if (mb_strlen($password) < 8) {
            return error('密码长度不能少于 8 位', 400);
        }
        if (!preg_match('/[a-z]/', $password) || !preg_match('/[A-Z]/', $password) || !preg_match('/[0-9]/', $password)) {
            return error('密码必须包含大小写字母和数字', 400);
        }
        // 邮箱格式（如提供）
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return error('邮箱格式不正确', 400);
        }

        // 3. 验证码校验（若开启）
        if ($setting->getBool('captcha_register')) {
            if ($captchaKey === '' || $captchaCode === '') {
                return error('请输入验证码', 400);
            }
            $captcha = new CaptchaService();
            if (!$captcha->verify($captchaKey, $captchaCode)) {
                return error('验证码错误或已失效', 400);
            }
        }

        // 4. 邀请码格式预检（邀请注册模式必填，可用性与核销在事务内锁定判定）
        $invite = null;
        if ($mode === 'invite') {
            if ($inviteCode === '') {
                return error('当前为邀请注册模式，请输入邀请码', 400);
            }
            $invite = InviteCodeModel::where('code', $inviteCode)->find();
            if (!$invite) {
                return error('邀请码不存在', 400);
            }
            if (!$invite->isAvailable()) {
                $statusText = $invite->status === 'unused' ? '已过期' : '不可用';
                return error('邀请码' . $statusText, 400);
            }
        }

        // 5-7. 事务内完成：用户名重复检查 + 创建用户 + 核销邀请码
        // （加锁重读邀请码防止并发 TOCTOU：两个请求同用一码注册，竞态下曾双双通过预检）
        $defaultRole = $setting->get('register_default_role', 'viewer');
        $now = date('Y-m-d H:i:s');

        try {
            $user = Db::transaction(function () use ($username, $password, $email, $nickname, $defaultRole, $invite, $now) {
                if (UserModel::where('username', $username)->find()) {
                    throw new \RuntimeException('用户名已存在');
                }

                $user = new UserModel();
                $user->save([
                    'username'  => $username,
                    'password'  => $password,
                    'email'     => $email,
                    'nickname'  => $nickname !== '' ? $nickname : $username,
                    'role'      => $defaultRole,
                    'status'    => 1,
                ]);

                if ($invite) {
                    // FOR UPDATE 锁定后重读最新状态，双重校验（预检仅是快速失败）
                    $locked = InviteCodeModel::where('id', $invite->id)->lock(true)->find();
                    if (!$locked || !$locked->isAvailable()) {
                        throw new \RuntimeException('邀请码已被使用或已过期');
                    }
                    $locked->save([
                        'status'     => 'used',
                        'used_by'    => $user->id,
                        'used_at'    => $now,
                        'update_time'=> $now,
                    ]);
                }

                return $user;
            });
        } catch (\RuntimeException $e) {
            return error($e->getMessage(), 400);
        }

        // 8. 审计日志（无登录用户，user_id 留空）
        AuditLogger::log('auth', 'register', [
            'target_type' => 'user',
            'target_id'   => (string) $user->id,
            'description' => '用户注册：' . $username,
            'detail'      => [
                'username'    => $username,
                'mode'        => $mode,
                'invite_code' => $inviteCode !== '' ? substr($inviteCode, 0, 4) . '****' : '',
                'client_ip'   => $this->request->ip(),
            ],
            'status'      => 'success',
        ]);

        return success(['id' => $user->id, 'username' => $user->username], '注册成功');
    }
}
