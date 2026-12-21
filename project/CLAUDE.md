# CLAUDE.md

## project/ 目录定位

部署与基础设施配置目录，管理开发环境启动、生产部署脚本、以及 nginx/supervisor 配置模板。

## 目录结构

```
project/
  config/
    development/
      nginx/          # 开发环境 nginx site 配置
      supervisor/     # 开发环境 supervisor queue_worker（+ kafka 版模板）+ job_watch
      bash/           # CLI 自动补全脚本
    production/
      caddy/          # 生产环境 caddy 配置（域名 + TLS）
      nginx/          # 生产环境 nginx site 配置
      supervisor/     # 生产环境 supervisor queue_worker（+ kafka 版模板）
      cron.d/         # 生产环境定时任务（部署时拷到 /etc/cron.d/）
    test/
      nginx/          # 测试环境 nginx site 配置
      caddy/          # 测试环境 caddy 配置（测试域名 + TLS）
      supervisor/     # 测试环境 supervisor queue_worker（+ kafka 版模板）
      php_fpm_pool/   # 测试环境 SSE 独立 pool
      cron.d/         # 测试环境定时任务（启动/部署时拷到 /etc/cron.d/）
  tool/
    classmap.sh                  # 生成自动加载类映射文件（autoload.php）
    naming_project.sh            # 一键重命名项目引用
    start_development_server.sh  # Docker 启动开发环境
    start_test_server.sh         # Docker 启动本地测试 harness 容器（Playwright 等；Windows 用同名 .bat）
    clickhouse_migrate.sh        # ClickHouse 建库 + 跑分析库迁移（测试与生产共用；不可达自动跳过，建库失败报错终止）
    development/
      after_env_start.sh         # 开发容器启动后初始化（日志、数据库、迁移）
      queue_job_watch_by_md5.sh  # 文件变更检测自动重启队列 worker
    production/
      after_push.sh              # 部署后步骤（caddy reload → migrate → 日志目录 → 定时任务 → worker → 清缓存）
    test/
      after_push.sh              # 测试环境部署后步骤（建日志目录 → 链接配置 → 建库 + 迁移 → 定时任务 → worker → 清模板缓存）
```

## 关键脚本说明

### tool/start_development_server.sh
Docker 容器启动开发环境，挂载整个项目到 `/var/www/php-vibe-coding-frame`，映射 nginx 和 supervisor 配置，设置 `ENV=development`。容器启动后自动执行 `after_env_start.sh`。端口映射可用 `HTTP_PORT`（80）、`MYSQL_PORT`（3306）、`CHROME_DO_ACTION_PORT`（12345）、`CHROME_CALL_YOUR_CLAUDE_CODE_PORT`（12346）覆盖，传 0 表示不映射该端口；`HTTP_PORT` 同时以同名环境变量传入容器。

### tool/start_test_server.sh / start_test_server.bat
Docker 启动**本机测试 harness 容器**（镜像 `harness_engineering_php_env_for_test`）：在开发环境基础上内置 Playwright、Chromium、Xvfb/noVNC 与前端覆盖率工具，额外发布 8080 端口供宿主观测实时画面 / 产物 / 覆盖率 / trace。容器内仍是开发配置（`ENV=development`，挂 development 的启动钩子），80、3306 与开发容器使用相同映射，两个容器不能同时启动。

这与「测试环境」是两回事——后者是独立服务器（`config/test/` + `project/tool/test/after_push.sh`）；本脚本只用于在本机跑自动化测试。

### tool/naming_project.sh <新名称>
将配置、脚本、根目录 README.md / SKILL.md 及各目录 CLAUDE.md 中所有 `php-vibe-coding-frame` 占位符替换为新项目名，同时重命名配置文件。创建新项目后首次使用前运行一次即可。

### tool/classmap.sh <目录>

框架不使用 composer autoload，而是依赖一套基于约定扫描的类自动加载机制。
`classmap.sh` 扫描目标目录，生成 `autoload.php`，当 PHP 引用不存在的类时，
`spl_autoload_register` 通过生成的类名→文件路径映射找到对应文件并 `include`。

**哪些目录需要生成**：

| 目录 | autoload.php 位置 | 加载链 |
|------|-------------------|--------|
| `util/` | `util/autoload.php` | `bootstrap.php` → `util/load.php` → `util/autoload.php` |
| `domain/` | `domain/autoload.php` | `bootstrap.php` → `domain/load.php` → `domain/autoload.php` |

