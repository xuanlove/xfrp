<?php
declare(strict_types=1);

namespace app\common\service;

use think\facade\Env;

/**
 * AES-256-GCM 对称加密服务
 * 用于加密节点 token、API 密码等敏感字段
 * 密文结构：base64(nonce + ciphertext + tag)
 *
 * 密钥轮换（xfrp:key-rotate）：
 *   - ENCRYPT_KEY         当前加密密钥（encrypt 永远用它）
 *   - ENCRYPT_KEY_LEGACY  逗号分隔的历史密钥列表（仅用于 decrypt 回退，
 *                          轮换完成后重加密全部字段即可移除）
 *   解密时先尝试当前密钥，失败后依次尝试 legacy 密钥，保证轮换过程中
 *   未重加密的存量数据仍可读。
 */
class Encryptor
{
    /** 加密算法 */
    private const CIPHER = 'aes-256-gcm';

    /** nonce 长度（字节） */
    private const NONCE_LEN = 16;

    /** GCM 认证标签长度（字节） */
    private const TAG_LEN = 16;

    /** AES-256 需要 32 字节密钥 */
    private const KEY_LEN = 32;

    private static ?Encryptor $instance = null;

    /** 派生后的 32 字节当前密钥 */
    private string $key;

    /** 派生后的 legacy 密钥（按声明顺序） */
    private array $legacyKeys = [];

    private function __construct()
    {
        $rawKey = (string) Env::get('ENCRYPT_KEY', '');
        if ($rawKey === '') {
            throw new \RuntimeException('加密密钥未配置：请在 .env 中设置 ENCRYPT_KEY');
        }
        // 通过 SHA-256 派生固定 32 字节密钥，保证 AES-256 可用
        $this->key = self::deriveKey($rawKey);

        // legacy 密钥（可选，逗号分隔）：仅用于轮换期间的回退解密
        $legacy = (string) Env::get('ENCRYPT_KEY_LEGACY', '');
        foreach (array_filter(array_map('trim', explode(',', $legacy))) as $k) {
            $this->legacyKeys[] = self::deriveKey($k);
        }
    }

    /** 禁止克隆 */
    private function __clone()
    {
    }

    /**
     * 从原始密钥字符串派生 32 字节 AES 密钥
     */
    private static function deriveKey(string $raw): string
    {
        return substr(hash('sha256', $raw, true), 0, self::KEY_LEN);
    }

    /**
     * 获取单例实例
     * @return static
     */
    public static function instance(): static
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * 重置单例（密钥轮换后 / 测试场景使用）
     */
    public static function reset(): void
    {
        self::$instance = null;
    }

    /**
     * 用指定原始密钥加密（xfrp:key-rotate 预演/迁移用）
     * @param string $plain  明文
     * @param string $rawKey 原始密钥字符串（非派生值）
     */
    public static function encryptWith(string $plain, string $rawKey): string
    {
        $key = self::deriveKey($rawKey);
        $nonce = random_bytes(self::NONCE_LEN);
        $tag   = '';
        $ciphertext = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($ciphertext === false) {
            throw new \RuntimeException('加密失败：' . (string) openssl_error_string());
        }
        return base64_encode($nonce . $ciphertext . $tag);
    }

    /**
     * 用指定原始密钥解密
     */
    public static function decryptWith(string $cipher, string $rawKey): string
    {
        return self::decryptUsingKey($cipher, self::deriveKey($rawKey));
    }

    /**
     * 加密明文（永远使用当前 ENCRYPT_KEY）
     * @param string $plain 明文
     * @return string base64(nonce + ciphertext + tag)
     * @throws \RuntimeException 加密失败时抛出
     */
    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(self::NONCE_LEN);
        $tag   = '';
        $ciphertext = openssl_encrypt($plain, self::CIPHER, $this->key, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($ciphertext === false) {
            throw new \RuntimeException('加密失败：' . (string) openssl_error_string());
        }
        return base64_encode($nonce . $ciphertext . $tag);
    }

    /**
     * 解密密文：先尝试当前密钥，失败后依次尝试 legacy 密钥
     * @param string $cipher base64(nonce + ciphertext + tag)
     * @return string 明文
     * @throws \RuntimeException 解密失败时抛出
     */
    public function decrypt(string $cipher): string
    {
        try {
            return self::decryptUsingKey($cipher, $this->key);
        } catch (\RuntimeException $e) {
            foreach ($this->legacyKeys as $key) {
                try {
                    return self::decryptUsingKey($cipher, $key);
                } catch (\RuntimeException $ignored) {
                    continue;
                }
            }
            throw $e;
        }
    }

    /**
     * 解密并返回使用的密钥序号（0=当前，1..n=legacy）
     * xfrp:key-rotate 用于识别哪些行仍是旧密钥加密
     * @return array {plain: string, key_index: int}
     */
    public function decryptWithKeyIndex(string $cipher): array
    {
        try {
            return ['plain' => self::decryptUsingKey($cipher, $this->key), 'key_index' => 0];
        } catch (\RuntimeException $e) {
            foreach ($this->legacyKeys as $i => $key) {
                try {
                    return ['plain' => self::decryptUsingKey($cipher, $key), 'key_index' => $i + 1];
                } catch (\RuntimeException $ignored) {
                    continue;
                }
            }
            throw $e;
        }
    }

    /**
     * 用派生密钥解密（所有解密路径的公共实现）
     */
    private static function decryptUsingKey(string $cipher, string $key): string
    {
        $raw = base64_decode($cipher, true);
        if ($raw === false) {
            throw new \RuntimeException('解密失败：base64 数据无效');
        }
        if (strlen($raw) < self::NONCE_LEN + self::TAG_LEN) {
            throw new \RuntimeException('解密失败：密文长度不足');
        }

        $nonce      = substr($raw, 0, self::NONCE_LEN);
        $tag        = substr($raw, -self::TAG_LEN);
        $ciphertext = substr($raw, self::NONCE_LEN, strlen($raw) - self::NONCE_LEN - self::TAG_LEN);

        $plain = openssl_decrypt($ciphertext, self::CIPHER, $key, OPENSSL_RAW_DATA, $nonce, $tag);
        if ($plain === false) {
            throw new \RuntimeException('解密失败：' . (string) openssl_error_string());
        }
        return $plain;
    }
}
