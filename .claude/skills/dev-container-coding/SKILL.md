---
name: dev-container-coding
description: php-vibe-coding-frame 项目的编码协作规范：读代码可直接读本地文件；禁止在宿主机直接修改项目文件，改代码必须通过 Docker 开发容器内的 Claude Code 执行——先启动 Docker 与开发容器（project/tool/start_development_server.sh），再用 call-claude CLI 向容器内的 Claude Code 提交任务，由它修改、测试并提交。凡是需要新增/修改/删除本项目任何文件（代码、配置、迁移、文档）或执行会改动项目的命令时，先读本技能。
---

# 开发容器协同编码（dev-container-coding）

## 铁律：读可以直接读，改不能直接改

- **读**：读代码、查文档、搜索、看 git 历史等只读操作，**直接读本地文件**即可，不必进容器。
- **改**：修改项目里的任何文件（代码、配置、迁移 SQL、视图、文档等）**禁止在宿主机直接改**——不要用 Edit/Write，也不要用 sed、patch、git apply 等手改文件。必须交给 Docker 开发容器里运行的 Claude Code 执行。
- 原因：开发与验证环境都在容器内（nginx、php-fpm、MariaDB、Redis、beanstalkd、supervisor 队列 worker、migration 等）。容器内的 Claude Code 能改代码、跑测试、看日志，并按环境约定自动 `git commit`。

工作链路：

```
宿主机 agent --(call-claude CLI → ws://127.0.0.1:12346)--> 容器内 call-claude 服务端
  --(注入 tmux init:0.0 终端)--> 容器内 Claude Code --(项目目录 bind mount)--> 本地项目文件立即可见
```

## 第一步：打开 Docker 并启动开发容器

1. 确认 Docker 程序在运行（macOS 用 `open -a Docker` 拉起 Docker Desktop，Linux 用 `sudo systemctl start docker`）：

```bash
docker info >/dev/null 2>&1 || open -a Docker
```

等待 `docker info` 成功后再往下走。

2. 检查开发容器是否已经在运行：

```bash
docker ps --filter name=^/php-vibe-coding-frame$ --format '{{.Names}} {{.Status}} {{.Ports}}'
```

已经在 `Up` 就跳过第 3 步。

3. 启动开发容器：

```bash
bash project/tool/start_development_server.sh
```

脚本会执行 `sudo docker run --rm -ti --name php-vibe-coding-frame ... start`，是**前台附着**进程，启动后直接进入容器的 tmux `init` 会话（`claude`、`bash`、日志窗口、`cyc` 等窗口）：

- 在 agent 的 Bash 工具里请用**后台运行**方式执行（脚本带 `-ti`，前台会阻塞）；如果报 `the input device is not a TTY` 或需要输入 sudo 密码，请让用户在自己的终端里执行该命令。
- 脚本固定容器名为 `php-vibe-coding-frame`，重复启动会因重名报错——先按第 2 步确认是否已在运行。
- 默认端口映射：80（nginx）、3306（MySQL）、12345（chrome_do_action）、12346（call-claude 服务端）。端口被占用（例如本机还跑着别的开发容器）时用环境变量覆盖，传 `0` 表示不映射该端口：

```bash
HTTP_PORT=8001 MYSQL_PORT=0 CHROME_DO_ACTION_PORT=0 bash project/tool/start_development_server.sh
```

> 若改动了 `CHROME_CALL_YOUR_CLAUDE_CODE_PORT`，后面所有 `call-claude` 调用都要用 `--server ws://127.0.0.1:<新端口>` 或 `CALL_CLAUDE_SERVER=ws://127.0.0.1:<新端口>` 指过去。

4. 等容器就绪后再提交任务（容器启动后还要跑 `after_env_start.sh` 建库、跑迁移，需要几十秒）：

```bash
docker exec php-vibe-coding-frame tmux list-windows -t init   # 应能看到 claude、cyc 等窗口
nc -z 127.0.0.1 12346 && echo ready                             # call-claude 服务端可连
```

