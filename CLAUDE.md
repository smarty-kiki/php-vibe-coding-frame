# CLAUDE.md

## 铁律（最高优先级，禁止违反）

> **禁止修改 `frame/` 目录下的任何代码文件。**
> `frame/CLAUDE.md` 仅作为文档存在，允许按需更新，但不作为存放修改建议或待办事项的地方。
> `frame/` 是框架核心库，代码只读。如有需要调整框架行为，提出来由人处理。

> **禁止绕过框架写库。**
> 表数据的写入必须经 `entity` + `unit_of_work`。业务代码不得调用 `db_insert` / `db_update` / `db_write` / `db_delete` / `db_simple_insert` / `db_simple_multi_insert`；
> 也不得以任何框架外的方式改表数据（手工 SQL、外部系统直连、数据导入脚本、运维直接改库）。
> 原因、后果与例外清单见 `domain/CLAUDE.md` 的「禁止绕过框架写库」一节。

## 项目概述

单层 MVC PHP 框架，专为 PHP-FPM 快速开发场景设计。无 DI 容器、无注解、无 YAML 路由配置——路由即闭包，控制器即函数，依赖通过 `include` 显式加载，无 Composer autoload。

## 架构概览

```
页面 → nginx /  → PHP-FPM → public/index.php → bootstrap.php（加载 frame/） → 注册错误处理
  → 注册 if_verify（unit_of_work 包裹） → 加载 controller/ → 路由匹配 → HTML 响应

api  → nginx /api/* → PHP-FPM → public/api.php → bootstrap.php（加载 frame/）+ frame/php_fpm.php
  → 注册 if_verify（unit_of_work 包裹） → 加载 controller_api/ → 路由匹配 → JSON 响应

cli  → public/cli.php    → bootstrap.php（加载 frame/） → 加载 command/ → 命令匹配

sse  → nginx /sse/* → PHP-FPM → public/sse.php → bootstrap.php（加载 frame/）+ frame/sse.php → 加载 controller_sse/ → 每请求处理一个流
```

核心设计理念：
- **入口决定响应格式**：页面入口（`controller/`）只出 HTML（闭包返回字符串）；API 入口（`controller_api/`）只出 JSON（任意返回值包装成 `{code, msg, data}`）；SSE 入口（`controller_sse/`）流式输出
- **所有控制器闭包默认包裹在 `unit_of_work()` 中**，自动提交实体变更并处理事务
- **`$_SERVER['ENV']`** 控制环境（development/test/production），环境目录有同名配置文件时整份采用，否则用基础配置（两者不合并）

## 目录结构

```
controller/       # 页面路由定义（闭包，按模块拆分文件，只返回 HTML）
controller_api/   # API 路由定义（闭包，按模块拆分文件，路由以 /api/ 开头，只返回 JSON）
domain/           # 领域层：Entity（ActiveRecord）、DAO
frame/            # 框架核心库（ORM、DB、Cache、Queue、Blade、SSE、日志、锁、Trace）
config/           # PHP 数组配置 + ENV 环境覆盖（development/test/production）
command/          # CLI 命令（migrate、queue、entity）
public/           # Web 根目录（index.php HTTP 入口、cli.php CLI 入口、sse.php SSE 服务入口）
controller_sse/   # SSE 流式业务逻辑（路由闭包，按模块拆分文件）
view/             # Blade 模板（.php 模板 + blade/ 编译缓存）
interceptor/      # 拦截器（请求前置/后置逻辑）
project/          # 部署配置（nginx、supervisor、docker）
util/             # 工具类（外部能力封装：支付、短信、OSS 等）
```

### 加载链

```
bootstrap.php
  ├── frame/base_function.php     # 数组/字符串/HTTP/配置/日期工具函数
  ├── frame/crypt.php             # 字段级加密（AES-256-GCM）+ 盲索引 / 末四位派生值
  ├── frame/orm_entity.php        # Entity 基类 + DAO 基类 + 关系系统 + 本地缓存
  ├── frame/otherwise.php         # 断言与异常
  ├── frame/database_mysql.php    # PDO MySQL（读写分离、事务）
  ├── frame/cache_redis.php       # Redis（连接池、KV/Hash/List/Bitmap）
  ├── frame/lock_cache.php        # 分布式锁（互斥、排队串行）
  ├── frame/clickhouse.php        # ClickHouse（HTTP 接口、param 绑定、批量写入）
  ├── frame/queue_beanstalk.php   # Beanstalkd（socket 协议实现）；kafka 队列换 frame/queue_kafka.php
  ├── frame/orm_unitofwork.php    # 工作单元 + Redis ID 生成器
  ├── frame/log.php               # 日志（JSON Lines，自动带 trace 上下文）
  ├── frame/trace.php             # 全链路 trace 上下文（trace_id / span_id）
  ├── config_dir()                # 注册 config/ 目录
  ├── util/load.php               # 工具类（外部 SDK）
  ├── domain/load.php             # 领域层（Entity + DAO + Knowledge）
  └── QUEUE_JOB_DIR/load.php      # 队列任务定义（command/queue/queue_job/，Web/CLI 共用）
```

## controller/ 路由编写

本目录只放**页面路由**（返回 HTML），由 `public/index.php` 加载。接口（API）路由放 `controller_api/`，由 `public/api.php` 加载，路由规则必须以 `/api/` 开头。

路由函数定义在 `frame/php_fpm.php`：

```php
if_get($rule, $action)     // GET 请求
if_post($rule, $action)    // POST 请求
if_put($rule, $action)     // PUT 请求
if_delete($rule, $action)  // DELETE 请求
if_any($rule, $action)     // 任意 HTTP 方法
```

路由规则中 `*` 作为通配符捕获路径段，按位置传递给闭包参数：

```php
if_get('/user/*/post/*', function ($user_id, $post_id) {
    return render('post/detail', [
        'user_id' => $user_id,
        'post_id' => $post_id,
    ]);
});
```

**路由注册顺序要求**（隐式约束，必须遵守）：路由按注册顺序逐个匹配，**首个命中即执行闭包并 `exit`**，后面的路由不再有机会匹配；且 `*` 只匹配**单个路径段**（不跨 `/`）。因此静态路由必须注册在同位置的通配路由之前，否则会被吞掉——`/post/list` 注册在 `/post/*` 之后时，请求 `/post/list` 会命中 `/post/*`，闭包收到的 `$id` 是字符串 `list`：

