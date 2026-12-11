#!/usr/bin/env bash
# Изолированный стенд для HTTP, браузеров и интеграционных тестов каталога справок.
set -euo pipefail
repo_dir="$(cd "$(dirname "$0")/../.." && pwd)"
task_dir="$repo_dir/docs/tests/MLP-516"
workspace_dir="$task_dir/workspace"
compose() { docker compose -p mlp516 -f "$task_dir/compose.yml" "$@"; }
owned() { test -f "$workspace_dir/.mlp516-owned"; }
case "${1:-}" in
  up)
    test ! -e "$workspace_dir"
    mkdir -p "$workspace_dir"
    git -C "$repo_dir" archive HEAD | tar -xf - -C "$workspace_dir"
    touch "$workspace_dir/.mlp516-owned"
    mkdir -p "$workspace_dir"/{logs,cache,upload/avatars}
    cat > "$workspace_dir/.env" <<'ENV'
DB_HOST=db
DB_NAME=mlp_phase3
DB_USER=mlp516
DB_PASS=synthetic516
DB_ROOT_PASS=synthetic516root
DB_CHARSET=utf8mb4
CHAT_DRIVER=sse
CENTRIFUGO_API_KEY=
CENTRIFUGO_SECRET=
ENV
    chmod 600 "$workspace_dir/.env"
    cat > "$task_dir/nginx.conf" <<'NGINX'
server {
    listen 80;
    root /var/www/html;
    index index.php;
    add_header Content-Security-Policy "default-src 'self' 'unsafe-inline' 'unsafe-eval' data: blob:; frame-src 'self'" always;
    location = /manifest.json { try_files $uri =404; }
    location ~ ^/(?:\.|docs/|dev_knowledge/|tests/|logs/|cache/|migrations/|database/|config\.php|centrifugo_config\.json) { return 404; }
    location ~* \.(?:md|json|sql|inc|lock)$ { return 404; }
    location ~* ^/src/.*\.php$ { return 404; }
    location ~ \.php$ {
        try_files $uri =404;
        include fastcgi_params;
        fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name;
        fastcgi_pass php:9000;
    }
    location / { try_files $uri $uri/ =404; }
}
NGINX
    cat > "$task_dir/compose.yml" <<YAML
services:
  db:
    image: mysql:8.0
    command: ['--sql-mode=STRICT_TRANS_TABLES,NO_ENGINE_SUBSTITUTION','--default-time-zone=+00:00','--character-set-server=utf8mb4','--collation-server=utf8mb4_0900_ai_ci']
    environment:
      MYSQL_DATABASE: mlp_phase3
      MYSQL_USER: mlp516
      MYSQL_PASSWORD: synthetic516
      MYSQL_ROOT_PASSWORD: synthetic516root
    volumes: [data:/var/lib/mysql]
    networks: [lab]
  php:
    image: mlp457-php:latest
    working_dir: /var/www/html
    entrypoint: [docker-php-entrypoint]
    command: [php-fpm]
    volumes: ["$workspace_dir:/var/www/html"]
    networks: [lab]
  web:
    image: nginx:alpine
    ports: ['127.0.0.1:8516:80']
    volumes: ["$workspace_dir:/var/www/html:ro","$task_dir/nginx.conf:/etc/nginx/conf.d/default.conf:ro"]
    depends_on: [php]
    networks: [lab,loopback]
networks:
  lab:
    internal: true
  loopback: {}
volumes:
  data: {}
YAML
    compose up -d --pull never --no-build db php web
    compose exec -T php php bootstrap.php --if-empty --demo --wait=90
    compose exec -T php php migrate.php
    ;;
  sync)
    owned
    cd "$repo_dir"
    # Только код, тесты и публичные SQL-файлы, включая новые файлы задачи.
    git ls-files -z --cached --others --exclude-standard -- src dashboard assets tests migrations database '*.php' database.sample.sql database.seed.sql sw.js ':!config.php' |
      tar --null -T - -cf - | tar -xf - -C "$workspace_dir"
    ;;
  strict|empty) owned; compose exec -T php php tests/helpers/conversation_sql_mode.php "$1" ;;
  seed)
    owned
    cp "$repo_dir/tests/helpers/whats_new_fixture.php" "$workspace_dir/tests/helpers/"
    compose exec -T php php tests/helpers/whats_new_fixture.php
    ;;
  exec) owned; shift; compose exec -T php "$@" ;;
  down) owned; compose down -v; rm -rf -- "$workspace_dir"; rm -f "$task_dir/nginx.conf" "$task_dir/compose.yml" ;;
  *) echo 'Usage: up|sync|strict|empty|seed|exec|down' >&2; exit 2 ;;
esac
