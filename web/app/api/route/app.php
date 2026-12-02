<?php
// +----------------------------------------------------------------------
// | XFrp api 应用路由
// | 多应用模式下路径自动带 /api/ 前缀，此处按相对路径定义
// +----------------------------------------------------------------------
use think\facade\Route;
use app\api\middleware\NodeTokenAuth;

// ------------------------------------------------------------------
// 公开认证接口（无需登录，供前台登录页/注册页使用）
// ------------------------------------------------------------------
Route::group('auth', function () {
    // GET  /api/auth/captcha   生成图形验证码
    Route::get('captcha', 'Auth/captcha');
    // GET  /api/auth/settings  公开系统设置（注册模式/验证码开关/2FA 开关）
    Route::get('settings', 'Auth/settings');
    // POST /api/auth/register  用户注册（按 register_mode 开关）
    Route::post('register', 'Auth/register');
});

// ------------------------------------------------------------------
// 公共节点（前台公开访问，无需鉴权）
// ------------------------------------------------------------------
Route::group('public', function () {
    // GET  /api/public/nodes         前台列表（仅 approved+visible，脱敏）
    Route::get('nodes', 'PublicNode/list')->completeMatch(true);
    // GET  /api/public/nodes/featured 后台节点管理中标记公开显示的精选节点（脱敏）
    Route::get('nodes/featured', 'PublicNode/featured');
    // GET  /api/public/nodes/:id     单条详情（脱敏）
    Route::get('nodes/:id', 'PublicNode/detail')->pattern(['id' => '\d+']);
    // POST /api/public/nodes/submit  社区提交公共节点（无需登录）
    Route::post('nodes/submit', 'PublicNode/submit');
});

// ------------------------------------------------------------------
// frps 节点上报（需 NodeToken 鉴权）
// ------------------------------------------------------------------
Route::group('nodes', function () {
    // POST /api/nodes/register      frps 启动注册
    Route::post('register', 'NodeReport/register');
    // POST /api/nodes/heartbeat     周期心跳上报
    Route::post('heartbeat', 'NodeReport/heartbeat');
    // GET  /api/nodes/config-pull   frps 拉取最新服务端配置（版本落后时触发）
    Route::get('config-pull', 'NodeReport/configPull');
    Route::get('check-dashboard', 'NodeReport/checkDashboard');
    // POST /api/nodes/offline       frps 卸载/停止前上报下线
    Route::post('offline', 'NodeReport/offline');
})->middleware(NodeTokenAuth::class);

// ------------------------------------------------------------------
// frpc 拉取节点配置（鉴权在控制器内处理：NodeToken 或公开节点放行）
// ------------------------------------------------------------------
// GET /api/nodes/:id/frpc-config   frpc 拉取 common 段配置
Route::get('nodes/:id/frpc-config', 'FrpcConfig/fetch')->pattern(['id' => '\d+']);
