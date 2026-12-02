<?php
declare(strict_types=1);

namespace app\common\service;

/**
 * Admin Secret 回退管理
 *
 * 双 Token 模型下，旧节点未设置独立 admin_secret 时会用 node_token
 * 回退签名（与心跳密钥同源，等于退回单 Token 模型）。为推动迁移，
 * 系统设置 admin_secret_fallback_deadline 可设定过渡期截止时间：
 * 截止后回退被拒绝，强制管理员为节点补设独立 admin_secret。
 */
class AdminSecretFallback
{
    /**
     * 节点是否允许回退到 node_token 签名
     *
     * 判定顺序：
     * 1. 未设截止时间（空）→ 允许（默认行为，兼容现状）
     * 2. 已过截止时间 → 拒绝
     *
     * @param string $nodeHasAdminSecret 节点是否已设置独立 admin_secret
     *                                   （已设置的节点不涉及回退，恒为 true）
     */
    public static function allowed(): bool
    {
        $deadline = trim((string) (new SettingService())->get('admin_secret_fallback_deadline'));
        if ($deadline === '') {
            return true;
        }
        return time() < strtotime($deadline);
    }

    /**
     * 构造拒绝回退时的统一错误信息
     */
    public static function blockedMessage(): string
    {
        $deadline = trim((string) (new SettingService())->get('admin_secret_fallback_deadline'));
        return '节点未设置独立 Admin Secret（admin_secret），回退到 node_token 签名已被禁用'
            . '（过渡期已于 ' . $deadline . ' 截止）。请先在节点编辑页设置 admin_secret 并重新安装后再操作。';
    }
}
