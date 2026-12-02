<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\Node as NodeModel;
use app\common\model\PublicNode as PublicNodeModel;
use think\facade\Db;

/**
 * Dashboard Token 自动刷新服务
 *
 * 职责：
 *  - 生成 32 位随机 Token（大小写英文 + 数字，CSPRNG 安全随机）
 *  - 批量扫描启用自动刷新的节点（自营 xfrp_nodes + 公共 xfrp_public_nodes），
 *    对到期节点生成新 Token 并更新 DB
 *  - 不触发 config_version 变更（Token 走心跳通道下发，独立于 config-pull）
 *  - 不写入 frps.toml 配置文件（Token 仅存 DB + frps 内存）
 *
 * 下发链路（自营节点）：
 *   本服务刷新 DB → frps 下次心跳 → 后端响应携带新 dashboard_token
 *   → frps 检测变化 → HTTPAuthMiddleware.UpdateToken() 内存热加载
 *
 * 公共节点（xfrp_public_nodes）：
 *   仅刷新 DB，新 Token 通过前台节点目录 / API 对外发布
 *
 * 供 xfrp:token-refresh 命令、异步任务、管理接口共用。
 */
class TokenRefreshService
{
    /**
     * 字符集：0-9 a-z A-Z（62 个字符）
     */
    protected const TOKEN_CHARS = '0123456789abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ';

    /**
     * 生成随机 Dashboard Token
     * @param int $length Token 长度，默认 32
     * @return string 随机 Token（大小写英文 + 数字）
     */
    public static function generateToken(int $length = 32): string
    {
        $chars   = self::TOKEN_CHARS;
        $charLen = strlen($chars);
        $bytes   = random_bytes($length);
        $result  = '';
        for ($i = 0; $i < $length; $i++) {
            $result .= $chars[ord($bytes[$i]) % $charLen];
        }
        return $result;
    }

    /**
     * 批量刷新到期节点
     *
     * 整个查询 + 刷新流程在单个事务内完成，查询使用 lock(true)
     * (SELECT ... FOR UPDATE) 对启用自动刷新的节点加行锁，防止
     * cron 入队任务与 --now 同步执行（或多 worker 消费者）并发选中
     * 同一批节点而各自生成不同 Token、最终 last-writer-wins 覆盖。
     * @param bool $onlyDue 仅刷新到期节点（token_refresh_hours>0 且距上次刷新已过间隔）
     * @return array {total, refreshed, skipped, items}
     */
    public function refreshDueNodes(bool $onlyDue = true, ?callable $onProgress = null): array
    {
        $now = time();

        return Db::transaction(function () use ($now, $onlyDue, $onProgress) {
            // lock(true) 在事务内对选中行加 FOR UPDATE，并发进程会阻塞
            // 直到当前事务提交，从而避免重复刷新同一节点。
            $nodes = NodeModel::where('token_refresh_hours', '>', 0)
                ->lock(true)
                ->order('id', 'asc')
                ->select();

            $summary = [
                'total'     => count($nodes),
                'refreshed' => 0,
                'skipped'   => 0,
                'items'     => [],
            ];

            foreach ($nodes as $node) {
                $hours  = (int) $node->token_refresh_hours;
                $lastAt = $node->token_refreshed_at;

                // 到期判断：onlyDue=true 时跳过未到期节点
                if ($onlyDue && !empty($lastAt)) {
                    $lastTs = strtotime((string) $lastAt);
                    if ($lastTs !== false && ($now - $lastTs) < $hours * 3600) {
                        $summary['skipped']++;
                        continue;
                    }
                }

                $item = $this->refreshNode($node);

                $summary['refreshed']++;
                $summary['items'][] = $item;

                if ($onProgress !== null) {
                    $onProgress($summary, $item);
                }
            }

            return $summary;
        });
    }

