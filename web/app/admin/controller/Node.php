<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\Node as NodeModel;
use app\common\model\NodeConfig as NodeConfigModel;
use app\common\model\NodeStat as NodeStatModel;
use app\common\service\AdminSecretFallback;
use app\common\service\AuditLogger;
use app\common\service\ConfigCompiler;
use app\common\service\ConfigDeployment;
use app\common\service\Encryptor;
use app\common\service\FrpsApiClient;
use app\common\service\JobService;
use app\common\service\PublicFields;
use app\common\service\NodeHealthChecker;
use app\common\service\NodeMonitorService;
use app\common\service\SettingService;
use app\common\service\TokenRefreshService;
use think\Response;

/**
 * 节点管理控制器
 * frps 节点的 CRUD、健康检测、frps API 透传、历史统计
 */
class Node extends BaseController
{
    /**
     * 节点列表
     * GET /admin/nodes
     */
    public function index(): Response
    {
        $query = NodeModel::order('id', 'desc');

        $keyword = (string) $this->request->get('keyword', '');
        if ($keyword !== '') {
            $query->where('name|server_addr|region', 'like', '%' . $keyword . '%');
        }

        $tag = (string) $this->request->get('tag', '');
        if ($tag !== '') {
            $query->where('tag', $tag);
        }

        $status = (string) $this->request->get('status', '');
        if ($status !== '') {
            $query->where('status', $status);
        }

        $region = (string) $this->request->get('region', '');
        if ($region !== '') {
            $query->where('region', $region);
        }

        // 脱敏：对每条记录调用 nodeDetail，避免泄露 api_password_encrypted / node_token_encrypted 密文；
        // Dashboard Token 明文仅写权限角色可见，viewer 只返回 has_dashboard_token 标记
        $result = $query->paginate($this->pageSize());
        $exposeToken = $this->canWriteNodes();
        $cleaned = array_map(function ($node) use ($exposeToken) {
            return $this->nodeDetail($node, $exposeToken);
        }, $result->items());

        return json([
            'code' => 0,
            'msg'  => 'success',
            'data' => [
                'items'    => $cleaned,
                'total'    => $result->total(),
                'page'     => $result->currentPage(),
                'pageSize' => $result->listRows(),
            ],
        ])->header([
            'Cache-Control' => 'no-store, no-cache, must-revalidate',
            'Pragma'        => 'no-cache',
            'Expires'       => '0',
        ]);
    }

