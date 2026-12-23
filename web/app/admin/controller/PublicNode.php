<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\PublicReview;
use app\common\service\PublicNodeEndpoint;
use app\common\model\PublicNode as PublicNodeModel;
use app\common\service\AiAuditService;
use app\common\service\AuditLogger;
use app\common\service\Encryptor;
use app\common\service\JobService;
use app\common\service\PublicFields;
use app\common\service\PublicNodeMonitorService;
use app\common\service\PublicNodeService;
use app\common\service\SettingService;
use app\common\service\TokenRefreshService;
use think\facade\Db;
use think\Response;

/**
 * 公共节点目录控制器
 * 管理前台展示的官方/公共节点，审核社区提交，连通性检测
 */
class PublicNode extends BaseController
{
    /**
     * 公共节点列表（管理视图，含 pending/rejected）
     * GET /admin/public-nodes
     */
    public function index(): Response
    {
        $isAdmin = $this->isAdmin();
        $currentUser = $this->request->currentUser;

        // 数据权限：所有登录用户均可查看全部公共节点。
        // 非管理员（operator/viewer）查看时，自己提交的节点顶置在最前：
        // 通过 raw 排序表达式 CASE WHEN submitter_id=$uid THEN 0 ELSE 1 END
        // 作为最高优先级排序，使自己的节点排在 sort 权重和 id 之前。
        // 管理员（superadmin/admin）无需顶置，按 sort 权重 + id 倒序即可。
        if (!$isAdmin && $currentUser) {
            $uid = (int) $currentUser->id;
            $query = PublicNodeModel::order(Db::raw("CASE WHEN submitter_id = {$uid} THEN 0 ELSE 1 END"))
                ->order('sort', 'desc')
                ->order('id', 'desc');
        } else {
            $query = PublicNodeModel::order('sort', 'desc')
                ->order('id', 'desc');
        }

        if (!$isAdmin) {
            $query->where(function ($q) use ($uid) {
                $q->where('submitter_id', $uid)->whereOr(function ($published) {
                    $published->where('audit_status', 'approved')->where('is_visible', 1);
                });
            });
        }
        if ((int) $this->request->get('mine', 0) === 1) {
            $query->where('submitter_id', $currentUser->id);
        }
        $keyword = (string) $this->request->get('keyword', '');
        if ($keyword !== '') {
            $query->where($isAdmin ? 'name|server_addr|region' : 'name|region', 'like', '%' . $keyword . '%');
        }

        $tag = (string) $this->request->get('tag', '');
        if ($tag !== '') {
            $query->where('tag', $tag);
        }

        $auditStatus = (string) $this->request->get('audit_status', '');
        if ($auditStatus !== '') {
            if ($auditStatus === 'pending') {
                $query->where(function ($q) use ($isAdmin, $currentUser) {
                    $q->where('audit_status', 'pending')->whereOr(function ($p) use ($isAdmin, $currentUser) {
                        $p->where('review_pending', 1);
                        if (!$isAdmin) {
                            $p->where('submitter_id', $currentUser->id);
                        }
                    });
                });
            } else {
                $query->where('audit_status', $auditStatus);
            }
        }

        $status = (string) $this->request->get('status', '');
        if ($status !== '') {
            $query->where('status', $status);
        }

        $region = (string) $this->request->get('region', '');
        if ($region !== '') {
            $query->where('region', $region);
        }

        $page = $query->paginate($this->pageSize());
        return success([
            'items' => array_map(fn ($node) => $this->readableData($node), $page->items()),
            'total' => $page->total(), 'page' => $page->currentPage(), 'pageSize' => $page->listRows(),
        ]);
    }

