<?php
declare(strict_types=1);

namespace app\common\service;

use think\Response;

/**
 * 登录态 httpOnly Cookie 辅助
 *
 * S5：浏览器端 JWT 改存 httpOnly Cookie（XSS 无法读取，token 不再
 * 落入 localStorage 被窃取/持久化外带）；API 客户端仍可用
 * Authorization: Bearer 头（JwtAuth 兼容两种来源）。
 *
 * Cookie 属性：
 * - httponly：禁止 JS 读取
 * - samesite=Lax：跨站 fetch/XHR 不携带，天然缓解 CSRF
 *   （跨站仅顶层 GET 导航会带，而写接口均为 fetch/XHR）
 * - secure：HTTPS 部署时自动启用
 * - path=/：管理端（/admin）与公开端（/api）共享登录态
 */
class AuthCookie
{
    /** Cookie 名（JwtAuth / 公开提交接口均按此名读取） */
    public const NAME = 'xfrp_token';

    /**
     * 在响应上设置登录 Cookie
     *
     * @param Response $response 响应对象（链式返回新对象）
     * @param string   $token    JWT
     * @param int      $ttl      有效期（秒）
     */
    public static function set(Response $response, string $token, int $ttl): Response
    {
        return $response->cookie(self::NAME, $token, [
            'expire'   => max(60, $ttl),
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => self::isSsl(),
        ]);
    }

    /**
     * 在响应上清除登录 Cookie（登出 / 改密 / 解绑 2FA 强制重登时调用）
     */
    public static function clear(Response $response): Response
    {
        return $response->cookie(self::NAME, '', [
            'expire'   => -3600,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
            'secure'   => self::isSsl(),
        ]);
    }

    /**
     * 当前请求是否 HTTPS（决定 Secure 属性）
     */
    protected static function isSsl(): bool
    {
        $request = request();
        return $request && method_exists($request, 'isSsl') && $request->isSsl();
    }
}
