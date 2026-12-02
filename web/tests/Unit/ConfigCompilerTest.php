<?php

declare(strict_types=1);

namespace Tests\Unit;

use app\common\service\ConfigCompiler;
use PHPUnit\Framework\TestCase;

/**
 * ConfigCompiler 单元测试
 * 覆盖：allowPorts 规范化矩阵、白名单校验、需重启字段 diff、
 * TOML ↔ JSON 转换、frpc common 段生成
 */
final class ConfigCompilerTest extends TestCase
{
    private ConfigCompiler $compiler;

    protected function setUp(): void
    {
        $this->compiler = new ConfigCompiler();
    }

    // ------------------------------------------------------------------
    // allowPorts 规范化
    // ------------------------------------------------------------------

    public function testAllowPortsEmptyValuesRemoveField(): void
    {
        $cases = [
            null,
            '',
            [],
        ];
        foreach ($cases as $value) {
            $config = ['allowPorts' => $value];
            $errors = $this->compiler->normalizeAllowPorts($config);
            $this->assertSame([], $errors, "value=" . var_export($value, true));
            $this->assertArrayNotHasKey('allowPorts', $config);
        }
    }

    public function testAllowPortsMissingKeyIsNoop(): void
    {
        $config = ['vhostHTTPPort' => 8080];
        $errors = $this->compiler->normalizeAllowPorts($config);
        $this->assertSame([], $errors);
        $this->assertArrayNotHasKey('allowPorts', $config);
    }

    public function testAllowPortsStringParses(): void
    {
        $config = ['allowPorts' => '1000-2000,3000,4000-5000'];
        $errors = $this->compiler->normalizeAllowPorts($config);
        $this->assertSame([], $errors);
        $this->assertSame(
            [
                ['start' => 1000, 'end' => 2000],
                ['single' => 3000],
                ['start' => 4000, 'end' => 5000],
            ],
            $config['allowPorts']
        );
    }

    public function testAllowPortsStringArrayParses(): void
    {
        $config = ['allowPorts' => ['1000-2000', '3000']];
        $errors = $this->compiler->normalizeAllowPorts($config);
        $this->assertSame([], $errors);
        $this->assertSame(
            [
                ['start' => 1000, 'end' => 2000],
                ['single' => 3000],
            ],
            $config['allowPorts']
        );
    }

    public function testAllowPortsObjectArrayKeptAsIs(): void
    {
        $expected = [['start' => 1000, 'end' => 2000], ['single' => 3000]];
        $config = ['allowPorts' => $expected];
        $errors = $this->compiler->normalizeAllowPorts($config);
        $this->assertSame([], $errors);
        $this->assertSame($expected, $config['allowPorts']);
    }

    public function testAllowPortsInvalidInputs(): void
    {
        $cases = [
            ['allowPorts' => 'abc'],
            ['allowPorts' => ', ,'],
            ['allowPorts' => '3000-1000'],          // start > end
            ['allowPorts' => '70000'],              // 超出端口范围
            ['allowPorts' => 123],                  // 非字符串非数组
            ['allowPorts' => '1000-2000-3000'],     // 范围段格式错
            ['allowPorts' => [['unknown' => 1]]],
            ['allowPorts' => [['single' => '8000abc']]],
            ['allowPorts' => [['start' => 8100.7, 'end' => 8110.2]]],
            ['allowPorts' => [['single' => true]]],   // 元素缺少 start/end/single
        ];
        foreach ($cases as $config) {
            $errors = $this->compiler->normalizeAllowPorts($config);
            $this->assertNotSame([], $errors, '期望报错: ' . var_export($config['allowPorts'], true));
        }
    }

    // ------------------------------------------------------------------
    // 白名单
    // ------------------------------------------------------------------

    public function testWhitelistForbiddenFieldsDetected(): void
    {
        $result = $this->compiler->validateWhitelist(['bindPort' => 7000, 'bindAddr' => '0.0.0.0']);
        $this->assertFalse($result['ok']);
        $this->assertSame(['bindAddr', 'bindPort'], $result['forbidden']);
    }

    public function testWhitelistAllowedFieldsPass(): void
    {
        $result = $this->compiler->validateWhitelist([
            'vhostHTTPPort' => 8080,
            'subDomainHost' => 'xfrp.example.com',
            'auth'          => ['method' => 'token', 'token' => 'x'],
        ]);
        $this->assertTrue($result['ok']);
        $this->assertSame([], $result['forbidden']);
    }

    // ------------------------------------------------------------------
    // 需重启字段 diff / 端口范围
    // ------------------------------------------------------------------

