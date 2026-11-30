#!/usr/bin/env bash
# MLP-487 disposable font scale environment, without production config or outbound access.
set -euo pipefail
repo_dir="$(cd "$(dirname "$0")/../.." && pwd)"
task_dir="${MLP487_ARTIFACTS:-$repo_dir/docs/tests/MLP-487}"
workspace_dir="$task_dir/workspace"
compose() { docker compose -p mlp487 -f "$task_dir/compose.yml" "$@"; }
sync_source() {
  test -f "$workspace_dir/.mlp487-owned"
  # Only source files known to Git; ignored production/private files never enter the lab.
  (cd "$repo_dir"; git ls-files -z --cached --others --exclude-standard | python3 -c '
import sys
blocked = {"config.php", "centrifugo_config.json"}
for raw in sys.stdin.buffer.read().split(b"\0"):
    if not raw:
        continue
    name = raw.decode()
    parts = name.split("/")
    if name in blocked or name.startswith(("docs/", "dev_knowledge/")) or any(p.startswith(".env") for p in parts):
        continue
    sys.stdout.buffer.write(raw + b"\0")
' | tar --null -T - -cf -) | tar -xf - -C "$workspace_dir"
}
case "${1:-}" in
  up)
    test ! -e "$workspace_dir"
    mkdir -p "$workspace_dir"
    # Historical complete-suite guards also require these synthetic-lab ownership markers.
    touch "$workspace_dir/.mlp487-owned" "$workspace_dir/.mlp468-owned" "$workspace_dir/.mlp482-owned"
    sync_source
    cat > "$workspace_dir/.env" <<'ENV'
DB_HOST=db
DB_NAME=mlp_phase3
DB_USER=mlp487
DB_PASS=synthetic_stream_status
DB_ROOT_PASS=synthetic_stream_status_root
DB_CHARSET=utf8mb4
CHAT_DRIVER=sse
CENTRIFUGO_API_KEY=
CENTRIFUGO_SECRET=
ENV
    chmod 600 "$workspace_dir/.env"
    mkdir -p "$workspace_dir/"{logs,cache,upload/chat,upload/avatars,upload/lyra,baseline,baseline-red}
    # Historical regression probes in the complete PHP suite use these source snapshots.
    git -C "$repo_dir" archive d8e43ff75a30c0f2ed9be598378ceb782aeb4d54 | tar -xf - -C "$workspace_dir/baseline"
    git -C "$repo_dir" archive 4fdbfec8d29a808126db29fb491681d3c0dff657 | tar -xf - -C "$workspace_dir/baseline-red"
    cp "$workspace_dir/.env" "$workspace_dir/baseline/.env"
    cp "$workspace_dir/.env" "$workspace_dir/baseline-red/.env"
    cat > "$task_dir/compose.yml" <<YAML
services:
  db:
    image: mysql:8.0
    command: ['--sql-mode=STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION','--default-time-zone=+00:00','--character-set-server=utf8mb4','--collation-server=utf8mb4_0900_ai_ci']
    environment:
      MYSQL_DATABASE: mlp_phase3
      MYSQL_USER: mlp487
      MYSQL_PASSWORD: synthetic_stream_status
      MYSQL_ROOT_PASSWORD: synthetic_stream_status_root
    volumes: [data:/var/lib/mysql]
    networks: [lab]
  php:
    image: ${MLP487_PHP_IMAGE:-mlp457-php:latest}
    working_dir: /var/www/html
    entrypoint: [docker-php-entrypoint]
    command: [php-fpm]
    volumes: ["$workspace_dir:/var/www/html"]
    networks: [lab]
networks:
  lab:
    internal: true
volumes:
  data:
YAML
    compose up -d --pull never --no-build db php
    compose exec -T php php bootstrap.php --if-empty --demo --wait=90
    compose exec -T php php migrate.php
    ;;
  sync) sync_source ;;
  seed) compose exec -T php php tests/helpers/font_scale_fixture.php ;;
  strict|empty) compose exec -T php php tests/helpers/conversation_sql_mode.php "$1" ;;
  test) compose exec -T -e IT_DB_WAIT=90 -e IT_FEEDBACK_SCRATCH=1 php php tests/run_all.php ;;
  exec) shift; compose exec -T php "$@" ;;
  serve)
    compose exec -T php php -r 'require "autoload.php"; Infra\ConfigManager::getInstance()->setOption("stream_source","self_hosted");'
    sed 's/\.mlp468-owned/.mlp487-owned/g; s/8468/8506/g' "$repo_dir/tests/helpers/drawing_http_tunnel.php" > "$workspace_dir/tests/helpers/header_http_tunnel.php"
    sed "s/MLP-468/MLP-487/g; s/mlp468/mlp487/g; s/8469/8507/g; s/drawing_http_tunnel.php/header_http_tunnel.php/g; s@../../docs/tests/MLP-487/workspace@$workspace_dir@g" "$repo_dir/tests/helpers/drawing_http_proxy.js" > "$task_dir/http-proxy.js"
    sed "s/mlp485/mlp487/g" "$repo_dir/tests/playwright/mlp-485-router.php" > "$workspace_dir/tests/playwright/mlp-487-router.php"
    compose exec -d -e PHP_CLI_SERVER_WORKERS=4 php php -S 0.0.0.0:8506 tests/playwright/mlp-487-router.php
    ;;
  down)
    test -f "$workspace_dir/.mlp487-owned"
    compose down -v
    rm -rf -- "$workspace_dir"
    ;;
  *) echo 'Usage: environment.sh up|sync|seed|strict|empty|test|serve|exec|down' >&2; exit 2 ;;
esac
