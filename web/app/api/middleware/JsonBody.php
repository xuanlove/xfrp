<?php
// +----------------------------------------------------------------------
// | XFrp api JSON Body 解析中间件
// +----------------------------------------------------------------------

namespace app\api\middleware;

use Closure;
use think\Request;
use think\Response;

/**
 * JSON 请求体解析中间件
 * 确保 application/json 请求体被解析为可被 param()/post() 读取的数组
 * （ThinkPHP 框架本身已具备解析能力，此处显式调用 withInput 兜底，
 *  覆盖部分 SAPI 下 contentType 识别不准或 $_POST 被异常填充的场景）
 */
class JsonBody
{
    public function handle(Request $request, Closure $next): Response
    {
        $contentType = strtolower((string) $request->contentType());

        if (str_contains($contentType, 'json')) {
            $content = $request->getContent();
            if (is_string($content) && $content !== '') {
                $data = json_decode($content, true);
                // 仅在解析为有效数组时回填，避免覆盖框架已有解析结果
                if (is_array($data)) {
                    $request->withInput($content);
                }
            }
        }

        return $next($request);
    }
}