```php
if_get('/post/list', function () { ... });   // 静态路由在前
if_get('/post/*', function ($id) { ... });   // 兜底通配在后
```

- 匹配顺序 = 注册顺序：同一文件内自上而下；跨文件按 `public/index.php` / `public/api.php` 中 `include` 的先后
- 请求方法不同不相互影响：`if_get('/post/*')` 不会拦截 POST 的 `/post/list`（`if_get`/`if_post` 等先判断请求方法，方法不符直接 return）
- `*` 不跨 `/` 且至少匹配一个字符：`/post/*` 匹配 `/post/list`，但不匹配 `/post/list/detail`（两段）也不匹配 `/post`（零段）

**返回值约定**（按入口区分）：
- 页面入口 `public/index.php`（controller/）：返回字符串 → HTML 响应（自动设置 `Content-Type: text/html`）；返回非字符串会被判为编程错误抛 500，提示迁移到 controller_api/
- API 入口 `public/api.php`（controller_api/）：任意返回值（数组/Entity/标量）→ 统一包装成 `{code, msg, data}` JSON 响应（自动设置 `Content-Type: application/json`）

**路由闭包编写原则**：
- 路由闭包保持简洁，复杂逻辑下沉到 `domain/` 层
- 不要在路由闭包中直接操作数据库，通过 DAO 和 Entity 操作
- 路由文件中不要封装函数——所有逻辑直接写在闭包内
- 局部拦截逻辑在路由闭包内显式调用，不隐藏在 `if_verify` 中
- **禁止在路由闭包及其调用链中手动启动 `unit_of_work()`**——框架已自动包裹，嵌套会直接抛 `UNITOFWORK_NESTED`（不会静默清空外层已收集的实体）

**新增路由文件**：页面路由按模块创建 `controller/模块名.php`，在 `public/index.php` 中追加 `include`；API 路由按模块创建 `controller_api/模块名.php`（路由以 `/api/` 开头），在 `public/api.php` 中追加 `include`。

## 领域层

### Entity（ActiveRecord）

命名约定为蛇形小写（与表名一致），继承 `entity` 基类：

```php
class demo extends entity
{
    public $structs = [
        'name' => '',
        'status' => 1,
    ];

    public static function create($name): demo
    {
        $demo = parent::init();
        $demo->name = $name;
        return $demo;
    }
}
```

**内置字段**（由 entity 基类管理，无需在 structs 中声明）：

| 字段 | 说明 |
|------|------|
| `id` | 主键，通过 Redis INCR 生成（bigint） |
| `version` | 乐观锁版本号（从 0 开始，每次更新 +1） |
| `create_time` | 创建时间（datetime(3)，毫秒） |
| `update_time` | 更新时间（datetime(3)，毫秒） |
| `delete_time` | 软删除时间（datetime(3)，毫秒，null 表示未删除） |

**实体状态判断**：
```php
$entity->just_new()       // 尚未持久化
$entity->just_updated()   // 内存值已变更（attributes != structs）
$entity->is_deleted()     // 已软删除
$entity->is_not_deleted() // 未软删除
$entity->just_deleted()   // 当前请求内被软删除
$entity->just_restored()  // 当前请求内恢复了软删除（提交时生成 UPDATE 清空 delete_time）
$entity->is_null()        // 是 null_entity
$entity->is_not_null()    // 不是 null_entity
```

**加密存储字段**（按需声明 `$encrypted`，实现见 `domain/CLAUDE.md`）：
- 列表写法 `public $encrypted = ['id_card', 'bank_account'];`：仅加密（AES-256-GCM，内存里仍是明文）
- 映射写法 `public $encrypted = ['identity_number' => ['blind_index' => 'identity_number_bidx', 'last4' => true]];`：额外自动维护盲索引列（HMAC-SHA256，供等值查询）与末四位派生列
- 加密列不能直接做等值 / `IN` / `LIKE` 条件（抛 `CRYPT_QUERY_UNSUPPORTED`）；用 `dao('x')->find_by_blind_index('identity_number', $value)` / `find_all_by_blind_index()`、`find_by_last4('identity_number', '1234')` / `find_all_by_last4()` 查询
- 密钥在 `config/{env}/crypt.php`；密钥轮换 / 新增派生列后用 `php public/cli.php crypt:backfill --entity=实体名` 回填历史数据

**关系定义**（懒加载，首次通过 `__get` 访问时查询）：
```php
$this->has_one('profile', 'user_profile', 'user_id');       // 当前实体拥有子实体
$this->belongs_to('creator', 'user', 'creator_id');         // 当前实体属于父实体
$this->has_many('orders', 'order', 'user_id');              // 一对多
```
每个关系自动附带 `_with_deleted` 变体（如 `orders_with_deleted`），包含软删除关联实体。

**批量加载关系**（防止 N+1）：
```php
relationship_batch_load($entities, 'relationship.chain');
```

**关联关系的设计与使用原则**：
- 实现 Entity 时，要主动思考实体之间的关联关系，在 Entity 中用 `has_one`、`belongs_to`、`has_many` 定义清楚
- Controller 取数时，如果涉及关联关系，优先用 Entity 的关系查询获取关联实体，而不是用 DAO 单独查一次
- 如果遍历一组实体并获取每个实体的关联关系，必须使用 `relationship_batch_load()` 批量加载，避免 N+1 查询问题

### DAO

每个 Entity 对应一个 DAO，命名约定 `{entity_name}_dao`：

```php
class demo_dao extends dao
{
    protected $table_name = 'demo';
    protected $db_config_key = 'entity';
}
```

**查询方法**：
```php
dao('demo')->find_by_id($id);                        // 单条（不存在返回 null_entity）
dao('demo')->find_by_column(['name' => 'test']);     // 按列查单条
dao('demo')->find_all();                             // 全部，key 为 id
dao('demo')->find_all_order_by_id_desc();            // 按 id 倒序
dao('demo')->find_all_by_column(['user_id' => $uid]); // 按列查多条
dao('demo')->count();                                // 计数
dao('demo', true)->find_all();                       // 含软删除记录

// 分页：返回关联数组，不是 list() 解构
$res = dao('demo')->find_all_paginated_by_current_page_and_column(
    $page, $size, ['status' => 1]
);
$list = $res['list'];              // 实体数组，key 为实体 id
$pagination = $res['pagination'];  // ['page_size', 'current_page', 'count', 'pages']
```

