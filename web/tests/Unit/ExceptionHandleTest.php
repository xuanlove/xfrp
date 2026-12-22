<?php
declare(strict_types=1);

namespace Tests\Unit;

use app\ExceptionHandle;
use app\Request;
use PHPUnit\Framework\TestCase;
use think\exception\HttpException;
use think\exception\ValidateException;

final class ExceptionHandleTest extends TestCase
{
    public function testProductionApiHidesInternalErrors(): void
    {
        $app = app();
        self::assertFalse($app->isDebug());
        $handler = new ExceptionHandle($app);
        $request = (new Request())->withHeader(['accept' => 'application/json']);

        $response = $handler->render($request, new \RuntimeException('internal diagnostic', 777));
        self::assertSame(500, $response->getCode());
        self::assertSame(['code' => 1, 'msg' => '服务器内部错误', 'data' => null], $response->getData());
        self::assertStringContainsString('no-store', $response->getHeader('Cache-Control'));

        $response = $handler->render($request, new HttpException(503, 'internal HTTP diagnostic', code: 778));
        self::assertSame(503, $response->getCode());
        self::assertSame(['code' => 503, 'msg' => '服务器内部错误', 'data' => null], $response->getData());
    }

    public function testProductionApiPreservesPublicClientErrors(): void
    {
        $handler = new ExceptionHandle(app());
        $request = (new Request())->withHeader(['accept' => 'application/json']);
        $response = $handler->render($request, new HttpException(409, '配置版本已变更'));

        self::assertSame(409, $response->getCode());
        self::assertSame(['code' => 409, 'msg' => '配置版本已变更', 'data' => null], $response->getData());

        $response = $handler->render($request, new ValidateException('节点名称不能为空'));
        self::assertSame(422, $response->getCode());
        self::assertSame(['code' => 422, 'msg' => '节点名称不能为空', 'data' => null], $response->getData());
    }
}
