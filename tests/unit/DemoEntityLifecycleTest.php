<?php

// demo 实体的生命周期：新建、更新、软删除、恢复、物理删除，以及脏检测与空对象语义。
final class DemoEntityLifecycleTest extends DemoTestCase
{
    public function test_create_initializes_system_fields_before_commit(): void
    {
        $name = $this->demo_name('create');
        $entity = null;
        $snapshot = [];

        unit_of_work(function () use ($name, &$entity, &$snapshot) {

            $entity = demo::create($name);

            $snapshot = [
                'just_new' => $entity->just_new(),
                'version' => $entity->version,
                'id' => $entity->id,
                'create_time' => $entity->create_time,
                'update_time' => $entity->update_time,
                'delete_time' => $entity->delete_time,
                'structs_name' => $entity->structs['name'],
                'is_not_deleted' => $entity->is_not_deleted(),
            ];
        });

        $this->demo_ids[] = $entity->id;

        $this->assertTrue($snapshot['just_new']);
        $this->assertSame(0, $snapshot['version']);
        $this->assertNotEmpty($snapshot['id']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}$/', $snapshot['create_time']);
        $this->assertSame($snapshot['create_time'], $snapshot['update_time']);
        $this->assertNull($snapshot['delete_time']);
        $this->assertSame('', $snapshot['structs_name'], 'structs 保留初始化快照');
        $this->assertSame($name, $entity->name);
        $this->assertTrue($snapshot['is_not_deleted']);
    }

    public function test_commit_persists_new_entity_with_version_one(): void
    {
        $demo = $this->create_demo('persist', 'persist note');

        $stored = $this->fetch_demo($demo->id);

        $this->assertTrue($stored->is_not_null());
        $this->assertSame($demo->name, $stored->name);
        $this->assertSame('persist note', $stored->note);
        $this->assertSame(1, (int) $stored->version);
        $this->assertFalse($stored->just_new());
        $this->assertFalse($stored->just_updated());
        $this->assertTrue($stored->is_not_deleted());
    }

    public function test_update_increments_version_and_persists_changes(): void
    {
        $demo = $this->create_demo('update');
        $id = $demo->id;

        unit_of_work(function () use ($id) {

            $entity = dao('demo')->find_by_id($id);
            $entity->note = 'updated note';
        });

        $stored = $this->fetch_demo($id);

        $this->assertSame('updated note', $stored->note);
        $this->assertSame(2, (int) $stored->version);
    }

    public function test_dirty_tracking_compares_against_database_snapshot(): void
    {
        $demo = $this->create_demo('dirty', 'original');
        $id = $demo->id;

        unit_of_work(function () use ($id) {

            $entity = dao('demo')->find_by_id($id);

            $this->assertFalse($entity->just_updated());

            $entity->note = 'original';
            $this->assertFalse($entity->just_updated(), '写入相同值时不算脏');

            $entity->note = 'changed';
            $this->assertTrue($entity->just_updated());
            $this->assertSame('original', $entity->structs['note'], 'structs 保留数据库快照');
            $this->assertSame('changed', $entity->attributes['note']);
        });
    }

    public function test_soft_delete_hides_row_from_default_dao(): void
    {
        $demo = $this->create_demo('soft-delete');
        $id = $demo->id;
        $flags = [];

        unit_of_work(function () use ($id, &$flags) {

            $entity = dao('demo')->find_by_id($id);
            $entity->delete();

            $flags = [
                'just_deleted' => $entity->just_deleted(),
                'delete_time' => $entity->delete_time,
            ];
        });

        $this->assertTrue($flags['just_deleted']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3}$/', $flags['delete_time']);

        $this->assertTrue($this->fetch_demo($id)->is_null(), '默认 dao 看不到软删除记录');

        $deleted = $this->fetch_demo($id, true);

        $this->assertTrue($deleted->is_not_null());
        $this->assertTrue($deleted->is_deleted());
        $this->assertSame(2, (int) $deleted->version);
    }

    public function test_restore_after_commit_brings_row_back(): void
    {
        $demo = $this->create_demo('restore');
        $id = $demo->id;

        $this->delete_demo($id);

        $this->assertTrue($this->fetch_demo($id)->is_null());

        unit_of_work(function () use ($id) {

            $entity = dao('demo', true)->find_by_id($id);

            $this->assertTrue($entity->is_deleted());

            $entity->restore();

            $this->assertTrue($entity->just_restored());
            $this->assertTrue($entity->is_not_deleted());
        });

        $restored = $this->fetch_demo($id);

        $this->assertTrue($restored->is_not_null());
        $this->assertTrue($restored->is_not_deleted());
        $this->assertSame(3, (int) $restored->version);
    }

