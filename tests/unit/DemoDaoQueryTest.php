<?php

// demo DAO 的查询口径：软删除过滤、ID 批量查询的键与顺序、分页的 count / pages / list 一致性。
final class DemoDaoQueryTest extends DemoTestCase
{
    public function test_find_by_column_returns_null_entity_when_missing(): void
    {
        $missing = unit_of_work(function () {

            return dao('demo')->find_by_column(['name' => '[unit-missing-'.uniqid('', true).']']);
        });

        $this->assertTrue($missing->is_null());
    }

    public function test_find_all_by_ids_returns_keyed_by_id_in_input_order(): void
    {
        $first = $this->create_demo('ids-first');
        $second = $this->create_demo('ids-second');

        $entities = unit_of_work(function () use ($first, $second) {

            return dao('demo')->find_all_by_ids([$second->id, $first->id]);
        });

        $this->assertSame([$second->id, $first->id], array_keys($entities));
        $this->assertSame($second->name, $entities[$second->id]->name);
        $this->assertSame($first->name, $entities[$first->id]->name);
    }

    public function test_find_all_by_column_applies_soft_delete_filter(): void
    {
        $first = $this->create_demo('column-filter');
        $second = $this->create_demo('column-filter');

        $this->assertSame($first->name, $second->name);

        $this->delete_demo($second->id);

        $live = unit_of_work(function () use ($first) {

            return dao('demo')->find_all_by_column(['name' => $first->name]);
        });

        $this->assertCount(1, $live);
        $this->assertArrayHasKey($first->id, $live);
        $this->assertArrayNotHasKey($second->id, $live);

        $all = unit_of_work(function () use ($first) {

            return dao('demo', true)->find_all_by_column(['name' => $first->name]);
        });

        $this->assertCount(2, $all);
        $this->assertArrayHasKey($first->id, $all);
        $this->assertArrayHasKey($second->id, $all);
    }

    public function test_pagination_by_column_returns_consistent_count_and_pages(): void
    {
        for ($i = 1; $i <= 3; $i++) {
            $this->create_demo('pagination');
        }

        $name = $this->demo_name('pagination');

        $page_one = unit_of_work(function () use ($name) {

            return dao('demo')->find_all_paginated_by_current_page_and_column(1, 2, ['name' => $name]);
        });

        $this->assertSame(2, $page_one['pagination']['page_size']);
        $this->assertSame(1, $page_one['pagination']['current_page']);
        $this->assertSame(3, (int) $page_one['pagination']['count']);
        $this->assertEquals(2, $page_one['pagination']['pages']);
        $this->assertCount(2, $page_one['list']);

        $page_two = unit_of_work(function () use ($name) {

            return dao('demo')->find_all_paginated_by_current_page_and_column(2, 2, ['name' => $name]);
        });

        $this->assertCount(1, $page_two['list']);
    }

    public function test_pagination_by_condition_excludes_soft_deleted(): void
    {
        $kept = $this->create_demo('condition-page');
        $removed = $this->create_demo('condition-page');

        $this->delete_demo($removed->id);

        $name = $this->demo_name('condition-page');

        $res = unit_of_work(function () use ($name) {

            return dao('demo')->find_all_paginated_by_current_page_and_condition(1, 10, 'name = :name', [':name' => $name]);
        });

        $this->assertSame(1, (int) $res['pagination']['count']);
        $this->assertCount(1, $res['list']);
        $this->assertArrayHasKey($kept->id, $res['list']);
        $this->assertArrayNotHasKey($removed->id, $res['list']);
    }
}
