<?php
// +----------------------------------------------------------------------
// | XFrp 管理后台 - 应用中间件
// +----------------------------------------------------------------------
// 执行顺序：跨域 -> JSON Body 解析 -> JWT 鉴权 -> 写接口速率限制
// +----------------------------------------------------------------------

return [
    \app\admin\middleware\Cors::class,
    \app\admin\middleware\JsonBody::class,
    \app\admin\middleware\JwtAuth::class,
    \app\admin\middleware\AdminRateLimit::class,
];
