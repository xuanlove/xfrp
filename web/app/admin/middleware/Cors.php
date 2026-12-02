<?php
declare(strict_types=1);

namespace app\admin\middleware;

use Closure;
use think\Request;
use think\Response;

/**
 * 跨域中间件
 * 允许前端 SPA 跨域调用管理后台 API
 */
class Cors
{
    /**
     * 跨域响应头
     */
    protected array $headers = [
        'Access-Control-Allow-Methods' => 'GET,POST,PUT,DELETE,OPTIONS',
        'Access-Control-Allow-Headers' => 'Content-Type,Authorization,X-Requested-With',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $headers = $this->buildCorsHeaders($request);

        // 预检请求直接返回 204（无 body）
        if (strtoupper($request->method()) === 'OPTIONS') {
            return Response::create('', 'html', 204)->header($headers);
        }

        return $next($request)->header($headers);
    }

    /**
     * 根据请求 Origin 与白名单配置构建 CORS 响应头
     * 白名单来源 .env 的 CORS_ALLOW_ORIGINS（逗号分隔）
     * 未配置白名单时默认允许所有（开发模式兼容）
     */
    protected function buildCorsHeaders(Request $request): array
    {
        $headers = $this->headers;

        $origin = (string) $request->header('origin', '');
        $allowedOrigins = array_filter(explode(',', (string) env('CORS_ALLOW_ORIGINS', '')));

        if (!empty($allowedOrigins)) {
            if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
                $headers['Access-Control-Allow-Origin'] = $origin;
                $headers['Access-Control-Allow-Credentials'] = 'true';
            }
        } else {
            // 未配置白名单时默认允许所有（开发模式兼容）
            $headers['Access-Control-Allow-Origin'] = '*';
        }

        return $headers;
    }
}
