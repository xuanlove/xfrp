<?php
// +----------------------------------------------------------------------
// | XFrp api frpc 拉取节点配置接口
// +----------------------------------------------------------------------

namespace app\api\controller;

use app\BaseController;
use app\common\model\Node;
use app\common\service\AuditLogger;
use app\common\service\ConfigCompiler;
use app\common\service\ConfigDeployment;
use app\common\service\Encryptor;

/**
 * frpc 拉取节点配置
 * GET /api/nodes/:id/frpc-config
 *
 * 鉴权策略（在控制器内处理）：
 *  - 优先校验 X-Node-Token（私有节点，需匹配 node_token_encrypted）
 *  - 若 tag=official，允许无 token 访问
 *  - 若 tag=public 且 is_public=1，允许无 token 访问
 *  - 其他情况返回 401（默认拒绝）
 *
 * token 安全：默认返回占位符 [PROTECTED]；
 * 仅当 ?include_token=true 且提供有效 X-Node-Token 时才返回真实 auth.token
 */
class FrpcConfig extends BaseController
{
    /**
     * 拉取 frpc common 段配置
     */
    public function fetch(int $id)
    {
        $request = $this->request;

        $node = Node::find($id);
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        // 鉴权：先校验 token，再判断是否公开节点放行
        $tokenValid = $this->validateNodeToken($node, (string) $request->header('x-node-token', ''));

        if (!$tokenValid) {
            if (!$this->isOpenNode($node)) {
                return error('未授权访问该节点配置', 401, null, 401);
            }
        }

        $serverConfig = ConfigDeployment::publishedConfig($node)['config'];
        if ($serverConfig === []) {
            $serverConfig = ConfigCompiler::defaultServerConfig();
        }

        // 是否返回真实 token：必须提供有效 token 且显式请求 include_token=true
        $includeToken = $tokenValid && ($request->get('include_token') === 'true');

        $compiler = new ConfigCompiler();
        $configJson = $compiler->frpcCommonFromServer($serverConfig, [
            'include_token' => $includeToken,
            'server_addr'   => $node->server_addr,
            'server_port'   => $node->server_port,
        ]);

        // B1 衍生防护：若节点存储的 auth.token 已被脱敏占位符污染
        // （'******'），下发该值会导致 frpc 使用错误 token 无法连接，
        // 此时明确报错而非静默下发。
        if ($includeToken && ($configJson['auth']['token'] ?? '') === '******') {
            return error('节点认证 token 异常（配置中存储了脱敏占位符），请联系管理员重新配置节点', 500, null, 500);
        }

        // 输出格式：toml（默认）或 json
        $format = strtolower((string) $request->get('format', 'toml'));
        if ($format === 'json') {
            $content = json_encode($configJson, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } else {
            $format  = 'toml';
            $content = $compiler->jsonToToml($configJson);
        }

        // 拉取含 token 的配置属于敏感操作，记录审计日志
        if ($includeToken) {
            AuditLogger::log('config', 'fetch', [
                'category'     => 'config',
                'action'       => 'fetch_frpc_config',
                'target_type'  => 'node',
                'target_id'    => (string) $node->id,
                'description'  => 'frpc 拉取节点配置（含 token）',
                'detail'       => ['node_id' => $node->id, 'include_token' => true],
                'client_ip'    => $this->request->ip(),
            ]);
        }

        return success([
            'format'      => $format,
            'content'     => $content,
            'config_json' => $configJson,
            'node'        => [
                'id'     => (int) $node->id,
                'name'   => (string) $node->name,
                'tag'    => (string) $node->tag,
                'region' => (string) ($node->region ?? ''),
            ],
        ]);
    }

    /**
     * 校验 X-Node-Token 是否匹配节点的 node_token_encrypted
     */
    protected function validateNodeToken(Node $node, string $token): bool
    {
        if ($token === '') {
            return false;
        }

        $cipher = (string) ($node->node_token_encrypted ?? '');
        if ($cipher === '') {
            return false;
        }

        try {
            $decrypted = Encryptor::instance()->decrypt($cipher);
        } catch (\Throwable $e) {
            return false;
        }

        return hash_equals($decrypted, $token);
    }

    /**
     * 判断节点是否为公开可访问节点（无需 token）
     * - tag=official：官方节点，配置公开
     * - tag=public 且 is_public=1：自建节点已明确公开
     *
     * 默认拒绝：未知标签、私有节点、未标记公开的节点一律返回 false。
     */
    protected function isOpenNode(Node $node): bool
    {
        $tag = (string) ($node->tag ?? '');
        if ($tag === 'official') {
            return true;
        }
        if ($tag === 'public') {
            return (int)($node->is_public ?? 0) === 1;
        }
        return false;
    }
}
