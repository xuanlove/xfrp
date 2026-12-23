<?php
// +----------------------------------------------------------------------
// | XFrp api 公共节点前台接口
// +----------------------------------------------------------------------

namespace app\api\controller;

use app\BaseController;
use app\common\model\Node as NodeModel;
use app\common\model\NodeStat;
use app\common\model\PublicNode as PublicNodeModel;
use app\common\model\User as UserModel;
use app\common\service\AuditLogger;
use app\common\service\DirectoryQuality;
use app\common\service\PublicReview;
use app\common\service\AuthCookie;
use app\common\service\ConfigDeployment;
use app\common\service\PublicFields;
use app\common\service\Encryptor;
use app\common\service\JwtService;
use app\common\service\PublicNodeService;
use app\common\service\RateLimiter;

/**
 * 公共节点前台接口
 * - list   前台列表（仅 approved+visible，脱敏）
 * - detail 单条详情（脱敏）
 * - submit 社区提交公共节点
 */
class PublicNode extends BaseController
{
    /** 提交限速：同一 IP 每小时最多提交次数 */
    protected const SUBMIT_HOURLY_LIMIT = 5;

    /** 提交限速：同一 IP 待审核（pending）提交数量上限 */
    protected const SUBMIT_PENDING_LIMIT = 3;

    /**
     * 公共节点列表（按公开范围返回字段）
     * GET /api/public/nodes
     */
    public function list()
    {
        $request = $this->request;

        // 基础查询：前台可见 + 已审核通过
        $query = PublicNodeModel::where('is_visible', 1)
            ->where('audit_status', 'approved');

        // 筛选 tag：official / public
        $tag = (string) $request->get('tag', '');
        if (in_array($tag, ['official', 'public'], true)) {
            $query->where('tag', $tag);
        }

        // 筛选 region
        $region = (string) $request->get('region', '');
        if ($region !== '') {
            $query->where('region', $region);
        }

        // 筛选 status：online / offline
        $status = (string) $request->get('status', '');
        $quality = new DirectoryQuality(time());
        if ($status === 'recent') {
            $quality->filter($query);
        } elseif (in_array($status, ['online', 'offline'], true)) {
            $query->where('status', $status);
        }

        // 关键字搜索（按名称模糊匹配）
        $keyword = (string) $request->get('keyword', '');
        if ($keyword !== '') {
            $query->whereLike('name', '%' . $keyword . '%');
        }

        // 排序：sort DESC, id ASC
        $query->order('sort', 'desc')->order('id', 'asc');

        // 分页
        $pageSize = (int) $request->get('page_size', 20);
        if ($pageSize < 1) {
            $pageSize = 20;
        }
        if ($pageSize > 100) {
            $pageSize = 100;
        }

        $paginator = $query->paginate($pageSize);

        // 按公开范围返回字段
        $items = [];
        $stats = $quality->forNodes($paginator->items());
        foreach ($paginator->items() as $item) {
            $items[] = $this->publicNodeData($item) + ['quality' => $stats[$item->id]];
        }

        return success([
            'items'    => $items,
            'total'    => $paginator->total(),
            'page'     => $paginator->currentPage(),
            'pageSize' => $paginator->listRows(),
        ]);
    }

