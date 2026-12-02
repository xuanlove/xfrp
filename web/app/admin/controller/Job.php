<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\model\Job as JobModel;
use app\common\service\JobService;
use think\Response;

/**
 * 异步任务控制器（只读）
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

        $status = (string) $this->request->get('status', '');
        if ($status !== '') {
            $query->where('status', $status);
        }

        $type = (string) $this->request->get('type', '');
        if ($type !== '') {
            $query->whereLike('type', '%' . $type . '%');
        }

        $keyword = (string) $this->request->get('keyword', '');
        if ($keyword !== '') {
            $query->whereLike('type|payload|error', '%' . $keyword . '%');
        }

        $pageSize = (int) $this->request->get('pageSize', 20);
        $pageSize = max(1, min(100, $pageSize));

        $paginator = $query->paginate($pageSize);

        return success([
            'items'    => $paginator->items(),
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
        return success($job);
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
