<?php
// +----------------------------------------------------------------------
// | XFrp 管理后台 - 公共函数
// +----------------------------------------------------------------------

use think\Response;

/**
 * API 响应公共 HTTP 头：禁止缓存，避免 CDN/浏览器将 SPA HTML 缓存复用给 API 请求
 */
function apiHeaders(): array
{
    return [
        'Cache-Control' => 'no-store, no-cache, must-revalidate',
        'Pragma'        => 'no-cache',
        'Expires'       => '0',
    ];
}

/**
 * 统一成功响应
 */
function success($data = null, string $message = 'success', int $code = 0): Response
{
    return json([
        'code' => $code,
        'msg'  => $message,
        'data' => $data,
    ])->header(apiHeaders());
}

/**
 * 统一失败响应
 *
 * B4 修复：业务错误码若落在标准 HTTP 错误码区间（400-599）且未显式指定
 * HTTP 状态码时，自动映射为同值状态码，便于 HTTP 客户端（curl 等）感知
 * 失败，而非恒为 200。显式传入第 4 参数（httpStatus）的调用不受影响。
 */
function error(string $message = 'error', int $code = 1, $data = null, int $httpStatus = 200): Response
{
    if ($httpStatus === 200 && $code >= 400 && $code <= 599) {
        $httpStatus = $code;
    }
    return json([
        'code' => $code,
        'msg'  => $message,
        'data' => $data,
    ], $httpStatus)->header(apiHeaders());
}

/**
 * 分页响应
 */
function paginate($paginator, string $message = 'success'): Response
{
    return json([
        'code' => 0,
        'msg'  => $message,
        'data' => [
            'items'    => $paginator->items(),
            'total'    => $paginator->total(),
            'page'     => $paginator->currentPage(),
            'pageSize' => $paginator->listRows(),
        ],
    ])->header(apiHeaders());
}
