<?php
// +----------------------------------------------------------------------
// | XFrp 管理后台 - 路由定义
// +----------------------------------------------------------------------
// 多应用模式下，应用前缀 admin/ 由 think-multi-app 自动剥离，
// 此处路由路径不含 admin/ 前缀（外部访问 URL 形如 /admin/auth/login）
// +----------------------------------------------------------------------

use think\facade\Route;

// 认证（login / login/totp 在 JwtAuth 中间件白名单内，无需鉴权）
Route::post('auth/login', 'Auth/login')->completeMatch(true);
Route::post('auth/login/totp', 'Auth/loginTotp')->completeMatch(true);
Route::post('auth/logout', 'Auth/logout');
Route::get('auth/profile', 'Auth/profile');
Route::put('auth/password', 'Auth/changePassword');

// 2FA 绑定 / 解绑（需登录）
Route::get('auth/totp/setup', 'Auth/totpSetup');
Route::post('auth/totp/confirm', 'Auth/totpConfirm');
Route::post('auth/totp/disable', 'Auth/totpDisable');

// 用户管理（仅 superadmin/admin 可写）
Route::group('users', function () {
    Route::get('', 'User/index');
    Route::post('', 'User/create');
    Route::get(':id', 'User/read');
    Route::put(':id', 'User/update');
    Route::delete(':id', 'User/delete');
})->pattern(['id' => '\d+'])->completeMatch(true);

// 节点管理
Route::group('nodes', function () {
    Route::get('', 'Node/index');
    Route::post('', 'Node/create');
    // 静态路由优先于 :id，避免被动态变量吞掉
    Route::post('check-all', 'Node/checkAll');
    Route::get('uptime-summary', 'Node/uptimeSummary');
    Route::get(':id', 'Node/read');
    Route::put(':id', 'Node/update');
    Route::delete(':id', 'Node/delete');
    Route::post(':id/check', 'Node/check');
    Route::post(':id/refresh-token', 'Node/refreshToken');
    Route::get(':id/server-info', 'Node/serverInfo');
    Route::get(':id/clients', 'Node/clients');
    Route::get(':id/proxies', 'Node/proxies');
    Route::get(':id/stats', 'Node/stats');
    Route::get(':id/uptime', 'Node/uptime');

    // 节点配置管理
    Route::get(':id/config', 'NodeConfig/read');
    Route::put(':id/config', 'NodeConfig/update');
    Route::post(':id/config/validate', 'NodeConfig/validate');
    Route::post(':id/config/reload', 'NodeConfig/reload');
    Route::get(':id/config/history', 'NodeConfig/history');
    Route::get(':id/config/status', 'NodeConfig/status');
    Route::post(':id/config/rollback', 'NodeConfig/rollback');
})->pattern(['id' => '\d+'])->completeMatch(true);

Route::group('rollouts', function () {
    Route::get('', 'Rollout/index');
    Route::post('', 'Rollout/create');
    Route::post('groups', 'Rollout/group');
    Route::delete('groups/:id', 'Rollout/removeGroup');
    Route::get(':id', 'Rollout/read');
    Route::post(':id/actions', 'Rollout/act');
})->pattern(['id' => '\d+'])->completeMatch(true);

// 公共节点目录
Route::group('public-nodes', function () {
    Route::get('', 'PublicNode/index');
    Route::post('', 'PublicNode/create');
    // 静态路由优先于 :id，避免被动态变量吞掉
    Route::get('pending', 'PublicNode/pending');
    Route::post('ai-audit-batch', 'PublicNode/aiAuditBatch');
    Route::post('check-all', 'PublicNode/checkAll');
    Route::get(':id', 'PublicNode/read');
    Route::put(':id', 'PublicNode/update');
    Route::delete(':id', 'PublicNode/delete');
    Route::post(':id/revisions', 'PublicNode/revise');
    Route::post(':id/withdraw', 'PublicNode/withdraw');
    Route::post(':id/approve', 'PublicNode/approve');
    Route::post(':id/reject', 'PublicNode/reject');
    Route::post(':id/check', 'PublicNode/check');
    Route::post(':id/refresh-token', 'PublicNode/refreshToken');
    Route::post(':id/ai-audit', 'PublicNode/aiAudit');

    // 公共节点配置管理（与自营节点 NodeConfig 对齐）
    Route::get(':id/config', 'PublicNodeConfig/read');
    Route::put(':id/config', 'PublicNodeConfig/update');
    Route::post(':id/config/validate', 'PublicNodeConfig/validate');
    Route::post(':id/config/reload', 'PublicNodeConfig/reload');
    Route::get(':id/config/history', 'PublicNodeConfig/history');
    Route::get(':id/config/status', 'PublicNodeConfig/status');
    Route::post(':id/config/rollback', 'PublicNodeConfig/rollback');
})->pattern(['id' => '\d+'])->completeMatch(true);

// 邀请码管理（仅 superadmin/admin）
Route::group('invite-codes', function () {
    Route::get('', 'InviteCode/index');
    Route::post('batch', 'InviteCode/batch');
    Route::post('cleanup', 'InviteCode/cleanup');
    Route::delete(':id', 'InviteCode/delete');
})->pattern(['id' => '\d+'])->completeMatch(true);

// 系统设置（仅 superadmin）
Route::group('notifications', function () {
    Route::get('', 'Notification/index');
    Route::post('test', 'Notification/deliver');
    Route::post(':id/resend', 'Notification/deliver');
})->pattern(['id' => '\d+'])->completeMatch(true);

Route::group('settings', function () {
    Route::get('', 'Setting/index');
    Route::put('', 'Setting/update');
    Route::post('favicon', 'Setting/favicon');
    Route::delete('favicon', 'Setting/removeFavicon');
    Route::post('ai-test', 'Setting/aiTest');
})->completeMatch(true);

Route::get('operations', 'Job/operations')->completeMatch(true);

// 异步任务队列和受限单节点复查
Route::group('jobs', function () {
    Route::get('', 'Job/index');
    Route::get(':id', 'Job/read');
    Route::post(':id/recheck', 'Job/recheck');
})->pattern(['id' => '\d+'])->completeMatch(true);

// 审计日志
Route::get('audit-logs', 'AuditLog/index');
