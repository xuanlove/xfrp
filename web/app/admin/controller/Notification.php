<?php
declare(strict_types=1);

namespace app\admin\controller;

use app\BaseController;
use app\common\service\{AuditLogger, NotificationLog};
use think\facade\Db;
use think\Response;

class Notification extends BaseController
{
    public function index(): Response
    {
        if (!in_array($this->request->currentUser->role, ['superadmin','admin'], true)) {
            return error('权限不足', 403);
        }
        $query = Db::name('notification_attempts');
        $event = trim((string) $this->request->get('event_id', ''));
        if ($event !== '') {
            $query->where('event_id', $event);
        }
        $page = $query->field('id,event_id,event_type,channel,node_id,attempt_no,operator_name,created_at,started_at,finished_at,state,detail,job_id')
            ->order('id','desc')->paginate(20);
        $items = $page->items();
        foreach ($items as &$item) {
            $item['can_resend'] = in_array($item['state'], ['uncertain','rejected'], true)
                && ($item['finished_at'] || time() - $item['started_at'] >= 90)
                && !Db::name('notification_attempts')->where('event_id', $item['event_id'])
                    ->where('channel', $item['channel'])->where('attempt_no','>', $item['attempt_no'])->find();
            if ($item['job_id']) {
                $item['job_status'] = Db::name('jobs')->where('id', $item['job_id'])->value('status');
            }
        }
        return success(['items'=>$items, 'total'=>$page->total(), 'signed'=>NotificationLog::signed()]);
    }

    public function deliver(): Response
    {
        $actor = $this->request->currentUser;
        if ($actor->role !== 'superadmin') {
            return error('仅超级管理员可以测试或补发', 403);
        }
        if ($this->request->post('confirm') !== true) {
            return error('请先确认投递', 409);
        }
        $id = (int) $this->request->route('id', 0);
        try {
            return Db::transaction(function () use ($id, $actor) {
                if ($id) {
                    NotificationLog::resend($id, $actor);
                    $event = Db::name('notification_attempts')->where('id',$id)->value('event_id');
                } else {
                    $event = NotificationLog::test($actor, (string) $this->request->post('channel', ''));
                }
                AuditLogger::log('system', $id ? 'notification_resend' : 'notification_test', [
                    'user_id'=>$actor->id, 'user_name'=>$actor->username, 'target_type'=>'notification',
                    'target_id'=>$event, 'description'=>$id ? '已确认补发' : '测试投递', 'detail'=>['previous_id'=>$id],
                ]);
                return success(['event_id'=>$event]);
            });
        } catch (\DomainException $e) {
            return error($e->getMessage(), 409);
        }
    }
}