    /**
     * 添加公共节点（所有登录用户均可提交）
     * POST /admin/public-nodes
     *
     * 权限模型（与前台公开提交统一）：
     *   - 管理员（superadmin/admin）：来源 manual，直接审核通过并发布（is_visible=1）
     *   - 非管理员（operator/viewer）：来源 submit，进入待审核（pending，is_visible=0），
     *     不可设置 tag/sort/is_visible/submitter_*（防止伪装官方节点或绕过审核）
     */
    public function create(): Response
    {
        $currentUser = $this->request->currentUser;
        if (!$currentUser) {
            return error('未登录', 401, null, 401);
        }
        $isAdmin = $this->isAdmin();

        $data = $this->request->only([
            'name', 'tag', 'region', 'country',
            'server_addr', 'server_port', 'dashboard_url', 'token',
            'description', 'is_free', 'bandwidth_limit',
            'submitter_name', 'submitter_contact', 'submitter_email',
            'sort', 'is_visible', 'public_fields',
            'frp_type', 'api_base_url', 'api_user', 'api_password', 'node_token',
            'admin_secret', 'dashboard_token', 'token_refresh_hours',
        ], 'post');
        if (array_key_exists('public_fields', $data)) {
            $data['public_fields'] = PublicFields::normalize($data['public_fields']);
        }

        if (empty($data['name']) || empty($data['server_addr'])) {
            return error('节点名称和服务器地址不能为空', 400);
        }

        // 非管理员安全约束：禁止设置 tag/sort/is_visible/submitter_*（审核相关与伪装字段），
        // 并禁止设置发布级运维凭据 admin_secret / dashboard_token / token_refresh_hours
        // （这些由管理员或系统在审核通过/发布时决定，避免提交者自设管理密钥劫持节点）。
        // node_token 保留（与前台 submit 一致，供节点心跳绑定）。
        if (!$isAdmin) {
            unset(
                $data['tag'],
                $data['sort'],
                $data['is_visible'],
                $data['public_fields'],
                $data['submitter_name'],
                $data['submitter_contact'],
                $data['submitter_email'],
                $data['admin_secret'],
                $data['dashboard_token'],
                $data['token_refresh_hours']
            );
        }

        // 字段长度限制、端口范围与 URL 格式校验（与自营节点对齐，防超大输入/存储滥用）
        if ($error = $this->validateNodeFields($data)) {
            return error($error, 1, null, 400);
        }

        // xfrp 节点：API 基础 URL 与用户名必填（前端必填，后端补齐防 API 直连绕过）
        $frpType = ($data['frp_type'] ?? 'frp') === 'xfrp' ? 'xfrp' : 'frp';
        if ($frpType === 'xfrp') {
            if (empty($data['api_base_url']) || empty($data['api_user'])) {
                return error('XFrp 节点的 API 基础 URL 与用户名不能为空', 1, null, 400);
            }
        }

        // token 加密存储（frpc 连接认证 auth.token）
        $token = (string) ($data['token'] ?? '');
        $data['token'] = $token !== '' ? Encryptor::instance()->encrypt($token) : '';

        // xfrp 字段加密存储
        $apiPassword = (string) ($data['api_password'] ?? '');
        $data['api_password'] = $apiPassword !== '' ? Encryptor::instance()->encrypt($apiPassword) : '';

        // 节点心跳令牌：xfrp 节点未提供时自动生成（与自营节点对齐）
        $nodeToken = (string) ($data['node_token'] ?? '');
        if ($nodeToken === '' && $frpType === 'xfrp') {
            $nodeToken = PublicNodeModel::genNodeToken();
        }
        $data['node_token'] = $nodeToken !== '' ? Encryptor::instance()->encrypt($nodeToken) : '';

        // Admin API 签名密钥（独立于 node_token，避免单密钥泄露导致全链路沦陷）
        $adminSecret = (string) ($data['admin_secret'] ?? '');
        if ($adminSecret === '' && $frpType === 'xfrp') {
            $adminSecret = PublicNodeModel::genAdminSecret();
        }
        $data['admin_secret'] = $adminSecret !== '' ? Encryptor::instance()->encrypt($adminSecret) : '';
        // Dashboard Token 明文存储（对外发布的免密访问 token，?token= 参数）
        $data['dashboard_token'] = (string) ($data['dashboard_token'] ?? '');
        // Token 自动刷新间隔：默认 0（禁用），上限 720 小时（30 天）
        $data['token_refresh_hours'] = min(720, max(0, (int) ($data['token_refresh_hours'] ?? 0)));

        // 归属与审核状态：管理员直接发布；非管理员提交待审核
        $now = date('Y-m-d H:i:s');
        $data['source']          = $isAdmin ? 'manual' : 'submit';
        $data['audit_status']    = $isAdmin ? 'approved' : 'pending';
        $data['is_visible']      = $isAdmin ? (int) ($data['is_visible'] ?? 1) : 0;
        $data['sort']            = $isAdmin ? (int) ($data['sort'] ?? 0) : 0;
        $data['tag']             = $isAdmin ? ($data['tag'] ?? 'public') : 'public';
        $data['server_port']     = (int) ($data['server_port'] ?? 7000);
        $data['is_free']         = (int) ($data['is_free'] ?? 1);
        $data['frp_type']        = $frpType;
        $data['status']          = 'unknown';
        if ($isAdmin) {
            $data['audited_by']  = $currentUser->id;
            $data['audited_at']  = $now;
        } else {
            // 非管理员：记录提交者身份与 IP（与前台 submit 对齐）
            $data['submitter_id']   = (int) $currentUser->id;
            $data['submitter_name'] = (string) ($currentUser->nickname !== '' ? $currentUser->nickname : $currentUser->username);
            $data['submitter_ip']   = (string) $this->request->ip();
        }

        try {
            PublicNodeEndpoint::validateHost((string) $data['server_addr']);
        } catch (\DomainException $e) {
            return error($e->getMessage(), 400);
        }
        if (!$isAdmin) {
            $data['submitter_email'] = (string) $currentUser->email;
        }
        $node = PublicReview::create($data);

        AuditLogger::log('public_node', 'create', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'public_node',
            'target_id'   => (string) $node->id,
            'description' => $isAdmin ? '添加公共节点：' . $node->name : '提交公共节点（待审核）：' . $node->name,
            'status'      => $isAdmin ? 'success' : 'pending',
        ]);

