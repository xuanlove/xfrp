<?php
// +----------------------------------------------------------------------
// | XFrp api 跨域中间件
// +----------------------------------------------------------------------

namespace app\api\middleware;

use Closure;
use think\Request;
use think\Response;

/**
 * 跨域资源共享（CORS）中间件
 * 处理浏览器预检请求并注入跨域响应头
 */
class Cors
{
    /**
     * 允许的自定义请求头（含 XFrp 节点鉴权头）
     */
    protected array $allowHeaders = [
        'Authorization',
        'Content-Type',
        'X-Requested-With',
        'X-Node-Token',
        'X-Node-Id',
        'X-Public-Node-Token',
        'X-Public-Node-Id',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        // 处理 OPTIONS 预检请求，直接返回空响应
        if (strtoupper($request->method()) === 'OPTIONS') {
            $response = Response::create('', 'json', 204);
        } else {
            $response = $next($request);
        }

        $origin = (string) $request->header('origin', '');
        $headers = [
            'Access-Control-Allow-Methods' => 'GET, POST, PUT, DELETE, PATCH, OPTIONS',
            'Access-Control-Allow-Headers' => implode(', ', $this->allowHeaders),
            'Access-Control-Max-Age'       => '86400',
        ];

        // 白名单来源 .env 的 CORS_ALLOW_ORIGINS（逗号分隔）
        $allowedOrigins = array_filter(explode(',', (string) env('CORS_ALLOW_ORIGINS', '')));

        if (!empty($allowedOrigins)) {
            // 配置了白名单：仅回显白名单中的 Origin
            if ($origin !== '' && in_array($origin, $allowedOrigins, true)) {
                $headers['Access-Control-Allow-Origin'] = $origin;
                $headers['Access-Control-Allow-Credentials'] = 'true';
            }
        } else {
            // 未配置白名单时默认允许所有（开发模式兼容）
            $headers['Access-Control-Allow-Origin'] = '*';
        }

        $response->header($headers);

        return $response;
    }
}
