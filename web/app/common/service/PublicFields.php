<?php
declare(strict_types=1);

namespace app\common\service;

/** 目录可见性独立于字段授权。依赖项关闭时，同时撤销其子项。 */
final class PublicFields
{
    public const ADDRESS = 1;
    public const TOKEN = 2;
    public const DASHBOARD = 4;
    public const LOGIN = 8;

    public static function normalize(mixed $value): int
    {
        if (!is_int($value) && !(is_string($value) && ctype_digit($value))) {
            return 0;
        }
        $bits = (int) $value;
        if ($bits < 0 || $bits > 15) {
            return 0;
        }
        return (($bits & self::ADDRESS) ? ($bits & 3) : 0)
            | (($bits & self::DASHBOARD) ? ($bits & 12) : 0);
    }

    /** 仅发布普通 HTTP(S) 入口，阻止地址本身携带登录参数。 */
    public static function dashboard(string $url): string
    {
        $parts = parse_url($url);
        if (!$parts || !isset($parts['host']) || !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true)
            || isset($parts['user']) || isset($parts['pass']) || str_contains($url, '\\')) {
            return '';
        }
        return preg_split('/[?#]/', $url, 2)[0];
    }
}
