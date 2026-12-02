<?php
// +----------------------------------------------------------------------
// | XFrp 自定义路由（PHP 内置服务器用）
// +----------------------------------------------------------------------
// | 解决前端 SPA 与后端 API 共享 URL 路径的问题：
// |   /admin/users  浏览器导航 -> 返回 admin/index.html（SPA）
// |   /admin/users  API 请求（带 Authorization 或 POST/PUT/DELETE）-> ThinkPHP
// |   /             浏览器导航 -> 返回 index.html（前台公开页 SPA）
// |   /api/*        始终 -> ThinkPHP
// +----------------------------------------------------------------------

$uri    = $_SERVER['REQUEST_URI'] ?? '';
$path   = parse_url($uri, PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

// ------------------------------------------------------------------
// 1. 实际存在的 .php 文件 -> 交给 PHP 内置服务器直接执行
//    例如 /install.php 安装向导
// ------------------------------------------------------------------
if (str_ends_with($path, '.php')) {
    $fullPath = __DIR__ . $path;
    if (is_file($fullPath)) {
        return false; // PHP 内置服务器执行 .php 文件
    }
}

// ------------------------------------------------------------------
// 2. /api/ 下的所有请求 -> ThinkPHP
// ------------------------------------------------------------------
if (str_starts_with($path, '/api/')) {
    forwardToThinkPHP($path);
    return;
}

// ------------------------------------------------------------------
// 3. 静态资源直接返回
// ------------------------------------------------------------------
// /admin/static/ 管理后台静态资源
// /static/       前台公开页静态资源
// /favicon.ico, /robots.txt
if (str_starts_with($path, '/admin/static/') ||
    str_starts_with($path, '/static/') ||
    $path === '/favicon.ico' ||
    $path === '/robots.txt') {
    $fullPath = __DIR__ . $path;
    if (is_file($fullPath)) {
        return false; // PHP 内置服务器直接返回静态文件
    }
}

// ------------------------------------------------------------------
// 4. /admin 下的请求 -> 区分 SPA HTML 和 API JSON
// ------------------------------------------------------------------
if (str_starts_with($path, '/admin')) {
    $hasAuth        = !empty($_SERVER['HTTP_AUTHORIZATION']);
    $hasContentType = isset($_SERVER['CONTENT_TYPE'])
        && str_contains($_SERVER['CONTENT_TYPE'], 'application/json');
    $hasAccept      = isset($_SERVER['HTTP_ACCEPT'])
        && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json');
    $isApiMethod    = in_array($method, ['POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS'], true);

    if ($hasAuth || $hasContentType || $hasAccept || $isApiMethod) {
        // API 请求 -> ThinkPHP
        forwardToThinkPHP($path);
        return;
    }

    // SPA HTML 请求 -> 返回 admin/index.html
    $adminIndex = __DIR__ . '/admin/index.html';
    if (is_file($adminIndex)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($adminIndex);
        return;
    }
}

// ------------------------------------------------------------------
// 5. 根目录下实际存在的静态文件（如 /install.sh）直接返回
//    与 .htaccess 的 !-f 条件保持一致，避免 SPA fallback 吞掉真实文件
// ------------------------------------------------------------------
if ($method === 'GET' && $path !== '/' && !str_contains($path, '..')) {
    $fullPath = __DIR__ . $path;
    if (is_file($fullPath)) {
        return false; // PHP 内置服务器直接返回静态文件
    }
}

// ------------------------------------------------------------------
// 6. 前台公开页 SPA 路由 -> 返回 index.html
//    前端路由：/、/nodes/:id、/submit
//    其余 GET 请求（非 /api/、非 /admin、非真实文件）都返回 index.html
// ------------------------------------------------------------------
if ($method === 'GET') {
    $indexFile = __DIR__ . '/index.html';
    if (is_file($indexFile)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($indexFile);
        return;
    }
}

// ------------------------------------------------------------------
// 7. 其他请求 -> ThinkPHP
// ------------------------------------------------------------------
forwardToThinkPHP($path);

/**
 * 转发请求到 ThinkPHP 入口文件
 */
function forwardToThinkPHP(string $path): void
{
    $_SERVER['SCRIPT_NAME']     = '/index.php';
    $_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';
    $_SERVER['PATH_INFO']       = $path;
    require __DIR__ . '/index.php';
}
