<?php

namespace app\common\model;

use think\Model;

/**
 * 异步任务模型
 * payload/result 为 JSON 字符串，通过访问器自动转换
 */
class Job extends Model
{
    protected $name = 'jobs';

    protected $autoWriteTimestamp = 'datetime';

    protected $type = [
        'attempts'     => 'integer',
        'max_attempts' => 'integer',
    ];

    protected $append = ['status_text'];

    /**
     * payload 自动解 JSON
     */
    public function getPayloadAttr($value)
    {
        $data = json_decode((string) $value, true);
        return is_array($data) ? $data : [];
    }

    /**
     * result 自动解 JSON
     */
    public function getResultAttr($value)
    {
        $data = json_decode((string) $value, true);
        return is_array($data) ? $data : null;
    }

    /**
     * 状态中文文本
     */
    public function getStatusTextAttr($value, $data)
    {
        $map = [
            'pending'    => '等待执行',
            'processing' => '执行中',
            'completed'  => '已完成',
            'failed'     => '失败',
        ];
        $status = $data['status'] ?? '';
        return $map[$status] ?? $status;
    }
}
