<?php
declare(strict_types=1);

namespace app\common\service;

/**
 * 图形验证码服务（基于 GD 库）
 * 存储采用文件方式（与 JwtService 黑名单一致），无需 Redis 依赖
 * 流程：
 *   1. 前端 GET /api/auth/captcha -> 返回 { key, img(base64) }
 *   2. 提交表单时携带 captcha_key + captcha_code
 *   3. 后端 verify() 校验并一次性消费（用后即焚，防重放）
 */
class CaptchaService
{
    /** 验证码字符集（去除易混淆字符 0O1Il） */
    protected const CHARSET = '23456789abcdefghjkmnpqrstuvwxyzABCDEFGHJKMNPQRSTUVWXYZ';

    /** 验证码长度 */
    protected const LENGTH = 4;

    /** 图片宽度 */
    protected const WIDTH = 120;

    /** 图片高度 */
    protected const HEIGHT = 40;

    /** 有效期（秒） */
    protected const TTL = 300;

    /** 字体文件（使用 GD 内置位图字体，避免外部字体依赖） */
    protected const FONT = 5;

    /**
     * 生成验证码：返回 key 与 base64 图片
     * @return array{key: string, img: string}
     */
    public function generate(): array
    {
        if (!function_exists('imagecreate')) {
            throw new \RuntimeException('GD 扩展未启用，无法生成验证码');
        }

        $code = '';
        $len = strlen(self::CHARSET);
        for ($i = 0; $i < self::LENGTH; $i++) {
            $code .= self::CHARSET[random_int(0, $len - 1)];
        }

        $key = bin2hex(random_bytes(16));
        $this->store($key, $code);

        $img = $this->render($code);

        return [
            'key' => $key,
            'img' => 'data:image/png;base64,' . base64_encode($img),
        ];
    }

    /**
     * 校验验证码（一次性消费）
     * @param string $key  generate() 返回的 key
     * @param string $code 用户输入的验证码
     * @param bool   $caseSensitive 是否区分大小写
     * @return bool
     */
    public function verify(string $key, string $code, bool $caseSensitive = false): bool
    {
        if ($key === '' || $code === '') {
            return false;
        }

        $stored = $this->load($key, $consume = true);
        if ($stored === null) {
            return false;
        }

        if (!$caseSensitive) {
            $stored = strtolower($stored);
            $code   = strtolower($code);
        }

        return hash_equals($stored, $code);
    }

    /**
     * 渲染验证码图片
     */
    protected function render(string $code): string
    {
        $w = self::WIDTH;
        $h = self::HEIGHT;

        $im = imagecreate($w, $h);
        // 背景色（浅色）
        $bg = imagecolorallocate($im, 245, 246, 250);
        // 文字色（深色）
        $fg = imagecolorallocate($im, 32, 41, 70);
        // 干扰点色
        $noise = imagecolorallocate($im, 180, 185, 200);
        // 干扰线色
        $line  = imagecolorallocate($im, 150, 160, 190);

        // 干扰点
        for ($i = 0; $i < 80; $i++) {
            imagesetpixel($im, random_int(0, $w - 1), random_int(0, $h - 1), $noise);
        }
        // 干扰线
        for ($i = 0; $i < 3; $i++) {
            imageline($im, random_int(0, $w - 1), random_int(0, $h - 1), random_int(0, $w - 1), random_int(0, $h - 1), $line);
        }

        // 字符宽度（GD 内置字体 5 约 9x15）
        $charW = imagefontwidth(self::FONT);
        $charH = imagefontheight(self::FONT);
        $totalW = $charW * strlen($code);
        $startX = (int) (($w - $totalW) / 2);
        $startY = (int) (($h - $charH) / 2);

        // 逐字绘制，带轻微随机偏移
        for ($i = 0, $n = strlen($code); $i < $n; $i++) {
            $x = $startX + $i * $charW + random_int(-1, 1);
            $y = $startY + random_int(-2, 2);
            imagechar($im, self::FONT, $x, $y, $code[$i], $fg);
        }

        // 边框
        imagerectangle($im, 0, 0, $w - 1, $h - 1, $line);

        ob_start();
        imagepng($im);
        $data = (string) ob_get_clean();
        // PHP 8.0+ GD 资源改为 GdImage 对象，自动垃圾回收，imagedestroy() 已废弃
        if (function_exists('imagedestroy') && !(PHP_MAJOR_VERSION >= 8)) {
            @imagedestroy($im);
        }

        return $data;
    }

    /**
     * 存储验证码（带过期时间）
     */
    protected function store(string $key, string $code): void
    {
        $file = $this->file($key);
        $data = [
            'code' => $code,
            'exp'  => time() + self::TTL,
        ];
        file_put_contents($file, json_encode($data), LOCK_EX);
    }

    /**
     * 读取验证码（可选消费）
     */
    protected function load(string $key, bool $consume = false): ?string
    {
        $fp = @fopen($this->file($key), 'r+b');
        if ($fp === false) {
            return null;
        }
        try {
            if (!flock($fp, $consume ? LOCK_EX : LOCK_SH)) {
                return null;
            }
            $data = json_decode((string) stream_get_contents($fp), true);
            if (!is_array($data) || !isset($data['code'], $data['exp']) || (int) $data['exp'] < time()) {
                return null;
            }
            if ($consume && (!ftruncate($fp, 0) || !fflush($fp))) {
                return null;
            }
            return (string) $data['code'];
        } finally {
            fclose($fp);
        }
    }

    /**
     * 全局 runtime 目录（不受多应用模块影响）
     * 多应用模式下 runtime_path() 会返回 runtime/{app}/，
     * 验证码生成（api 模块）与验证（admin 模块）不在同一模块，
     * 必须使用全局 runtime 路径确保跨模块共享。
     */
    protected function globalRuntimePath(): string
    {
        return app()->getRootPath() . 'runtime' . DIRECTORY_SEPARATOR;
    }

    /**
     * 验证码存储文件路径
     */
    protected function file(string $key): string
    {
        $dir = $this->globalRuntimePath() . 'captcha' . DIRECTORY_SEPARATOR;
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir . $key . '.json';
    }

    /**
     * 清理过期验证码文件（可定期调用）
     */
    public function gc(): void
    {
        $dir = $this->globalRuntimePath() . 'captcha' . DIRECTORY_SEPARATOR;
        if (!is_dir($dir)) {
            return;
        }
        $now = time();
        foreach (glob($dir . '*.json') ?: [] as $file) {
            $raw = file_get_contents($file);
            $data = json_decode((string) $raw ?: '', true);
            if (!is_array($data) || (int) ($data['exp'] ?? 0) < $now) {
                @unlink($file);
            }
        }
    }
}