**软删除过滤**：dao 默认排除已软删除记录，`find_by_column`、`find_all_by_column` 以及两个分页方法（count 与 list 两侧口径一致）都会自动带上 `delete_time is null`，调用方不需要自己传 `delete_time`；`dao($name, true)`（with_deleted）则不过滤。分页传入的自定义 condition 会先加括号再注入软删除条件，含 `or` 的条件也不会绕过过滤。两种模式各自持有独立实例，交错调用不会改变已取得的 dao 的过滤行为。

在 DAO 子类里拼自定义查询 SQL 时，软删除条件统一用基类的三个受保护方法注入：`with_deleted_and_sql()`（接在已有 where 之后）、`with_deleted_where_sql()`（无其他 where 时）、`with_deleted_where_sql_and()`（后面还要接条件时），不要手写 `delete_time is null`。

**自定义查询方法**：当查询逻辑较为复杂时，可以在对应实体的 DAO 中新增 `public` 查询方法，返回单个实体用 `find_by_xxx` 命名，返回实体数组用 `find_all_by_xxx` 命名：

```php
class demo_dao extends dao
{
    protected $table_name = 'demo';
    protected $db_config_key = 'entity';

    // 返回单个实体
    public function find_by_name_and_status($name, $status): entity
    {
        return $this->find_by_column(['name' => $name, 'status' => $status]);
    }

    // 返回实体数组
    public function find_all_by_create_time_range($start, $end): array
    {
        return $this->find_all_by_column([
            ['create_time >= ?', $start],
            ['create_time <= ?', $end],
        ]);
    }
}
```

### Unit of Work

控制器闭包已自动包裹在 `unit_of_work()` 中。手动使用：

```php
unit_of_work(function () {
    $demo = demo::create('test');
    // 无需手动 save，闭包结束时自动 commit
});
```

工作流程：扫描本地缓存中所有实体变更 → 生成 INSERT/UPDATE/DELETE SQL → 乐观锁校验 → 事务提交。

生命周期钩子：
```php
if_unit_of_work_executed(function () { /* 成功后执行，如推队列任务 */ });
if_unit_of_work_disturbed(function (\Exception $e) { /* 异常后执行 */ });
```

### null entity 模式

`dao()->find_by_id()` 查询不存在的记录时返回 `null_entity` 实例而非 null，避免空指针。**判断实体是否取到统一用 `$entity->is_not_null()` / `is_null()`**：不要写 `$entity === null`，更不要用 `! $entity` / `empty($entity)` 判空——`null_entity` 是对象恒为真值，判空永不成立。访问 null_entity 的任何属性返回另一个 null_entity，不会报错。

**索引意识**：实现条件查询类的 DAO 方法或编写查询 SQL 时，要主动关注 WHERE 条件字段的索引状态。由于框架有软删除字段 `delete_time`，DAO 查询默认会带 `delete_time is null` 条件，因此绝大多数索引设计时要将 `delete_time` 纳入考虑（如联合索引 `idx_status_delete_time`），避免索引未命中导致全表扫描。开发完成后，通过查看环境中的慢 SQL 日志和未命中索引 SQL 日志来验证并优化查询性能。

### 新增 Entity/DAO 步骤

1. 创建 `domain/entity/xxx.php` 和 `domain/dao/xxx.php`
2. 在 `domain/autoload.php` 的 `$class_maps` 中注册映射（或运行 `bash project/tool/classmap.sh domain`）
3. 创建数据库迁移文件

## 配置系统

```php
config('mysql');  // config/{ENV}/mysql.php 存在就整份读它，否则读 config/mysql.php
```

环境配置与基础配置**不做合并**：环境文件是完整配置，需要环境差异时整份复制基础文件再改值。
`{ENV}` 取 `$_SERVER['ENV']`（默认 `production`），现有 `development/`、`test/`、`production/` 三个环境目录——各环境的取值差异、测试环境的隔离口径（独立库与账号、独立日志目录）见 `config/CLAUDE.md`。

**midwares → resources 模式**（基础设施配置的标准格式）：
```php
return [
    'midwares' => [
        'default' => 'local',   // 逻辑名称 → 资源名称
    ],
    'resources' => [
        'local' => [            // 实际连接参数
            'host' => '127.0.0.1',
            'port' => 6379,
        ],
    ],
];
```
环境配置是整份文件，保留 `midwares` 映射、只改 `resources` 里的连接参数即可换环境连接。
通过 `config_midware('redis')` 获取 `default` 对应的 resource 配置。

## 错误处理

业务异常使用 `otherwise_error_code()` 抛出，错误码定义在 `config/error_code.php`：

```php
otherwise_error_code('USER_NOT_FOUND', $user->is_not_null());
```

格式为 `{错误码}---{描述}`，由异常处理器自动解析；页面入口（`controller/`）统一渲染 HTML 错误页，接口入口（`controller_api/`）统一返回 JSON 错误结构——两个入口都按入口固定格式，不区分是否 AJAX。

低级断言使用 `otherwise()`：
```php
otherwise($assertion, 'description', 'exception_class', 'error_code');
```

**日志归属**：带 `{错误码}---{描述}` 结构的异常算预期内的业务分支（`otherwise()` 与 `otherwise_error_code()` 抛出的都是这个结构，入参校验失败走的就是它），三个入口统一记到模块日志（module 名 `business_exception`）；不带这个结构的才是真异常，记异常日志。日志路径见 `config/log.php` 与环境覆盖——开发环境是 `/tmp/php_module.log` / `/tmp/php_exception.log`，测试与生产是 `/var/log/php-vibe-coding-frame/module.log` / `exception.log`。所以写代码时不用因为「怕污染异常日志」而回避断言式校验。

## 全链路 Trace

单次请求/任务有一个贯穿各层的 trace 上下文（`frame/trace.php`，静态容器）：`trace_id` 32 位 hex、`span_id` 16 位 hex、`parent_span_id`。串起 Nginx → PHP → MySQL → Redis → 队列 → 出站 HTTP：

