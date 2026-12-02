<?php
// +----------------------------------------------------------------------
// | XFrp api 应用中间件
// | 全局中间件：CORS 跨域 + JSON Body 解析
// | 鉴权（NodeTokenAuth）在路由组内按需挂载，不在此处全局注册
// +----------------------------------------------------------------------

return [
    \app\api\middleware\Cors::class,
    \app\api\middleware\JsonBody::class,
];