    /**
     * 自营节点列表（后台节点管理中标记为公开显示的节点）
     * GET /api/public/nodes/featured
     * 返回 xfrp_nodes 中 is_public=1 的节点，用于公开页面置顶展示。
     * 除基本信息外，附带：
     *  - connect：frpc 连接配置（server_addr/server_port/auth token/tls）
     *  - stats：最新状态快照（客户端数/流量/连接数/代理类型）
     */
    public function featured()
    {
        $nodes = NodeModel::where('is_public', 1)
            ->order('id', 'desc')
            ->select();

        $items = [];
        foreach ($nodes as $node) {
            $fields = PublicFields::normalize($node->public_fields ?? 0);
            $config = ($fields & PublicFields::ADDRESS) ? ConfigDeployment::publishedConfig($node)['config'] : [];
            if (!is_array($config)) {
                $config = [];
            }
            $auth      = $config['auth'] ?? [];
            $transport = $config['transport'] ?? [];
            $tls       = $transport['tls'] ?? [];

            // 最新状态快照
            $stat = NodeStat::where('node_id', $node->id)
                ->order('snapshot_at', 'desc')
                ->find();

            $items[] = [
                'id'              => (int) $node->id,
                'name'            => (string) $node->name,
                'tag'             => (string) $node->tag,
                'region'          => (string) ($node->region ?? ''),
                'country'         => (string) ($node->country ?? ''),
                'status'          => (string) $node->status,
                'description'     => (string) ($node->description ?? ''),
                'is_free'         => (int) ($node->is_free ?? 0),
                'bandwidth_limit' => (string) ($node->bandwidth_limit ?? ''),
                'dashboard_url'   => ($fields & PublicFields::DASHBOARD) ? PublicFields::dashboard((string) $node->dashboard_url) : '',
                'dashboard_token' => ($fields & PublicFields::LOGIN) && PublicFields::dashboard((string) $node->dashboard_url) !== '' ? (string) $node->dashboard_token : '',
                'frps_version'    => (string) ($node->frps_version ?? ''),
                // 连接配置信息（仅公开 frpc 连接认证 auth.token，不公开节点管理令牌 node_token）
                'connect'         => [
                    'server_addr' => ($fields & PublicFields::ADDRESS) ? (string) $node->server_addr : '',
                    'server_port' => ($fields & PublicFields::ADDRESS) ? (int) $node->server_port : 0,
                    'token'       => ($fields & PublicFields::TOKEN) ? (string) ($auth['token'] ?? '') : '',
                    'auth_method' => (string) ($auth['method'] ?? 'token'),
                    'tls'         => (bool) ($tls['force'] ?? false),
                    'tcp_mux'     => (bool) ($transport['tcpMux'] ?? true),
                ],
                // 状态信息（最新快照）
                'stats'           => $stat ? [
                    'client_counts'     => (int) ($stat->client_counts ?? 0),
                    'total_traffic_in'  => (int) ($stat->total_traffic_in ?? 0),
                    'total_traffic_out' => (int) ($stat->total_traffic_out ?? 0),
                    'cur_conns'         => (int) ($stat->cur_conns ?? 0),
                    'proxy_type_counts' => $stat->proxy_type_counts ?? [],
                    'snapshot_at'       => (string) ($stat->snapshot_at ?? ''),
                ] : null,
            ];
        }

        return success($items);
    }

    /**
     * 公共节点详情（按公开范围返回字段）
     * GET /api/public/nodes/:id
     */
    public function detail(int $id)
    {
        $node = PublicNodeModel::where('is_visible', 1)
            ->where('audit_status', 'approved')
            ->find($id);

        if (!$node) {
            return error('节点不存在或不可见', 404, null, 404);
        }

        return success($this->publicNodeData($node) + [
            'quality' => (new DirectoryQuality(time()))->forNodes([$node])[$node->id],
        ]);
    }

