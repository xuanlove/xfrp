<?php

declare(strict_types=1);

namespace Tests\Unit;

use app\common\service\TotpService;
use PHPUnit\Framework\TestCase;

/**
 * TotpService 单元测试
 * 使用 RFC 6238 附录 B 的官方测试向量（HMAC-SHA1，截取后 6 位）
 * 以及恢复码生成 / 哈希 / 消费逻辑
 */
final class TotpServiceTest extends TestCase
{
    private TotpService $totp;

    /** RFC 6238 测试密钥（"12345678901234567890" 的 Base32） */
    private const RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    protected function setUp(): void
    {
        $this->totp = new TotpService();
    }

    // ------------------------------------------------------------------
    // RFC 6238 官方向量（8 位向量截取后 6 位）
    // ------------------------------------------------------------------

    public function testRfc6238Vectors(): void
    {
        // [unix 时间, 期望 6 位码（8 位向量 % 10^6）]
        $vectors = [
            [59,          '287082'],  // 94287082
            [1111111109,  '081804'],  // 07081804
            [1111111111,  '050471'],  // 14050471
            [1234567890,  '005924'],  // 89005924
            [2000000000,  '279037'],  // 69279037
            [20000000000, '353130'],  // 65353130
        ];

        foreach ($vectors as [$time, $expected]) {
            $this->assertSame($expected, $this->totp->getCode(self::RFC_SECRET, $time), "T={$time}");
        }
    }

    public function testVerifyAcceptsCurrentAndNeighborWindows(): void
    {
        $t = 1111111109;
        $code = $this->totp->getCode(self::RFC_SECRET, $t);

        // 当前窗口与前后各 1 窗口均通过
        $this->assertTrue($this->totp->verify(self::RFC_SECRET, $code, $t));
        $this->assertTrue($this->totp->verify(self::RFC_SECRET, $code, $t - 30));
        $this->assertTrue($this->totp->verify(self::RFC_SECRET, $code, $t + 30));

        // 超出 ±1 窗口拒绝
        $this->assertFalse($this->totp->verify(self::RFC_SECRET, $code, $t - 90));
        $this->assertFalse($this->totp->verify(self::RFC_SECRET, $code, $t + 90));
    }

    public function testVerifyRejectsMalformedCodes(): void
    {
        $this->assertFalse($this->totp->verify(self::RFC_SECRET, '12345'));
        $this->assertFalse($this->totp->verify(self::RFC_SECRET, '1234567'));
        $this->assertFalse($this->totp->verify(self::RFC_SECRET, 'abcdef'));
        $this->assertFalse($this->totp->verify(self::RFC_SECRET, ''));
    }

    // ------------------------------------------------------------------
    // Base32 编解码
    // ------------------------------------------------------------------

    public function testBase32RoundTrip(): void
    {
        // 通过 otpauth URI 输出验证 secret 未被破坏
        $uri = $this->totp->getOtpAuthUri(self::RFC_SECRET, 'user@example.com');
        $this->assertStringContainsString('secret=' . self::RFC_SECRET, $uri);
        $this->assertStringContainsString('otpauth://totp/', $uri);
        $this->assertStringContainsString('issuer=XFrp', $uri);
        $this->assertStringContainsString('digits=6', $uri);
        $this->assertStringContainsString('period=30', $uri);
    }

    public function testGeneratedSecretIsBase32(): void
    {
        $secret = $this->totp->generateSecret();
        $this->assertMatchesRegularExpression('/^[A-Z2-7]+=*$/', $secret);
        // 生成的密钥能产生有效 6 位码
        $code = $this->totp->getCode($secret, time());
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
    }

    // ------------------------------------------------------------------
    // 2FA 恢复码（O5）
    // ------------------------------------------------------------------

    public function testRecoveryCodesFormatAndUniqueness(): void
    {
        $codes = $this->totp->generateRecoveryCodes(10);

        $this->assertCount(10, $codes);
        foreach ($codes as $code) {
            $this->assertMatchesRegularExpression('/^[A-Z2-9]{4}-[A-Z2-9]{4}$/', $code, "格式错误: {$code}");
        }
        // 无重复
        $this->assertCount(10, array_unique($codes));
    }

    public function testRecoveryCodeHashIsDeterministic(): void
    {
        $h1 = $this->totp->hashRecoveryCode('AB2C-9XYZ');
        $h2 = $this->totp->hashRecoveryCode('ab2c 9xyz'); // 大小写/分隔符差异归一

        $this->assertSame($h1, $h2);
        $this->assertSame(64, strlen($h1)); // SHA-256 hex
    }

    public function testConsumeRecoveryCode(): void
    {
        $codes = ['ABCD-2345', 'EFGH-6789', 'JKLM-2345'];
        $json = json_encode(array_map(
            fn (string $c): string => $this->totp->hashRecoveryCode($c),
            $codes
        ));

        // 命中第一个：返回剩余 2 个的 JSON
        $remaining = $this->totp->consumeRecoveryCode($json, 'abcd2345');
        $this->assertNotNull($remaining);
        $this->assertCount(2, json_decode($remaining, true));

        // 已消费的码不可重复使用
        $this->assertNull($this->totp->consumeRecoveryCode($remaining, 'ABCD-2345'));

        // 剩余码仍可消费
        $remaining2 = $this->totp->consumeRecoveryCode($remaining, 'EFGH-6789');
        $this->assertNotNull($remaining2);
        $this->assertCount(1, json_decode($remaining2, true));

        // 最后一个
        $remaining3 = $this->totp->consumeRecoveryCode($remaining2, 'JKLM-2345');
        $this->assertNotNull($remaining3);
        $this->assertCount(0, json_decode($remaining3, true));

        // 全部消费后不可再命中
        $this->assertNull($this->totp->consumeRecoveryCode($remaining3, 'ABCD-2345'));
    }

    public function testConsumeRecoveryCodeWithInvalidInput(): void
    {
        $this->assertNull($this->totp->consumeRecoveryCode('', 'ABCD-2345'));
        $this->assertNull($this->totp->consumeRecoveryCode('[]', 'ABCD-2345'));
        $this->assertNull($this->totp->consumeRecoveryCode('not-json', 'ABCD-2345'));
    }
}
