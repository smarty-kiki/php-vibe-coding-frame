<?php

use PHPUnit\Framework\TestCase;

// demo 实体的测试基类：统一生成唯一名称前缀，并在每个用例结束后物理清理造出的数据。
// 清理本身也走 entity + unit_of_work，不绕过框架直接写库。
abstract class DemoTestCase extends TestCase
{
    protected $demo_name_prefix = '';

    protected $demo_ids = [];

    protected function setUp(): void
    {
        $this->demo_name_prefix = '[unit-'.uniqid('', true).']';

        $this->demo_ids = [];
    }

    protected function tearDown(): void
    {
        $ids = $this->demo_ids;

        $this->demo_ids = [];

        // 即便没有要清理的数据也进一次 unit_of_work：它会在进入时清掉本地缓存，
        // 避免上一条用例遗留的未提交实体串到下一条。
        unit_of_work(function () use ($ids) {

            foreach ($ids as $id) {

                $entity = dao('demo', true)->find_by_id($id);

                if ($entity->is_not_null()) {
                    $entity->force_delete();
                }
            }
        });
    }

    protected function demo_name(string $suffix = ''): string
    {
        return $this->demo_name_prefix.($suffix === '' ? '' : '-'.$suffix);
    }

    protected function create_demo(string $suffix = '', string $note = 'unit test note'): demo
    {
        $name = $this->demo_name($suffix);
        $entity = null;

        unit_of_work(function () use ($name, $note, &$entity) {

            $entity = demo::create($name);
            $entity->note = $note;
        });

        $this->demo_ids[] = $entity->id;

        return $entity;
    }

    protected function delete_demo($id): void
    {
        unit_of_work(function () use ($id) {

            dao('demo')->find_by_id($id)->delete();
        });
    }

    // 每次读取都开一个空的工作单元：进入时清空本地缓存，保证读到的是数据库里的最新值
    protected function fetch_demo($id, bool $with_deleted = false): entity
    {
        return unit_of_work(function () use ($id, $with_deleted) {

            return dao('demo', $with_deleted)->find_by_id($id);
        });
    }
}