    /**
     * 构建公共节点按公开范围返回字段
     */
    protected function publicNodeData(PublicNodeModel $node): array
    {
        // 解密 frps 连接 token（AES-256-GCM 存储）
        $token = '';
        $fields = PublicFields::normalize($node->public_fields ?? 0);
        if (($fields & PublicFields::TOKEN) && !empty($node->token)) {
            try {
                $token = Encryptor::instance()->decrypt((string) $node->token);
            } catch (\Throwable $e) {
                $token = '';
            }
        }

        return [
            'id'              => (int) $node->id,
            'name'            => (string) $node->name,
            'tag'             => (string) $node->tag,
            'tag_text'        => (string) ($node->tag_text ?? ''),
            'region'          => (string) ($node->region ?? ''),
            'country'         => (string) ($node->country ?? ''),
            'server_addr'     => ($fields & PublicFields::ADDRESS) ? (string) $node->server_addr : '',
            'server_port'     => ($fields & PublicFields::ADDRESS) ? (int) $node->server_port : 0,
            'token'           => $token,
            'has_token'       => $token !== '',
            'frp_type'        => (string) ($node->frp_type ?? 'frp'),
            'frp_type_text'   => (string) ($node->frp_type_text ?? ''),
            'status'          => (string) $node->status,
            'status_text'     => (string) ($node->status_text ?? ''),
            'proxy_count'     => (int) ($node->proxy_count ?? 0),
            'traffic_in'      => (int) ($node->traffic_in ?? 0),
            'traffic_out'     => (int) ($node->traffic_out ?? 0),
            // vhost 端口（来源于 frps Dashboard API 检测，0=未启用）
            'vhost_http_port'  => ($fields & PublicFields::ADDRESS) ? (int) ($node->vhost_http_port ?? 0) : 0,
            'vhost_https_port' => ($fields & PublicFields::ADDRESS) ? (int) ($node->vhost_https_port ?? 0) : 0,
            'is_free'         => (int) ($node->is_free ?? 0),
            'bandwidth_limit' => (string) ($node->bandwidth_limit ?? ''),
            'description'     => (string) ($node->description ?? ''),
            'dashboard_url'   => ($fields & PublicFields::DASHBOARD) ? PublicFields::dashboard((string) $node->dashboard_url) : '',
            // Dashboard 免密访问 token（仅 xfrp 节点配置，明文发布供 ?token= 参数使用）
            'dashboard_token' => ($fields & PublicFields::LOGIN) && PublicFields::dashboard((string) $node->dashboard_url) !== '' ? (string) $node->dashboard_token : '',
        ];
    }