    public function testDiffRestartRequired(): void
    {
        $old = ['vhostHTTPPort' => 8080, 'vhostHTTPSPort' => 0];
        $new = ['vhostHTTPPort' => 8081, 'vhostHTTPSPort' => 0];
        $this->assertSame(['vhostHTTPPort'], $this->compiler->diffRestartRequired($old, $new));

        // 无变化
        $this->assertSame([], $this->compiler->diffRestartRequired($old, $old));

        // 嵌套点路径：sshTunnelGateway.bindPort
        $old2 = ['sshTunnelGateway' => ['bindPort' => 2200]];
        $new2 = ['sshTunnelGateway' => ['bindPort' => 2201]];
        $this->assertSame(['sshTunnelGateway.bindPort'], $this->compiler->diffRestartRequired($old2, $new2));
    }

    public function testValidatePortRange(): void
    {
        $ok = $this->compiler->validatePortRange(['vhostHTTPPort' => 8080]);
        $this->assertTrue($ok['ok']);

        $bad = $this->compiler->validatePortRange(['vhostHTTPPort' => 70000]);
        $this->assertFalse($bad['ok']);

        // 0 = 禁用，合法
        $zero = $this->compiler->validatePortRange(['vhostHTTPPort' => 0]);
        $this->assertTrue($zero['ok']);
    }

    // ------------------------------------------------------------------
    // TOML ↔ JSON
    // ------------------------------------------------------------------

    public function testTomlToJsonRoundTrip(): void
    {
        $json = [
            'vhostHTTPPort' => 8080,
            'auth'          => ['method' => 'token', 'token' => 'secret'],
            'transport'     => ['tcpMux' => true, 'maxPoolCount' => 5],
        ];
        $toml = $this->compiler->jsonToToml($json);
        $back = $this->compiler->tomlToJson($toml);

        $this->assertSame(8080, $back['vhostHTTPPort']);
        $this->assertSame('token', $back['auth']['method']);
        $this->assertSame('secret', $back['auth']['token']);
        $this->assertTrue($back['transport']['tcpMux']);
        $this->assertSame(5, $back['transport']['maxPoolCount']);
    }

    public function testDesiredSnapshotExportsPortTablesAndOmitsResetKeys(): void
    {
        $config = [
            'allowPorts' => [['start' => 1000, 'end' => 2000], ['single' => 3000]],
            'vhostHTTPPort' => null,
        ];
        $toml = $this->compiler->jsonToToml($config);
        self::assertStringNotContainsString('allowPorts =', $toml);
        self::assertStringNotContainsString('vhostHTTPPort', $toml);
        self::assertSame($config['allowPorts'], $this->compiler->tomlToJson($toml)['allowPorts']);
    }

    public function testTomlToJsonParsesCommentsAndArrays(): void
    {
        $toml = "# 注释行\nbindPort = 7000\nallowPorts = [1000, 2000]\nsubDomainHost = \"xfrp.example.com\" # 行尾注释\n";
        $back = $this->compiler->tomlToJson($toml);
        $this->assertSame(7000, $back['bindPort']);
        $this->assertSame([1000, 2000], $back['allowPorts']);
        $this->assertSame('xfrp.example.com', $back['subDomainHost']);
    }

    public function testTomlToJsonArrayTable(): void
    {
        $toml = "[[allowPorts]]\nstart = 1000\nend = 2000\n";
        $back = $this->compiler->tomlToJson($toml);
        $this->assertSame([['start' => 1000, 'end' => 2000]], $back['allowPorts']);
    }

    // ------------------------------------------------------------------
    // frpc common 段
    // ------------------------------------------------------------------

    public function testFrpcCommonFromServer(): void
    {
        $serverConfig = [
            'bindPort'  => 7000,
            'auth'      => ['method' => 'token', 'token' => 'the-token'],
            'transport' => ['tls' => ['force' => true], 'tcpMux' => true],
        ];

        // 默认脱敏
        $common = $this->compiler->frpcCommonFromServer($serverConfig, ['server_addr' => '1.2.3.4']);
        $this->assertSame('1.2.3.4', $common['serverAddr']);
        $this->assertSame(7000, $common['serverPort']);
        $this->assertSame('[PROTECTED]', $common['auth']['token']);
        $this->assertTrue($common['transport']['tls']['enable']);

        // 显式包含 token
        $withToken = $this->compiler->frpcCommonFromServer($serverConfig, [
            'server_addr'   => '1.2.3.4',
            'include_token' => true,
        ]);
        $this->assertSame('the-token', $withToken['auth']['token']);
    }

    // ------------------------------------------------------------------
    // 默认配置
    // ------------------------------------------------------------------

    public function testDefaultServerConfigExcludesForbiddenFields(): void
    {
        $default = ConfigCompiler::defaultServerConfig();
        foreach (['bindAddr', 'bindPort', 'kcpBindPort', 'quicBindPort', 'tcpmuxHTTPConnectPort', 'proxyBindAddr'] as $field) {
            $this->assertArrayNotHasKey($field, $default, "默认配置不应包含白名单禁改字段 {$field}");
        }
    }
}
