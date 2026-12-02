<?php
declare(strict_types=1);

namespace Tests\Unit;

use app\common\model\User;
use app\common\service\JwtService;
use PHPUnit\Framework\TestCase;

final class JwtServiceTest extends TestCase
{
    protected function setUp(): void
    {
        \think\facade\Env::set(['JWT_SECRET' => 'xfrp-session-test-key-32-byte-minimum']);
    }

    public function testChallengeIsRejectedBySessionVerifier(): void
    {
        $jwt = new JwtService();
        $user = User::where('username', 'admin')->findOrFail();
        $this->expectException(\RuntimeException::class);
        $jwt->verifySession($jwt->issueTotpChallenge($user, 300));
    }

    public function testCredentialChangeInvalidatesSession(): void
    {
        $jwt = new JwtService();
        $user = User::where('username', 'admin')->findOrFail();
        $payload = $jwt->verifySession($jwt->issueSession($user));
        self::assertTrue($jwt->matchesCredentials($payload, $user));
        $user->password = 'UnitTestPassword-Only-2026';
        self::assertFalse($jwt->matchesCredentials($payload, $user));
    }
}
