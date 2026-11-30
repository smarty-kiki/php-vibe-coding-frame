<?php

use PHPUnit\Framework\TestCase;

// 框架基础能力：环境与配置、日期、数组、断言异常、trace 上下文。
final class FrameworkFunctionsTest extends TestCase
{
    public function test_environment_and_config_loading(): void
    {
        $this->assertSame(getenv('ENV') ?: 'development', env());
        $this->assertTrue(is_env(env()));

        $config = config('mysql');

        $this->assertIsArray($config);
        $this->assertSame('local', $config['midwares']['entity']);
        $this->assertArrayHasKey('local', $config['resources']);

        $resource = config_midware('mysql', 'entity');

        $this->assertIsArray($resource);
        $this->assertArrayHasKey('read', $resource);
        $this->assertArrayHasKey('write', $resource);
        $this->assertSame(\PDO::ERRMODE_EXCEPTION, $resource['options'][\PDO::ATTR_ERRMODE]);
    }

    public function test_config_midware_reports_missing_mapping(): void
    {
        try {
            config_midware('mysql', 'not_exists');
            $this->fail('缺失的 midware 映射应抛配置异常');
        } catch (\Exception $ex) {
            $this->assertStringContainsString('CONFIG_MIDWARE_NOT_FOUND', $ex->getMessage());
        }
    }

    public function test_datetime_formats_with_millisecond_precision(): void
    {
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}$/', datetime());
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', datetime(null, 'Y-m-d'));
        $this->assertSame('2026-01-02 03:04:05.678', datetime('2026-01-02 03:04:05.678'));
    }

    public function test_array_get_supports_dot_path_and_default(): void
    {
        $data = [
            'user' => [
                'name' => 'harness',
                'roles' => [
                    ['id' => 1],
                    ['id' => 2],
                ],
            ],
        ];

        $this->assertSame('harness', array_get($data, 'user.name'));
        $this->assertSame([1, 2], array_get($data, 'user.roles.*.id'));
        $this->assertSame('fallback', array_get($data, 'user.missing', 'fallback'));
        $this->assertNull(array_get($data, null));

        $this->assertTrue(array_exists($data, 'user.roles'));
        $this->assertFalse(array_exists($data, 'user.missing'));
    }

    public function test_otherwise_throws_structured_error_info(): void
    {
        $this->assertNull(otherwise(true, '不会触发'));

        try {
            otherwise(false, 'boom', 'exception', 'BOOL_FAIL');
            $this->fail('otherwise 断言失败应抛异常');
        } catch (\Exception $ex) {
            $this->assertSame('BOOL_FAIL---boom', $ex->getMessage());
            $this->assertSame('BOOL_FAIL', otherwise_get_error_info($ex)['code']);
            $this->assertSame('boom', otherwise_get_error_message($ex));
        }
    }

    public function test_otherwise_error_code_replaces_placeholder(): void
    {
        $this->assertNull(otherwise_error_code('INVALID_PARAM', true));

        try {
            otherwise_error_code('INVALID_PARAM', false, ['{param}' => 'demo_id']);
            $this->fail('断言失败应抛业务异常');
        } catch (business_exception $ex) {
            $this->assertSame('INVALID_PARAM---invalid parameter: demo_id', $ex->getMessage());
            $this->assertSame('INVALID_PARAM', otherwise_get_error_info($ex)['code']);
        }
    }

    public function test_trace_context_preserves_valid_client_id(): void
    {
        $client_trace_id = strtoupper(str_repeat('ab', 16));

        $this->assertSame($client_trace_id, trace_init($client_trace_id));
        $this->assertSame($client_trace_id, trace_id());
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', trace_span_id());
        $this->assertSame('/* trace_id='.$client_trace_id.' span='.trace_span_id().' */ ', trace_sql_comment());
        $this->assertCount(2, trace_http_headers());

        trace_reset();

        $this->assertNull(trace_id());
        $this->assertSame('', trace_sql_comment());
        $this->assertSame([], trace_http_headers());

        $generated = trace_init('not-a-trace-id');

        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $generated);

        trace_reset();
    }

    public function test_json_helper_keeps_unicode(): void
    {
        $this->assertSame('{"name":"中文"}', json(['name' => '中文']));
    }
}
