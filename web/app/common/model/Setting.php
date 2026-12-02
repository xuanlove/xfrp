<?php
declare(strict_types=1);

namespace app\common\model;

use think\Model;

/**
 * 系统设置模型
 * key-value 结构，键名与 SettingService::ALLOWED_KEYS 对齐
 */
class Setting extends Model
{
    // 表名（自动加前缀 xfrp_）
    protected $name = 'settings';

    // 自动写入时间戳（仅 update_time，settings 表无 create_time）
    protected $autoWriteTimestamp = 'datetime';
    protected $createTime = false;

    // 字段类型转换
    protected $type = [
        'id' => 'integer',
    ];

    /**
     * key 访问器统一小写（防止大小写不一致）
     */
    public function setKeyAttr($value)
    {
        return strtolower((string) $value);
    }

    /**
     * 按 key 获取值（静态快捷方法）
     */
    public static function getValue(string $key, string $default = ''): string
    {
        $row = self::where('key', $key)->find();
        return $row ? (string) $row->value : $default;
    }
}
