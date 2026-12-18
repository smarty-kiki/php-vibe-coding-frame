<?php

use PHPUnit\Framework\TestCase;

// 测试夹具：纯加密列表写法
class crypt_plain_entity extends entity
{
    public $structs = [
        'secret' => '',
    ];

    public $encrypted = ['secret'];
}

// 测试夹具：声明式加密字段，带盲索引与末四位派生列
class crypt_fixture_entity extends entity
{
    public $structs = [
        'name' => '',
        'identity_number' => '',
        'id_card' => '',
        'plain_secret' => '',
    ];

    public $encrypted = [
        'identity_number' => ['blind_index' => 'identity_number_bidx', 'last4' => true],
        'id_card' => ['blind_index' => 'id_card_bidx', 'last4' => 'id_card_last4'],
        'plain_secret' => [],
    ];
}

class crypt_fixture_entity_dao extends dao
{
    protected $table_name = 'crypt_fixture_entity';
}

// 测试夹具：简短写法（blind_index 直接给列名）
class crypt_shorthand_entity extends entity
{
    public $structs = [
        'identity_number' => '',
    ];

    public $encrypted = [
        'identity_number' => ['blind_index' => 'identity'],
    ];
}

// 测试夹具：捕获查询条件，不访问数据库
class crypt_capture_entity extends crypt_fixture_entity
{
}

class crypt_capture_entity_dao extends dao
{
    protected $table_name = 'crypt_capture_entity';

    public $captured = [];

    public function find_by_column(array $columns)
    {
        $this->captured = $columns;

        return 'single';
    }

    public function find_all_by_column(array $columns)
    {
        $this->captured = $columns;

        return ['all'];
    }
}

// 字段加密、盲索引、末四位派生列与加密查询守卫
final class CryptTest extends TestCase
{
    private function require_openssl(): void
    {
        if (! function_exists('openssl_encrypt')) {
            $this->markTestSkipped('openssl 扩展未安装');
        }
    }

    public function test_encrypted_specs_support_list_options_and_shorthand(): void
    {
        $plain = new crypt_plain_entity();
        $this->assertSame(['secret'], $plain->encrypted_fields());
        $this->assertSame([], $plain->encrypted_derived_columns());

        $plain->refresh_encrypted_fields();
        $this->assertTrue($plain->just_encrypted_dirty());

        $entity = new crypt_fixture_entity();
        $specs = $entity->encrypted_field_specs();

        $this->assertSame('identity_number_bidx', $specs['identity_number']['blind_index_column']);
        $this->assertSame('identity_number_last4', $specs['identity_number']['last4_column']);
        $this->assertSame('id_card_bidx', $specs['id_card']['blind_index_column']);
        $this->assertSame('id_card_last4', $specs['id_card']['last4_column']);
        $this->assertNull($specs['plain_secret']['blind_index_column']);
        $this->assertNull($specs['plain_secret']['last4_column']);
        $this->assertSame(
            ['identity_number_bidx', 'identity_number_last4', 'id_card_bidx', 'id_card_last4'],
            $entity->encrypted_derived_columns()
        );

        $shorthand = new crypt_shorthand_entity();
        $shorthand_specs = $shorthand->encrypted_field_specs();
        $this->assertSame('identity', $shorthand_specs['identity_number']['blind_index_column']);
        $this->assertNull($shorthand_specs['identity_number']['last4_column']);

        $no_specs = new demo();
        $no_specs->refresh_encrypted_fields();
        $this->assertFalse($no_specs->just_encrypted_dirty());
    }

    public function test_encrypt_decrypt_roundtrip_and_aad_binding(): void
    {
        $this->require_openssl();

        $plain = '110101199001011234';
        $cipher = crypt_encrypt($plain, 'crypt_fixture_entity.identity_number');

        $this->assertStringStartsWith('enc:v1:', $cipher);
        $this->assertStringNotContainsString($plain, $cipher);
        $this->assertSame($plain, crypt_decrypt($cipher, 'crypt_fixture_entity.identity_number'));
        $this->assertSame(crypt_ciphertext_length(strlen($plain), 'v1'), strlen($cipher));

        $cipher2 = crypt_encrypt($plain, 'crypt_fixture_entity.identity_number');
        $this->assertNotSame($cipher, $cipher2, '每次加密应使用随机 IV');

        $caught = null;
        try {
            crypt_decrypt($cipher, 'crypt_fixture_entity.id_card');
        } catch (\Exception $ex) {
            $caught = $ex;
        }
        $this->assertNotNull($caught);
        $this->assertStringContainsString('CRYPT_DECRYPT_FAILED', $caught->getMessage());

        $caught = null;
        try {
            crypt_decrypt('not-ciphertext', '');
        } catch (\Exception $ex) {
            $caught = $ex;
        }
        $this->assertNotNull($caught);
        $this->assertStringContainsString('CRYPT_DECRYPT_FAILED', $caught->getMessage());
    }