    /**
     * 创建节点
     * POST /admin/nodes
     */
    public function create(): Response
    {
        if (!$this->canWriteNodes()) {
            return error('权限不足', 403, null, 403);
        }

        $currentUser = $this->request->currentUser;

        $data = $this->request->only([
            'name', 'tag', 'region', 'country',
            'server_addr', 'server_port', 'api_base_url', 'api_user',
            'description', 'remark', 'is_free', 'bandwidth_limit', 'dashboard_url',
            'dashboard_token', 'token_refresh_hours', 'is_public', 'public_fields',
        ], 'post');
        if (array_key_exists('public_fields', $data)) {
            $data['public_fields'] = PublicFields::normalize($data['public_fields']);
        }

        if (empty($data['name']) || empty($data['server_addr']) || empty($data['api_base_url'])) {
            return error('节点名称、服务器地址、API 地址不能为空', 400);
        }

        // 必填项：API 用户名（前端必填，后端补齐校验防 API 直连绕过）
        if (empty($data['api_user'])) {
            return error('API 用户名不能为空', 400);
        }

        // 字段长度限制与格式校验（与公共节点提交对齐，防超大输入/存储滥用）
        if ($error = $this->validateNodeFields($data)) {
            return error($error, 400);
        }

        // token_refresh_hours 默认 0（禁用自动刷新），上限 720 小时（30 天）
        $data['token_refresh_hours'] = min(720, max(0, (int) ($data['token_refresh_hours'] ?? 0)));

        if (NodeModel::where('name', $data['name'])->find()) {
            return error('节点名称已存在', 400);
        }

        // 敏感字段加密存储
        $apiPassword = (string) $this->request->post('api_password', '');
        $data['api_password_encrypted'] = $apiPassword !== ''
            ? Encryptor::instance()->encrypt($apiPassword)
            : '';

        $nodeToken = (string) $this->request->post('node_token', '');
        if ($nodeToken === '') {
            $nodeToken = NodeModel::genNodeToken();
        }
        $data['node_token_encrypted'] = Encryptor::instance()->encrypt($nodeToken);

        // Admin API 签名密钥（独立于 node_token，避免单密钥泄露导致全链路沦陷）
        $adminSecret = (string) $this->request->post('admin_secret', '');
        if ($adminSecret === '') {
            $adminSecret = NodeModel::genAdminSecret();
        }
        $data['admin_secret_encrypted'] = Encryptor::instance()->encrypt($adminSecret);

        // 默认配置
        $fullConfig = $this->request->post('full_config_json');
        $config = $this->normalizeConfig($fullConfig);

        // auth.token（frpc 连接 frps 的认证 token）：前端创建表单可指定，为空时由前端自动生成
        $authToken = (string) $this->request->post('auth_token', '');
        if ($authToken !== '') {
            if (!isset($config['auth']) || !is_array($config['auth'])) {
                $config['auth'] = ['method' => 'token'];
            }
            $config['auth']['token'] = $authToken;
        }

        // 白名单校验：禁止修改绑定端口等敏感字段
        $compiler = new ConfigCompiler();
        $check = $compiler->validateWhitelist($config);
        if (!$check['ok']) {
            return error('配置包含禁止字段：' . implode(', ', $check['forbidden']), 400);
        }

        $data['full_config_json'] = $config;

        // 默认值
        $data['config_version'] = 1;
        $data['owner_id']       = $currentUser->id;
        $data['tag']            = $data['tag'] ?? 'private';
        $data['server_port']    = (int) ($data['server_port'] ?? 7000);
        $data['is_free']        = (int) ($data['is_free'] ?? 1);
        $data['is_public']      = (int) ($data['is_public'] ?? 0);
        $data['status']         = 'unknown';

        $node = new NodeModel();
        $node->save($data);

        // B2 修复：创建节点时写入 v1 初始配置历史，
        // 使回滚能够回到创建时的初始状态（此前仅下发才产生历史）。
        $compiler = new ConfigCompiler();
        NodeConfigModel::create([
            'node_id'       => $node->id,
            'version'       => 1,
            'config_json'   => json_encode($config, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'config_toml'   => $compiler->jsonToToml($config),
            'operator_id'   => $currentUser->id,
            'operator_name' => $currentUser->username,
            'client_ip'     => $this->request->ip(),
            'apply_status'  => 'applied',
            'applied_at'    => date('Y-m-d H:i:s'),
        ]);

        AuditLogger::log('node', 'create', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'node',
            'target_id'   => (string) $node->id,
            'description' => '创建节点：' . $node->name,
            'detail'      => ['name' => $node->name, 'tag' => $node->tag, 'server_addr' => $node->server_addr],
        ]);

        // 创建接口已限写权限角色（canWriteNodes），可回显明文与安装命令
        $detail = $this->nodeDetail($node, true);
        $detail['install_command'] = $this->installCommand($node);

        return success($detail, '创建成功');
    }

    /**
     * 节点详情
     * GET /admin/nodes/:id
     * 注意：api_password / node_token 不返回明文，仅返回是否已设置
     */
    public function read(): Response
    {
        $node = NodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        // Dashboard Token 明文仅写权限角色可见，viewer 只返回 has_dashboard_token 标记
        $detail = $this->nodeDetail($node, $this->canWriteNodes());
        // 安装命令含解密后的明文凭据（node_token/admin_secret/api_password/auth.token），
        // 仅授予节点写权限角色，避免 viewer 越权获取可伪造心跳/调用 Admin API 的凭据。
        if ($this->canWriteNodes()) {
            $detail['install_command'] = $this->installCommand($node);
            $detail['has_auth_token'] = !empty(ConfigDeployment::publishedConfig($node)['config']['auth']['token']);
            $detail['heartbeat_stale'] = $node->last_heartbeat_at
                && time() - strtotime((string) $node->last_heartbeat_at) > max(30, (int) env('XFRP_HEARTBEAT_STALE', 180));
            $detail['last_probe'] = \app\common\service\Operations::signal('check:' . $node->id) ?: null;
            $detail['reported_versions'] = \app\common\service\Operations::signal('versions:' . $node->id) ?: null;
        }

        return success($detail);
    }