- **入口初始化**：`public/index.php` / `api.php` / `sse.php` 在 bootstrap 后调 `trace_begin_request()`——取值优先级 `traceparent`（提取 32hex，正则与 nginx map 逐字对齐）> `X-Request-Id`（严格 32hex）> 自生成；客户端传来的合法值**原样沿用、不做大小写转换**（只有自生成时才产出小写），并回写 `X-Request-Id` 响应头。`public/cli.php` 调 `trace_init()` 生成本地根上下文
- **日志**：`frame/log.php` 输出 JSON Lines，每条自动带 `trace_id` / `span_id` / `parent_span_id`
- **SQL**：所有 DML 统一带 `/* trace_id=… span=… */` 前缀注释（`_mysql_sql_binds()`），MariaDB 的 general log / 慢日志可按 trace 关联（DDL 不走这里、不注入）
- **Redis**：连接使用前按当前 trace 发 `CLIENT SETNAME trace:{trace_id 前 24 位}`（与上次相同不发），slowlog 里能看出命令归属哪次请求
- **队列**：投递时 payload 带上 trace，worker 消费时恢复（job 的 parent span = 投递方 span），每个 job 处理完 `trace_reset()`
- **出站 HTTP**：`http()` 自动透传 `traceparent` / `X-Request-Id`（调用方显式带同名头时不追加）

nginx 侧配合（见 `project/config/{env}/nginx/*.conf` 文件顶部的 `map` 链与 JSON `log_format`）：`$trace_id` 由客户端 `traceparent` > `X-Request-Id` > `$request_id` 三级选出（正则与 PHP 侧逐字对齐，保证 access log 与 PHP 日志逐字符一致），经 `fastcgi_param HTTP_X_REQUEST_ID` 传给 PHP；响应头由 nginx `add_header X-Request-Id $trace_id always` 回写（含未进 PHP 的 502、静态 404 等），`fastcgi_hide_header X-Request-Id` 隐藏 PHP 写的那份、避免出现两个同名头。Caddy 前置（生产/测试域名）不做配置——客户端头由 fastcgi 原样交给 PHP 采用，响应头由 PHP 回写、Caddy 透传。

## 输入处理（frame/php_fpm.php）

```php
input('name')                      // GET/POST 参数
input_list('a', 'b')               // 批量获取
input_json('path.to.key')          // JSON body
input_post_raw()                   // 原始 POST body
input_file('file')                 // 上传文件
cookie('name')                     // Cookie
server('REQUEST_URI')              // SERVER 变量
```

## 视图渲染

```php
render('index/index', ['title' => 'hello world']);
```

模板路径相对于 `view/`，去掉 `.php` 扩展名。`view/` 下按模块建子目录。

Blade 语法（自实现轻量引擎，仅支持以下指令）：

```
{{ $var }}             输出变量
{{ $var or '默认值' }}  带默认值的输出
{{{ $var }}}           转义输出（防 XSS）
@if / @elseif / @else / @endif
@unless / @endunless
@foreach / @endforeach
@for / @endfor
@while / @endwhile
@include('layout/header')  引入子模板（自动继承当前作用域变量）
@php / @endphp            原生 PHP 块
{{-- 注释 --}}
```

不支持 `@extends`、`@section`、`@yield` 等 Laravel 特有指令。

> **注意**：本项目使用的是自实现的轻量 Blade 模板引擎（`frame/blade.php`），与 Laravel Blade 是**不同的实现**，指令集和语法行为均有差异，仅支持上述列出的指令。写模板时不要套用 Laravel Blade 的经验，遇到不确定的语法先查阅引擎源码确认是否支持。

**默认页面风格**：如果用户没有明确说明页面风格要求，视图必须采用简洁美观的现代风格——合理使用间距、字体层级、颜色搭配，避免过于简陋的纯文本输出。
- 禁止在页面中使用浏览器原生的 `alert`、`confirm`、`prompt` 进行提示，应使用自定义的 UI 提示组件（如 toast、modal 等）替代

**模板拆分**：如果某个页面内容过多，可以按照页面的大结构拆成几个子模板，在主模板中通过 `@include` 加载。同一页面的子模板放在同一目录下，命名清晰即可。

## 管理后台界面约定

- **自适应布局**：页面需支持响应式设计，在不同分辨率设备上均有良好的排列效果
- **左右结构布局**：左侧为后台功能菜单栏，右侧为具体页面内容区域（窄屏时可收起菜单）
- **紧凑间距**：组件与组件之间间距适当减小，提高空间利用率，在单屏内展示更多信息
- 列表页、表单页默认紧凑设计，避免大面积留白

## 官网及前台页面界面约定

- **自适应布局**：页面需支持响应式设计，在不同分辨率设备上均有良好的排列效果
- **内容居中**：PC 端页面主体内容水平居中，左右两侧适量留白，适配不同分辨率
- 适用于官网首页、欢迎页、产品介绍等非后台功能页面
- 内容区域建议设置最大宽度（如 1200px），超出部分自动留白，移动端可取消最大宽度限制以充分利用屏幕

## CLI 命令

```bash
# 迁移
php public/cli.php migrate:install          # 初始化迁移追踪表
php public/cli.php migrate                  # 执行迁移
php public/cli.php migrate:rollback         # 回滚最近一批
php public/cli.php migrate:reset            # 回滚全部
php public/cli.php migrate:dry-run          # 预览 SQL

# ClickHouse 迁移（与 MySQL 迁移并列，文件放 command/migration/clickhouse_sql/）
php public/cli.php clickhouse:install       # 初始化 ClickHouse 迁移追踪表
php public/cli.php clickhouse:migrate       # 执行迁移
php public/cli.php clickhouse:make --name=xxx  # 生成迁移模板（需手工填 SQL）
php public/cli.php clickhouse:rollback      # 回滚最近一批
php public/cli.php clickhouse:reset         # 回滚全部
php public/cli.php clickhouse:dry-run       # 预览 SQL
php public/cli.php clickhouse:status        # 查看已应用 / 待应用

# 队列
php public/cli.php queue:worker             # 启动 worker
php public/cli.php queue:status             # 查看状态
php public/cli.php queue:pause              # 暂停任务派发
php public/cli.php queue:peek-buried        # 交互式处理 buried 任务
php public/cli.php queue:buried-dump        # 导出 buried 任务

# 其他
php public/cli.php entity:restep-last-id    # 重置实体 ID 生成器
```

命令行参数：`--key=value`（字符串值）、`-key`（布尔 true），通过 `command_paramater($key, $default)` 获取。

## 迁移系统

迁移 SQL 文件放在 `command/migration/sql/` 目录。

**文件名格式**：`YYYY_mm_dd_HH_MM_SS_描述.sql`，全部使用下划线分隔，描述使用英文蛇形小写。手动创建迁移文件时严格按此规则命名，**时分秒必须写入当前实际时间，禁止使用 `00_00_00` 占位**。

```
示例：2026_06_08_14_30_00_create_user_table.sql
      2026_06_08_15_07_22_add_login_log_table.sql
```

