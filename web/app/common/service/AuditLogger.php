<?php
declare(strict_types=1);

namespace app\common\service;

use think\facade\Log;
use think\facade\Request;

/**
 * 审计日志服务
 * 记录敏感操作到 xfrp_audit_logs 表
 * 自动从请求中获取客户端 IP、User-Agent，从 JWT payload 中获取操作者信息
 * 写入失败不影响主流程，仅记录到 think log
 */
class AuditLogger
{
    /**
     * 记录审计日志
     * @param string $category 类别：auth/node/config/public_node/user/system
     * @param string $action   操作：login/logout/create/update/delete/deploy/approve/reject
     * @param array  $context  上下文：user_id/user_name/target_type/target_id/description/detail/status/error_message
     * @return void
     */
    public static function log(string $category, string $action, array $context = []): void
    {
        try {
            // 操作者：优先使用 context，其次从 JWT payload 获取
            $userId   = $context['user_id'] ?? null;
            $userName = $context['user_name'] ?? '';
            if ($userId === null && $userName === '') {
                $payload = self::getCurrentPayload();
                if ($payload !== null) {
                    $userId   = $payload->user_id ?? $payload->sub ?? null;
                    $userName = $payload->username ?? ($payload->user_name ?? '');
                }
            }

            // 客户端信息
            $clientIp  = '';
            $userAgent = '';
            try {
                $clientIp  = (string) Request::ip();
                $userAgent = (string) Request::server('HTTP_USER_AGENT', '');
            } catch (\Throwable $e) {
                // 非HTTP上下文（如CLI）下忽略
            }

            $detail = '';
            if (isset($context['detail'])) {
                $detail = is_string($context['detail'])
                    ? $context['detail']
                    : json_encode($context['detail'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }

            \app\common\model\AuditLog::record([
                'user_id'      => $userId,
                'user_name'    => $userName,
                'category'     => $category,
                'action'       => $action,
                'target_type'  => $context['target_type'] ?? '',
                'target_id'    => (string) ($context['target_id'] ?? ''),
                'description'  => $context['description'] ?? '',
                'detail'       => $detail,
                'client_ip'    => $clientIp,
                'user_agent'   => $userAgent,
                'status'       => $context['status'] ?? 'success',
                'error_message' => $context['error_message'] ?? '',
            ]);
        } catch (\Throwable $e) {
            // 日志写入失败不影响主流程
            Log::error('审计日志写入失败：' . $e->getMessage());
        }
    }

    /**
     * 记录登录成功
     * @param array|object $user 用户模型
     * @return void
     */
    public static function loginSuccess($user): void
    {
        $userId   = self::pluck($user, 'id');
        $userName = self::pluck($user, 'username');
        self::log('auth', 'login', [
            'user_id'     => $userId,
            'user_name'   => $userName,
            'target_type' => 'user',
            'target_id'   => (string) ($userId ?? ''),
            'description' => '用户登录成功：' . $userName,
            'status'      => 'success',
        ]);
    }

    /**
     * 记录登录失败
     * @param string $username 尝试登录的用户名
     * @param string $reason   失败原因
     * @return void
     */
    public static function loginFailed(string $username, string $reason = '用户名或密码错误'): void
    {
        self::log('auth', 'login', [
            'user_name'     => $username,
            'target_type'   => 'user',
            'target_id'     => '',
            'description'   => '用户登录失败：' . $username,
            'status'        => 'failed',
            'error_message' => $reason,
        ]);
    }

    /**
     * 从当前请求的 JWT 中解析 payload
     * @return object|null
     */
    private static function getCurrentPayload(): ?object
    {
        $token = self::extractBearerToken();
        if ($token === null) {
            return null;
        }
        try {
            return (new JwtService())->getPayload($token);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 从 Authorization 头提取 Bearer token
     * @return string|null
     */
    private static function extractBearerToken(): ?string
    {
        $header = '';
        try {
            $header = (string) Request::header('authorization', '');
        } catch (\Throwable $e) {
            return null;
        }
        if ($header === '') {
            return null;
        }
        if (stripos($header, 'Bearer ') === 0) {
            return trim(substr($header, 7));
        }
        return null;
    }

    /**
     * 从数组或对象中取属性值
     * @param array|object $obj
     * @param string       $key
     * @return mixed
     */
    private static function pluck($obj, string $key)
    {
        if (is_array($obj)) {
            return $obj[$key] ?? null;
        }
        if (is_object($obj)) {
            return $obj->{$key} ?? ($obj instanceof \ArrayAccess && isset($obj[$key]) ? $obj[$key] : null);
        }
        return null;
    }
}
