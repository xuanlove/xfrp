<?php
declare(strict_types=1);

namespace app\common\job;

use app\common\model\{Job, Node, PublicNode, User};
use app\common\service\{NodeMonitorService, PublicNodeMonitorService, SettingService};

/** 新任务类型防止旧 Worker 将单台复查误执行为全量巡检。 */
class NodeRecheck implements JobHandler
{
    public static function type(): string
    {
        return 'node_recheck';
    }

    public function handle(array $payload, Job $job): array
    {
        $public = $job->type === 'public_node_recheck';
        $user = User::find((int) ($payload['operator_id'] ?? 0));
        $roles = $public ? ['superadmin', 'admin'] : ['superadmin', 'admin', 'operator'];
        if (!$user || (int) $user->status !== 1 || !in_array($user->role, $roles, true)) {
            throw new \RuntimeException('复查权限已变更');
        }
        $id = (int) $payload['node_id'];
        $node = $public ? PublicNode::where('audit_status', 'approved')->find($id) : Node::find($id);
        if (!$node) {
            throw new \RuntimeException('节点不存在或不可用');
        }
        $config = (new SettingService())->getMonitorConfig();
        $config['failure_threshold'] = 1;
        $service = $public ? new PublicNodeMonitorService() : new NodeMonitorService();
        $item = $service->checkNode($node, $config);
        return ['total' => 1, 'checked' => 1, 'items' => [$item]];
    }
}
