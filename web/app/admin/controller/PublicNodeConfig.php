<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\PublicNode as PublicNodeModel;
use app\common\model\PublicNodeConfig as PublicNodeConfigModel;
use app\common\service\AdminSecretFallback;
use app\common\service\AuditLogger;
use app\common\service\ConfigCompiler;
use app\common\service\ConfigDeployment;
use app\common\service\Encryptor;
use app\common\service\FrpsApiClient;
use think\Response;

/**
 * 公共节点配置管理控制器
 * 配置读取、下发（带白名单校验与版本历史）、校验、重载、回滚
 * 与自营节点 NodeConfig 功能对齐，仅数据源为公共节点（xfrp_public_nodes）
 */
class PublicNodeConfig extends BaseController
{
    /**
     * 读取节点当前配置
     * GET /admin/public-nodes/:id/config
     */
    public function read(): Response
    {
        $user = $this->request->currentUser;
        if (!$user) {
            return error('未登录', 401, null, 401);
        }

        $node = $this->loadNode();
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        // 配置含 auth.token 明文凭据，仅管理员或节点提交者可读
        // （与自营节点 canManageNodes 收紧策略一致，防任意登录用户越权读取凭据）
        if (!$this->canAccessNode($node)) {
            return error('无权访问该节点', 403, null, 403);
        }

        // 与自营节点一致：auth.token 明文显示，方便管理端维护与校验
        $config = ConfigDeployment::publishedConfig($node)['config'];
        if (!is_array($config)) {
            $config = [];
        }

        return success([
            'config'         => $config,
            'config_version' => (int) $node->config_version,
        ]);
    }

    public function status(): Response
    {
        $node = $this->loadNode();
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }
        if (!$this->canAccessNode($node)) {
            return error('无权访问该节点', 403, null, 403);
        }

