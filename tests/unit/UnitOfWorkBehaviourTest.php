<?php

// 工作单元的行为：嵌套防护、跨库实体报错、异常后的深度恢复、提交/异常钩子、乐观锁冲突。
//
// 测试专用的跨库实体：dao 指向 default 库，与工作单元默认目标库 entity 不一致
class cross_db_demo extends demo
{
}

class cross_db_demo_dao extends demo_dao
{
    protected $db_config_key = 'default';
}

final class UnitOfWorkBehaviourTest extends DemoTestCase
{
    public function test_nested_unit_of_work_throws_without_touching_outer(): void
    {
        $outer_id = null;
        $nested_error = null;

        unit_of_work(function () use (&$outer_id, &$nested_error) {

            try {
                unit_of_work(function () {
                    return 'inner';
                });
            } catch (\Exception $ex) {
                $nested_error = $ex;
            }

            $entity = demo::create($this->demo_name('nested-outer'));
            $outer_id = $entity->id;
        });

        $this->demo_ids[] = $outer_id;

        $this->assertNotNull($nested_error);
        $this->assertStringContainsString('UNITOFWORK_NESTED', $nested_error->getMessage());

        $stored = $this->fetch_demo($outer_id);

        $this->assertTrue($stored->is_not_null(), '内层报错不能影响外层提交');
        $this->assertSame(1, (int) $stored->version);
    }

    public function test_cross_db_entity_mismatch_throws_and_does_not_commit(): void
    {
        $demo_id = null;
        $mismatch_error = null;

        try {
            unit_of_work(function () use (&$demo_id) {

                $entity = demo::create($this->demo_name('cross-db-outer'));
                $demo_id = $entity->id;

                cross_db_demo::create($this->demo_name('cross-db-mismatch'));
            });
        } catch (\Exception $ex) {
            $mismatch_error = $ex;
        }

        $this->demo_ids[] = $demo_id;

        $this->assertNotNull($mismatch_error, '工作单元内混入其他库的实体应抛异常');
        $this->assertStringContainsString('UNITOFWORK_DB_CONFIG_MISMATCH', $mismatch_error->getMessage());
        $this->assertStringContainsString('cross_db_demo', $mismatch_error->getMessage());
        $this->assertStringContainsString('default', $mismatch_error->getMessage());
        $this->assertStringContainsString('entity', $mismatch_error->getMessage());
        $this->assertTrue($this->fetch_demo($demo_id, true)->is_null(), '跨库报错时同单元内的其他实体也不应提交');
    }

    public function test_depth_recovers_after_exception(): void
    {
        try {
            unit_of_work(function () {
                throw new \RuntimeException('uow boom');
            });

            $this->fail('工作单元内的异常应向外抛出');
        } catch (\RuntimeException $ex) {
            $this->assertSame('uow boom', $ex->getMessage());
        }

        $result = unit_of_work(function () {
            return 'ok';
        });

        $this->assertSame('ok', $result);
    }

    public function test_executed_hook_runs_after_commit(): void
    {
        $id = null;
        $hook_times = 0;
        $hook_saw_row = null;

        unit_of_work(function () use (&$id, &$hook_times, &$hook_saw_row) {

            $entity = demo::create($this->demo_name('executed-hook'));
            $id = $entity->id;

            if_unit_of_work_executed(function () use (&$hook_times, &$hook_saw_row, $id) {

                $hook_times++;

                $hook_saw_row = (int) db_query_value(
                    'count',
                    'select count(*) as count from `demo` where id = :id',
                    [':id' => $id],
                    'entity'
                );
            });
        });

        $this->demo_ids[] = $id;

        $this->assertSame(1, $hook_times);
        $this->assertSame(1, $hook_saw_row, '钩子执行时数据应已提交');
        $this->assertNull(if_unit_of_work_executed(), '钩子执行后应被清空');
    }

    public function test_disturbed_hook_receives_exception_and_nothing_commits(): void
    {
        $id = null;
        $hook_exception = null;

        try {
            unit_of_work(function () use (&$id, &$hook_exception) {

                $entity = demo::create($this->demo_name('disturbed-hook'));
                $id = $entity->id;

                if_unit_of_work_disturbed(function (\Exception $ex) use (&$hook_exception) {
                    $hook_exception = $ex;
                });

                throw new \RuntimeException('disturb');
            });

            $this->fail('异常应向外抛出');
        } catch (\RuntimeException $ex) {
            $this->assertSame('disturb', $ex->getMessage());
        }

        $this->demo_ids[] = $id;

        $this->assertInstanceOf(\RuntimeException::class, $hook_exception);
        $this->assertSame('disturb', $hook_exception->getMessage());
        $this->assertTrue($this->fetch_demo($id, true)->is_null(), '异常后未提交的实体不应落库');
    }

    public function test_multiple_entities_commit_in_one_work_unit(): void
    {
        $existing = $this->create_demo('multi-existing', 'before');

        $first_id = null;
        $second_id = null;

        unit_of_work(function () use ($existing, &$first_id, &$second_id) {

            $first = demo::create($this->demo_name('multi-first'));
            $second = demo::create($this->demo_name('multi-second'));

            $first_id = $first->id;
            $second_id = $second->id;

            dao('demo')->find_by_id($existing->id)->note = 'after';
        });

        $this->demo_ids[] = $first_id;
        $this->demo_ids[] = $second_id;

        $this->assertTrue($this->fetch_demo($first_id)->is_not_null());
        $this->assertTrue($this->fetch_demo($second_id)->is_not_null());

        $updated = $this->fetch_demo($existing->id);

        $this->assertSame('after', $updated->note);
        $this->assertSame(2, (int) $updated->version);
    }

    public function test_stale_version_raises_optimistic_lock_error(): void
    {
        $demo = $this->create_demo('optimistic-lock', 'original');
        $id = $demo->id;
        $conflict = null;

        try {
            unit_of_work(function () use ($id) {

                $entity = dao('demo')->find_by_id($id);

                // 模拟持有过期版本：提交时 WHERE version = -1 命中 0 行
                $entity->version = -1;
                $entity->note = 'stale update';
            });

            $this->fail('过期版本提交应抛乐观锁异常');
        } catch (\Exception $ex) {
            $conflict = $ex;
        }

        $this->assertStringContainsString('UNITOFWORK_DEFAULT_ERROR', $conflict->getMessage());
        $this->assertStringContainsString('data in unit of work is expired', $conflict->getMessage());

        $stored = $this->fetch_demo($id);

        $this->assertSame('original', $stored->note, '冲突的更新不应生效');
        $this->assertSame(1, (int) $stored->version);
    }
}