每个文件必须包含 `# up` 和 `# down` 两部分：
```sql
# up
create table `demo` (
    `id` bigint unsigned not null,
    `version` int not null default 0,
    `create_time` datetime(3) not null,
    `update_time` datetime(3) not null,
    `delete_time` datetime(3) default null,
    `name` varchar(255) not null default '',
    primary key (`id`)
) engine=InnoDB default charset=utf8mb4;

# down
drop table `demo`;
```

建表必须包含 `id`、`version`、`create_time`、`update_time`、`delete_time` 五个系统列，三个时间列用 `datetime(3)`（毫秒精度，与 `datetime()` 的默认输出对齐；写成 `datetime` 会把毫秒静默截断）。

### ClickHouse 迁移

ClickHouse 的结构变更走一套独立的迁移命令（`clickhouse:*`），SQL 文件放 `command/migration/clickhouse_sql/`，与 MySQL 的 `command/migration/sql/` 并列，两套互不干扰。文件格式（`# up` / `# down`、`;` 分隔）与命名规则和上面完全一致，`clickhouse:make` 可生成骨架：

```bash
php public/cli.php clickhouse:make --name=add_event_channel
```

**上述五个系统列的规则不适用于 ClickHouse 表**——ORM/entity 体系只覆盖 MySQL，ClickHouse 表按分析场景自行设计列（如 `UInt64` 主键、`DateTime64(3)` 分区时间），不需要 `version` / `delete_time`。

```sql
# up
create table if not exists `event` (
    `id` UInt64,
    `user_id` UInt64,
    `create_time` DateTime64(3)
) engine = MergeTree() order by (`id`) partition by toYYYYMM(`create_time`);

# down
drop table `event`;
```

几条 ClickHouse 特有的约束：

- **没有事务**：每条变更自带 `if not exists` / `if exists`，否则失败重跑会重放已执行的语句
- **`down` 的局限**：改 `ORDER BY` / 分区键 / 引擎无法 `ALTER`，只能重建表，down 会丢数据
- **字符串字面量里的 `;` 会被误拆**成两条语句，写迁移时避开（整行 `--` 注释里的分号不受影响）
- 追踪表建在 ClickHouse 自身，回滚记录走 mutation，命令内部已强制 `mutations_sync`
- `clickhouse:install` 是 `create table if not exists`：老部署的追踪表若建于 `create_time` 还是 `DateTime`（秒级）的版本，需要一次性 `alter table migrations modify column create_time DateTime64(3)`，否则新写入的毫秒被静默截断（不报错）

## ClickHouse 使用

分析型数据走 `frame/clickhouse.php` 的 `ch_*` 函数（HTTP 接口，非 ORM 体系，没有 entity / dao / 事务）：

```php
ch_ping();                                        // 健康检查，失败返回 false
ch_query('select * from `event` where `user_id` = {uid:UInt64}', ['uid' => $uid]);
ch_query_first('select ... order by `create_time` desc');   // 未命中返回 null
ch_query_column('event_type', 'select distinct ...');       // 取单列
ch_query_value('c', 'select count() as `c` from `event`');  // 取单值
ch_write('alter table `event` delete where ... settings mutations_sync = 2');
ch_insert_rows('event', [['id' => '1', 'name' => 'a'], ...]);   // 批量写入
```

绑定一律走 `{name:Type}` 占位符 + 数组参数，不做 SQL 拼接；PHP 数组会编码成 ClickHouse 的 Array / Map 字面量，可以直接用于 `in {types:Array(String)}` 这类条件。查询逻辑放 `domain/knowledge/`，路由闭包只做入参校验与响应组装。

几条容易踩的：

- **不要自己写 `format` 子句**：框架用 `default_format` 参数指定输出格式，SQL 里再写 format 会让响应不是 JSONEachRow，框架会直接抛异常（过去是静默返回坏数据）
- **64 位整数与 Decimal 默认以字符串返回**（框架的安全默认，避免 JSON 走 double 丢精度），要数字类型在 `config/clickhouse.php` 的 `settings` 里关掉对应的 `output_format_json_quote_*`
- **批量写入每行的键必须一致**，缺键的列会被静默填默认值（DateTime64 变 1970）；大批量按 chunk 分批调用，别一个请求塞几十万行
- **时间列用 `DateTime64(3)`**（毫秒，与 `datetime()` 的默认输出对齐）；`DateTime` 只有秒，写入带毫秒的时间串会丢精度
- **`ch_write` 的返回值不能当成功判据**（DDL、mutation 恒为 0，异步插入时 insert 也可能是 0），要确认写入请回查
- **update / delete 是异步 mutation**，要立刻读到结果就得带 `settings mutations_sync = 2`
- 连接配置与迁移命令的配置分属 `config/clickhouse.php` 的 `midwares` 下 `default` / `migrate` 两项，都指向 `local` resource

## 队列系统

两套并列实现，**一个项目只用一种**（两套的函数同名，只能加载一个）：

| 实现 | 框架文件 | 命令文件 | 连接配置 | 默认 |
|------|----------|----------|----------|------|
| Beanstalkd（纯 socket 协议） | `frame/queue_beanstalk.php` | `command/queue/queue.php` | `config/beanstalk.php` | ✓ 本仓库在用 |
| Kafka（php-rdkafka 扩展） | `frame/queue_kafka.php` | `command/queue/queue_kafka.php` | `config/kafka.php` | 可选 |

**切到 Kafka**：把 `bootstrap.php` 的 `queue_beanstalk.php` 换成 `queue_kafka.php`、`public/cli.php` 的 `command/queue/queue.php` 换成 `command/queue/queue_kafka.php`、`command/queue/queue_job/load.php` 的 `demo.php` 换成 `demo_kafka.php`，再把 supervisor 的 worker 配置换成 `*_queue_worker_kafka.conf`；运行环境需装 rdkafka 扩展（librdkafka 绑定）。

**Beanstalkd 版**（任务定义 / 投递）：

```php
queue_job('demo', function ($data, $job_id) {
    // 处理逻辑
    return true;  // true = delete, false = release/bury
}, $priority, $retry_delays_array, $tube_key);

queue_push('demo', ['key' => 'value'], $delay_seconds);
```

**Kafka 版**（同一套函数名，参数按 Kafka 语义裁剪）：

```php
queue_job('demo', function ($data, $meta) {
    // $meta = ['topic', 'partition', 'offset', 'key', 'timestamp']
    return true;  // true = 提交 offset, false = 按 retry 重试、超限落死信 topic
}, $retry_delays_array, $topic_key);

queue_push('demo', ['key' => 'value'], $partition_key);   // key 决定分区，同 key 保序
```

