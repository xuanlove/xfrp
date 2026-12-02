<?php
declare(strict_types=1);

namespace Tests\Unit;

use app\common\service\PublicNodeEndpoint;
use PHPUnit\Framework\TestCase;

final class PublicNodeEndpointTest extends TestCase
{
    public function testLiteralPublicEndpointHasNoRedirectOrProxy(): void
    {
        $options = PublicNodeEndpoint::curlOptions('https://1.1.1.1:7500');
        self::assertFalse($options[CURLOPT_FOLLOWLOCATION]);
        self::assertSame('', $options[CURLOPT_PROXY]);
        self::assertTrue($options[CURLOPT_SSL_VERIFYPEER]);
    }

    public function testPrivateLiteralAddressIsRejectedBeforeConnecting(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        PublicNodeEndpoint::resolve('192.168.1.10');
    }
}
