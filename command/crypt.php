<?php

command('crypt:backfill', '用当前密钥重写实体的加密字段密文并回填盲索引 / 末四位派生列（密钥轮换或新增派生列后使用）', function ()
{
    $entity_param = (string) command_paramater('entity');
    $entity_names = array_values(array_filter(array_map('trim', explode(',', $entity_param)), function ($name) {
        return $name !== '';
    }));

    $batch_size = (int) command_paramater('batch', 200);

    if (empty($entity_names)) {
        echo "需要指定 --entity=实体名（多个用逗号分隔）\n";
        return 1;
    }

    if ($batch_size < 1) {
        echo "--batch 必须大于 0\n";
        return 1;
    }

    foreach ($entity_names as $entity_name) {

        if (! preg_match('/^[a-z][a-z0-9_]*$/', $entity_name) || ! class_exists($entity_name) || ! is_subclass_of($entity_name, entity::class)) {
            echo "[skip] {$entity_name}: 未找到 entity 类\n";
            continue;
        }

        $specs = (new $entity_name())->encrypted_field_specs();

        if (empty($specs)) {
            echo "[skip] {$entity_name}: 未声明加密字段\n";
            continue;
        }

        $last_id = 0;
        $total = 0;

        while (true) {

            $next_last_id = $last_id;
            $count = 0;

            // 写入必须经 entity + unit_of_work：每批一个工作单元，refresh_encrypted_fields 标记后由提交阶段重写密文与派生列
            unit_of_work(function () use ($entity_name, $last_id, $batch_size, &$next_last_id, &$count) {

                $entities = dao($entity_name, true)->find_all_by_id_greater_than($last_id, $batch_size);

                foreach ($entities as $entity) {
                    $entity->refresh_encrypted_fields();
                }

                $next_last_id = $entities ? max(array_keys($entities)) : $last_id;
                $count = count($entities);
            });

            $total += $count;

            if ($count < $batch_size) {
                break;
            }

            $last_id = $next_last_id;
        }

        echo "{$entity_name}: {$total} rows rewritten, key_id=".crypt_current_key_id()."\n";
    }
});
