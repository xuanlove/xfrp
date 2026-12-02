<?php
declare(strict_types=1);

namespace app\admin\middleware;

use app\common\service\RateLimiter;
use Closure;
use think\Request;
use think\Response;

/**
 * Admin 写接口速率限制中间件
 * 对 POST/PUT/DELETE 请求按用户 ID + 方法维度限速，防止暴力枚举或滥用
 * 默认 60 次/分钟/用户/方法
 */
class AdminRateLimit
{
    /** 每窗口期最大请求数 */
    protected int $maxAttempts = 60;

    /** 窗口期（秒） */
    protected int $windowSeconds = 60;

    /** 需要限速的 HTTP 方法 */
    protected array $rateLimitedMethods = ['POST', 'PUT', 'DELETE', 'PATCH'];

    public function handle(Request $request, Closure $next): Response
    {
        // OPTIONS 预检放行
        if (strtoupper($request->method()) === 'OPTIONS') {
            return $next($request);
        }

        // 仅对写接口限速
        $method = strtoupper($request->method());
        if (!in_array($method, $this->rateLimitedMethods, true)) {
            return $next($request);
        }

        // 未登录用户（如登录接口）按 IP 维度限速
        $userId = 0;
        if (isset($request->currentUser) && $request->currentUser) {
            $userId = (int) $request->currentUser->id;
        }
        $key = $userId > 0
            ? 'admin_write_u' . $userId . '_' . $method
            : 'admin_write_ip' . md5((string) $request->ip()) . '_' . $method;

        if (!RateLimiter::allow($key, $this->maxAttempts, $this->windowSeconds)) {
            $wait = RateLimiter::retryAfter($key, $this->windowSeconds);
            return error(
                "操作过于频繁，请 {$wait} 秒后再试",
                429,
                ['retry_after' => $wait],
                429
            );
        }

        return $next($request);
    }
}