> `frame/` 目录不走 classmap，核心文件在 `bootstrap.php` 中显式 `include`。
> `command/queue/queue_job/` 目录较小（仅 `demo.php`），在 `load.php` 中直接 `include`，暂未使用 classmap。

**如何运行**：

```bash
# 新增/删除/重命名 util/ 下的类后
bash project/tool/classmap.sh util

# 新增/删除/重命名 domain/ 下的 Entity 或 DAO 后
bash project/tool/classmap.sh domain
```

> 生成的 `autoload.php` 不应手动编辑——每次运行 classmap.sh 会覆盖。

**扫描约定（不满足则不会被收录）**：
- `class`、`abstract class`、`interface` 关键字必须小写，位于行首
- 关键字与类名之间为一个空格
- 类声明的左花括号 `{` 必须另起一行

示例——符合约定：
```php
class demo
{
```

示例——不符合约定（不会被收录）：
```php
class demo {
    final class demo ...
```

### tool/development/queue_job_watch_by_md5.sh
通过 md5 监控 `command/queue/queue_job/` 目录中文件的新增/修改/删除，检测到变更时自动杀死旧队列 worker，supervisor 会自动拉起新 worker。仅开发环境使用。

### tool/production/after_push.sh
生产部署流程：
1. 链接 caddy 配置 → reload
2. 以 www-data 跑 `migrate:install` 和 `migrate`，再调 `clickhouse_migrate.sh` 初始化 ClickHouse（不可达自动跳过）
3. 建日志目录与文件（`/var/log/php-vibe-coding-frame/`，路径与 `config/production/log.php` 一致）：目录 2775 + 文件 664 + 属主 www-data，只建不截断
4. 把定时任务拷到 `/etc/cron.d/php-vibe-coding-frame`
5. 链接 supervisor 配置 → update + restart queue worker
6. 清空 Blade 编译缓存

### tool/test/*（测试环境）

测试环境是独立服务器，配置与应用侧的 `config/test/` 配套：

- `after_push.sh` —— 每次部署后的步骤，全部收在这一个脚本里：建日志目录与文件（`/var/log/php-vibe-coding-frame/`，supervisor 起 worker 时要能打开日志文件，PHP 不会自建目录）→ 链接 nginx 与 SSE pool 配置并 reload（要用域名 + TLS 时改链 caddy 那份，脚本里有注释）→ 建测试库与账号（MySQL 库/账号/密码与 ClickHouse 库名统一为带项目名的 `php-vibe-coding-frame`，与 `config/test/` 的对应配置一致）→ 跑 MySQL 迁移与 `clickhouse_migrate.sh`（同 `tool/` 根目录那份，测试与生产共用；不可达自动跳过）→ 装定时任务到 `/etc/cron.d/` → 链接 supervisor 配置并 `update` + `restart` → 清 Blade 编译缓存

> 测试环境的所有命令都要带 `ENV=test`：不设 ENV 时 `env()` 会退回 `production`，迁移与 worker 都会打到生产配置上。

### 定时任务（cron）

测试与生产的定时任务由仓库统一管理：`project/config/{test,production}/cron.d/php-vibe-coding-frame`，启动/部署脚本把它**拷贝**到 `/etc/cron.d/php-vibe-coding-frame`（不是软链——cron 会校验 `/etc/cron.d` 下文件的属主与权限，软链会指回仓库里那个文件）。

文件里的两条纪律：

- **业务命令用 `www-data` 跑**（`分 时 日 月 周 www-data 命令`）：与 web、队列 worker 同一身份，谁写日志都是 www-data，不会出现属主错位
- **php 命令写全 `ENV=test` / `ENV=production` 与 `/usr/bin/php` 绝对路径**：cron 的执行环境里没有 `ENV`、`PATH` 也很短，漏了 `ENV` 会退回 production

文件里带了一个 `touch /var/log/php-vibe-coding-frame/cron_heartbeat.log` 的心跳示例（`*/5 * * * *`，不需要就删掉）和业务命令示例。

### 日志目录的权限（测试与生产都要管）

