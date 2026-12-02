<?php
// +----------------------------------------------------------------------
// | XFrp api 节点 Token 鉴权中间件
// +----------------------------------------------------------------------

namespace app\api\middleware;

use Closure;
use think\Request;
use think\Response;
use app\common\model\Node;
use app\common\model\PublicNode as PublicNodeModel;
use app\common\service\Encryptor;

/**
 * 节点 Token 鉴权中间件
 *
 * 支持两种鉴权方式：
 * 1. 私有节点（xfrp_nodes）：
 *    - header X-Node-Token 读取 token
 *    - header X-Node-Id 或 query node_id 读取节点 ID
 *    - 查 xfrp_nodes 表，解密 node_token_encrypted 比对
 * 2. 公共节点（xfrp_public_nodes）：
 *    - header X-Public-Node-Token 读取 token
 *    - header X-Public-Node-Id 或 query public_node_id 读取节点 ID
 *    - 查 xfrp_public_nodes 表，解密 node_token 比对
 *
 * 鉴权通过后将节点对象注入到 $request->currentNode，供控制器读取
 */
class NodeTokenAuth
{
    public function handle(Request $request, Closure $next): Response
    {
        $nodeToken = (string) $request->header('x-node-token', '');

        // 1. 私有节点鉴权
        if ($nodeToken !== '') {
            $node = $this->authenticatePrivateNode($request, $nodeToken);
            if ($node === null) {
                return error('节点鉴权失败：token 无效', 401, null, 401);
            }
            $request->currentNode = $node;
            return $next($request);
        }

        // 2. 公共节点鉴权
        $publicToken = (string) $request->header('x-public-node-token', '');
        if ($publicToken !== '') {
            $publicNode = $this->authenticatePublicNode($request, $publicToken);
            if ($publicNode === null) {
                return error('公共节点鉴权失败：token 无效', 401, null, 401);
            }
            $request->currentNode = $publicNode;
            return $next($request);
        }

        // 未提供任何鉴权信息
        return error('缺少节点鉴权信息', 401, null, 401);
    }

    /**
     * 私有节点鉴权：查 xfrp_nodes 并解密 token 比对
     */
    protected function authenticatePrivateNode(Request $request, string $token): ?Node
    {
        $nodeId = $this->resolveNodeId($request);
        if ($nodeId <= 0) {
            return null;
        }

        $node = Node::find($nodeId);
        if (!$node) {
            return null;
        }

        $cipher = (string) ($node->node_token_encrypted ?? '');
        if ($cipher === '') {
            return null;
        }

        try {
            $decrypted = Encryptor::instance()->decrypt($cipher);
        } catch (\Throwable $e) {
            return null;
        }

        // 定长字符串安全比对，避免时序攻击
        if (!hash_equals($decrypted, $token)) {
            return null;
        }

        return $node;
    }

    /**
     * 公共节点鉴权：查 xfrp_public_nodes，解密 node_token 后比对
     */
    protected function authenticatePublicNode(Request $request, string $token): ?PublicNodeModel
    {
        $nodeId = $this->resolvePublicNodeId($request);
        if ($nodeId <= 0) {
            return null;
        }

        $node = PublicNodeModel::find($nodeId);
        if (!$node) {
            return null;
        }

        // node_token 已加密存储，需先解密再比对（心跳鉴权令牌，
        // 与 frpc 连接认证字段 token 语义不同，勿混淆）
        $cipher = (string) ($node->node_token ?? '');
        if ($cipher === '') {
            return null;
        }

        try {
            $decrypted = Encryptor::instance()->decrypt($cipher);
        } catch (\Throwable $e) {
            return null;
        }

        // 定长字符串安全比对，避免时序攻击
        if (!hash_equals($decrypted, $token)) {
            return null;
        }

        return $node;
    }

    /**
     * 解析私有节点 ID：header X-Node-Id 优先，其次 query node_id
     */
    protected function resolveNodeId(Request $request): int
    {
        $raw = $request->header('x-node-id');
        if ($raw === null || $raw === '') {
            $raw = $request->get('node_id');
        }
        $id = (int) $raw;
        return $id > 0 ? $id : 0;
    }

    /**
     * 解析公共节点 ID：header X-Public-Node-Id 优先，其次 query public_node_id
     */
    protected function resolvePublicNodeId(Request $request): int
    {
        $raw = $request->header('x-public-node-id');
        if ($raw === null || $raw === '') {
            $raw = $request->get('public_node_id');
        }
        $id = (int) $raw;
        return $id > 0 ? $id : 0;
    }
}
