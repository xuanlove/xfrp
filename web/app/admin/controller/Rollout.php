<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\Node;
use app\common\service\{AuditLogger, RolloutChecks, RolloutPlan};
use DomainException;
use think\facade\Db;
use think\Response;

class Rollout extends BaseController
{
    private function admin(callable $handler): Response
    {
        if (!RolloutPlan::authorized($this->request->currentUser)) {
            return error('仅管理员可以管理分批变更', 403);
        }
        try {
            return success($handler());
        } catch (DomainException $e) {
            return error($e->getMessage(), 409);
        }
    }

    private function input(array $keys): array
    {
        $data = $this->request->post();
        if (array_diff(array_keys($data), $keys)) {
            throw new DomainException('包含不允许的字段');
        }
        return $data;
    }

    private function audit(string $action, int $id, array $detail): void
    {
        $user = $this->request->currentUser;
        AuditLogger::log('config', $action, [
            'user_id' => $user->id, 'user_name' => $user->username, 'target_type' => 'rollout',
            'target_id' => (string) $id, 'description' => "分批变更 #{$id} {$action}", 'detail' => $detail,
        ]);
    }

    public function index(): Response
    {
        return $this->admin(function () {
            $groups = Db::name('rollout_groups')->order('id', 'desc')->select()->toArray();
            foreach ($groups as &$g) {
                $g['node_ids'] = json_decode($g['node_ids'], true);
            }
            return [
                'nodes' => Node::field('id,name,region,config_version')->order('id')->select()->toArray(),
                'groups' => $groups,
                'plans' => Db::name('rollouts')->field('id,title,state,author,created_at')->order('id', 'desc')
                    ->page(max(1, (int) $this->request->get('page', 1)), 20)->select()->toArray(),
                'total' => Db::name('rollouts')->count(),
            ];
        });
    }

    public function group(): Response
    {
        return $this->admin(function () {
            $data = $this->input(['name', 'node_ids']);
            $name = is_string($data['name'] ?? null) ? trim($data['name']) : '';
            $ids = RolloutPlan::ids($data['node_ids'] ?? null);
            if ($name === '' || mb_strlen($name) > 80 || Db::name('rollout_groups')->where('name', $name)->find()
                || Node::whereIn('id', $ids)->count() !== count($ids)) {
                throw new DomainException('请使用未占用的分组名并核对自营节点');
            }
            $id = (int) Db::name('rollout_groups')->insertGetId(['name' => $name, 'node_ids' => json_encode($ids)]);
            $this->audit('create_group', $id, ['nodes' => $ids]);
            return ['id' => $id];
        });
    }

    public function removeGroup(): Response
    {
        return $this->admin(function () {
            $id = (int) $this->request->route('id');
            if (!Db::name('rollout_groups')->where('id', $id)->delete()) {
                throw new DomainException('分组不存在');
            }
            $this->audit('remove_group', $id, []);
            return [];
        });
    }

    public function create(): Response
    {
        return $this->admin(function () {
            $data = $this->input(['title', 'group_id', 'node_ids', 'allowPorts', 'batch_size']);
            $ids = RolloutPlan::ids($data['node_ids'] ?? null);
            if (isset($data['group_id'])) {
                $group = is_int($data['group_id']) ? Db::name('rollout_groups')->find($data['group_id']) : null;
                if (!$group || json_decode($group['node_ids'], true) !== $ids) {
                    throw new DomainException('分组成员已变更，请刷新核对');
                }
            }
            $size = $data['batch_size'] ?? 2;
            $title = is_string($data['title'] ?? null) ? trim($data['title']) : '';
            $ports = RolloutChecks::ports($data['allowPorts'] ?? null);
            $id = RolloutPlan::create($title, $ids, $ports, is_int($size) ? $size : 0,
                $this->request->currentUser, $this->request->ip());
            $this->audit('preview', $id, ['nodes' => $ids, 'allowPorts' => $ports]);
            return RolloutPlan::view($id);
        });
    }

    public function read(): Response
    {
        return $this->admin(fn() => RolloutPlan::view((int) $this->request->route('id')));
    }

    public function act(): Response
    {
        return $this->admin(function () {
            $data = $this->input(['revision', 'action', 'node_ids', 'node_id', 'note']);
            $id = (int) $this->request->route('id');
            RolloutPlan::action($id, $data, $this->request->currentUser, $this->request->ip());
            $this->audit($data['action'], $id, array_intersect_key($data, array_flip(['revision','node_ids','node_id'])));
            return RolloutPlan::view($id);
        });
    }
}
