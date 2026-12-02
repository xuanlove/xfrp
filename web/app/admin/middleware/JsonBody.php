<?php
declare(strict_types=1);

namespace app\admin\middleware;

use Closure;
use think\Request;
use think\Response;

/**
 * JSON 请求体解析中间件
 * 当 Content-Type 为 application/json 时，将 php://input 解析到 request->post
 * 不影响普通表单提交（application/x-www-form-urlencoded / multipart/form-data）
 */
class JsonBody
{
    public function handle(Request $request, Closure $next): Response
    {
        $contentType = $request->contentType();

        if ($contentType && stripos($contentType, 'application/json') !== false) {
            $raw = file_get_contents('php://input');
            if ($raw !== '' && $raw !== false) {
                $data = json_decode($raw, true);
                if (is_array($data)) {
                    // 合并到 POST 参数（JSON 请求下 $_POST 通常为空）
                    $request->withPost(array_merge($request->post() ?: [], $data));
                }
            }
        }

        return $next($request);
    }
}