    /**
     * 更新节点
     * PUT /admin/nodes/:id
     */
    public function update(): Response
    {
        if (!$this->canWriteNodes()) {
            return error('权限不足', 403, null, 403);
        }

        $currentUser = $this->request->currentUser;
        $node = NodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        $data = $this->request->only([
            'name', 'tag', 'region', 'country',
            'server_addr', 'server_port', 'api_base_url', 'api_user',
            'description', 'remark', 'is_free', 'bandwidth_limit', 'dashboard_url',
            'dashboard_token', 'token_refresh_hours', 'is_public', 'public_fields',
        ], 'post');
        if (array_key_exists('public_fields', $data)) {
            $data['public_fields'] = PublicFields::normalize($data['public_fields']);
        }

        // 字段长度限制与格式校验（与创建一致，防超大输入/存储滥用）
        if ($error = $this->validateNodeFields($data)) {
            return error($error, 400);
        }

        // token_refresh_hours 默认 0（禁用自动刷新），上限 720 小时（30 天）
        $data['token_refresh_hours'] = min(720, max(0, (int) ($data['token_refresh_hours'] ?? 0)));

        // 敏感字段单独处理（非空才更新）
        $apiPassword = $this->request->post('api_password');
        if ($apiPassword !== null && $apiPassword !== '') {
            $data['api_password_encrypted'] = Encryptor::instance()->encrypt((string) $apiPassword);
        }
        $nodeToken = $this->request->post('node_token');
        if ($nodeToken !== null && $nodeToken !== '') {
            $data['node_token_encrypted'] = Encryptor::instance()->encrypt((string) $nodeToken);
        }
        $adminSecret = $this->request->post('admin_secret');
        if ($adminSecret !== null && $adminSecret !== '') {
            $data['admin_secret_encrypted'] = Encryptor::instance()->encrypt((string) $adminSecret);
        }

        // Dashboard Token：仅提供非空值时更新（空串视为不修改，
        // 防止编辑表单不回显明文时误清空已对外发布的免密 Token）
        if (array_key_exists('dashboard_token', $data) && (string) $data['dashboard_token'] === '') {
            unset($data['dashboard_token']);
        }

        // tag 字段仅 superadmin/admin 可修改
        if (isset($data['tag']) && !in_array($currentUser->role, ['superadmin', 'admin'], true)) {
            unset($data['tag']);
        }

        if (isset($data['server_port'])) {
            $data['server_port'] = (int) $data['server_port'];
        }
        if (isset($data['is_free'])) {
            $data['is_free'] = (int) $data['is_free'];
        }
        if (isset($data['is_public'])) {
            $data['is_public'] = (int) $data['is_public'];
        }

        // 名称唯一性校验
        if (isset($data['name']) && $data['name'] !== $node->name) {
            if (NodeModel::where('name', $data['name'])->where('id', '<>', $node->id)->find()) {
                return error('节点名称已存在', 400);
            }
        }

        if (!empty($data)) {
            $node->save($data);
        }

        AuditLogger::log('node', 'update', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'node',
            'target_id'   => (string) $node->id,
            'description' => '更新节点：' . $node->name,
            'detail'      => array_keys($data),
        ]);