业务侧的写入方（web、队列 worker、crontab 里的业务命令、部署脚本里的 `migrate`）现在统一是 `www-data`，日志归属一致；部署脚本本身以 root 跑，是唯一可能的例外：

- 目录 `2775`（组内可写 + 新建文件继承 `www-data` 组）、文件 `664`，属主 `www-data`
- 这套权限是**兜底**：万一 root 的部署脚本新建了日志文件（`root:www-data 0644`），部署时那次 `chmod` 会把它掰回来，避免之后 www-data 写不进去（`error_log` 写失败只报警告、不会中断业务，很容易静默丢日志）
- 脚本只建不截断（`touch` 而不是 `date >`）：部署与服务重启不能清掉现场日志
- 建目录/文件这一步要在服务启动之前做（`before_env_start.sh` / `after_push.sh` 里都是这个顺序）

## 配置模板惯例

- nginx/supervisor 配置文件中使用 `php-vibe-coding-frame` 作为项目名占位符
- 三个环境的配置差异：
  - nginx：开发版与测试版显式写 `fastcgi_param ENV 'development' / 'test'`（生产版不写——`env()` 默认就是 production）
  - nginx 的 trace 配置：三个环境的 site 文件顶部（server 块外，随 sites-enabled 在 http 级生效）带全链路 trace 的 `map` 链（`$trace_id` ＝ 客户端 `traceparent` > `X-Request-Id` > `$request_id`，正则与 `frame/trace.php` 逐字对齐，保证 access log 与 PHP 日志逐字符一致）与 JSON `log_format`；server 块内 `add_header X-Request-Id $trace_id always`（502、静态 404 等未进 PHP 的响应也带头）+ `fastcgi_hide_header X-Request-Id`（隐藏 PHP 写的那份、避免出现两个同名头），三个 fastcgi location 都传 `fastcgi_param HTTP_X_REQUEST_ID $trace_id`。Caddy 那份不配置这些：客户端头由 fastcgi 原样交给 PHP 采用，响应头由 PHP 回写、Caddy 透传
  - supervisor：执行用户开发版是 `root`、测试/生产版是 `www-data`（与 web、crontab 同一身份）；开发版 `stopwaitsecs=5` 且多一个 `queue_job_watch` 程序（改代码自动重启 worker），测试版与生产版 `stopwaitsecs=60` + 日志轮转，worker 日志落 `/var/log/php-vibe-coding-frame/queue_worker.log`，测试版显式写 `environment= ENV="test"`
  - supervisor 的 kafka 版 worker 模板（`*_queue_worker_kafka.conf`）：与 beanstalk 版并列，**二选一启用**——项目切到 `frame/queue_kafka.php` 时，把启动/部署脚本里指向 `*_queue_worker.conf` 的软链改指 `*_queue_worker_kafka.conf`（命令由 `--tube_key` 改 `--topic_key`）。开发版 `stopwaitsecs=15`：kafka worker 收到 SIGTERM 后最多要等一轮消费等待（`consume_timeout`，默认 5 秒）再加离组提交的时间，太短会被 supervisor 直接 SIGKILL、来不及提交 offset 与离组；`queue_job_watch` 按进程名匹配 `queue:worker`，两种驱动通用
  - caddy：只有生产与测试环境有（域名 + TLS）；测试版域名是 `php-vibe-coding-frame-test.yao-yang.cn`，建新项目时记得替换
  - SSE pool：开发与测试环境带 `php_fpm_pool/sse.conf`（独立 SSE pool），nginx 的 `/sse/` 分流到它
- Docker 模式下 supervisor 配置直接挂载进容器，生产环境通过 `ln -fs` 链接到系统目录

## 使用流程

新项目初始化：
```bash
bash project/tool/naming_project.sh my-app    # 替换项目名占位符
bash project/tool/start_development_server.sh # 启动开发环境
```

本机跑自动化测试（Playwright / 覆盖率等，与开发容器端口冲突、二选一）：`bash project/tool/start_test_server.sh`（Windows 用 `.bat`）。

生产部署：发布完成后由发布流程调用 `after_push.sh`（步骤见下面「tool/production/after_push.sh」一节）。

测试环境（独立服务器，与应用侧 `config/test/` 配套）：发布完成后调用 `project/tool/test/after_push.sh`（建日志目录、链接配置并 reload、建库 + 跑迁移、装定时任务、重启 worker、清模板缓存）。
