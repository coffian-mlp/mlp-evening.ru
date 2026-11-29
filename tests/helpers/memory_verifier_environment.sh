#!/usr/bin/env bash
# MLP-482 disposable memory_verification prompt regression environment, without production config or outbound access.
set -euo pipefail
repo_dir="$(cd "$(dirname "$0")/../.." && pwd)"
task_dir="$repo_dir/docs/tests/MLP-482"
workspace_dir="$task_dir/workspace"
compose() { docker compose -p mlp482 -f "$task_dir/compose.yml" "$@"; }
sync_source() {
  test -f "$workspace_dir/.mlp482-owned"
  (cd "$repo_dir"; git ls-files -z --cached --others --exclude-standard | tar --null -T - -cf -) | tar -xf - -C "$workspace_dir"
}
case "${1:-}" in
  up)
    test ! -e "$workspace_dir"
    mkdir -p "$workspace_dir"
    touch "$workspace_dir/.mlp482-owned" "$workspace_dir/.mlp468-owned"
    sync_source
    cat > "$workspace_dir/.env" <<'ENV'
DB_HOST=db
DB_NAME=mlp_phase3
DB_USER=mlp482
DB_PASS=synthetic_memory_verification
DB_ROOT_PASS=synthetic_memory_verification_root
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
      MYSQL_USER: mlp482
      MYSQL_PASSWORD: synthetic_memory_verification
      MYSQL_ROOT_PASSWORD: synthetic_memory_verification_root
    volumes: [data:/var/lib/mysql]
    networks: [lab]
  php:
    image: ${MLP482_PHP_IMAGE:-mlp457-php:latest}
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
  strict|empty) compose exec -T php php tests/helpers/conversation_sql_mode.php "$1" ;;
  test) compose exec -T -e IT_DB_WAIT=90 -e IT_FEEDBACK_SCRATCH=1 php php tests/run_all.php ;;
  exec) shift; compose exec -T php "$@" ;;
  serve)
    sed 's/\.mlp468-owned/.mlp482-owned/g; s/8468/8484/g' "$repo_dir/tests/helpers/drawing_http_tunnel.php" > "$workspace_dir/tests/helpers/memory_verification_http_tunnel.php"
    sed "s/MLP-468/MLP-482/g; s/mlp468/mlp482/g; s/8469/8485/g; s/drawing_http_tunnel.php/memory_verification_http_tunnel.php/g; s@../../docs/tests/MLP-482/workspace@workspace@g" "$repo_dir/tests/helpers/drawing_http_proxy.js" > "$task_dir/http-proxy.js"
    compose exec -d -e PHP_CLI_SERVER_WORKERS=4 php php -S 0.0.0.0:8484 tests/playwright/mlp-482-router.php
    ;;
  down)
    test -f "$workspace_dir/.mlp482-owned"
    compose down -v
    rm -rf -- "$workspace_dir"
    ;;
  *) echo 'Usage: memory_verification_environment.sh up|sync|strict|empty|test|serve|exec|down' >&2; exit 2 ;;
esac
