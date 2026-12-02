<?php
declare(strict_types=1);

namespace app\common\service;

use app\common\model\User;
use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use think\facade\Env;

/**
 * JWT 鉴权服务
 * 使用 firebase/php-jwt v7，HS256 算法
 * 用于管理后台登录态签发与校验
 */
class JwtService
{
    /** 签名算法 */
    private const ALG = 'HS256';

    /** 签名密钥 */
    private string $secret;

    /** 有效期（秒） */
    private int $ttl;

    public function __construct()
    {
        $this->secret = (string) Env::get('JWT_SECRET', '');
        $this->ttl    = (int) Env::get('JWT_TTL', 7200);
        if ($this->secret === '') {
            throw new \RuntimeException('JWT 密钥未配置：请在 .env 中设置 JWT_SECRET');
        }
    }

    public function issueSession(User $user): string
    {
        return $this->issueFor($user, 'session', $this->ttl);
    }

    public function issueTotpChallenge(User $user, int $ttl): string
    {
        return $this->issueFor($user, 'totp', $ttl);
    }

    private function issueFor(User $user, string $purpose, int $ttl): string
    {
        $now = time();
        return JWT::encode([
            'user_id' => (int) $user->id,
            'username' => (string) $user->username,
            'role' => (string) $user->role,
            'purpose' => $purpose,
            'credential_stamp' => $this->credentialStamp($user),
            'iat' => $now,
            'exp' => $now + $ttl,
            'jti' => bin2hex(random_bytes(16)),
        ], $this->secret, self::ALG);
    }

    public function verifySession(string $token): object
    {
        return $this->verifyPurpose($token, 'session');
    }

    public function verifyTotpChallenge(string $token): object
    {
        return $this->verifyPurpose($token, 'totp');
    }

    private function verifyPurpose(string $token, string $purpose): object
    {
        $payload = JWT::decode($token, new Key($this->secret, self::ALG));
        $jti = (string) ($payload->jti ?? '');
        if (($payload->purpose ?? '') !== $purpose || $jti === '' || $this->isRevoked($jti)) {
            throw new \RuntimeException('登录已失效，请重新登录');
        }
        return $payload;
    }

    public function matchesCredentials(object $payload, User $user): bool
    {
        return hash_equals($this->credentialStamp($user), (string) ($payload->credential_stamp ?? ''));
    }

    private function credentialStamp(User $user): string
    {
        $credentials = [(string) $user->password, (int) $user->totp_enabled, (string) $user->totp_secret];
        return hash_hmac('sha256', serialize($credentials), $this->secret);
    }

    public function consumeTotpChallenge(object $payload): bool
    {
        return $this->blacklist((string) $payload->jti, (int) $payload->exp, true);
    }

    /**
     * 获取 payload，不抛异常
     * @param string $token JWT
     * @return object|null 无效返回 null
     */
    public function getPayload(string $token): ?object
    {
        try {
            return $this->verifySession($token);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * 撤销指定 jti 的 token（写入文件黑名单）
     * 使用 flock(LOCK_EX) 保证多进程下原子性，同时清理已过期条目
     * @param string $jti  token 唯一 ID
     * @param int    $exp  token 过期时间戳，用于清理
     * @return void
     */
    public function revoke(string $jti, int $exp): void
    {
        if (!$this->blacklist($jti, $exp, false)) {
            throw new \RuntimeException('无法撤销登录令牌');
        }
    }

    private function blacklist(string $jti, int $exp, bool $once): bool
    {
        if ($jti === '') {
            return false;
        }
        $blacklistFile = $this->blacklistFile();
        $dir = dirname($blacklistFile);
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        $fp = @fopen($blacklistFile, 'c+');
        if ($fp === false) {
            return false;
        }
        try {
            if (!flock($fp, LOCK_EX)) {
                return false;
            }
            // 读取现有黑名单
            $content = stream_get_contents($fp);
            $blacklist = json_decode((string) $content ?: '{}', true) ?: [];
            // 写入新条目
            if ($once && (int) ($blacklist[$jti] ?? 0) >= time()) {
                return false;
            }
            $blacklist[$jti] = $exp;
            // 清理已过期条目
            $now = time();
            foreach ($blacklist as $j => $e) {
                if ((int) $e < $now) {
                    unset($blacklist[$j]);
                }
            }
            // 原子写回：truncate + rewind + write
            $encoded = json_encode($blacklist, JSON_THROW_ON_ERROR);
            return ftruncate($fp, 0) && rewind($fp)
                && fwrite($fp, $encoded) === strlen($encoded) && fflush($fp);
        } finally {
            fclose($fp);
        }
    }

    /**
     * 判断指定 jti 是否已被撤销
     * 使用 flock(LOCK_SH) 保证并发安全读取，不做写入清理（清理在 revoke 中完成）
     * @param string $jti token 唯一 ID
     * @return bool
     */
    public function isRevoked(string $jti): bool
    {
        if ($jti === '') {
            return false;
        }
        $blacklistFile = $this->blacklistFile();
        if (!is_file($blacklistFile)) {
            return false;
        }

        $fp = @fopen($blacklistFile, 'r');
        if ($fp === false) {
            return false;
        }
        try {
            if (!flock($fp, LOCK_SH)) {
                return false;
            }
            $content = stream_get_contents($fp);
            flock($fp, LOCK_UN);
        } finally {
            fclose($fp);
        }

        $blacklist = json_decode((string) $content ?: '{}', true) ?: [];
        // 仅当条目存在且未过期时才视为已撤销
        if (isset($blacklist[$jti])) {
            return (int) $blacklist[$jti] >= time();
        }
        return false;
    }

    /**
     * 黑名单文件路径
     * 使用全局 runtime 路径，确保跨模块共享
     * （登录撤销在 admin 模块，JWT 验证中间件可能运行在任何模块）
     * @return string
     */
    protected function blacklistFile(): string
    {
        return app()->getRootPath() . 'runtime' . DIRECTORY_SEPARATOR . 'jwt_blacklist.json';
    }

    /**
     * 获取有效期（秒）
     * @return int
     */
    public function getTtl(): int
    {
        return $this->ttl;
    }
}