> 使用自定义端口时把上面的 12346 换成实际端口。端口通了才说明容器内 `cyc` 窗口的 call-claude 服务端已经跑起来。

## 第二步：用 call-claude 向容器内 Claude Code 提交任务

容器启动后，tmux `init:0.0`（`claude` 窗口）里运行着 Claude Code（`--permission-mode acceptEdits`），`cyc` 窗口运行 call-claude 服务端。宿主机用 `call-claude` CLI 提交的任务会进入服务端队列，服务端等容器内 Claude 空闲时把 prompt 注入终端并回车。

### 关键认知

- **提交成功 ≠ 执行完成**：CLI 收到服务端 `ok` 就退出（exit 0），只代表任务已入队。服务端同一时间只处理一条任务，等容器内 Claude 当前对话真正结束后才发送下一条。
- **不要等待结果**：CLI 不提供「等待完成 / 读取回复」能力，服务端也没有查询接口。需要进度请让用户看服务端三列看板，或直接看容器里的终端（可只读查看：`docker exec php-vibe-coding-frame tmux capture-pane -t init:cyc -p` 看 cyc 看板、`docker exec php-vibe-coding-frame tmux capture-pane -t init:claude -p` 看 Claude 窗口）。
- **任务描述必须自包含**：容器内 Claude 是独立会话，看不到当前 agent 的上下文。要写清楚：改哪个文件、现状是什么、要改成什么、为什么、约束（如不得修改 `frame/` 目录、要跑什么验证）。不要写「按上面的方案改」这类指代。
- **项目目录是挂载的**：容器内改的文件立刻反映到本地项目目录。提交后可直接读本地文件、`git diff`、`git log` 确认结果；还没变化多半是 Claude 还在处理或排队，**不要重复提交相同任务**。
- **容器内 Claude 会自己测试并提交**：环境约定它改完代码后自行验证（访问页面 / API、看日志），并把改动 `git add --all` + commit（四段式 commit message）。看到新的 commit 是正常现象。
- **不要绕过 CLI**：不要用 `docker exec ... tmux send-keys` 注入或直接进容器手改文件，那样会破坏服务端的队列与状态检测。

### 命令可用性

优先使用 PATH 中的 `call-claude`；若提示 `command not found`（属正常，不代表功能不可用），改用 call-claude 仓库内的 `cli/call-claude.js`：

```bash
call-claude --version 2>/dev/null || node cli/call-claude.js --version
```

> 当前工作目录不在该仓库根目录时，把 `node cli/call-claude.js` 换成脚本实际路径；或一次性软链到 PATH：
> `ln -s "<call-claude 仓库路径>/cli/call-claude.js" /usr/local/bin/call-claude`

### 基础用法

```bash
# 直接提交任务描述
call-claude "在 controller/demo.php 新增 /demo/list 页面路由，渲染 view/demo/list.php，展示全部 demo 记录；改完自己测试页面并确认无异常。约束：遵循项目 CLAUDE.md，不得修改 frame/ 目录。"

# 管道输入作为「选中内容」
git diff | call-claude "帮我审查这次改动"
cat error.log | call-claude "分析一下这个报错"

# 不带任务描述时，管道输入作为「任务描述」
echo "统计这个目录有多少文件" | call-claude

# 文件内容作为「选中内容」
call-claude --file src/app.js "帮我审查这段代码"

# JSON 输出（脚本集成）
call-claude --json "帮我跑一下测试"
```

### 选项