    /**
     * 社区提交公共节点（需登录）
     * POST /api/public/nodes/submit
     * 鉴权：Authorization: Bearer <token>（复用后台登录 JWT）
     * 审核：admin/superadmin 直接通过并可见；其他角色待审核、不可见
     * 限速：同一 IP 每小时最多 5 次；待审核（pending）提交最多 3 条
     */
    public function submit()
    {
        // 登录鉴权：提交者身份来自 JWT，不再从表单读取
        $user = $this->authenticateUser();
        if (!$user) {
            return error('请先登录后提交', 401, null, 401);
        }

        // 白名单字段：仅接受以下字段，防止多余字段污染数据库
        $data = $this->request->only([
            'name', 'server_addr', 'server_port',
            'region', 'country', 'dashboard_url',
            'token', 'description', 'is_free', 'bandwidth_limit',
            'frp_type', 'api_base_url', 'api_user', 'api_password', 'node_token',
        ], 'param');

        // 必填字段校验
        $required = ['name', 'server_addr', 'server_port'];
        foreach ($required as $field) {
            if (!isset($data[$field]) || $data[$field] === '' || $data[$field] === null) {
                return error('缺少必填字段：' . $field, 1, null, 400);
            }
        }

        // 频率限速（滑动窗口，按 IP）
        $ip = (string) $this->request->ip();
        $rateKey = 'public_submit_' . $ip;
        if (!RateLimiter::allow($rateKey, self::SUBMIT_HOURLY_LIMIT, 3600)) {
            $wait = RateLimiter::retryAfter($rateKey, 3600);
            $waitMin = (int) ceil($wait / 60);
            return error("提交过于频繁，请 {$waitMin} 分钟后再试", 429, null, 429);
        }

        // 同 IP 待审核数量上限（防止堆积滥用，间接保护 AI 审核 API 成本）
        $pendingCount = (int) PublicNodeModel::where('audit_status', 'pending')
            ->where('submitter_ip', $ip)
            ->count();
        if ($pendingCount >= self::SUBMIT_PENDING_LIMIT) {
            return error('您有 ' . $pendingCount . ' 条提交正在等待审核，请耐心等待处理后再提交', 429, null, 429);
        }

        // 字段长度限制，防止超大输入或存储滥用
        $lengthLimits = [
            'name'             => 100,
            'server_addr'      => 255,
            'description'      => 1000,
            'region'           => 50,
            'country'          => 50,
            'dashboard_url'    => 500,
            'token'            => 256,
            'bandwidth_limit'  => 50,
            'api_base_url'     => 500,
            'api_user'         => 100,
            'api_password'     => 256,
            'node_token'       => 256,
        ];
        foreach ($lengthLimits as $field => $maxLen) {
            if (isset($data[$field]) && mb_strlen((string) $data[$field]) > $maxLen) {
                return error("字段 {$field} 长度超过限制（最多 {$maxLen} 字符）", 1, null, 400);
            }
        }

        // 端口范围校验
        $serverPort = (int) ($data['server_port']);
        if ($serverPort < 1 || $serverPort > 65535) {
            return error('服务器端口必须在 1-65535 范围内', 1, null, 400);
        }

        // 服务器地址格式校验（IP 或域名，不含路径/协议/特殊字符）
        $serverAddr = (string) $data['server_addr'];
        if (!filter_var($serverAddr, FILTER_VALIDATE_IP) &&
            !preg_match('/^[a-zA-Z0-9]([a-zA-Z0-9\-\.]*[a-zA-Z0-9])?$/', $serverAddr)) {
            return error('服务器地址格式不正确（应为 IP 或域名）', 1, null, 400);
        }

        // frp_type 枚举校验
        $frpType = (string) ($data['frp_type'] ?? 'frp');
        if (!in_array($frpType, ['frp', 'xfrp'], true)) {
            $frpType = 'frp';
        }

        // 同名节点检查，避免重复提交
        if (PublicNodeModel::where('name', $data['name'])->find()) {
            return error('同名节点已存在，请勿重复提交', 1, null, 409);
        }

        // 创建为待审核、不可见状态
        // token 加密存储
        $plainToken = (string) ($data['token'] ?? '');
        // xfrp 敏感字段加密存储
        $plainApiPassword = (string) ($data['api_password'] ?? '');
        $plainNodeToken = (string) ($data['node_token'] ?? '');
        // xfrp 节点未提供心跳令牌时自动生成（与后台录入一致，保证心跳可用）
        if ($plainNodeToken === '' && $frpType === 'xfrp') {
            $plainNodeToken = PublicNodeModel::genNodeToken();
        }

        // Admin API 签名密钥：xfrp 节点独立生成，避免与心跳 token 同源
        // （单密钥泄露会导致全链路沦陷），与后台 create() 对齐。
        // 提交表单不暴露此字段，始终自动生成。
        $plainAdminSecret = '';
        if ($frpType === 'xfrp') {
            $plainAdminSecret = PublicNodeModel::genAdminSecret();
        }

        // 提交者信息来自登录用户（审核结果邮件通知用邮箱）
        $submitterName = !empty($user->nickname) ? (string) $user->nickname : (string) $user->username;
        $submitterEmail = (string) ($user->email ?? '');

        // 审核状态：admin/superadmin 直接通过并可见；其他角色待审核、不可见
        $isAdmin = in_array($user->role, ['superadmin', 'admin'], true);

        try {
            \app\common\service\PublicNodeEndpoint::validateHost($serverAddr);
        } catch (\DomainException $e) {
            return error($e->getMessage(), 400);
        }
        $node = PublicReview::create([
            'name'              => (string) $data['name'],
            'tag'               => 'public',
            'region'            => (string) ($data['region'] ?? ''),
            'country'           => (string) ($data['country'] ?? ''),
            'server_addr'       => $serverAddr,
            'server_port'       => $serverPort,
            'dashboard_url'     => (string) ($data['dashboard_url'] ?? ''),
            'token'             => $plainToken !== '' ? Encryptor::instance()->encrypt($plainToken) : '',
            'description'       => (string) ($data['description'] ?? ''),
            'is_free'           => isset($data['is_free']) ? (int) $data['is_free'] : 1,
            'bandwidth_limit'   => (string) ($data['bandwidth_limit'] ?? ''),
            'frp_type'          => $frpType,
            'api_base_url'      => (string) ($data['api_base_url'] ?? ''),
            'api_user'          => (string) ($data['api_user'] ?? ''),
            'api_password'      => $plainApiPassword !== '' ? Encryptor::instance()->encrypt($plainApiPassword) : '',
            'node_token'        => $plainNodeToken !== '' ? Encryptor::instance()->encrypt($plainNodeToken) : '',
            'admin_secret'      => $plainAdminSecret !== '' ? Encryptor::instance()->encrypt($plainAdminSecret) : '',
            'source'            => 'submit',
            'submitter_id'      => (int) $user->id,
            'submitter_name'    => $submitterName,
            'submitter_contact' => $submitterEmail,
            'submitter_email'   => $submitterEmail,
            'submitter_ip'      => $ip,
            'audit_status'      => $isAdmin ? 'approved' : 'pending',
            'status'            => 'unknown',
            'is_visible'        => $isAdmin ? 1 : 0,
        ]);

        // 记录一次成功提交（滑动窗口计数）

        // 记录审计日志
        AuditLogger::log('public_node', 'submit', [
            'user_id'      => (int) $user->id,
            'user_name'    => (string) $user->username,
            'target_type'  => 'public_node',
            'target_id'    => (string) $node->id,
            'description'  => '社区提交公共节点：' . $node->name,
            'detail'       => [
                'name'           => $node->name,
                'server_addr'    => $data['server_addr'],
                'submitter_name' => $submitterName,
                'audit_status'   => $isAdmin ? 'approved' : 'pending',
            ],
            'status'       => 'success',
        ]);

        $msg = $isAdmin ? '提交成功，节点已发布' : '已提交，等待管理员审核';

        // xfrp 节点：为提交者生成一键安装脚本，使其可立即部署 frps 并上报心跳。
        // 凭据均为提交者本人在表单中填写/系统自动生成，回传不涉及额外泄露。
        // 非管理员提交虽待审核，仍需先部署 frps 才能让管理员在审核时核实连通性。
        $installCommand = '';
        if ($frpType === 'xfrp') {
            $installCommand = PublicNodeService::installCommand($node, (string) $this->request->domain());
        }

        return success(
            [
                'id'              => $node->id,
                'audit_status'    => $isAdmin ? 'approved' : 'pending',
                'install_command' => $installCommand,
            ],
            $msg
        );
    }

    /**
     * 从 Authorization: Bearer <token> 头或 httpOnly Cookie 解析并校验登录用户
     * 复用后台登录 JWT（JwtService），无效/过期/禁用返回 null
     */
    protected function authenticateUser(): ?UserModel
    {
        $token = '';
        $authorization = (string) $this->request->header('authorization', '');
        if (stripos($authorization, 'Bearer ') === 0) {
            $token = trim(substr($authorization, 7));
        }
        // S5：浏览器端登录态存 httpOnly Cookie，回退读取
        if ($token === '') {
            $token = (string) $this->request->cookie(AuthCookie::NAME, '');
        }
        if ($token === '') {
            return null;
        }

        try {
            $jwt = new JwtService();
            $payload = $jwt->verifySession($token);
        } catch (\Throwable $e) {
            return null;
        }

        $userId = (int) ($payload->user_id ?? ($payload->sub ?? 0));
        if ($userId <= 0) {
            return null;
        }

        $user = UserModel::find($userId);
        if (!$user || (int) $user->status !== 1 || (int) $user->must_change_password === 1
            || !$jwt->matchesCredentials($payload, $user)) {
            return null;
        }

        return $user;
    }
}