    public function test_blind_index_tokens_are_deterministic_and_scope_bound(): void
    {
        $value = '110101199001011234';
        $scope = 'crypt_fixture_entity.identity_number';

        $first = crypt_blind_index_token($value, $scope);

        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
        $this->assertSame($first, crypt_blind_index_token($value, $scope));
        $this->assertNotSame($first, crypt_blind_index_token($value, 'crypt_fixture_entity.id_card'));
        $this->assertNotSame($first, crypt_blind_index_token('110101199001011235', $scope));

        $tokens = crypt_blind_index_tokens($value, $scope);

        $this->assertCount(count(config('crypt')['keys']), $tokens);
        $this->assertContains($first, $tokens);

        $caught = null;
        try {
            crypt_blind_index_token(['not', 'scalar'], $scope);
        } catch (\Exception $ex) {
            $caught = $ex;
        }
        $this->assertNotNull($caught);
        $this->assertStringContainsString('CRYPT_QUERY_VALUE_INVALID', $caught->getMessage());
    }

    public function test_last4_handles_short_ascii_and_unicode(): void
    {
        $this->assertSame('1234', crypt_last4('110101199001011234'));
        $this->assertSame('12', crypt_last4('12'));
        $this->assertSame('', crypt_last4(''));
        $this->assertSame('张三丰', crypt_last4('张三丰'));
        $this->assertSame('张三李四', crypt_last4('王小张三李四'));
    }

    public function test_dao_dump_insert_encrypts_and_fills_derived_columns(): void
    {
        $this->require_openssl();

        $plain = '110101199001011234';

        $entity = new crypt_fixture_entity();
        $entity->id = 101;
        $entity->version = 0;
        $entity->create_time = $entity->update_time = datetime();
        $entity->attributes = [
            'name' => 'alice',
            'identity_number' => $plain,
            'id_card' => $plain,
            'plain_secret' => 's',
        ];

        $sql = dao('crypt_fixture_entity')->dump_insert_sql($entity);
        $binds = $sql['binds'];

        $this->assertStringNotContainsString($plain, json_encode($binds));
        $this->assertStringStartsWith('enc:', $binds[':identity_number']);
        $this->assertStringStartsWith('enc:', $binds[':id_card']);
        $this->assertNotSame($binds[':identity_number'], $binds[':id_card'], '不同列的 AAD 应产生不同密文');
        $this->assertSame(
            crypt_blind_index_token($plain, 'crypt_fixture_entity.identity_number'),
            $binds[':identity_number_bidx']
        );
        $this->assertSame('1234', $binds[':identity_number_last4']);
        $this->assertSame(
            crypt_blind_index_token($plain, 'crypt_fixture_entity.id_card'),
            $binds[':id_card_bidx']
        );
        $this->assertSame('1234', $binds[':id_card_last4']);
        $this->assertArrayNotHasKey(':plain_secret_bidx', $binds);
        $this->assertStringContainsString('`identity_number_bidx`', $sql['sql_template']);
        $this->assertStringContainsString('`identity_number_last4`', $sql['sql_template']);
    }

    public function test_dao_dump_update_encrypts_changed_field_and_refresh_rewrites_all(): void
    {
        $this->require_openssl();

        $old = '110101199001011234';
        $new = '110101199001015678';

        $entity = new crypt_fixture_entity();
        $entity->id = 102;
        $entity->version = 3;
        $entity->create_time = $entity->update_time = datetime();
        $entity->structs = [
            'name' => 'alice',
            'identity_number' => $old,
            'id_card' => '110101199001011111',
            'plain_secret' => 's',
        ];
        $entity->attributes = $entity->structs;
        $entity->attributes['identity_number'] = $new;

        $sql = dao('crypt_fixture_entity')->dump_update_sql($entity);
        $binds = $sql['binds'];

        $this->assertSame(3, $binds[':old_version']);
        $this->assertStringStartsWith('enc:', $binds[':identity_number']);
        $this->assertStringNotContainsString($new, json_encode($binds));
        $this->assertSame(
            crypt_blind_index_token($new, 'crypt_fixture_entity.identity_number'),
            $binds[':identity_number_bidx']
        );
        $this->assertSame('5678', $binds[':identity_number_last4']);
        $this->assertArrayNotHasKey(':id_card', $binds, '未变更的加密字段不应重写');
        $this->assertArrayNotHasKey(':id_card_bidx', $binds);

        $entity->refresh_encrypted_fields();
        $this->assertTrue($entity->just_updated());

        $sql2 = dao('crypt_fixture_entity')->dump_update_sql($entity);
        $this->assertArrayHasKey(':identity_number', $sql2['binds']);
        $this->assertArrayHasKey(':id_card', $sql2['binds']);
        $this->assertArrayHasKey(':id_card_bidx', $sql2['binds']);
        $this->assertArrayHasKey(':id_card_last4', $sql2['binds']);
    }

