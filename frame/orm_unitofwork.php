<?php

const IDGENTER_CACHE_MIDWARE_KEY = 'idgenter';
const IDGENTER_CACHE_KEY_SUFFIX = '_last_id';
const UNITOFWORK_DEFAULT_ERROR_CODE = 'UNITOFWORK_DEFAULT_ERROR';
const UNITOFWORK_NESTED_ERROR_CODE = 'UNITOFWORK_NESTED';
const UNITOFWORK_DB_CONFIG_MISMATCH_ERROR_CODE = 'UNITOFWORK_DB_CONFIG_MISMATCH';

// 用于跨库场景指定目标数据库；默认 entity，与 dao 的 db_config_key 对齐
function unit_of_work_db_config_key(?string $config_key = null)
{
    static $container = 'entity';

    if (!is_null($config_key)) {
        $container = $config_key;
    }

    return $container;
}

// 校验影响行数为 1，否则抛乐观锁异常
function _unit_of_work_write($sql_template, array $binds = [], $config_key = 'entity')
{
    $row_count = db_write($sql_template, $binds, $config_key);

    otherwise(
        $row_count === 1,
        'data in unit of work is expired',
        'exception',
        UNITOFWORK_DEFAULT_ERROR_CODE
    );
}

// 传入空数组时重置
function if_unit_of_work_executed($action = null)
{
    static $container = null;

    if (is_array($action)) {
        return $container = null;
    } else if (! empty($action)) {
        return $container = $action;
    }

    return $container;
}

function if_unit_of_work_disturbed($action = null)
{
    static $container = null;

    if (is_array($action)) {
        return $container = null;
    } else if (! empty($action)) {
        return $container = $action;
    }

    return $container;
}

// 回调执行完毕后调用，避免重复触发
function clean_unit_of_work_delegate()
{
    if_unit_of_work_executed([]);
    if_unit_of_work_disturbed([]);
}

// 执行闭包 → 收集实体变更 → 生成 SQL → 事务提交 → 乐观锁校验
// 不支持嵌套：内层会清空外层已收集的实体、让外层提交落空，这里在进入时就抛 UNITOFWORK_NESTED
function unit_of_work(Closure $action)
{
    static $depth = 0;

    otherwise(
        $depth === 0,
        'unit_of_work 不支持嵌套：页面/接口入口已自动包裹，路由闭包及其调用链中不要再手动包；CLI / SSE / 队列任务只在最外层包一次',
        'exception',
        UNITOFWORK_NESTED_ERROR_CODE
    );

    $depth++;

    try {
        local_cache_delete_all();
        clean_unit_of_work_delegate();

        try {
            $res = $action();

            $entities = local_cache_get_all();
        } finally {
            local_cache_delete_all();
        }

        $sqls = [];

        $db_config_key = unit_of_work_db_config_key();

        foreach ($entities as $entity) {

            $dao = $entity->get_dao();

            // 一个工作单元只提交目标库的实体：混入其他库的实体直接报错，避免变更被静默丢弃
            otherwise(
                $dao->get_db_config_key() === $db_config_key,
                '实体 '.get_class($entity).' 所属库 ['.$dao->get_db_config_key().'] 与当前工作单元目标库 ['.$db_config_key.'] 不一致',
                'exception',
                UNITOFWORK_DB_CONFIG_MISMATCH_ERROR_CODE
            );

            if ($entity->just_force_deleted()) {
                if (!$entity->just_new()) {
                    $sqls[] = $dao->dump_delete_sql($entity);
                }
            } elseif ($entity->just_new()) {
                $sqls[] = $dao->dump_insert_sql($entity);
            } elseif ($entity->just_updated() || $entity->just_deleted() || $entity->just_restored()) {
                $sqls[] = $dao->dump_update_sql($entity);
            }
        }

        if ($sqls) {
            if (count($sqls) > 1) {
                db_transaction(function () use ($sqls, $db_config_key) {
                    foreach ($sqls as $sql) {
                        _unit_of_work_write($sql['sql_template'], $sql['binds'], $db_config_key);
                    }
                }, $db_config_key);
            } else {
                $sql = reset($sqls);
                _unit_of_work_write($sql['sql_template'], $sql['binds'], $db_config_key);
            }
        }

        $action = if_unit_of_work_executed();
        if ($action instanceof closure) {
            call_user_func($action);
            clean_unit_of_work_delegate();
        }

        return $res;

    } catch (exception $ex) {

        $action = if_unit_of_work_disturbed();
        if ($action instanceof closure) {
            call_user_func($action, $ex);
            clean_unit_of_work_delegate();
        }

        throw $ex;

    } finally {

        $depth--;
    }
}

// Redis INCR 批量取号减少网络开销
function generate_id($mark = 'idgenter')
{
    static $step = 1;

    static $generators = [];

    if (! array_key_exists($mark, $generators)) {

        $generator = $generators[$mark] = function () use ($step, $mark) {

            static $now_id;
            static $step_last_id;

            if ($now_id === $step_last_id) {
                $step_last_id = cache_increment($mark.IDGENTER_CACHE_KEY_SUFFIX, $step, 0, IDGENTER_CACHE_MIDWARE_KEY);
                $now_id = $step_last_id - $step;
            }

            return $now_id += 1;
        };
    } else {

        $generator = $generators[$mark];
    }

    return call_user_func($generator);
}
