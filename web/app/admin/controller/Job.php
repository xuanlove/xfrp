<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\Job as JobModel;
use app\common\service\{JobService, JobView, Operations, AuditLogger};
use think\facade\Db;
use think\Response;

/**
 * 异步任务控制器
 * 查询任务队列状态与进度，配合批量 AI 审核等异步功能的前端轮询。
 */
class Job extends BaseController
{
    /**
     * 任务列表 + 队列统计
     * GET /admin/jobs?status=&type=&keyword=&page=&pageSize=
     */
    public function index(): Response
    {
        if (!$this->canView()) {
            return error('权限不足', 403, null, 403);
        }

        $query = JobModel::order('id', 'desc');
        if ($this->request->currentUser->role === 'operator') {
            $query->whereIn('type', JobView::OPERATOR);
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
            $date = (string) $this->request->get($key, '');
            if ($date !== '') {
                if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || !checkdate((int) substr($date, 5, 2), (int) substr($date, 8), (int) substr($date, 0, 4))) {
                    return error('日期格式错误', 400, null, 400);
                }
                $query->where('create_time', $op, $date . ($key === 'from' ? ' 00:00:00' : ' 23:59:59'));
            }
        }
        if ($this->request->get('scope') === 'node' && $this->request->currentUser->role !== 'operator') {
            $query->whereIn('type', JobView::OPERATOR);
        }
        $node = (int) $this->request->get('node_id', 0);
        if ($node > 0) {
            // 精确匹配单目标及历史批次内的节点 ID，避免 #1 匹配到 #10。
            $table = Db::connect()->getConfig('prefix') . 'jobs';
            $match = config('database.default') === 'sqlite'
                ? "json_extract(payload, '$.node_id') = CAST(? AS INTEGER) OR EXISTS (
                    SELECT 1 FROM json_each({$table}.result, '$.items') AS entry
                    WHERE json_extract(entry.value, '$.id') = CAST(? AS INTEGER))"
                : "JSON_EXTRACT(payload, '$.node_id') = CAST(? AS UNSIGNED)
                    OR JSON_CONTAINS(result, JSON_OBJECT('id', CAST(? AS UNSIGNED)), '$.items')";
            $query->whereRaw("({$match})", [$node, $node]);
        }

        $status = (string) $this->request->get('status', '');
        if ($status !== '') {
            $query->where('status', $status);
        }

        $type = (string) $this->request->get('type', '');
        if ($type !== '') {
            $query->where('type', $type);
        }

        $keyword = (string) $this->request->get('keyword', '');
        if ($keyword !== '') {
            if (ctype_digit($keyword)) {
                $query->where('id', (int) $keyword);
            } else {
                $query->whereLike('type', '%' . $keyword . '%');
            }
        }

        $pageSize = (int) $this->request->get('pageSize', 20);
        $pageSize = max(1, min(100, $pageSize));

        $paginator = $query->paginate($pageSize);

        return success([
            'items'    => array_map(fn ($job) => JobView::present($job, false), $paginator->items()),
            'total'    => $paginator->total(),
            'page'     => $paginator->currentPage(),
            'pageSize' => $paginator->listRows(),
            'stats'    => JobService::stats(),
        ]);
    }

    /**
     * 任务详情（含进度 result / 失败原因）
     * GET /admin/jobs/:id
     */
    public function read(): Response
    {
        if (!$this->canView()) {
            return error('权限不足', 403, null, 403);
        }

        $job = JobModel::find((int) $this->request->route('id', 0));
        if (!$job) {
            return error('任务不存在', 404, null, 404);
        }
        if (!$this->canRead($job)) {
            return error('权限不足', 403, null, 403);
        }
        return success(JobView::present($job));
    }

    public function operations(): Response
    {
        if (!$this->canView()) {
            return error('权限不足', 403, null, 403);
        }
        return success(Operations::overview());
    }

    private function canRead(JobModel $job): bool
    {
        return $this->canView() && ($this->request->currentUser->role !== 'operator'
            || in_array($job->type, JobView::OPERATOR, true));
    }

    public function recheck(): Response
    {
        $job = JobModel::find((int) $this->request->route('id', 0));
        if (!$job || !$this->canRead($job)) {
            return error('无权复查此任务', 403, null, 403);
        }
        $id = (int) $this->request->post('node_id', 0);
        if ($id < 1 || $job->status !== 'completed' || !in_array($job->type, JobView::CHECKS, true)) {
            return error('只能复查已完成巡检中的异常节点', 409, null, 409);
        }
        $eligible = false;
        foreach ($job->result['items'] ?? [] as $item) {
            if ((int) $item['id'] === $id && JobView::failed($item)) {
                $eligible = true;
                break;
            }
        }
        if (!$eligible) {
            return error('该节点没有明确的巡检故障', 409, null, 409);
        }
        $key = $job->id . ':' . $id;
        $type = str_starts_with($job->type, 'public_') ? 'public_node_recheck' : 'node_recheck';
        $user = $this->request->currentUser;
        try {
            $child = JobService::push($type, [
                'node_id' => $id, 'parent_id' => (int) $job->id,
                'operator_id' => (int) $user->id, 'operator_name' => (string) $user->username,
            ], 0, 'default', $key);
        } catch (\Throwable $e) {
            $existing = JobModel::where('recheck_key', $key)->find();
            if (!$existing) {
                throw $e;
            }
            return success(['job_id' => (int) $existing->id, 'existing' => true]);
        }
        AuditLogger::log('node', 'recheck', [
            'user_id' => $user->id, 'user_name' => $user->username,
            'target_type' => 'job', 'target_id' => (string) $child,
            'description' => "复查巡检任务 #{$job->id} 的节点 #{$id}",
            'detail' => ['parent_id' => $job->id, 'node_id' => $id, 'type' => $type],
        ]);
        return success(['job_id' => $child, 'existing' => false]);
    }

    /**
     * 是否有任务队列查看权限（superadmin / admin / operator）
     * 任务 payload/result 含节点与操作者信息；operator 可触发节点批量巡检
     * 并轮询进度（Node::checkAll），故允许管理节点角色查看，仅拦截 viewer。
     */
    protected function canView(): bool
    {
        $user = $this->request->currentUser;
        return $user && in_array($user->role, ['superadmin', 'admin', 'operator'], true);
    }
}