        return success($this->nodeDetail($node, $this->canWriteNodes()), '更新成功');
    }

    /**
     * 删除节点（软删除）
     * DELETE /admin/nodes/:id
     */
    public function delete(): Response
    {
        if (!$this->canWriteNodes()) {
            return error('权限不足', 403, null, 403);
        }

        $currentUser = $this->request->currentUser;
        $node = NodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        $name = $node->name;

        // 在软删除前覆写敏感凭据字段，防止历史 db dump 泄露后凭据仍可用。
        // 覆写为随机值而非 NULL：Encryptor::encrypt 对空串仍产出密文，
        // 用随机值可避免"空密文=无凭据"的旁路推断，且与有凭据时的密文形态一致。
        $garbageToken = bin2hex(random_bytes(16));
        $garbageSecret = bin2hex(random_bytes(32));
        $garbageApiPwd = bin2hex(random_bytes(16));
        $node->node_token_encrypted    = Encryptor::instance()->encrypt($garbageToken);
        $node->admin_secret_encrypted  = Encryptor::instance()->encrypt($garbageSecret);
        $node->api_password_encrypted  = Encryptor::instance()->encrypt($garbageApiPwd);
        // 同步置 status=revoked：即便软删除字段被清空（恢复节点），
        // 心跳鉴权仍会因 token 不匹配而拒绝，且后台可识别已吊销节点。
        $node->status = 'revoked';
        $node->save();

        $node->delete();

        AuditLogger::log('node', 'delete', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'node',
            'target_id'   => (string) $node->id,
            'description' => '删除节点：' . $name,
        ]);

        return success(null, '删除成功');
    }

    /**
     * 触发节点健康检测
     * POST /admin/nodes/:id/check
     */
    public function check(): Response
    {
        if (!$this->canWriteNodes()) {
            return error('权限不足', 403, null, 403);
        }

        $currentUser = $this->request->currentUser;
        $node = NodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        try {
            $result = (new NodeHealthChecker())->checkNode($node);
            \app\common\service\Operations::check((int) $node->id, $result);

            // 更新节点状态与检测时间
            $node->save([
                'status'        => $result['status'],
                'last_check_at' => date('Y-m-d H:i:s'),
                'frps_version'  => (string) ($result['server_info']['version'] ?? $node->frps_version),
            ]);

            // 写入统计快照
            $this->recordStatSnapshot($node, $result);
        } catch (\Throwable $e) {
            // 健康检查不应因统计快照写入失败而 500，降级返回检测结果
            $result = $result ?? [
                'status'      => 'unknown',
                'tcp'         => ['ok' => false, 'latency_ms' => 0],
                'api'         => ['ok' => false, 'response_ms' => 0, 'data' => [], 'error' => $e->getMessage()],
                'server_info' => [],
            ];
        }

        AuditLogger::log('node', 'update', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'node',
            'target_id'   => (string) $node->id,
            'description' => '触发节点健康检测：' . $node->name,
            'detail'      => ['status' => $result['status']],
        ]);

        return success($result, '检测完成');
    }

    /**
     * 手动刷新节点 Dashboard Token
     * POST /admin/nodes/:id/refresh-token
     *
     * 立即生成新的 32 位随机 Token 写入 DB，frps 下次心跳时自动热加载。
     * 不受 token_refresh_hours 到期判断限制，适用于运维手动轮换场景。
     */
    public function refreshToken(): Response
    {
        if (!$this->canWriteNodes()) {
            return error('权限不足', 403, null, 403);
        }

        $currentUser = $this->request->currentUser;
        $node = NodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        try {
            $result = (new TokenRefreshService())->refreshNode($node);
        } catch (\Throwable $e) {
            return error('刷新 Token 失败：' . $e->getMessage(), 500, null, 500);
        }

        AuditLogger::log('node', 'update', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'node',
            'target_id'   => (string) $node->id,
            'description' => '手动刷新 Dashboard Token：' . $node->name,
            'detail'      => ['old_token_len' => $result['old_token_len'], 'new_token_len' => $result['new_token_len']],
        ]);

        return success($result, 'Token 刷新成功，frps 将在下次心跳时自动加载新 Token');
    }

    /**
     * 透传 frps /api/v2/system/info
     * GET /admin/nodes/:id/server-info
     */
    public function serverInfo(): Response
    {
        if (!$this->canWriteNodes()) {
            return error('权限不足', 403, null, 403);
        }

        $node = NodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        try {
            $result = FrpsApiClient::fromNode($node)->getServerInfo();
            $data = $result['data'] ?? null;
            // 归一化：/api/v2/system/info 返回嵌套结构 {version, config:{...}, status:{...}}，
            // 前端按平铺字段读取，需将 config.* / status.* 提升到顶层（与 ServerInfo 类型对齐）。
            if (is_array($data)) {
                $data = (new NodeHealthChecker())->normalizeServerInfo($data);
            }
            return success($data);
        } catch (\Throwable $e) {
            return error('frps 请求失败，请检查节点连接配置', 502);
        }
    }

    /**
     * 透传 frps /api/v2/clients
     * GET /admin/nodes/:id/clients
     */
    public function clients(): Response
    {
        if (!$this->canWriteNodes()) {
            return error('权限不足', 403, null, 403);
        }

        $node = NodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        try {
            $query = $this->request->get();
            $result = FrpsApiClient::fromNode($node)->getClients($query);
            return success($result['data'] ?? null);
        } catch (\Throwable $e) {
            return error('frps 请求失败，请检查节点连接配置', 502);
        }
    }

    /**
     * 透传 frps /api/v2/proxies
     * GET /admin/nodes/:id/proxies
     */
    public function proxies(): Response
    {
        if (!$this->canWriteNodes()) {
            return error('权限不足', 403, null, 403);
        }

        $node = NodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        try {
            $query = $this->request->get();
            $result = FrpsApiClient::fromNode($node)->getProxies($query);
            return success($result['data'] ?? null);
        } catch (\Throwable $e) {
            return error('frps 请求失败，请检查节点连接配置', 502);
        }
    }

    /**
     * 触发全部节点健康巡检（异步任务化）
     * POST /admin/nodes/check-all
     * 入队 node_health_check_batch 任务，由队列 worker 执行，
     * 前端通过 GET /admin/jobs/:id 轮询进度。
     */
    public function checkAll(): Response
    {
        if (!$this->canWriteNodes()) {
            return error('权限不足', 403, null, 403);
        }

        $currentUser = $this->request->currentUser;
        $total       = NodeModel::count();
        if ((int) $total === 0) {
            return success(['job_id' => null, 'total_nodes' => 0], '暂无节点');
        }

        $jobId = JobService::push(\app\common\job\NodeHealthCheckBatch::type(), [
            'force'         => true, // 手动触发忽略 monitor_enabled 开关
            'only_due'      => false,
            'operator_id'   => (int) $currentUser->id,
            'operator_name' => (string) $currentUser->username,
        ]);

        AuditLogger::log('node', 'check_all', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'node',
            'target_id'   => 'all',
            'description' => "触发全部节点健康巡检（{$total} 个节点）",
            'detail'      => ['job_id' => $jobId, 'total_nodes' => $total],
        ]);

        return success([
            'job_id'     => $jobId,
            'total_nodes' => (int) $total,
        ], '巡检任务已提交，请稍后查看进度');
    }

    /**
     * 节点可用率总览
     * GET /admin/nodes/uptime-summary?time_range=1h|24h|7d|30d
     */
    public function uptimeSummary(): Response
    {
        $timeRange = (string) $this->request->get('time_range', '24h');
        if (!isset(NodeMonitorService::TIME_RANGES[$timeRange])) {
            return error('time_range 仅支持 1h/24h/7d/30d', 400);
        }

        return success((new NodeMonitorService())->uptimeSummary($timeRange));
    }

    /**
     * 单节点可用率
     * GET /admin/nodes/:id/uptime?time_range=1h|24h|7d|30d
     */
    public function uptime(): Response
    {
        $node = NodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        $timeRange = (string) $this->request->get('time_range', '24h');
        if (!isset(NodeMonitorService::TIME_RANGES[$timeRange])) {
            return error('time_range 仅支持 1h/24h/7d/30d', 400);
        }

        return success((new NodeMonitorService())->uptime((int) $node->id, $timeRange));
    }

    /**
     * 节点历史统计
     * GET /admin/nodes/:id/stats?time_range=1h|24h|7d|30d
     */
    public function stats(): Response
    {
        $node = NodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        $timeRange = (string) $this->request->get('time_range', '24h');
        $ranges = [
            '1h'  => 3600,
            '24h' => 86400,
            '7d'  => 604800,
            '30d' => 2592000,
        ];
        $seconds = $ranges[$timeRange] ?? 86400;
        $from = date('Y-m-d H:i:s', time() - $seconds);

        $stats = NodeStatModel::where('node_id', $node->id)
            ->where('snapshot_at', '>=', $from)
            ->order('snapshot_at', 'asc')
            ->select();

        return success($stats);
    }

    // ------------------------------------------------------------------
    // 辅助方法
    // ------------------------------------------------------------------

    /**
     * 是否有节点写权限（superadmin / admin / operator）
     */
    protected function canWriteNodes(): bool
    {
        $user = $this->request->currentUser;
        return $user && in_array($user->role, ['superadmin', 'admin', 'operator'], true);
    }

    /**
     * 从路由获取 id
     */
    protected function routeId(): int
    {
        return (int) $this->request->route('id', 0);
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
     * 节点详情输出（脱敏：不返回 api_password / node_token 明文）
     */
    protected function nodeDetail(NodeModel $node, bool $exposeDashboardToken = false): array
    {
        $arr = $node->toArray();
        $hasApiPassword = !empty($node->getData('api_password_encrypted'));
        $hasNodeToken   = !empty($node->getData('node_token_encrypted'));
        $hasAdminSecret = !empty($node->getData('admin_secret_encrypted'));
        unset($arr['api_password_encrypted'], $arr['node_token_encrypted'], $arr['admin_secret_encrypted']);
        $arr['has_api_password'] = $hasApiPassword;
        $arr['has_node_token']   = $hasNodeToken;
        $arr['has_admin_secret'] = $hasAdminSecret;
        $dashboardToken = (string)($node->getData('dashboard_token') ?? '');
        if ($exposeDashboardToken) {
            $arr['dashboard_token'] = $dashboardToken;
        } else {
            unset($arr['dashboard_token']);
            $arr['has_dashboard_token'] = $dashboardToken !== '';
        }
        return $arr;
    }

    /**
     * 生成节点一键安装命令
     * 复用站点 /install.sh，通过参数预填节点信息（bindPort / Dashboard / 心跳上报）
     */
    protected function installCommand(NodeModel $node): string
    {
        $setting = new SettingService();
        $downloadBase = rtrim((string) $setting->get('download_base_url'), '/');

        // 管理后台地址（心跳上报目标）：优先 site_url，回退当前请求域名
        $siteUrl = rtrim((string) $setting->get('site_url'), '/');
        $reportUrl = $siteUrl !== '' ? $siteUrl : rtrim((string) $this->request->domain(), '/');

        // 解密节点 token（心跳鉴权）
        $nodeToken = '';
        if (!empty($node->node_token_encrypted)) {
            try {
                $nodeToken = Encryptor::instance()->decrypt((string) $node->node_token_encrypted);
            } catch (\Throwable $e) {
                $nodeToken = '';
            }
        }

        // 解密 Admin API 签名密钥（独立于 node_token）
        $adminSecret = '';
        if (!empty($node->admin_secret_encrypted)) {
            try {
                $adminSecret = Encryptor::instance()->decrypt((string) $node->admin_secret_encrypted);
            } catch (\Throwable $e) {
                $adminSecret = '';
            }
        }
        // 向后兼容：旧节点未设置 admin_secret，回退到 node_token。
        // S6：过渡期（admin_secret_fallback_deadline）截止后不再回退，
        // 生成的安装命令不含 --admin-api（远程配置下发不可用），
        // 需先在节点编辑页补设 admin_secret 并重新安装。
        $adminApiEnabled = true;
        if ($adminSecret === '') {
            if (AdminSecretFallback::allowed()) {
                $adminSecret = $nodeToken;
            } else {
                $adminApiEnabled = false;
            }
        }

        // 解密 Dashboard 密码
        $apiPassword = '';
        if (!empty($node->api_password_encrypted)) {
            try {
                $apiPassword = Encryptor::instance()->decrypt((string) $node->api_password_encrypted);
            } catch (\Throwable $e) {
                $apiPassword = '';
            }
        }

        // 从 api_base_url 解析 Dashboard 端口（默认 7500）
        $apiPort = 7500;
        $parsed = parse_url((string) $node->api_base_url);
        if (is_array($parsed) && !empty($parsed['port'])) {
            $apiPort = (int) $parsed['port'];
        }

        $scriptUrl = $reportUrl . '/install.sh';

        $lines = ['curl -fsSL ' . $this->shellQuote($scriptUrl) . ' | bash -s --'];
        if ($downloadBase !== '') {
            $lines[] = '  --download-base ' . $this->shellQuote($downloadBase);
        }
        $lines[] = '  --bind-port ' . (int) $node->server_port;
        $lines[] = '  --tls-server-name ' . $this->shellQuote(trim((string) $node->server_addr, '[]'));
        if (!empty($node->api_base_url)) {
            $lines[] = '  --dashboard-url ' . $this->shellQuote((string) $node->api_base_url);
        }

        // auth.token（frpc 连接认证）
        $config = ConfigDeployment::publishedConfig($node)['config'];
        if (is_array($config) && !empty($config['auth']['token'])) {
            $lines[] = '  --token ' . $this->shellQuote((string) $config['auth']['token']);
        }

        // Dashboard
        $lines[] = '  --dashboard';
        $lines[] = '  --dashboard-port ' . $apiPort;
        if (!empty($node->api_user)) {
            $lines[] = '  --dashboard-user ' . $this->shellQuote((string) $node->api_user);
        }
        if ($apiPassword !== '') {
            $lines[] = '  --dashboard-pass ' . $this->shellQuote($apiPassword);
        }
        if (!empty($node->dashboard_token)) {
            $lines[] = '  --dashboard-token ' . $this->shellQuote((string) $node->dashboard_token);
        }

        // 心跳上报
        $lines[] = '  --report';
        $lines[] = '  --report-url ' . $this->shellQuote($reportUrl);
        $lines[] = '  --report-name ' . $this->shellQuote((string) $node->name);
        if ($nodeToken !== '') {
            $lines[] = '  --report-token ' . $this->shellQuote($nodeToken);
        }
        $lines[] = '  --report-id ' . (int) $node->id;

        // Admin API（供后台远程下发/回滚配置，签名密钥独立于心跳 token）
        if ($adminApiEnabled) {
            $lines[] = '  --admin-api';
            if ($adminSecret !== '') {
                $lines[] = '  --admin-token ' . $this->shellQuote($adminSecret);
            }
        } else {
            $lines[] = '  # 警告：该节点未设置独立 admin_secret 且回退过渡期已截止，'
                . '本命令不启用 Admin API（远程配置下发不可用）。'
                . '请在后台节点编辑页设置 admin_secret 后重新生成本命令。';
        }

        return implode(" \\\n", $lines);
    }

    /**
     * shell 单引号包裹（用于生成 bash 命令）
     */
    protected function shellQuote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }

    /**
     * 规范化配置输入为数组
     */
    protected function normalizeConfig($config): array
    {
        if (empty($config)) {
            return ConfigCompiler::defaultServerConfig();
        }
        if (is_string($config)) {
            $decoded = json_decode($config, true);
            if (is_array($decoded)) {
                return $decoded;
            }
            return ConfigCompiler::defaultServerConfig();
        }
        if (is_array($config)) {
            return $config;
        }
        return ConfigCompiler::defaultServerConfig();
    }

    /**
     * 节点基础字段校验（长度限制 + 端口范围 + URL 格式）
     * 与公共节点提交的 lengthLimits 对齐，防超大输入/存储滥用与非法值。
     * @param array $data 待校验数据（仅校验存在的字段，编辑模式部分字段可为空）
     * @return string 错误信息；空串 = 通过
     */
    protected function validateNodeFields(array $data): string
    {
        $lengthLimits = [
            'name'            => 100,
            'server_addr'     => 255,
            'api_base_url'    => 500,
            'api_user'        => 100,
            'api_password'    => 256,
            'node_token'      => 256,
            'admin_secret'    => 256,
            'auth_token'      => 256,
            'description'     => 1000,
            'region'          => 50,
            'country'         => 50,
            'bandwidth_limit' => 50,
            'dashboard_url'   => 500,
            'dashboard_token' => 256,
        ];
        foreach ($lengthLimits as $field => $maxLen) {
            if (isset($data[$field]) && mb_strlen((string) $data[$field]) > $maxLen) {
                return "字段 {$field} 长度超过限制（最多 {$maxLen} 字符）";
            }
        }

        // 端口范围（存在且非空时校验）
        if (isset($data['server_port'])) {
            $port = (int) $data['server_port'];
            if ($port < 1 || $port > 65535) {
                return '服务器端口必须在 1-65535 范围内';
            }
        }

        // URL 格式（api_base_url / dashboard_url 存在且非空时校验，须以 http(s):// 开头）
        foreach (['api_base_url', 'dashboard_url'] as $urlField) {
            if (isset($data[$urlField]) && $data[$urlField] !== '') {
                if (!preg_match('/^https?:\/\/.+/i', (string) $data[$urlField])) {
                    return "字段 {$urlField} 必须是合法的 URL（以 http:// 或 https:// 开头）";
                }
            }
        }

        return '';
    }

    /**
     * 记录节点统计快照
     */
    protected function recordStatSnapshot(NodeModel $node, array $result): void
    {
        $serverInfo = $result['server_info'] ?? [];
        $api = $result['api'] ?? [];
        $transport = $serverInfo['transport'] ?? [];
        $tls = $transport['tls'] ?? [];

        NodeStatModel::create([
            'node_id'                  => $node->id,
            'snapshot_at'              => date('Y-m-d H:i:s'),
            'frps_version'             => (string) ($serverInfo['version'] ?? ''),
            'bind_port'                => (int) ($serverInfo['bindPort'] ?? 0),
            'vhost_http_port'          => (int) ($serverInfo['vhostHTTPPort'] ?? 0),
            'vhost_https_port'         => (int) ($serverInfo['vhostHTTPSPort'] ?? 0),
            'kcp_bind_port'            => (int) ($serverInfo['kcpBindPort'] ?? 0),
            'quic_bind_port'           => (int) ($serverInfo['quicBindPort'] ?? 0),
            'tcpmux_http_connect_port' => (int) ($serverInfo['tcpmuxHTTPConnectPort'] ?? 0),
            'subdomain_host'           => (string) ($serverInfo['subDomainHost'] ?? ''),
            'max_pool_count'           => (int) ($transport['maxPoolCount'] ?? 0),
            'max_ports_per_client'     => (int) ($serverInfo['maxPortsPerClient'] ?? 0),
            'heartbeat_timeout'        => (int) ($transport['heartbeatTimeout'] ?? 0),
            'tls_force'                => (int) ($tls['force'] ?? 0),
            'total_traffic_in'         => (int) ($serverInfo['totalTrafficIn'] ?? 0),
            'total_traffic_out'        => (int) ($serverInfo['totalTrafficOut'] ?? 0),
            'cur_conns'                => (int) ($serverInfo['curConns'] ?? 0),
            'client_counts'            => (int) ($serverInfo['clientCounts'] ?? 0),
            'proxy_type_counts'        => json_encode($serverInfo['proxyTypeCount'] ?? [], JSON_UNESCAPED_UNICODE),
            'tcp_latency_ms'           => (int) ($result['tcp']['latency_ms'] ?? 0),
            'api_response_ms'          => (int) ($api['response_ms'] ?? 0),
            'status'                   => $result['status'],
            'raw_server_info'          => json_encode($serverInfo, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }
}