    public function test_restore_before_commit_cancels_pending_delete_without_sql(): void
    {
        $demo = $this->create_demo('restore-pending');
        $id = $demo->id;

        unit_of_work(function () use ($id) {

            $entity = dao('demo')->find_by_id($id);

            $entity->delete();
            $this->assertTrue($entity->just_deleted());

            $entity->restore();
            $this->assertFalse($entity->just_deleted());
            $this->assertFalse($entity->just_restored());
            $this->assertNull($entity->delete_time);
        });

        $stored = $this->fetch_demo($id, true);

        $this->assertTrue($stored->is_not_null());
        $this->assertTrue($stored->is_not_deleted());
        $this->assertSame(1, (int) $stored->version, '撤销未提交的删除不应产生 UPDATE');
    }

    public function test_restore_on_live_entity_is_noop(): void
    {
        $demo = $this->create_demo('restore-live');
        $id = $demo->id;

        unit_of_work(function () use ($id) {

            $entity = dao('demo')->find_by_id($id);
            $entity->restore();

            $this->assertNotSame(true, $entity->just_restored(), '未删除的实体恢复时不进入待恢复状态');
            $this->assertNull($entity->delete_time);
        });

        $this->assertSame(1, (int) $this->fetch_demo($id)->version);
    }

    public function test_force_delete_removes_row_permanently(): void
    {
        $demo = $this->create_demo('force-delete');
        $id = $demo->id;

        unit_of_work(function () use ($id) {

            $entity = dao('demo')->find_by_id($id);
            $entity->force_delete();

            $this->assertTrue($entity->just_force_deleted());
        });

        $this->assertTrue($this->fetch_demo($id, true)->is_null(), '物理删除后带软删除的 dao 也查不到');
    }

    public function test_force_delete_new_entity_skips_insert(): void
    {
        $id = null;

        unit_of_work(function () use (&$id) {

            $entity = demo::create($this->demo_name('force-new'));
            $id = $entity->id;

            $entity->force_delete();
        });

        $this->demo_ids[] = $id;

        $this->assertTrue($this->fetch_demo($id, true)->is_null(), '未插入即物理删除不应落库');
    }

    public function test_setting_unknown_attribute_throws(): void
    {
        $entity = demo::create($this->demo_name('unknown-set'));

        try {
            $entity->not_exists = 'x';
            $this->fail('给不存在的字段赋值应抛异常');
        } catch (\Exception $ex) {
            $this->assertStringContainsString('ENTITY_DEFAULT_ERROR', $ex->getMessage());
            $this->assertStringContainsString('not_exists', $ex->getMessage());
        }
    }

    public function test_reading_unknown_attribute_throws(): void
    {
        $entity = demo::create($this->demo_name('unknown-get'));

        try {
            $entity->not_exists;
            $this->fail('读取不存在的字段应抛异常');
        } catch (\Exception $ex) {
            $this->assertStringContainsString('ENTITY_DEFAULT_ERROR', $ex->getMessage());
        }
    }

    public function test_null_entity_semantics(): void
    {
        $missing = unit_of_work(function () {

            return dao('demo')->find_by_id('999999999999999');
        });

        $this->assertTrue($missing->is_null());
        $this->assertFalse($missing->is_not_null());
        $this->assertSame('空', (string) $missing);
        $this->assertTrue($missing->name->is_null(), '链式访问继续传播空对象');

        $missing->name = 'ignored';

        $this->assertTrue($missing->name->is_null(), '空对象吸收所有赋值');
        $this->assertNull($missing->any_method());
    }

    public function test_json_serialize_contains_system_and_business_fields(): void
    {
        $entity = demo::create($this->demo_name('json'));
        $entity->note = 'json note';

        $json = $entity->jsonSerialize();

        foreach (['id', 'version', 'create_time', 'update_time', 'delete_time', 'name', 'note'] as $field) {
            $this->assertArrayHasKey($field, $json);
        }

        $this->assertSame($entity->name, $json['name']);
        $this->assertSame('json note', $json['note']);
        $this->assertSame(0, $json['version']);
        $this->assertNull($json['delete_time']);
    }
}