| 选项 | 说明 |
|------|------|
| `-s, --server <url>` | 服务端地址，默认 `ws://127.0.0.1:12346`，也可设环境变量 `CALL_CLAUDE_SERVER` |
| `--page-link <url>` | 页面链接 |
| `--page-title <title>` | 页面标题 |
| `--element <selector>` | 选中元素选择器 |
| `--iframe-url <url>` | iframe 链接 |
| `--iframe-position <sel>` | iframe 在父页面中的位置 |
| `--iframe-element <sel>` | iframe 内选中元素 |
| `--selection <text>` | 选中内容（设为 `-` 从标准输入读取） |
| `-f, --file <path>` | 从文件读取选中内容 |
| `--timeout <ms>` | 等待服务端响应超时，默认 `10000` |
| `--json` | 以 JSON 输出结果 |
| `-h, --help` | 显示帮助 |
| `-v, --version` | 显示版本 |

### 标准输入规则

- 同时提供了任务描述参数：管道输入作为「选中内容」。
- 没有提供任务描述：管道输入作为「任务描述」。
- 已有 `--selection` 或 `--file` 时，不会再把管道输入当作选中内容（除非用 `--selection -` 显式读取）。

### 提交后的回报

- 成功（exit 0）：输出 `任务 #N 已提交到服务端（待完成队列）`；`--json` 输出 `{"ok":true,"taskId":N,"requestId":"...","server":"..."}`。
- 失败（exit 1）：stderr 输出 `错误：...`；`--json` 输出 `{"ok":false,"error":"..."}`。
- 向用户汇报时只声称「已提交到队列」，不要声称「Claude 已完成」或「已收到回复」；有 `taskId` 时可以带上。

## 第三步：确认改动

- 直接读本地文件或 `git diff` / `git log --oneline -5`，看容器内 Claude 是否已改好并提交。
- 还没变化：容器内 Claude 可能正忙、等待选择或压缩上下文；队列会等它回到空闲再发送，**不要重复提交**。
- 结果不对或有报错：把具体问题和新的要求再次用 `call-claude` 提交（仍然是一次一事、描述自包含）。

## 故障排查

| 现象 | 原因与处理 |
|------|-----------|
| `Cannot connect to the Docker daemon` | Docker 程序未启动。macOS 执行 `open -a Docker` 等它就绪；Linux 执行 `sudo systemctl start docker` |
| `The container name "/php-vibe-coding-frame" is already in use` | 同名容器已存在：`docker ps -a` 查看，在运行就无需重起；只是已退出的残留则 `docker rm` 后再跑启动脚本 |
| `bind: address already in use` / 端口已分配 | 默认端口被其它程序或其它项目的开发容器占用，用 `HTTP_PORT` / `MYSQL_PORT` / `CHROME_DO_ACTION_PORT` / `CHROME_CALL_YOUR_CLAUDE_CODE_PORT` 环境变量换端口（传 `0` 不映射） |
| `无法连接到服务端 ws://...` | 容器没起，或端口映射/地址不对。确认容器内 `cyc` 窗口的服务端在跑、宿主机映射端口可达；检查 `--server` / `CALL_CLAUDE_SERVER` |
| `等待服务端响应超时（10000ms）` | 网络不通或被拦截；排查地址，或临时调大 `--timeout` |
| `请提供问题描述` | 既没有位置参数，也没有管道输入；补上描述 |
| `无法读取文件 xxx` | `--file` 路径不存在或无权限 |
| `服务端拒绝了任务` | 查看服务端返回的 error 原文 |
| 提交成功但看板一直「待完成」 | 容器内 Claude 正忙 / 等待选择 / 压缩上下文（属正常等待，不要重复提交）；或终端不可用（看 cyc 看板显示） |

## 注意事项

- 只发送用户明确要发的内容，不要把敏感凭证、密钥放进任务描述或选中内容。
- 一个任务只描述一件事；多条独立任务分多次提交，服务端按 FIFO 排队。
- 不要把无关的大段上下文塞进任务描述；需要背景时用 `--file` / 管道作为选中内容，或直接写清文件路径让容器内 Claude 自己读。
- 读可以直接读本地文件；任何对项目文件的修改都走容器，不要在宿主机上「先改好再让容器跑测试」。
