#!/bin/bash

# 端口映射可用环境变量覆盖（默认值如下，传 0 表示不做映射）：
#   HTTP_PORT                          本机访问 nginx 的端口，默认 80；同时以同名环境变量传入容器
#   MYSQL_PORT                         MySQL 端口，默认 3306
#   CHROME_DO_ACTION_PORT              chrome_do_action 端口，默认 12345
#   CHROME_CALL_YOUR_CLAUDE_CODE_PORT  chrome_call_your_claude_code 端口，默认 12346
# 例：HTTP_PORT=8001 MYSQL_PORT=0 bash project/tool/start_development_server.sh
ROOT_DIR="$(cd "$(dirname $0)" && pwd)"/../..

HTTP_PORT=${HTTP_PORT:-80}
MYSQL_PORT=${MYSQL_PORT:-3306}
CHROME_DO_ACTION_PORT=${CHROME_DO_ACTION_PORT:-12345}
CHROME_CALL_YOUR_CLAUDE_CODE_PORT=${CHROME_CALL_YOUR_CLAUDE_CODE_PORT:-12346}

for port in "$HTTP_PORT" "$MYSQL_PORT" "$CHROME_DO_ACTION_PORT" "$CHROME_CALL_YOUR_CLAUDE_CODE_PORT"; do
    case $port in
        ''|*[!0-9]*)
            echo "端口配置必须是数字（0 表示不映射）：$port" >&2
            exit 1
            ;;
    esac
done

# 端口 0 表示这个映射不需要（例如本机已有 MySQL，不想暴露容器 3306）
PORT_ARGS=()
add_port() {
    if [ "$1" != '0' ]; then
        PORT_ARGS+=(-p "$1:$2")
    fi
}
add_port "$HTTP_PORT" 80
add_port "$MYSQL_PORT" 3306
add_port "$CHROME_DO_ACTION_PORT" 12345
add_port "$CHROME_CALL_YOUR_CLAUDE_CODE_PORT" 12346

# claude 配置：数据目录照挂（会话历史、backups 继续与宿主共用），主配置改用 CLAUDE_CONFIG_DIR 放进这个目录
# （容器 /root/.claude/.claude.json ⇔ 宿主 ~/.claude/.claude.json）；不再单文件挂载 ~/.claude.json——
# 单文件 bind mount 会和宿主侧互写打架（容器报 not found、宿主文件被清成 0 字节），不要加回来
sudo docker run --rm -ti "${PORT_ARGS[@]}" --name php-vibe-coding-frame \
    -v $ROOT_DIR/:/var/www/php-vibe-coding-frame \
    -v ~/.claude:/root/.claude \
    -e 'CLAUDE_CONFIG_DIR=/root/.claude' \
    -e 'PRJ_HOME=/var/www/php-vibe-coding-frame' \
    -e 'ENV=development' \
    -e 'TIMEZONE=Asia/Shanghai' \
    -e "HTTP_PORT=$HTTP_PORT" \
    -e 'BEFORE_START_SHELL=/var/www/php-vibe-coding-frame/project/tool/development/before_env_start.sh' \
    -e 'AFTER_START_SHELL=/var/www/php-vibe-coding-frame/project/tool/development/after_env_start.sh' \
    registry.cn-shenzhen.aliyuncs.com/smarty/harness_engineering_php_env start
