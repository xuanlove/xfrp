<?php
declare(strict_types=1);

namespace app\common\model;

use think\Model;

/**
 * 邀请码模型
 * 用于邀请注册模式：批量生成、状态跟踪、注册时核销
 */
class InviteCode extends Model
{
    // 表名（自动加前缀 xfrp_）
    protected $name = 'invite_codes';

    // 自动写入时间戳
    protected $autoWriteTimestamp = 'datetime';

    // 字段类型转换
    protected $type = [
        'id'         => 'integer',
        'created_by' => 'integer',
        'used_by'    => 'integer',
    ];

    /**
     * 状态中文文本
     */
    public function getStatusTextAttr($value, $data)
    {
        $map = [
            'unused' => '未使用',
            'used'   => '已使用',
            'expired'=> '已过期',
        ];
        $status = $data['status'] ?? '';
        return $map[$status] ?? $status;
    }

    /**
     * 是否已过期
     */
    public function getIsExpiredAttr($value, $data): bool
    {
        $expiresAt = $data['expires_at'] ?? '';
        if ($expiresAt === '' || $expiresAt === null) {
            return false;
        }
        return strtotime((string) $expiresAt) < time();
    }

    /**
     * 是否可用（unused 且未过期）
     */
    public function isAvailable(): bool
    {
        if ($this->status !== 'unused') {
            return false;
        }
        $expiresAt = $this->expires_at;
        if ($expiresAt === '' || $expiresAt === null) {
            return true;
        }
        return strtotime((string) $expiresAt) >= time();
    }

    /**
     * 批量生成邀请码（静态快捷方法）
     *
     * @param int    $count      生成数量
     * @param int    $createdBy  创建者用户 ID
     * @param string $createdName 创建者用户名
     * @param int    $ttl        有效期秒数（0=永不过期）
     * @param string $remark     备注
     * @return array 生成的邀请码列表（含 code 与模型对象）
     */
    public static function batchGenerate(int $count, int $createdBy, string $createdName, int $ttl = 0, string $remark = ''): array
    {
        $count = max(1, min(500, $count));
        $expiresAt = $ttl > 0 ? date('Y-m-d H:i:s', time() + $ttl) : null;

        $list = [];
        $now = date('Y-m-d H:i:s');
        for ($i = 0; $i < $count; $i++) {
            $code = self::generateCode();
            $list[] = [
                'code'         => $code,
                'created_by'   => $createdBy ?: null,
                'created_name' => $createdName,
                'status'       => 'unused',
                'expires_at'   => $expiresAt,
                'remark'       => $remark,
                'create_time'  => $now,
                'update_time'  => $now,
            ];
        }
        // 批量插入
        $model = new self();
        $model->saveAll($list);

        // 返回 code 列表
        return array_column($list, 'code');
    }

    /**
     * 生成单条邀请码（12 位大写字母+数字，去除易混淆字符）
     */
    public static function generateCode(int $length = 12): string
    {
        $charset = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';
        $n = strlen($charset);
        $code = '';
        for ($i = 0; $i < $length; $i++) {
            $code .= $charset[random_int(0, $n - 1)];
        }
        // 极低概率碰撞，重试一次
        if (self::where('code', $code)->find()) {
            return self::generateCode($length);
        }
        return $code;
    }
}
