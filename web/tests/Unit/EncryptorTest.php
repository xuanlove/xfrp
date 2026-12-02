<?php

declare(strict_types=1);

namespace Tests\Unit;

use app\common\service\Encryptor;
use PHPUnit\Framework\TestCase;
use think\facade\Env;

/**
 * Encryptor 单元测试
 * 覆盖：加解密 round trip、密钥轮换多密钥回退（legacy key）、
 * 解密失败路径、密钥索引识别
 */
final class EncryptorTest extends TestCase
{
    /** 当前密钥（.env ENCRYPT_KEY 实际值） */
    private string $currentKey;

    /** legacy 密钥列表（.env ENCRYPT_KEY_LEGACY 或 bootstrap putenv 值） */
    private array $legacyKeys;

    protected function setUp(): void
    {
        Encryptor::reset();

        $this->currentKey = (string) Env::get('ENCRYPT_KEY', '');
        $this->assertNotSame('', $this->currentKey, 'ENCRYPT_KEY 必须已配置');

        $legacy = (string) Env::get('ENCRYPT_KEY_LEGACY', '');
        $this->legacyKeys = array_filter(array_map('trim', explode(',', $legacy)));
    }

    protected function tearDown(): void
    {
        Encryptor::reset();
    }

    public function testRoundTripWithInstance(): void
    {
        $enc = Encryptor::instance();

        $plain = 'node-token-secret-' . bin2hex(random_bytes(8));
        $cipher = $enc->encrypt($plain);

        $this->assertNotSame($plain, $cipher);
        $this->assertSame($plain, $enc->decrypt($cipher));
    }

    public function testRoundTripWithExplicitKey(): void
    {
        $plain = 'api-password-123';
        $cipher = Encryptor::encryptWith($plain, 'explicit-key-abcdef');

        $this->assertSame($plain, Encryptor::decryptWith($cipher, 'explicit-key-abcdef'));
    }

    public function testCiphertextVariesPerEncryption(): void
    {
        // 随机 nonce：同一明文两次加密产生不同密文
        $enc = Encryptor::instance();
        $c1 = $enc->encrypt('same-plain');
        $c2 = $enc->encrypt('same-plain');
        $this->assertNotSame($c1, $c2);
        $this->assertSame($enc->decrypt($c1), $enc->decrypt($c2));
    }

    public function testDecryptWithWrongKeyThrows(): void
    {
        $cipher = Encryptor::encryptWith('secret', 'correct-key');

        $this->expectException(\RuntimeException::class);
        Encryptor::decryptWith($cipher, 'wrong-key');
    }

    public function testDecryptTamperedCiphertextThrows(): void
    {
        $enc = Encryptor::instance();
        $cipher = $enc->encrypt('secret-data');

        // 篡改密文中间字节（GCM 认证标签校验应失败）
        $raw = base64_decode($cipher, true);
        $raw[strlen($raw) - 20] = chr((ord($raw[strlen($raw) - 20]) + 1) % 256);
        $tampered = base64_encode($raw);

        $this->expectException(\RuntimeException::class);
        $enc->decrypt($tampered);
    }

    public function testDecryptInvalidBase64Throws(): void
    {
        $this->expectException(\RuntimeException::class);
        Encryptor::instance()->decrypt('not-base64!!!');
    }

    /**
     * 密钥轮换核心场景：旧密钥加密的数据可被当前实例解密（legacy 回退）
     */
    public function testLegacyKeyFallbackDecrypt(): void
    {
        if ($this->legacyKeys === []) {
            $this->markTestSkipped('ENCRYPT_KEY_LEGACY 未配置');
        }

        $enc = Encryptor::instance();
        $legacyKey = $this->legacyKeys[array_key_first($this->legacyKeys)];

        $plain = 'old-key-encrypted-value';
        $cipher = Encryptor::encryptWith($plain, $legacyKey);

        // 旧密钥加密 → 当前实例（新密钥 + legacy 回退）可解
        $this->assertSame($plain, $enc->decrypt($cipher));

        // 密钥索引：legacy 命中返回 >= 1
        $result = $enc->decryptWithKeyIndex($cipher);
        $this->assertSame($plain, $result['plain']);
        $this->assertGreaterThanOrEqual(1, $result['key_index']);
    }

    public function testKeyIndexCurrentKeyIsZero(): void
    {
        $enc = Encryptor::instance();
        $cipher = $enc->encrypt('current-key-data');

        $result = $enc->decryptWithKeyIndex($cipher);
        $this->assertSame('current-key-data', $result['plain']);
        $this->assertSame(0, $result['key_index']);
    }

    public function testRotateWorkflow(): void
    {
        // 模拟完整轮换流程：old 加密 → new key-rotate 重加密 → 旧实例仍可解
        $oldKey = 'rotate-old-key-1111';
        $newKey = 'rotate-new-key-2222';

        $plain = 'rotate-me';
        $oldCipher = Encryptor::encryptWith($plain, $oldKey);

        // 模拟 xfrp:key-rotate 的重加密逻辑：旧解密 → 新加密
        $plainBack = Encryptor::decryptWith($oldCipher, $oldKey);
        $this->assertSame($plain, $plainBack);

        $newCipher = Encryptor::encryptWith($plainBack, $newKey);
        $this->assertSame($plain, Encryptor::decryptWith($newCipher, $newKey));

        // 轮换后旧密文不应能用新密钥解开
        $this->expectException(\RuntimeException::class);
        Encryptor::decryptWith($oldCipher, $newKey);
    }
}