        $result = ['id' => $node->id, 'audit_status' => $node->audit_status];
        // xfrp 类型公共节点：附带一键安装命令（与前台 submit 一致，供提交者部署）
        if ($frpType === 'xfrp') {
            $result['install_command'] = $this->installCommand($node);
        }
        return success($result, $isAdmin ? '创建成功' : '提交成功，等待管理员审核');
    }

    /**
     * 节点详情
     * GET /admin/public-nodes/:id
     *
     * 所有登录用户均可查看任意公共节点详情（仅只读）；编辑/删除/下发配置
     * 仍限管理员或提交者（见 canAccessNode）。
     * Dashboard Token 明文与一键安装命令（含解密凭据）仅管理员/提交者可见，
     * 其他登录用户仅返回 has_dashboard_token 标记。
     */
    public function read(): Response
    {
        $node = PublicNodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        if (!$this->canReadNode($node)) {
            return error('无权访问该节点', 403, null, 403);
        }

        $data = $this->readableData($node);
        if ($this->canAccessNode($node)) {
            $data['revisions'] = PublicReview::history($node, $this->isAdmin());
        }

        // Dashboard Token 明文仅管理员/提交者可见（模型 hidden 默认不外泄）
        if ($this->canAccessNode($node)) {
            $data['dashboard_token'] = (string) ($node->getData('dashboard_token') ?? '');
        }

        // xfrp 类型公共节点：附带一键安装命令（含解密后的明文凭据，
        // 仅管理员/提交者可获取，避免任意登录用户提取凭据伪造心跳/Admin API 调用）
        if (($node->frp_type ?? 'frp') === 'xfrp' && $this->canAccessNode($node)) {
            $data['install_command'] = $this->installCommand($node);
        }

        return success($data);
    }

    /**
     * 更新节点
     * PUT /admin/public-nodes/:id
     */
    public function update(): Response
    {
        $currentUser = $this->request->currentUser;
        $node = PublicNodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        if (!$this->canAccessNode($node)) {
            return error('无权操作该节点', 403, null, 403);
        }

        $data = $this->request->only([
            'name', 'tag', 'region', 'country',
            'server_addr', 'server_port', 'dashboard_url', 'token',
            'description', 'is_free', 'bandwidth_limit',
            'submitter_name', 'submitter_contact', 'submitter_email',
            'sort', 'is_visible', 'public_fields',
            'frp_type', 'api_base_url', 'api_user', 'api_password', 'node_token',
            'admin_secret', 'dashboard_token', 'token_refresh_hours',
        ], 'post');
        if (array_key_exists('public_fields', $data)) {
            $data['public_fields'] = PublicFields::normalize($data['public_fields']);
        }

        // 字段长度限制、端口范围与 URL 格式校验（与创建一致）
        if ($error = $this->validateNodeFields($data)) {
            return error($error, 1, null, 400);
        }

        // 非管理员不可修改 tag/排序/可见性（避免绕过审核或将节点伪装为官方）
        if (!$this->isAdmin()) {
            // Legacy clients cannot write through to the approved directory entry.
            if (!array_diff(array_keys($data), ['tag','sort','is_visible','public_fields','dashboard_token','admin_secret','token_refresh_hours'])) {
                return success($this->readableData($node));
            }
            return $this->revise();
        }

        if (isset($data['server_port'])) {
            $data['server_port'] = (int) $data['server_port'];
        }
        if (isset($data['is_free'])) {
            $data['is_free'] = (int) $data['is_free'];
        }
        if (isset($data['is_visible'])) {
            $data['is_visible'] = (int) $data['is_visible'];
        }
        if (isset($data['sort'])) {
            $data['sort'] = (int) $data['sort'];
        }
        if (isset($data['frp_type'])) {
            $data['frp_type'] = $data['frp_type'] === 'xfrp' ? 'xfrp' : 'frp';
        }

        // token 加密存储（提供才更新）
        if (array_key_exists('token', $data)) {
            $token = (string) $data['token'];
            $data['token'] = $token !== '' ? Encryptor::instance()->encrypt($token) : '';
        }

        // xfrp 敏感字段加密存储（提供才更新）
        if (array_key_exists('api_password', $data)) {
            $pwd = (string) $data['api_password'];
            $data['api_password'] = $pwd !== '' ? Encryptor::instance()->encrypt($pwd) : '';
        }
        if (array_key_exists('node_token', $data)) {
            $nt = (string) $data['node_token'];
            $data['node_token'] = $nt !== '' ? Encryptor::instance()->encrypt($nt) : '';
        }
        // Admin API 签名密钥加密存储（提供才更新）
        if (array_key_exists('admin_secret', $data)) {
            $sec = (string) $data['admin_secret'];
            $data['admin_secret'] = $sec !== '' ? Encryptor::instance()->encrypt($sec) : '';
        }
        // Dashboard Token 明文存储（对外发布，提供即覆盖）；
        // 空串视为不修改，防止编辑表单不回显明文时误清空已发布的免密 Token
        if (array_key_exists('dashboard_token', $data)) {
            $dt = (string) $data['dashboard_token'];
            if ($dt !== '') {
                $data['dashboard_token'] = $dt;
            } else {
                unset($data['dashboard_token']);
            }
        }
        // Token 自动刷新间隔：0=禁用，上限 720 小时（30 天）
        if (array_key_exists('token_refresh_hours', $data)) {
            $data['token_refresh_hours'] = min(720, max(0, (int) $data['token_refresh_hours']));
        }

        if (!empty($data)) {
            try {
                if (isset($data['server_addr']) && $data['server_addr'] !== $node->server_addr) {
                    PublicNodeEndpoint::validateHost($data['server_addr']);
                }
                $node = PublicReview::edit($node, $data, $currentUser->username);
            } catch (\DomainException $e) {
                return error($e->getMessage(), 409);
            }
        }

        AuditLogger::log('public_node', 'update', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'public_node',
            'target_id'   => (string) $node->id,
            'description' => '更新公共节点：' . $node->name,
            'detail'      => array_keys($data),
        ]);

        return success($node, '更新成功');
    }

    /**
     * 删除节点（软删除）
     * DELETE /admin/public-nodes/:id
     */
    public function delete(): Response
    {
        $currentUser = $this->request->currentUser;
        $node = PublicNodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        if (!$this->canAccessNode($node)) {
            return error('无权操作该节点', 403, null, 403);
        }

        $name = $node->name;
        $node->delete();

        AuditLogger::log('public_node', 'delete', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'public_node',
            'target_id'   => (string) $node->id,
            'description' => '删除公共节点：' . $name,
        ]);

        return success(null, '删除成功');
    }

    /**
     * 待审核列表
     * GET /admin/public-nodes/pending
     */
    public function pending(): Response
    {
        if (!$this->isAdmin()) {
            return error('权限不足', 403, null, 403);
        }

        $page = self::waiting()->order('id', 'asc')->paginate($this->pageSize());
        $items = [];
        foreach ($page->items() as $node) {
            $items[] = $node->toArray() + ['revisions' => PublicReview::history($node, true)];
        }
        return success(['items' => $items, 'total' => $page->total(), 'page' => $page->currentPage(), 'pageSize' => $page->listRows()]);
    }

    /**
     * AI 审核
     * POST /admin/public-nodes/:id/ai-audit  body: {auto_apply?}
     * 对节点执行技术检测（frp/xfrp 区分）并调用 AI 生成审核建议。
     * auto_apply=true 时，依据自动审核策略决定是否自动通过/拒绝，直接改变节点状态并通知提交者。
     */
    public function aiAudit(): Response
    {
        if (!$this->isAdmin()) {
            return error('权限不足', 403, null, 403);
        }

        $node = PublicNodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        $autoApply = (bool) $this->request->post('auto_apply', false);

        $service = new AiAuditService();
        try {
            if (!PublicReview::pending($node) || (int) $this->request->post('revision', -1) !== (int) $node->review_seq) {
                return error('待审版本已变化', 409);
            }
            $result = $service->audit(PublicReview::candidate($node));
            PublicReview::advice($node, $result);
        } catch (\Throwable $e) {
            return error('AI 审核失败：' . $e->getMessage(), 500, null, 500);
        }

        $currentUser = $this->request->currentUser;

        $applied   = false;
        $newStatus = null;
        $action    = null;
        $notify    = null;

        if ($autoApply && ($result['enabled'] ?? false) && !isset($result['error'])) {
            $strategy = (new SettingService())->getAiStrategy();
            $action   = $service->decideAutoAction($result, $strategy);
            if ($action !== null) {
                $remark = (string) ($result['ai']['reason'] ?? ($action === 'approve' ? 'AI 自动审核通过' : 'AI 自动审核拒绝'));
                $newStatus = $action === 'approve' ? 'approved' : 'rejected';
                try {
                    $event = PublicReview::decide($node, (int) $node->review_seq, $newStatus,
                        mb_substr($remark, 0, 255), (int) $currentUser->id, 'AI / ' . $currentUser->username);
                    $notify = ['event_id' => $event];
                    $applied = true;
                } catch (\DomainException $e) {
                    return error($e->getMessage(), 409);
                }
            }
        }

        AuditLogger::log('public_node', $applied ? 'ai_auto_audit' : 'ai_audit', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'public_node',
            'target_id'   => (string) $node->id,
            'description' => ($applied ? 'AI 自动审核' : 'AI 审核') . '公共节点：' . $node->name,
            'detail'      => [
                'frp_type'   => $node->frp_type ?? 'frp',
                'approve'    => $result['ai']['approve'] ?? null,
                'auto_apply' => $autoApply,
                'action'     => $action,
                'applied'    => $applied,
                'new_status' => $newStatus,
                'notify'     => $notify,
            ],
        ]);

        $result['applied']    = $applied;
        $result['new_status'] = $newStatus;
        $result['action']     = $action;
        $result['notify']     = $notify;

        $msg = $applied
            ? ($newStatus === 'approved' ? 'AI 自动审核通过' : 'AI 自动审核拒绝')
            : 'AI 审核完成';

        return success($result, $msg);
    }

    /**
     * 批量 AI 自动审核（异步任务化）
     * POST /admin/public-nodes/ai-audit-batch
     * 对所有待审核节点入队批量自动审核任务，由队列 worker（php think xfrp:queue-work）执行，
     * 前端通过 GET /admin/jobs/:id 轮询进度与结果，避免同步阻塞导致请求超时。
     */
    public function aiAuditBatch(): Response
    {
        if (!$this->isAdmin()) {
            return error('权限不足', 403, null, 403);
        }

        $currentUser = $this->request->currentUser;

        $pending = self::waiting()->count();
        if ((int) $pending === 0) {
            return success(['job_id' => null, 'total_pending' => 0], '暂无待审核节点');
        }

        $jobId = JobService::push(\app\common\job\PublicNodeAutoAuditBatch::type(), [
            'operator_id'   => (int) $currentUser->id,
            'operator_name' => (string) $currentUser->username,
        ]);

        AuditLogger::log('public_node', 'ai_auto_audit_batch', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'public_node',
            'target_id'   => 'batch',
            'description' => "批量 AI 自动审核任务已入队（{$pending} 条待审核）",
            'detail'      => ['job_id' => $jobId, 'total_pending' => $pending],
        ]);

        return success([
            'job_id'        => $jobId,
            'total_pending' => (int) $pending,
        ], '批量审核任务已提交，请稍后查看进度');
    }

    /**
     * 审核通过
     * POST /admin/public-nodes/:id/approve  body: {audit_remark?}
     */
    public function approve(): Response
    {
        return $this->decide('approved');
    }

    public function reject(): Response
    {
        return $this->decide('rejected');
    }

    private static function waiting()
    {
        return PublicNodeModel::where(fn($q) => $q->where('audit_status','pending')->whereOr('review_pending',1));
    }

    private function decide(string $status): Response
    {
        if (!$this->isAdmin()) {
            return error('权限不足', 403);
        }
        $node = PublicNodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404);
        }
        $actor = $this->request->currentUser;
        $version = $this->request->post('revision');
        if (!is_int($version)) {
            return error('请刷新后确认审核版本', 409);
        }
        try {
            $event = PublicReview::decide($node, $version, $status, trim((string) $this->request->post('audit_remark', '')),
                (int) $actor->id, $actor->username);
        } catch (\DomainException $e) {
            $this->trace($node, 'decide_conflict', ['revision' => $version, 'reason' => $e->getMessage()]);
            return error($e->getMessage(), 409);
        }
        $this->trace($node, $status, ['revision' => $version, 'event_id' => $event]);
        return success(PublicNodeModel::find($node->id), '审核决定已保存');
    }

    public function revise(): Response
    {
        $node = PublicNodeModel::find($this->routeId());
        $actor = $this->request->currentUser;
        if (!$node || (int) $node->submitter_id !== (int) $actor->id) {
            return error('只能修订本人提交的节点', 403);
        }
        $data = $this->request->post();
        $version = $data['revision'] ?? null;
        unset($data['revision']);
        if (!is_int($version)) {
            return error('请刷新后确认修订版本', 409);
        }
        try {
            $seq = PublicReview::submit($node, $data, $version);
        } catch (\DomainException $e) {
            $this->trace($node, 'revise_conflict', ['revision' => $version, 'reason' => $e->getMessage()]);
            return error($e->getMessage(), 409);
        }
        $this->trace($node, 'revise', ['revision' => $seq]);
        return success(['revision' => $seq]);
    }

    public function withdraw(): Response
    {
        $node = PublicNodeModel::find($this->routeId());
        if (!$node || !$this->canAccessNode($node)) {
            return error('无权撤回此节点', 403);
        }
        try {
            PublicReview::edit($node, ['is_visible' => 0, 'public_fields' => 0], $this->request->currentUser->username);
        } catch (\DomainException $e) {
            return error($e->getMessage(), 409);
        }
        $this->trace($node, 'withdraw', ['revision' => $node->review_seq]);
        return success([], '已停止公开');
    }

    private function trace(PublicNodeModel $node, string $action, array $detail): void
    {
        $user = $this->request->currentUser;
        AuditLogger::log('public_node', $action, [
            'user_id' => $user->id, 'user_name' => $user->username, 'target_type' => 'public_node',
            'target_id' => (string) $node->id, 'description' => $node->name . ' / ' . $action, 'detail' => $detail,
            'status' => str_ends_with($action, '_conflict') ? 'failed' : 'success',
        ]);
    }

    public function check(): Response
    {
        $currentUser = $this->request->currentUser;
        $node = PublicNodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        if (!$this->canAccessNode($node)) {
            return error('无权操作该节点', 403, null, 403);
        }

        // 手动检测：强制立即判定（failure_threshold=1，跳过防抖动）
        $config = (new SettingService())->getMonitorConfig();
        $config['failure_threshold'] = 1;

        $result = (new PublicNodeMonitorService())->checkNode($node, $config);

        AuditLogger::log('public_node', 'update', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'public_node',
            'target_id'   => (string) $node->id,
            'description' => '检测公共节点：' . $node->name,
            'detail'      => [
                'frp_type'     => $result['frp_type'],
                'status'       => $result['status'],
                'raw_status'   => $result['raw_status'],
                'tcp_ok'       => $result['tcp']['ok'],
                'latency_ms'   => $result['tcp']['latency_ms'],
                'api_ok'       => $result['api']['ok'],
                'frp_verified' => $result['frp_verified'],
                'proxy_count'  => $result['proxy_count'],
            ],
        ]);

        return success($result, '检测完成');
    }

    /**
     * 手动刷新公共节点 Dashboard Token
     * POST /admin/public-nodes/:id/refresh-token
     *
     * 立即生成新的 32 位随机 Token 写入 DB（仅 xfrp 节点），前台目录与
     * API 随之发布新 Token。不受 token_refresh_hours 到期判断限制，
     * 适用于运维手动轮换场景。
     */
    public function refreshToken(): Response
    {
        $currentUser = $this->request->currentUser;
        $node = PublicNodeModel::find($this->routeId());
        if (!$node) {
            return error('节点不存在', 404, null, 404);
        }

        if (!$this->canAccessNode($node)) {
            return error('无权操作该节点', 403, null, 403);
        }

        if ((string) ($node->frp_type ?? 'frp') !== 'xfrp') {
            return error('仅 XFrp 节点支持 Dashboard Token 刷新', 400);
        }

        try {
            $result = (new TokenRefreshService())->refreshPublicNode($node);
        } catch (\Throwable $e) {
            return error('刷新 Token 失败：' . $e->getMessage(), 500, null, 500);
        }

        AuditLogger::log('public_node', 'update', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'public_node',
            'target_id'   => (string) $node->id,
            'description' => '手动刷新 Dashboard Token：' . $node->name,
            'detail'      => ['old_token_len' => $result['old_token_len'], 'new_token_len' => $result['new_token_len']],
        ]);

        return success($result, 'Token 刷新成功，新 Token 已对外发布');
    }

    /**
     * 批量检测全部已审核公共节点（异步任务化）
     * POST /admin/public-nodes/check-all
     * 对所有已审核通过的公共节点入队批量巡检任务，由队列 worker（php think xfrp:queue-work）执行，
     * 前端通过 GET /admin/jobs/:id 轮询进度与结果。
     */
    public function checkAll(): Response
    {
        if (!$this->isAdmin()) {
            return error('权限不足', 403, null, 403);
        }

        $currentUser = $this->request->currentUser;

        $total = PublicNodeModel::where('audit_status', 'approved')->count();
        if ((int) $total === 0) {
            return success(['job_id' => null, 'total' => 0], '暂无已审核的公共节点');
        }

        $jobId = JobService::push(\app\common\job\PublicNodeHealthCheckBatch::type(), [
            'only_due' => false,
            'operator_id' => (int) $currentUser->id,
            'operator_name' => (string) $currentUser->username,
            'force'    => true,
        ]);

        AuditLogger::log('public_node', 'check_all', [
            'user_id'     => $currentUser->id,
            'user_name'   => $currentUser->username,
            'target_type' => 'public_node',
            'target_id'   => 'batch',
            'description' => "批量检测公共节点任务已入队（{$total} 条）",
            'detail'      => ['job_id' => $jobId, 'total' => $total],
        ]);

        return success([
            'job_id' => $jobId,
            'total'  => (int) $total,
        ], '批量检测任务已提交，请稍后查看进度');
    }

    // ------------------------------------------------------------------
    // 辅助方法
    // ------------------------------------------------------------------

    protected function isAdmin(): bool
    {
        $user = $this->request->currentUser;
        return $user && in_array($user->role, ['superadmin', 'admin'], true);
    }

    /**
     * 是否可访问指定公共节点
     * 管理员可访问所有节点；非管理员仅可访问自己提交的节点（submitter_id）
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
     * 是否可读取指定公共节点详情
     * 所有登录用户均可只读查看任意公共节点（列表已对全部登录用户开放）
     */
    protected function canReadNode(PublicNodeModel $node): bool
    {
        $user = $this->request->currentUser;
        return $this->canAccessNode($node) || ($user !== null && $node->is_visible && $node->audit_status === 'approved');
    }

    /** 保留后台只读目录权限，非管理员且非所有者不得借后台目录读取未公开的连接字段。 */
    private function readableData(PublicNodeModel $node): array
    {
        $data = $node->toArray();
        if ($this->canAccessNode($node)) {
            return $data;
        }
        $fields = $node->is_visible && $node->audit_status === 'approved'
            ? PublicFields::normalize($node->public_fields ?? 0) : 0;
        if (!($fields & PublicFields::ADDRESS)) {
            $data['server_addr'] = '';
            $data['server_port'] = $data['vhost_http_port'] = $data['vhost_https_port'] = 0;
        }
        $data['dashboard_url'] = ($fields & PublicFields::DASHBOARD)
            ? PublicFields::dashboard((string) $node->dashboard_url) : '';
        unset($data['review_pending'], $data['review_seq'], $data['api_base_url'], $data['api_user'], $data['submitter_email'], $data['submitter_ip'],
            $data['submitter_contact'], $data['audit_remark']);
        return $data;
    }

    /**
     * 公共节点基础字段校验（长度限制 + 端口范围 + URL 格式）
     * 与自营节点 validateNodeFields 对齐，防超大输入/存储滥用与非法值。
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
            'description'     => 1000,
            'region'          => 50,
            'country'         => 50,
            'bandwidth_limit' => 50,
            'dashboard_url'   => 500,
            'dashboard_token' => 256,
            'token'           => 256,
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
     * 生成公共节点一键安装命令（仅 xfrp 类型）
     * 委托 PublicNodeService，与前台提交接口共享同一实现，保证脚本一致。
     */
    protected function installCommand(PublicNodeModel $node): string
    {
        return PublicNodeService::installCommand($node, (string) $this->request->domain());
    }
}