Kafka 版多出：消费组（同组多 worker 自动分摊分区，`--group=` 可指定别的组做广播消费）、消息 key 分区保序、`queue:status` 的堆积量（lag）与 `queue:reset-offset` 回溯重放、死信 topic（`queue:dead-letter` 查看与重投）；**没有**优先级、延时投递、TTR、暂停派发与 bury 体系（`queue:pause` / `queue:peek-buried` 等在 Kafka 侧不存在）。

`$tube_key` / `$topic_key` 分别经 `config/queue.php` 的 `tubes` / `topics` 映射落到真实 queue——各环境覆盖映射即可换真实对象而业务代码不改；未映射的 key 直接报错。

两套的投递都自动带上当前 trace 上下文，worker 消费时恢复（job 的 parent span = 投递方 span）、处理完清掉——队列日志与投递方请求可按 `trace_id` 串起来（见「全链路 Trace」）。

任务文件放在 `command/queue/queue_job/`，在 `load.php` 中 include。

## SSE 流式服务

流式响应服务（Server-Sent Events）：**单次 HTTP 请求，服务端分片返回 `text/event-stream`，流结束关闭连接**。用于 AI 逐字返回、长任务进度等场景。**运行在 PHP-FPM 上**：每个 SSE 请求独占一个 FPM worker，请求期间同步迭代 generator、逐块 `flush()` 推给客户端，无需独立进程。

**架构**：nginx 起即分流——`/sse/*` 通过 `location ^~ /sse/` 直接 fastcgi 到 `public/sse.php`（与普通请求同一个 FPM pool），其余请求仍走 `public/index.php`。每个并发 SSE 连接占用一个 FPM worker，并发能力由 `pm.max_children` 决定。

**入口**：`public/sse.php`（PHP-FPM 每请求执行一次，nginx 的 `fastcgi_param SCRIPT_FILENAME $document_root/sse.php` 指向它）：

```
nginx /sse/* → fastcgi_pass php-fpm → public/sse.php → bootstrap.php + frame/sse.php → 注册异常/404/verify → 加载 controller_sse/（sse_route 命中即分发）→ not_found()
```

**业务逻辑**：根目录 `controller_sse/` 文件夹（与 `controller/` 命名对齐），在入口中直接 include（无聚合器，镜像 index.php 直接 include controller 的写法）：

```php
// controller_sse/echo.php
sse_route('/echo', function ($params) {
    foreach (str_split($params['text'] ?? 'hello') as $char) {
        yield ['char' => $char];
        usleep(100000); // 模拟流式节奏
    }
    yield true; // 约定：流结束，框架立即关闭连接
});
```

**API**：
- `sse_route($path, $closure)` — 流式路由，命中当前请求路径即分发执行（镜像 if_any）。闭包签名 `($params)`；返回 Generator 时每个 yield 发一个 SSE data 事件（流式主用法），也可在闭包内调用 `sse_send`/`sse_close`
- `sse_send($data, $event = null)` — 显式推送一个事件（数组自动 JSON 编码，中文不转义）
- `sse_close()` — 结束当前流（之后 `sse_send` 不再输出，脚本结束由 FPM 关闭连接）
- `if_has_exception` / `if_not_found` / `if_verify`（镜像 php_fpm）— 在 `public/sse.php` 注册异常兜底、404、路由包装，`not_found()` 在末尾触发 404
- 客户端信息（IP 等）直接用 `$_SERVER`（如 `REMOTE_ADDR`）

**流结束约定**：`yield true` / `return true` / `sse_send(true)`（严格 bool 字面量）＝ 流结束，框架立即关闭流——不发送数据、其后的代码不再执行。因此**不需要**专门发一条 `done` 事件，前端把「连接关闭」当作正常结束即可（EventSource 需在 `onerror` 里 `source.close()` 停止自动重连）。判断用严格 `=== true`，所以 `['done' => true]`、`'true'`、`1` 仍是普通数据，不受影响。
- 请求方法不区分 GET/POST：浏览器 `EventSource` 只支持 GET（query 传参）；POST 传 JSON body 配合 `fetch` 流式读取

**流式要点**：
- 每个 yield / `sse_send` 都是一次 `echo` + `flush()`，立即到达 nginx → 客户端；`frame/sse.php` 已关输出缓冲（`ob_end_clean` + `implicit_flush`）并 `set_time_limit(0)`
- 框架不提供自动保活 `: ping`（FPM 同步迭代下，generator 阻塞期间框架无法运行）——handler 应频繁 yield；单次迭代内长时间无数据会触发 nginx `fastcgi_read_timeout`（配置为 3600s）断流
- handler 避免在单次迭代内长阻塞；若需等待外部事件，应在等待循环里主动 yield / `sse_send` 保活
- 客户端断开即停止迭代（`connection_aborted()` 检测 + FPM 默认 `ignore_user_abort=false` 终止脚本），worker 释放

**部署**：nginx 分流见 `location ^~ /sse/`（`fastcgi_buffering off` + 关 gzip + `fastcgi_read_timeout` 放宽，配置见 `project/config/{env}/nginx/*.conf`）；FPM pool 需 `request_terminate_timeout=0`（默认），否则长流会被杀。新增事件文件后在 `public/sse.php` 中追加 include。

## 拦截器

`if_verify` 只允许注册一次：入口（`public/index.php` / `public/api.php`）已用它把路由闭包包进 `unit_of_work` 与响应处理，重复注册直接报错（`IF_VERIFY_ALREADY_REGISTERED`）。全局拦截写成 `interceptor/` 里的函数、由入口那个闭包调用；闭包的返回值会被当响应体输出（`null` = 不输出），`return $action` 会把闭包交给 `echo` 直接致命错误。局部拦截在路由闭包内显式调用：

```php
// interceptor/base.php —— 不通过时 redirect('/login') 并返回 false
function verify_global()
{
    // 鉴权、通用参数校验
    return true;
}

// public/index.php 的 if_verify 闭包（唯一注册）——拦截调用加在这里
if (! verify_global()) {
    return null;
}

// 局部（controller 内显式调用）
if_get('/admin/*', function ($id) {
    verify_admin();
    return dao('admin')->find_by_id($id);
});
```

## API 速查表（按场景查找）

每个场景只列首选函数，AI 生成代码时按此表决策，不需要记忆全部 API。

### 路由定义