        return success(ConfigDeployment::status($node));
    }

    /**
     * 下发新配置
     * PUT /admin/public-nodes/:id/config
     * body: {config: {...}} 或 {config_toml: "..."}
     */
    public function update(): Response
    {
        $node = $this->loadNode();
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        if (!$this->canAccessNode($node)) {
            return error('权限不足', 403, null, 403);
        }

        $baseVersion = $this->request->post('base_version');
        if ($baseVersion !== null) {
            if ((!is_int($baseVersion) && !is_string($baseVersion))
                || ($baseVersion = filter_var($baseVersion, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]])) === false) {
                return error('base_version 必须是非负整数', 400);
            }
        }

        $compiler = new ConfigCompiler();

        // 记录旧配置（用于判断是否触发需重启字段的变化）
        $oldConfig = ConfigDeployment::publishedConfig($node)['config'];

        // 解析配置输入
        $config = $this->request->post('config');
        $configToml = (string) $this->request->post('config_toml', '');

        $config = $this->resolveConfig($config, $configToml, $compiler);
        if ($config === null) {
            return error('配置内容无效或为空', 400);
        }

        // B1 修复：前端配置页回传的敏感字段为脱敏占位符（'******'），
        // 直接下发会覆盖 frps 真实密钥，须用旧配置还原后再校验/下发。
        $config = $this->restoreMaskedSecrets($config, $oldConfig);

        // allowPorts 规范化：前端以字符串编辑，frps 期望 PortsRange 数组，
        // 空值转换为空数组，显式清空端口限制。
        $hasAllowPorts = array_key_exists('allowPorts', $config);
        $allowPortsErrors = $compiler->normalizeAllowPorts($config);
        if ($hasAllowPorts && !isset($config['allowPorts'])) {
            $config['allowPorts'] = [];
        }
        if (!empty($allowPortsErrors)) {
            return error('allowPorts 配置错误：' . implode('; ', $allowPortsErrors), 400);
        }

        // 白名单校验
        $check = $compiler->validateWhitelist($config);
        if (!$check['ok']) {
            return error('配置包含禁止字段：' . implode(', ', $check['forbidden']), 400);
        }

        // 端口范围校验（vhost 端口等已放开字段）
        $portCheck = $compiler->validatePortRange($config);
        if (!$portCheck['ok']) {
            return error(implode('; ', $portCheck['errors']), 400);
        }

        // 解密 Admin API 签名密钥（过渡期截止后拒绝 node_token 回退）
        try {
            $adminSecret = $this->decryptAdminSecret($node);
        } catch (\RuntimeException $e) {
            return error($e->getMessage(), 400);
        }

        return $this->deployConfig($node, FrpsApiClient::fromPublicNode($node), $adminSecret, $config, baseVersion: $baseVersion);

    }

    /**
     * 校验配置（透传 frps /api/v2/admin/config/validate）
     * POST /admin/public-nodes/:id/config/validate
     *
     * 注意：方法签名需与 BaseController::validate 兼容（PHP 8 重写约束），
     * 参数全部可选，路由分发时不绑定，方法体内通过 request 读取输入。
     */
    public function validate(array $data = [], string|array $validate = '', array $message = [], bool $batch = false): Response
    {
        $node = $this->loadNode();
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        if (!$this->canAccessNode($node)) {
            return error('权限不足', 403, null, 403);
        }

        $config = $this->request->post('config');
        $configToml = (string) $this->request->post('config_toml', '');
        $compiler = new ConfigCompiler();
        $config = $this->resolveConfig($config, $configToml, $compiler);
        if ($config === null) {
            return error('配置内容无效或为空', 400);
        }

        // 白名单校验（本地拦截，不需要连接 frps）
        $check = $compiler->validateWhitelist($config);
        if (!$check['ok']) {
            return error('配置包含禁止字段：' . implode(', ', $check['forbidden']), 400);
        }

        // allowPorts 规范化（与下发逻辑一致）
        $hasAllowPorts = array_key_exists('allowPorts', $config);
        $allowPortsErrors = $compiler->normalizeAllowPorts($config);
        if ($hasAllowPorts && !isset($config['allowPorts'])) {
            $config['allowPorts'] = [];
        }
        if (!empty($allowPortsErrors)) {
            return error('allowPorts 配置错误：' . implode('; ', $allowPortsErrors), 400);
        }

        // 端口范围校验（vhost 端口等已放开字段）
        $portCheck = $compiler->validatePortRange($config);
        if (!$portCheck['ok']) {
            return error(implode('; ', $portCheck['errors']), 400);
        }

        try {
            $adminSecret = $this->decryptAdminSecret($node);
        } catch (\RuntimeException $e) {
            return error($e->getMessage(), 400);
        }

        try {
            $result = FrpsApiClient::fromPublicNode($node)->validateConfig($config, $adminSecret);
            return success($result['data'] ?? null);
        } catch (\Throwable $e) {
            return error('校验失败：' . $e->getMessage(), 502);
        }
    }

    /**
     * 强制 reload（透传 frps /api/v2/admin/reload）
     * POST /admin/public-nodes/:id/config/reload
     */
    public function reload(): Response
    {
        $node = $this->loadNode();
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        if (!$this->canAccessNode($node)) {
            return error('权限不足', 403, null, 403);
        }

        $currentUser = $this->request->currentUser;
        try {
            $adminSecret = $this->decryptAdminSecret($node);
        } catch (\RuntimeException $e) {
            return error($e->getMessage(), 400);
        }

        try {
            $result = FrpsApiClient::fromPublicNode($node)->reloadAdmin($adminSecret);

            AuditLogger::log('config', 'deploy', [
                'user_id'     => $currentUser->id,
                'user_name'   => $currentUser->username,
                'target_type' => 'public_node',
                'target_id'   => (string) $node->id,
                'description' => '强制 reload 公共节点配置：' . $node->name,
            ]);

            return success($result['data'] ?? null, 'reload 成功');
        } catch (\Throwable $e) {
            return error('reload 失败：' . $e->getMessage(), 502);
        }
    }

    /**
     * 配置历史
     * GET /admin/public-nodes/:id/config/history
     */
    public function history(): Response
    {
        $node = $this->loadNode();
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        if (!$this->canAccessNode($node)) {
            return error('无权访问该节点', 403, null, 403);
        }

        $query = PublicNodeConfigModel::where('node_id', $node->id)
            ->order('version', 'desc');

        return paginate($query->paginate($this->pageSize()));
    }

    /**
     * 回滚到指定版本
     * POST /admin/public-nodes/:id/config/rollback  body: {version: int}
     */
    public function rollback(): Response
    {
        $node = $this->loadNode();
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        if (!$this->canAccessNode($node)) {
            return error('权限不足', 403, null, 403);
        }

        $version = (int) $this->request->post('version', 0);
        if ($version <= 0) {
            return error('请指定要回滚的版本号', 400);
        }

        // 找到目标版本记录
        $target = PublicNodeConfigModel::where('node_id', $node->id)
            ->where('version', $version)
            ->whereIn('apply_status', ['applied', 'rolled_back'])
            ->order('id', 'desc')
            ->find();
        if (!$target) {
            return error('指定的配置版本不存在', 404, null, 404);
        }

        // 解析历史配置
        $config = json_decode((string) $target->config_json, true);
        if (!is_array($config)) {
            return error('历史配置解析失败', 500);
        }

        // B1/B3 修复：历史配置中的敏感字段可能为脱敏占位符（'******'），
        // 回滚下发前用当前节点配置还原真实值，避免覆盖 frps 真实密钥。
        $currentConfig = ConfigDeployment::publishedConfig($node)['config'];
        if (is_array($currentConfig)) {
            $config = $this->restoreMaskedSecrets($config, $currentConfig);
        }

        $compiler = new ConfigCompiler();
        // allowPorts 规范化（历史配置中可能存有字符串格式/空值，避免回滚时 frps 解码失败）
        $hasAllowPorts = array_key_exists('allowPorts', $config);
        $allowPortsErrors = $compiler->normalizeAllowPorts($config);
        if ($hasAllowPorts && !isset($config['allowPorts'])) {
            $config['allowPorts'] = [];
        }
        if (!empty($allowPortsErrors)) {
            return error('历史配置 allowPorts 错误：' . implode('; ', $allowPortsErrors), 400);
        }
        $whitelist = $compiler->validateWhitelist($config);
        if (!$whitelist['ok']) {
            return error('历史配置包含禁止字段：' . implode(', ', $whitelist['forbidden']), 400);
        }
        $ports = $compiler->validatePortRange($config);
        if (!$ports['ok']) {
            return error(implode('; ', $ports['errors']), 400);
        }

        try {
            $adminSecret = $this->decryptAdminSecret($node);
        } catch (\RuntimeException $e) {
            return error($e->getMessage(), 400);
        }

        return $this->deployConfig($node, FrpsApiClient::fromPublicNode($node), $adminSecret, $config, $version);

    }

    private function deployConfig(PublicNodeModel $node, FrpsApiClient $client, string $secret, array $config, ?int $rollbackVersion = null, ?int $baseVersion = null): Response
    {
        try {
            $result = (new ConfigDeployment())->deploy(
                $node, $this->request->currentUser, $this->request->ip(), $client, $secret, $config, $rollbackVersion, $baseVersion
            );
        } catch (\DomainException $e) {
            return error($e->getMessage(), 409, null, 409);
        }
        if ($result['apply_status'] === 'failed') {
            return error('配置下发失败：' . $result['error'], 502, $result, 502);
        }
        if ($result['apply_status'] === 'pending') {
            return success($result, $result['restart_triggered']
                ? '配置已保存，等待节点重启确认'
                : '配置已保存，节点尚未确认重启');
        }
        return success($result, $rollbackVersion === null ? '配置下发成功' : '回滚成功');
    }

    // ------------------------------------------------------------------
    // 辅助方法
    // ------------------------------------------------------------------

    /**
     * 还原配置中被脱敏的敏感字段（掩码占位符 '******'）
     *
     * 配置读取接口（frps GET /api/v2/admin/config 与 web read）
     * 会将 auth.token / adminAPI.nodeToken / xfrpReport.nodeToken /
     * webServer.password / webServer.token / metricsServer.password 脱敏为 '******'。前端配置页编辑保存时会把该
     * 占位符原样回传，若直接下发给 frps 会覆盖其真实密钥（B1）。
     * 此方法用参照配置（旧配置/当前节点配置）中的真实值还原；
     * 参照配置同样无有效值时，删除该字段交由 frps 端保护逻辑保留现有配置。
     *
     * @param array $config    待下发/回滚的配置
     * @param array $reference 参照配置（真实值来源）
     * @return array 还原后的配置
     */
    protected function restoreMaskedSecrets(array $config, array $reference): array
    {
        $masked = '******';
        // 与 frps maskConfig 脱敏字段保持一致
        $paths = ['auth.token', 'adminAPI.nodeToken', 'xfrpReport.nodeToken', 'webServer.password', 'webServer.token', 'metricsServer.password'];

        foreach ($paths as $path) {
            $segments = explode('.', $path);
            $value    = $this->configGet($config, $segments);
            if ($value !== $masked) {
                continue;
            }
            $real = $this->configGet($reference, $segments);
            if ($real !== null && $real !== '' && $real !== $masked) {
                $config = $this->configSet($config, $segments, $real);
            } else {
                // 参照配置无有效值：移除掩码字段，交由 frps 端保护逻辑保留现有配置
                $config = $this->configUnset($config, $segments);
            }
        }

        return $config;
    }

    /**
     * 读取配置中带点路径的字段值（如 auth.token）
     * @param array  $config   配置数组
     * @param string[] $segments 路径分段
     * @return mixed 不存在返回 null
     */
    private function configGet(array $config, array $segments)
    {
        $current = $config;
        foreach ($segments as $seg) {
            if (!is_array($current) || !array_key_exists($seg, $current)) {
                return null;
            }
            $current = $current[$seg];
        }
        return $current;
    }

    /**
     * 设置配置中带点路径的字段值
     * @param array    $config   配置数组
     * @param string[] $segments 路径分段
     * @param mixed    $value    新值
     * @return array
     */
    private function configSet(array $config, array $segments, $value): array
    {
        $ref = &$config;
        $last = count($segments) - 1;
        foreach ($segments as $i => $seg) {
            if ($i === $last) {
                $ref[$seg] = $value;
            } else {
                if (!isset($ref[$seg]) || !is_array($ref[$seg])) {
                    $ref[$seg] = [];
                }
                $ref = &$ref[$seg];
            }
        }
        unset($ref);
        return $config;
    }

    /**
     * 删除配置中带点路径的字段
     * @param array    $config   配置数组
     * @param string[] $segments 路径分段
     * @return array
     */
    private function configUnset(array $config, array $segments): array
    {
        $ref  = &$config;
        $last = count($segments) - 1;
        foreach ($segments as $i => $seg) {
            if ($i === $last) {
                unset($ref[$seg]);
            } else {
                if (!isset($ref[$seg]) || !is_array($ref[$seg])) {
                    unset($ref);
                    return $config;
                }
                $ref = &$ref[$seg];
            }
        }
        unset($ref);
        return $config;
    }

    /**
     * 是否管理员（superadmin / admin）
     */
    protected function isAdmin(): bool
    {
        $user = $this->request->currentUser;
        return $user && in_array($user->role, ['superadmin', 'admin'], true);
    }

    /**
     * 是否可访问指定公共节点的配置（管理员可访问所有；非管理员仅自己的节点）
     */
    protected function canAccessNode(PublicNodeModel $node): bool
    {
        if ($this->isAdmin()) {
            return true;
        }
        $user = $this->request->currentUser;
        return $user && (int) $node->submitter_id === (int) $user->id;
    }

    /**
     * 加载公共节点
     */
    protected function loadNode(): ?PublicNodeModel
    {
        $id = (int) $this->request->route('id', 0);
        return $id > 0 ? PublicNodeModel::find($id) : null;
    }

    /**
     * 分页大小
     */
    protected function pageSize(): int
    {
        $size = (int) $this->request->get('pageSize', 20);
        return max(1, min(100, $size));
    }

    /**
     * 解密 Admin API 签名密钥
     * 公共节点敏感字段名为 admin_secret（加密存储，无 _encrypted 后缀）；
     * 若为空回退到 node_token 以保持向后兼容。
     *
     * S6：设置了 admin_secret_fallback_deadline 且已过期时拒绝回退，
     * 抛出 RuntimeException，由调用方转为明确的 400 错误。
     */
    protected function decryptAdminSecret(PublicNodeModel $node): string
    {
        $encrypted = (string) $node->getOrigin('admin_secret');
        if ($encrypted !== '') {
            try {
                return Encryptor::instance()->decrypt($encrypted);
            } catch (\Throwable $e) {
                return '';
            }
        }
        // 向后兼容：未设置 admin_secret 时回退到 node_token
        // （过渡期截止后拒绝，强制迁移到独立 admin_secret）
        if (!AdminSecretFallback::allowed()) {
            throw new \RuntimeException(AdminSecretFallback::blockedMessage());
        }
        $fallback = (string) $node->getOrigin('node_token');
        if ($fallback === '') {
            return '';
        }
        try {
            return Encryptor::instance()->decrypt($fallback);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * 从 updateAdminConfig 的返回结果中提取 warnings
     * frps 响应结构：{version, config, reload: {applied, warnings: [...]}}
     * @return string[]
     */
    /**
     * 将配置输入统一解析为数组
     * @return array|null 解析失败返回 null
     */
    protected function resolveConfig($config, string $configToml, ConfigCompiler $compiler): ?array
    {
        // 优先使用 config 字段
        if ($config !== null && $config !== '') {
            if (is_string($config)) {
                $decoded = json_decode($config, true);
                return is_array($decoded) ? $decoded : null;
            }
            if (is_array($config)) {
                return $config;
            }
        }

        // 其次解析 config_toml
        if ($configToml !== '') {
            $parsed = $compiler->tomlToJson($configToml);
            return !empty($parsed) ? $parsed : null;
        }

        return null;
    }
}
