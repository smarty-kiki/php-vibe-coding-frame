<?php
/**
 * E2E 测试辅助：通过 entity + unit_of_work 创建一条 demo 记录，或按 id 物理删除。
 *
 * 放在项目目录内（tests/e2e/），让黑盒覆盖率采集器把执行到的 domain 代码计入本轮覆盖率；
 * 本文件属于测试代码，coverage-report 默认排除 tests 目录，不进入业务覆盖率分母。
 *
 * 运行：
 *   TEST_TAG=<轮次> php tests/e2e/entity_demo_write.php               # 创建，输出 {id,name}
 *   TEST_TAG=<轮次> php tests/e2e/entity_demo_write.php --delete=<id> # 物理删除，输出 {deleted,id}
 */

chdir(getenv('PRJ_HOME') ?: getcwd());

include 'bootstrap.php';

$options = [];

foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--([^=]+)=(.*)$/', $arg, $match)) {
        $options[$match[1]] = $match[2];
    }
}

if (isset($options['delete'])) {

    $id = $options['delete'];
    $deleted = 0;

    unit_of_work(function () use ($id, &$deleted) {

        $entity = dao('demo', true)->find_by_id($id);

        if ($entity->is_not_null()) {
            $entity->force_delete();
            $deleted = 1;
        }
    });

    echo json_encode(['deleted' => $deleted, 'id' => $id], JSON_UNESCAPED_UNICODE)."\n";

    exit(0);
}

$tag = getenv('TEST_TAG') ?: date('YmdHis');
$name = '[e2e-'.$tag.'] entity-write';
$id = null;

unit_of_work(function () use ($name, &$id) {

    $entity = demo::create($name);
    $entity->note = 'entity-write-note';

    $id = (string) $entity->id;
});

echo json_encode(['id' => $id, 'name' => $name], JSON_UNESCAPED_UNICODE)."\n";