| 我要做 | 调用 |
|--------|------|
| 注册 GET 路由 | `if_get('/path/*', function ($param) { ... })` |
| 注册 POST 路由 | `if_post('/path/*', function ($param) { ... })` |
| 注册任意方法路由 | `if_any('/path/*', function ($param) { ... })` |
| 404 处理 | `not_found(function () { ... })` |
| 全局鉴权拦截 | 写进入口（`public/index.php` / `public/api.php`）已注册的 `if_verify` 闭包（`if (! verify_global()) { return null; }`），校验函数放 `interceptor/`——`if_verify` 只允许注册一次，重复注册报错；返回 `null` 不输出响应体，`return $action` 会致命错误 |

路由闭包中 `*` 按位置对应闭包参数，如 `/user/*/post/*` → `function ($user_id, $post_id)`

### 读请求数据

| 我要做 | 调用 |
|--------|------|
| 读 GET/POST 参数 | `input('name', $default)` |
| 批量读参数 | `input_list('a', 'b')` |
| 读 JSON body 字段 | `input_json('path.to.key', $default)` |
| 读原始 POST body | `input_post_raw()` |
| 读上传文件 | `input_file('file', $default)` |
| 读 Cookie | `cookie('name', $default)` |
| 读 SERVER 变量 | `server('REQUEST_URI', $default)` |

### 查数据

| 我要做 | 调用 |
|--------|------|
| 按 ID 查单条 | `dao('entity_name')->find_by_id($id)` — 不存在返回 null_entity |
| 按列查单条 | `dao('entity_name')->find_by_column(['key' => 'val'])` |
| 查询全部 | `dao('entity_name')->find_all()` — 返回数组，key 为 id |
| 按列查多条 | `dao('entity_name')->find_all_by_column(['key' => 'val'])` |
| 分页查询 | `dao('entity_name')->find_all_paginated_by_current_page_and_column($page, $size, $column)` — 返回关联数组 `['list' => [...], 'pagination' => ['page_size', 'current_page', 'count', 'pages']]`，用 `$res['list']` 取实体数组，**不要用 `list()` 解构**；结果自动排除已软删除记录（count 与 list 两侧口径一致，与 dao 默认过滤口径相同） |
| 计数 | `dao('entity_name')->count()` |
| 含软删除记录 | `dao('entity_name', true)->find_all()` — 第二个参数 `true` 表示 with_deleted；两种模式的 dao 实例互相隔离，交错调用不会改变已取得实例的过滤行为 |
| 按盲索引查单条 / 多条 | `dao('entity_name')->find_by_blind_index('字段名', $明文)` / `find_all_by_blind_index('字段名', $明文)` — 字段需在 entity `$encrypted` 声明 `blind_index`；查询会自动覆盖所有 key id 的候选 token |
| 按末四位查单条 / 多条 | `dao('entity_name')->find_by_last4('字段名', '1234')` / `find_all_by_last4('字段名', '1234')` — 字段需在 entity `$encrypted` 声明 `last4` |
| 查不存在的记录 | 用 `$entity->is_null()` 判断，不要用 `=== null` |
| DAO 自定义复杂查询 | 在 DAO 类中新增 `public` 方法，返回单个实体用 `find_by_xxx`，返回实体数组用 `find_all_by_xxx` |

### 写数据

| 我要做 | 调用 |
|--------|------|
| 创建实体 | `$entity = EntityName::create($required_param); $entity->field = 'val';` — 在 unit_of_work 内操作，不需要手动 save |
| 修改实体 | `$entity->field = 'new_val';` — 在 unit_of_work 内修改 |
| 删除实体（软删除） | `$entity->delete();` — 设置 delete_time |
| 恢复软删除 | `$entity->restore();` — 提交时生成 UPDATE 清空 `delete_time`；已删除记录需 `dao('x', true)` 才能取到 |
| 物理删除 | `$entity->force_delete();` |
| 批量操作事务 | `unit_of_work(function () { /* 多实体操作 */ });` |

控制器闭包已自动包裹在 unit_of_work 中，不需要手动调用。

### 加密字段（字段级加密 / 盲索引）

| 我要做 | 调用 |
|--------|------|
| 声明加密字段 | entity 里 `public $encrypted = ['id_card', 'phone'];`（仅加密）或 `['identity_number' => ['blind_index' => 'identity_number_bidx', 'last4' => true]]`（加密 + 盲索引列 + 末四位派生列） |
| 按盲索引查 | `dao('user')->find_by_blind_index('identity_number', $value)` / `find_all_by_blind_index(...)` |
| 按末四位查 | `dao('user')->find_by_last4('identity_number', '1234')` / `find_all_by_last4(...)` |
| 直接加密 / 解密 | `crypt_encrypt($plaintext, '表名.字段名')` / `crypt_decrypt($stored, '表名.字段名')` — 框架在 SQL 边界自动调用，业务代码一般不用手调 |
| 估算密文列长度 | `crypt_ciphertext_length($plaintext_bytes)` — 迁移里加密列按密文长度定义（`text` / `mediumtext`） |
| 密钥轮换 / 回填历史数据 | 在 `config/{env}/crypt.php` 新增 key id 并切 `current_key_id`（旧 key 保留），跑 `php public/cli.php crypt:backfill --entity=实体名` 重写密文与派生列后再删旧 key |

要点：盲索引列用 `varchar(64)`（HMAC-SHA256 hex）、末四位列用 `varchar(4)`，都要建索引；派生列框架自动写入、读取时自动剥离，不要手写维护；加密字段直接作为 `find_by_column` 条件会抛 `CRYPT_QUERY_UNSUPPORTED`（`is null` 条件允许）。

### ClickHouse（分析库）

分析型数据走 `ch_*` 函数，**不走 ORM**：没有 entity / dao / unit_of_work / 事务，纯数组进出，也不参与 `if_verify` 里那句 `unit_of_work` 的提交。

| 我要做 | 调用 |
|--------|------|
| 健康检查 | `ch_ping()` — 连接或认证失败返回 false，不抛异常 |
| 查多行 | `ch_query($sql, $binds)` — 返回关联数组列表 |
| 查单行 | `ch_query_first($sql, $binds)` — SQL 未带 limit 时自动补 `limit 1`，未命中返回 null |
| 取单列 / 取单值 | `ch_query_column('event_type', $sql, $binds)` / `ch_query_value('c', $sql, $binds)` |
| 执行非查询语句 | `ch_write($sql, $binds)` — 建表 / INSERT / mutation；返回值不能当成功判据 |
| 批量写入 | `ch_insert_rows('event', $rows)` — `$rows` 是字段一致的关联数组列表 |
| 传参 | SQL 里写 `{uid:UInt64}` 占位符，第二个参数传 `['uid' => 1]`；数组、Map 直接传 PHP 数组 |
| 换连接配置 | 各函数的最后一个参数 `$config_key`，取值是 `config/clickhouse.php` 的 `midwares` 键（默认 `default`） |
| 查询逻辑放哪 | `domain/knowledge/`，路由闭包只做入参校验与响应组装 |

