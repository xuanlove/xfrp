<?php
declare(strict_types=1);

namespace app\common\service;

/**
 * TOTP 服务（RFC 6238 时间一次性密码）
 * 自实现，无需第三方依赖。兼容 Google Authenticator / Microsoft Authenticator 等。
 */
class TotpService
{
    /** 时间步长（秒） */
    protected const STEP = 30;
    /** 验证码位数 */
    protected const DIGITS = 6;
    /** HMAC 算法 */
    protected const ALGO = 'sha1';

    /**
     * 生成随机密钥（Base32 编码）
     */
    public function generateSecret(int $length = 32): string
    {
        $bytes = random_bytes($length);
        return $this->base32Encode($bytes);
    }

    /**
     * 根据密钥和时间计算当前 TOTP 验证码
     */
    public function getCode(string $secret, ?int $timestamp = null): string
    {
        $timestamp = $timestamp ?? time();
        $counter = intdiv($timestamp, self::STEP);

        $key = $this->base32Decode($secret);
        if ($key === '') {
            return '';
        }

        // counter 转 8 字节大端序
        $bin = pack('N*', 0) . pack('N*', $counter);
        $hash = hash_hmac(self::ALGO, $bin, $key, true);

        // 动态截取
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $code = (
            ((ord($hash[$offset]) & 0x7F) << 24) |
            ((ord($hash[$offset + 1]) & 0xFF) << 16) |
            ((ord($hash[$offset + 2]) & 0xFF) << 8) |
            (ord($hash[$offset + 3]) & 0xFF)
        ) % (10 ** self::DIGITS);

        return str_pad((string) $code, self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * 校验验证码（允许前后各 1 个时间窗口的偏差）
     */
    public function verify(string $secret, string $code, ?int $timestamp = null): bool
    {
        $timestamp = $timestamp ?? time();
        if (strlen($code) !== self::DIGITS || !ctype_digit($code)) {
            return false;
        }

        // 检查当前及前后各一个窗口
        for ($i = -1; $i <= 1; $i++) {
            $t = $timestamp + ($i * self::STEP);
            if (hash_equals($this->getCode($secret, $t), $code)) {
                return true;
            }
        }
        return false;
    }

    /**
     * 生成 otpauth URI（用于二维码）
     * otpauth://totp/LABEL?secret=SECRET&issuer=ISSUER&algorithm=SHA1&digits=6&period=30
     */
    public function getOtpAuthUri(string $secret, string $account, string $issuer = 'XFrp'): string
    {
        $label = rawurlencode($issuer . ':' . $account);
        $params = http_build_query([
            'secret'     => $secret,
            'issuer'     => $issuer,
            'algorithm'  => 'SHA1',
            'digits'     => self::DIGITS,
            'period'     => self::STEP,
        ]);
        return "otpauth://totp/{$label}?{$params}";
    }

    // ------------------------------------------------------------------
    // 2FA 恢复码（O5）
    // ------------------------------------------------------------------

    /** 恢复码字符集（去除易混淆字符 0/O/1/I） */
    protected const RECOVERY_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    /**
     * 生成一组一次性恢复码
     * @param int $count 数量（默认 10）
     * @return string[] 形如 ['AB2C-9XYZ', ...]（明文，仅在生成时返回一次）
     */
    public function generateRecoveryCodes(int $count = 10): array
    {
        $codes = [];
        for ($i = 0; $i < $count; $i++) {
            $codes[] = $this->generateRecoveryCode();
        }
        return $codes;
    }

    /**
     * 生成单个恢复码（8 字符，XXXX-XXXX 格式）
     */
    protected function generateRecoveryCode(): string
    {
        $chars = self::RECOVERY_ALPHABET;
        $len = strlen($chars);
        $raw = '';
        for ($i = 0; $i < 8; $i++) {
            $raw .= $chars[random_int(0, $len - 1)];
        }
        return substr($raw, 0, 4) . '-' . substr($raw, 4, 4);
    }

    /**
     * 恢复码哈希（SHA-256，存库格式）
     * 输入先规范化（大写、去空格、可选中划线），保证用户按任意常见格式输入均可命中。
     */
    public function hashRecoveryCode(string $code): string
    {
        $normalized = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
        return hash('sha256', $normalized);
    }

    /**
     * 校验并消费一个恢复码
     * @param string $recoveryCodesJson users.recovery_codes 字段值（JSON 数组的哈希）
     * @param string $input             用户输入的恢复码
     * @return string|null 命中时返回剔除该码后的新 JSON（调用方直接落库），未命中返回 null
     */
    public function consumeRecoveryCode(string $recoveryCodesJson, string $input): ?string
    {
        $hashes = json_decode($recoveryCodesJson ?: '[]', true);
        if (!is_array($hashes) || $hashes === []) {
            return null;
        }
        $inputHash = $this->hashRecoveryCode($input);
        $idx = array_search($inputHash, $hashes, true);
        if ($idx === false) {
            return null;
        }
        array_splice($hashes, (int) $idx, 1);
        return json_encode(array_values($hashes));
    }

    // ------------------------------------------------------------------
    // Base32 编解码
    // ------------------------------------------------------------------

    protected const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    protected function base32Encode(string $data): string
    {
        if ($data === '') {
            return '';
        }
        $alphabet = self::BASE32_ALPHABET;
        $result = '';
        $buffer = 0;
        $bitsLeft = 0;
        for ($i = 0, $len = strlen($data); $i < $len; $i++) {
            $buffer = ($buffer << 8) | ord($data[$i]);
            $bitsLeft += 8;
            while ($bitsLeft >= 5) {
                $index = ($buffer >> ($bitsLeft - 5)) & 0x1F;
                $result .= $alphabet[$index];
                $bitsLeft -= 5;
            }
        }
        if ($bitsLeft > 0) {
            $index = ($buffer << (5 - $bitsLeft)) & 0x1F;
            $result .= $alphabet[$index];
        }
        // 填充到 8 的倍数
        while (strlen($result) % 8 !== 0) {
            $result .= '=';
        }
        return $result;
    }

    protected function base32Decode(string $data): string
    {
        if ($data === '') {
            return '';
        }
        $alphabet = self::BASE32_ALPHABET;
        $map = array_flip(str_split($alphabet));
        $data = rtrim(strtoupper($data), '=');
        $result = '';
        $buffer = 0;
        $bitsLeft = 0;
        for ($i = 0, $len = strlen($data); $i < $len; $i++) {
            $char = $data[$i];
            if (!isset($map[$char])) {
                continue;
            }
            $buffer = ($buffer << 5) | $map[$char];
            $bitsLeft += 5;
            if ($bitsLeft >= 8) {
                $bitsLeft -= 8;
                $result .= chr(($buffer >> $bitsLeft) & 0xFF);
            }
        }
        return $result;
    }
}
