<?php
declare(strict_types=1);

namespace app\common\service;

/**
 * 限速器（滑动窗口，基于文件存储）
 * 适用于公开接口的简单频控（如社区节点提交）。
 * 文件位于全局 runtime/ratelimit/ 目录，跨应用共享。
 */
class RateLimiter
{
    public static function allow(string $key, int $limit, int $windowSeconds): bool
    {
        return self::withAttempts($key, LOCK_EX, static function ($fp) use ($limit, $windowSeconds): bool {
            $attempts = self::readAttempts($fp, $windowSeconds);
            if (count($attempts) >= $limit) {
                return false;
            }
            $attempts[] = time();
            return self::writeAttempts($fp, $attempts);
        }) ?? false;
    }

    /**
     * 距离窗口解除还需等待的秒数（0 = 不受限）
     */
    public static function retryAfter(string $key, int $windowSeconds): int
    {
        $attempts = self::attempts($key, $windowSeconds);
        if ($attempts === []) {
            return 0;
        }
        $earliest = min($attempts);
        $wait = $earliest + $windowSeconds - time();
        return max(0, $wait);
    }

    /**
     * 清除计数
     */
    public static function clear(string $key): void
    {
        self::withAttempts($key, LOCK_EX, static fn ($fp) => self::writeAttempts($fp, []));
    }

    private static function attempts(string $key, int $windowSeconds): array
    {
        return self::withAttempts($key, LOCK_SH, static fn ($fp) => self::readAttempts($fp, $windowSeconds)) ?? [];
    }

    private static function withAttempts(string $key, int $lock, callable $operation): mixed
    {
        $fp = @fopen(self::file($key), 'c+b');
        if ($fp === false) {
            return null;
        }
        try {
            return flock($fp, $lock) ? $operation($fp) : null;
        } finally {
            fclose($fp);
        }
    }

    private static function readAttempts($fp, int $windowSeconds): array
    {
        $attempts = json_decode((string) stream_get_contents($fp), true);
        $deadline = time() - $windowSeconds;
        return array_values(array_filter(
            is_array($attempts) ? $attempts : [],
            static fn ($ts) => is_int($ts) && $ts > $deadline
        ));
    }

    private static function writeAttempts($fp, array $attempts): bool
    {
        $json = json_encode($attempts, JSON_THROW_ON_ERROR);
        return rewind($fp) && ftruncate($fp, 0) && fwrite($fp, $json) === strlen($json) && fflush($fp);
    }

    /**
     * 计数文件路径（全局 runtime，跨模块共享）
     * 目录 0700：计数文件含 IP 维度的访问行为数据，仅运行用户可读。
     * 生产建议使用 Redis 存储（本实现为无外部依赖的简单频控）。
     */
    protected static function file(string $key): string
    {
        $dir = app()->getRootPath() . 'runtime' . DIRECTORY_SEPARATOR . 'ratelimit' . DIRECTORY_SEPARATOR;
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }
        return $dir . md5($key) . '.json';
    }
}