    /**
     * 单节点刷新（生成新 Token + 更新 DB）
     * 不触碰 config_version（Token 走心跳通道下发，独立于 config-pull）
     *
     * 在事务内对节点行加 FOR UPDATE 锁后重新读取，确保并发调用
     * （如手动刷新与 cron 自动刷新同时命中同一节点）串行执行，
     * 不会出现两个进程各自生成不同 Token 并互相覆盖。
     * @return array {id, name, old_token_len, new_token_len, refreshed_at}
     */
    public function refreshNode(NodeModel $node): array
    {
        return Db::transaction(function () use ($node) {
            // 重新加锁读取，拿到事务内最新状态，避免传入的 $node
            // 是过期快照导致 old_token_len 等信息不准确。
            $locked = NodeModel::where('id', $node->id)->lock(true)->find();
            if (!$locked) {
                throw new \RuntimeException('节点不存在，无法刷新 Token');
            }

            $newToken = self::generateToken(32);
            $now      = date('Y-m-d H:i:s');
            $oldLen   = strlen((string) ($locked->dashboard_token ?? ''));

            $locked->save([
                'dashboard_token'    => $newToken,
                'token_refreshed_at' => $now,
            ]);

            return [
                'id'            => (int) $locked->id,
                'name'          => (string) $locked->name,
                'old_token_len' => $oldLen,
                'new_token_len' => strlen($newToken),
                'refreshed_at'  => $now,
            ];
        });
    }

    /**
     * 批量刷新到期公共节点（仅 xfrp 类型且启用自动刷新）
     *
     * 与 refreshDueNodes 相同的事务 + lock(true) 防并发策略。
     * 新 Token 通过前台节点目录 / API 对外发布。
     * @param bool $onlyDue 仅刷新到期节点（token_refresh_hours>0 且距上次刷新已过间隔）
     * @return array {total, refreshed, skipped, items}
     */
    public function refreshDuePublicNodes(bool $onlyDue = true, ?callable $onProgress = null): array
    {
        $now = time();

        return Db::transaction(function () use ($now, $onlyDue, $onProgress) {
            $nodes = PublicNodeModel::where('token_refresh_hours', '>', 0)
                ->where('frp_type', 'xfrp')
                ->lock(true)
                ->order('id', 'asc')
                ->select();

            $summary = [
                'total'     => count($nodes),
                'refreshed' => 0,
                'skipped'   => 0,
                'items'     => [],
            ];

            foreach ($nodes as $node) {
                $hours  = (int) $node->token_refresh_hours;
                $lastAt = $node->token_refreshed_at;

                // 到期判断：onlyDue=true 时跳过未到期节点
                if ($onlyDue && !empty($lastAt)) {
                    $lastTs = strtotime((string) $lastAt);
                    if ($lastTs !== false && ($now - $lastTs) < $hours * 3600) {
                        $summary['skipped']++;
                        continue;
                    }
                }

                $item = $this->refreshPublicNode($node);

                $summary['refreshed']++;
                $summary['items'][] = $item;

                if ($onProgress !== null) {
                    $onProgress($summary, $item);
                }
            }

            return $summary;
        });
    }

    /**
     * 单个公共节点刷新（生成新 Token + 更新 DB）
     * 与 refreshNode 相同的 FOR UPDATE 锁策略，防止并发覆盖。
     * @return array {id, name, old_token_len, new_token_len, refreshed_at}
     */
    public function refreshPublicNode(PublicNodeModel $node): array
    {
        return Db::transaction(function () use ($node) {
            $locked = PublicNodeModel::where('id', $node->id)->lock(true)->find();
            if (!$locked) {
                throw new \RuntimeException('节点不存在，无法刷新 Token');
            }

            $newToken = self::generateToken(32);
            $now      = date('Y-m-d H:i:s');
            $oldLen   = strlen((string) ($locked->dashboard_token ?? ''));

            $locked->save([
                'dashboard_token'    => $newToken,
                'token_refreshed_at' => $now,
            ]);

            return [
                'id'            => (int) $locked->id,
                'name'          => (string) $locked->name,
                'old_token_len' => $oldLen,
                'new_token_len' => strlen($newToken),
                'refreshed_at'  => $now,
            ];
        });
    }
}