    public function test_row_to_entity_decrypts_and_strips_derived_columns(): void
    {
        $this->require_openssl();

        $plain = '110101199001011234';
        $dao = dao('crypt_fixture_entity');

        $method = new \ReflectionMethod($dao, 'row_to_entity');

        $row = [
            'id' => '201',
            'version' => '2',
            'create_time' => '2026-01-01 00:00:00.000',
            'update_time' => '2026-01-01 00:00:00.000',
            'delete_time' => null,
            'name' => 'alice',
            'identity_number' => crypt_encrypt($plain, 'crypt_fixture_entity.identity_number'),
            'identity_number_bidx' => 'ignored',
            'identity_number_last4' => '1234',
            'id_card' => null,
            'id_card_bidx' => null,
            'id_card_last4' => null,
            'plain_secret' => crypt_encrypt('s', 'crypt_fixture_entity.plain_secret'),
        ];

        $entity = $method->invoke($dao, $row);

        $this->assertSame($plain, $entity->identity_number);
        $this->assertSame($plain, $entity->structs['identity_number']);
        $this->assertSame('s', $entity->plain_secret);
        $this->assertNull($entity->id_card);
        $this->assertArrayNotHasKey('identity_number_bidx', $entity->attributes);
        $this->assertArrayNotHasKey('identity_number_last4', $entity->attributes);
        $this->assertArrayNotHasKey('id_card_bidx', $entity->attributes);
    }

    public function test_query_guard_rejects_encrypted_column_conditions(): void
    {
        $dao = dao('crypt_fixture_entity');

        foreach (['find_by_column', 'find_all_by_column'] as $method) {
            $caught = null;

            try {
                $dao->$method(['identity_number' => '110101199001011234']);
            } catch (\Exception $ex) {
                $caught = $ex;
            }

            $this->assertNotNull($caught, $method.' 应该拦截加密字段查询条件');
            $this->assertStringContainsString('CRYPT_QUERY_UNSUPPORTED', $caught->getMessage());
            $this->assertStringContainsString('identity_number', $caught->getMessage());
        }

        $caught = null;
        try {
            $dao->find_all_paginated_by_current_page_and_column(1, 10, ['identity_number' => '110101199001011234']);
        } catch (\Exception $ex) {
            $caught = $ex;
        }
        $this->assertNotNull($caught);
        $this->assertStringContainsString('CRYPT_QUERY_UNSUPPORTED', $caught->getMessage());

        // null 条件（is null）允许通过
        $guard = new \ReflectionMethod($dao, 'assert_columns_queryable');
        $guard->invoke($dao, ['identity_number' => null]);
        $this->assertTrue(true);
    }

    public function test_blind_index_and_last4_finders_use_derived_columns(): void
    {
        $capture_dao = dao('crypt_capture_entity');
        $capture_dao->captured = [];

        $value = '110101199001011234';
        $scope = 'crypt_capture_entity.identity_number';

        $this->assertSame('single', $capture_dao->find_by_blind_index('identity_number', $value));
        $this->assertSame(
            ['identity_number_bidx' => crypt_blind_index_tokens($value, $scope)],
            $capture_dao->captured
        );

        $this->assertSame(['all'], $capture_dao->find_all_by_blind_index('identity_number', $value));
        $this->assertSame(
            ['identity_number_bidx' => crypt_blind_index_tokens($value, $scope)],
            $capture_dao->captured
        );

        $this->assertSame('single', $capture_dao->find_by_last4('identity_number', '1234'));
        $this->assertSame(['identity_number_last4' => '1234'], $capture_dao->captured);

        $this->assertSame(['all'], $capture_dao->find_all_by_last4('identity_number', '1234'));
        $this->assertSame(['identity_number_last4' => '1234'], $capture_dao->captured);
    }

    public function test_finders_report_missing_configuration(): void
    {
        $dao = dao('crypt_fixture_entity');

        $cases = [
            ['find_by_blind_index', 'plain_secret', 'CRYPT_BLIND_INDEX_MISSING'],
            ['find_by_last4', 'plain_secret', 'CRYPT_LAST4_MISSING'],
            ['find_by_blind_index', 'name', 'CRYPT_FIELD_NOT_ENCRYPTED'],
        ];

        foreach ($cases as [$method, $field, $expected_code]) {
            $caught = null;

            try {
                $dao->$method($field, 'x');
            } catch (\Exception $ex) {
                $caught = $ex;
            }

            $this->assertNotNull($caught, $method.' 应报错');
            $this->assertStringContainsString($expected_code, $caught->getMessage());
            $this->assertStringContainsString($field, $caught->getMessage());
        }
    }
}