要点：`UInt64` 与 `Decimal` 默认以字符串返回（精度安全默认）；批量写入每行键必须一致、大批量按 chunk 分批；`update` / `delete` 是异步 mutation，要立刻读到结果得带 `settings mutations_sync = 2`；细节见下方 `clickhouse.php` 条目。

### 返回响应

**按入口区分**：API 路由（`controller_api/`，以 `/api/` 开头）由 `public/api.php` 处理，任意返回值统一包装成 `{code, msg, data}` JSON；页面路由（`controller/`）由 `public/index.php` 处理，只接受字符串（HTML），返回非字符串会被判为编程错误。

| 我要做 | 调用 |
|--------|------|
| 返回 JSON（API 路由） | `return $entity;` 或 `return ['key' => 'val'];` — 返回数组/Entity 自动 JSON 序列化 |
| 返回 HTML（页面路由） | `return render('模块/页面', ['title' => 'xxx']);` |
| 重定向 | `redirect('/path');` — 在路由闭包末尾自动触发 Location header |

### 异常与校验

| 我要做 | 调用 |
|--------|------|
| 业务断言失败 | `otherwise($assertion, '描述', '异常类名', '错误码');` |
| 返回业务错误码 | `otherwise_error_code('USER_NOT_FOUND', $entity->is_not_null());` — 自动返回 code---message 格式 |
| 自定义异常处理 | `if_has_exception(function ($ex) { ... })` |

### 视图

| 我要做 | 调用 |
|--------|------|
| 渲染 Blade 模板 | `render('模块/模板名', $data)` — 模板路径相对于 view/，去掉 .php 扩展名 |
| 引入子模板 | `@include('layout/header')` — Blade 模板内使用 |

### 配置

| 我要做 | 调用 |
|--------|------|
| 读取配置 | `config('mysql')` — 环境目录有同名文件就整份读取，否则读基础配置（不合并） |
| 读取中间件资源 | `config_midware('redis')` — 从 midwares → resources 解析 |

### 日志

| 我要做 | 调用 |
|--------|------|
| 记录异常 | `log_exception($ex)` |
| 记录通知 | `log_notice('消息')` |
| 记录模块日志 | `log_module('模块名', '消息')` |
| 取当前 trace 上下文 | `trace_id()` / `trace_all()` — 日志/SQL/队列已自动带上，一般不需要手取 |

### 队列

| 我要做 | 调用 |
|--------|------|
| 投递任务（beanstalk） | `queue_push('job_name', ['key' => 'val'], $delay_seconds)` |
| 定义任务处理器（beanstalk） | `queue_job('job_name', function ($data, $job_id) { return true; }, ...)` — 任务文件放在 command/queue/queue_job/ |
| 投递任务（kafka） | `queue_push('job_name', ['key' => 'val'], $partition_key)` — 第三个参数是消息 key（决定分区，同 key 保序），没有延时投递 |
| 定义任务处理器（kafka） | `queue_job('job_name', function ($data, $meta) { return true; }, $retry_delays, $topic_key)` — 失败按 retry 重试、超限落死信 topic |
| 让不同环境用不同真实 tube / topic | 业务侧写 tube_key / topic_key（如 `'default'`）；真实名称在 `config/queue.php` 的 `tubes` / `topics` 里映射，按环境覆盖 |
| 换队列实现 | 两套函数同名，改 bootstrap.php 的 include（queue_beanstalk.php ↔ queue_kafka.php），命令文件与任务定义同步换 |

### 锁（并发控制）

| 我要做 | 调用 |
|--------|------|
| 互斥执行，拿不到就跳过 | `singly_run('key', 10, function () { ... })` — 其余调用方不等待，返回 fail_closure 的结果 |
| 排队串行执行 | `serially_run('key', 60, 5, function () { ... })` — 并发调用按到达顺序排队执行（保序），`wait_second` 内等不到交接则超时走 fail_closure，退出不影响队列 |

### SSE 流式

| 我要做 | 调用 |
|--------|------|
| 匹配即分发路由 | `sse_route('/path', function ($params) { ... })` — 命中当前请求路径即分发，返回 Generator 时每个 yield 发一个 SSE 事件 |
| 显式推送事件 | `sse_send(['key' => 'val'], $event_name)` — 作用于当前连接 |
| 结束流（约定） | `yield true` / `sse_send(true)` — 严格 bool，立即关闭连接，不发数据 |
| 关闭流 | `sse_close()` |
| 分发流式结果 | `_sse_dispatch($closure, $params)` — 设置流式环境、经 `if_verify` 包装执行路由闭包并按返回类型处理流式结果 |

业务文件放根目录 `controller_sse/`，在 `public/sse.php` 中直接 include。闭包内避免单次迭代长阻塞，长时间无数据应主动 yield / `sse_send` 保活。

### 工具函数

| 我要做 | 调用 |
|--------|------|
| 获取当前日期时间 | `datetime()` — 默认精确到毫秒（`Y-m-d H:i:s.v`），要秒级显式传第二参如 `'Y-m-d H:i:s'` |
| 计算时间差 | `datetime_diff($time1, $time2)` |
| HTTP 请求 | `http('http://url', $params, $method, $callback, $timeout)` |
| HTTP JSON 请求 | `http_json('http://url', $data, $timeout)` |
| 数组取嵌套值 | `array_get($array, 'key.sub.key', $default)` — 支持点号分隔路径 |
| 调试输出 | `dd($var)` — var_dump + die |

## 编码约定

- PHP 纯函数 + 静态方法，无类实例化的 DI
- 数组一律使用 `[]` 短语法
- 类名、函数名使用蛇形小写
- 无注解、无反射、无 composer autoload——基于 class map 的类加载
- Entity 工厂方法命名为 `create()`，必填参数前置
- 表名使用单数名词
- **禁止使用 PHP Session**：如需记录登录相关标记，使用 Cookie；如需记录用户临时信息，使用 Cache（Redis）
