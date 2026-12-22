<?php
namespace app;

use think\db\exception\DataNotFoundException;
use think\db\exception\ModelNotFoundException;
use think\exception\Handle;
use think\exception\HttpException;
use think\exception\HttpResponseException;
use think\exception\ValidateException;
use think\Response;
use Throwable;

/**
 * 应用异常处理类
 * API 应用统一返回 JSON，不返回 HTML 调试页
 */
class ExceptionHandle extends Handle
{
    protected $ignoreReport = [
        HttpException::class,
        HttpResponseException::class,
        ModelNotFoundException::class,
        DataNotFoundException::class,
        ValidateException::class,
    ];

    protected function isIgnoreReport(Throwable $exception): bool
    {
        if ($exception instanceof HttpException && $exception->getStatusCode() >= 500) {
            return false;
        }

        return parent::isIgnoreReport($exception);
    }

    public function render($request, Throwable $e): Response
    {
        // API 请求（admin/api 应用或 ajax 请求）统一返回 JSON
        try {
            $app = $request->app() ?? '';
        } catch (\Throwable $_) {
            $app = '';
        }
        // URL 路径兜底：异常上下文中 $request->app() 可能返回空，通过 REQUEST_URI 判断
        $requestUri = (string) ($_SERVER['REQUEST_URI'] ?? '');
        $isApiPath = str_starts_with($requestUri, '/admin/') || str_starts_with($requestUri, '/api/')
            || $requestUri === '/admin' || $requestUri === '/api';
        $isApiApp = in_array($app, ['admin', 'api'], true) || $isApiPath;
        $wantJson = $isApiApp || $request->isAjax() || str_contains((string) $request->header('accept', ''), 'application/json');

        if ($wantJson) {
            $debug = $this->app->isDebug();
            $code = $e->getCode();
            $msg  = $e->getMessage();
            $httpStatus = 500;

            if ($e instanceof HttpException) {
                $httpStatus = $e->getStatusCode() ?: 500;
                $code = $code ?: $httpStatus;
            } elseif ($e instanceof ValidateException) {
                $httpStatus = 422;
                $code = $code ?: 422;
            } elseif ($e instanceof \think\db\exception\PDOException || str_contains(get_class($e), 'Db')) {
                // 数据库异常，始终隐藏细节，不拼接 $e->getMessage()
                $msg = '数据库连接异常，请检查数据库配置';
            }

            if (!$debug && $httpStatus >= 500) {
                $code = $e instanceof HttpException ? $httpStatus : 1;
                $msg = '服务器内部错误';
            }

            $data = [
                'code' => $code ?: 1,
                'msg'  => $msg ?: '服务器内部错误',
                'data' => null,
            ];

            // 调试模式下附带异常类名便于排查（不暴露文件路径与堆栈）
            if ($debug) {
                $data['_debug'] = [
                    'exception' => get_class($e),
                ];
            }

            return json($data, $httpStatus)->header([
                'Cache-Control' => 'no-store, no-cache, must-revalidate',
                'Pragma'        => 'no-cache',
                'Expires'       => '0',
            ]);
        }

        return parent::render($request, $e);
    }
}
