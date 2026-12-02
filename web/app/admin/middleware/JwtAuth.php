<?php
declare(strict_types=1);

namespace app\admin\middleware;

use app\common\model\User;
use app\common\service\AuthCookie;
use app\common\service\JwtService;
use Closure;
use think\Request;
use think\Response;

/**
 * JWT 鉴权中间件
 * 校验 Authorization: Bearer <token> 头或 httpOnly Cookie（xfrp_token），
 * 注入当前用户到 request。白名单路由（如登录）跳过鉴权。
 *
 * S5：
 * - 浏览器端登录态存 httpOnly Cookie（XSS 无法读取 token）；
 *   Authorization 头仍受支持（API 客户端 / 过渡期）。
 * - Cookie 认证的写请求要求携带 X-Requested-With 头（CSRF 纵深防御：
 *   跨站表单/简单请求无法携带自定义头；配合 SameSite=Lax 双保险）。
 */
class JwtAuth
{
    /**
     * 无需鉴权的路径（相对应用，不含应用前缀）
     * 仅放行登录入口：auth/login（账号密码）与 auth/login/totp（2FA 二次校验）
     * 其他 auth/* 路径（profile/password/totp setup 等）均需鉴权
     */
    protected array $allowNoAuth = [
        'auth/login',
        'auth/login/totp',
    ];

    /** 需 CSRF 校验的方法（Cookie 认证时） */
    protected array $writeMethods = ['POST', 'PUT', 'DELETE', 'PATCH'];

    public function handle(Request $request, Closure $next): Response
    {
        // OPTIONS 预检由 Cors 处理，此处放行
        if (strtoupper($request->method()) === 'OPTIONS') {
            return $next($request);
        }

        // 白名单放行（login 等无需鉴权）
        $path = ltrim($request->pathinfo(), '/');
        if (strtoupper($request->method()) === 'POST' && in_array(trim($path, '/'), $this->allowNoAuth, true)) {
            return $next($request);
        }

        // 提取 token：优先 Authorization 头，回退 httpOnly Cookie
        $viaCookie = false;
        $token = $this->extractBearerToken($request);
        if ($token === '') {
            $token = (string) $request->cookie(AuthCookie::NAME, '');
            $viaCookie = $token !== '';
        }
        if ($token === '') {
            return error('未登录或登录已过期', 401, null, 401);
        }

        // Cookie 认证的写请求：要求 X-Requested-With 头（CSRF 防护）
        if ($viaCookie && in_array(strtoupper($request->method()), $this->writeMethods, true)
            && (string) $request->header('x-requested-with', '') === '') {
            return error('缺少必要请求头', 403, null, 403);
        }

        // 校验 token
        $jwt = new JwtService();
        try {
            $payload = $jwt->verifySession($token);
        } catch (\Throwable $e) {
            return error('未登录或登录已过期', 401, null, 401);
        }

        // 加载当前用户
        $userId = $payload->user_id ?? ($payload->sub ?? null);
        $user = $userId ? User::find($userId) : null;
        if (!$user) {
            return error('用户不存在或已被删除', 401, null, 401);
        }

        // 检查用户状态
        if ((int) $user->status !== 1) {
            return error('账号已被禁用', 403, null, 403);
        }

        if (!$jwt->matchesCredentials($payload, $user)) {
            return error('登录已失效，请重新登录', 401, null, 401);
        }
        if ((int) $user->must_change_password === 1
            && !in_array(strtoupper($request->method()) . ' ' . trim($path, '/'), [
                'GET auth/profile', 'PUT auth/password', 'POST auth/logout',
            ], true)) {
            return error('请先修改初始密码', 403, null, 403);
        }

        $request->jwt_payload = $payload;
        $request->currentUser = $user;

        return $next($request);
    }

    /**
     * 从 Authorization 头提取 Bearer token
     */
    protected function extractBearerToken(Request $request): string
    {
        $authorization = (string) $request->header('authorization', '');
        if (stripos($authorization, 'Bearer ') === 0) {
            return trim(substr($authorization, 7));
        }
        return '';
    }
}
