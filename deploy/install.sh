#!/usr/bin/env bash
# Установка Моностейна на чистый Ubuntu 24.04 одной командой (от root):
#
#   curl -fsSL https://raw.githubusercontent.com/i652/monostain/main/deploy/install.sh | bash -s -- ваша@почта.ru
#
# Что делает: ставит PHP (последний), PostgreSQL, nginx; создаёт пользователя, базу, пароли и настройки;
# выкладывает текущую версию из GitHub; создаёт администратора; включает:
#   - автообновление: раз в 10 минут сервер сверяется с веткой main на GitHub и сам выкладывает новые коммиты
#     (тесты → миграции → переключение; если сайт не отвечает — возврат прошлой версии);
#   - HTTPS: каждые 5 минут проверяет DNS домена и, как только он указывает на сервер, сам выпускает сертификат;
#   - cron партий, ночные копии базы, WebSocket, файрвол.
# Повторный запуск безопасен: база, пароли, .env и администратор сохраняются.
#
# Параметры:
#   первый аргумент или --email E  почта администратора (логин на сайте) и для Let's Encrypt
#   --domain D       домен (по умолчанию monostain.ru), --no-domain — только по IP
#   --branch B       ветка для автообновления (по умолчанию main)
#   --php X.Y        версия PHP (по умолчанию — самая новая из ppa:ondrej/php)
#   --fpm-children N сколько PHP-процессов держит пул (по умолчанию по памяти)
#
# Проект изолирован, чтобы рядом жил второй сайт: свой системный пользователь monostain,
# каталог /srv/monostain, свой пул php-fpm и сокет, свой vhost nginx, своя база и роль PostgreSQL.
set -euo pipefail

APP=monostain
APP_DIR=/srv/$APP
REPO=i652/monostain
BRANCH=main
DOMAIN=monostain.ru
EMAIL=""
PHP_VERSION=""
FPM_CHILDREN=""

while [[ $# -gt 0 ]]; do
  case "$1" in
    --domain) DOMAIN="${2:-}"; shift 2 ;;
    --no-domain) DOMAIN=""; shift ;;
    --email) EMAIL="${2:-}"; shift 2 ;;
    --branch) BRANCH="${2:-}"; shift 2 ;;
    --php) PHP_VERSION="${2:-}"; shift 2 ;;
    --fpm-children) FPM_CHILDREN="${2:-}"; shift 2 ;;
    -*) echo "Неизвестный параметр: $1" >&2; exit 1 ;;
    *) EMAIL="$1"; shift ;;
  esac
done

[[ $EUID -eq 0 ]] || { echo "Запустите от root" >&2; exit 1; }
say() { printf '\n\033[1;32m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m!!  %s\033[0m\n' "$*"; }

if [[ -z "$EMAIL" && -f "$APP_DIR/shared/.env" ]]; then
  EMAIL=$(grep -E '^ADMIN_EMAILS=' "$APP_DIR/shared/.env" | cut -d= -f2- | cut -d, -f1)
fi
if [[ -z "$EMAIL" && -r /dev/tty ]]; then
  read -r -p "Почта администратора (логин на сайте): " EMAIL </dev/tty || true
fi
[[ "$EMAIL" =~ ^[^@[:space:]]+@[^@[:space:]]+\.[^@[:space:]]+$ ]] || { echo "Укажите почту: bash -s -- ваша@почта.ru" >&2; exit 1; }

export DEBIAN_FRONTEND=noninteractive
PUBLIC_IP=$(curl -fsS4 --max-time 5 https://api.ipify.org 2>/dev/null || hostname -I | awk '{print $1}')
SERVER_NAME=${DOMAIN:-$PUBLIC_IP}

say "Пакеты системы"
apt-get update -q
apt-get install -yq software-properties-common ca-certificates curl gnupg cron ufw git \
  nginx postgresql postgresql-client certbot python3-certbot-nginx unattended-upgrades

say "PHP из ppa:ondrej/php"
if ! grep -rqs "ondrej/php" /etc/apt/sources.list.d/; then
  add-apt-repository -y ppa:ondrej/php
  apt-get update -q
fi
if [[ -z "$PHP_VERSION" ]]; then
  PHP_VERSION=$(apt-cache search --names-only '^php[0-9]+\.[0-9]+-fpm$' | awk '{print $1}' \
    | sed -E 's/^php([0-9]+\.[0-9]+)-fpm$/\1/' | sort -V | tail -1)
fi
[[ -n "$PHP_VERSION" ]] || { echo "Не нашёл пакет php-fpm" >&2; exit 1; }
echo "PHP $PHP_VERSION"
apt-get install -yq "php$PHP_VERSION-fpm" "php$PHP_VERSION-cli" "php$PHP_VERSION-pgsql" \
  "php$PHP_VERSION-mbstring" "php$PHP_VERSION-curl" "php$PHP_VERSION-sqlite3"
# В новых версиях opcache встроен и отдельного пакета нет.
apt-get install -yq "php$PHP_VERSION-opcache" 2>/dev/null || true
# Системный `php` не переключаем: на сервере может жить второй проект со своей версией.
PHP_BIN="/usr/bin/php$PHP_VERSION"
# pdo_sqlite нужен тестам, которые сервер гоняет перед каждой выкладкой.
for ext in pdo_pgsql pdo_sqlite mbstring curl openssl; do
  "php$PHP_VERSION" -m | grep -qi "^$ext$" || { echo "Нет расширения PHP $ext" >&2; exit 1; }
done
FPM_SERVICE="php$PHP_VERSION-fpm"

say "Память и swap"
MEM_MB=$(awk '/MemTotal/ {print int($2/1024)}' /proc/meminfo)
if [[ $(swapon --show | wc -l) -eq 0 && $MEM_MB -lt 4096 && ! -f /swapfile ]]; then
  fallocate -l 2G /swapfile && chmod 600 /swapfile && mkswap /swapfile >/dev/null && swapon /swapfile
  grep -q '^/swapfile' /etc/fstab || echo '/swapfile none swap sw 0 0' >> /etc/fstab
  echo "Добавлен swap 2 ГБ"
fi
if [[ -z "$FPM_CHILDREN" ]]; then
  # ~40 МБ на процесс, половина памяти — этому проекту, вторая — соседу и базе.
  FPM_CHILDREN=$(( MEM_MB / 2 / 40 )); (( FPM_CHILDREN < 5 )) && FPM_CHILDREN=5; (( FPM_CHILDREN > 40 )) && FPM_CHILDREN=40
fi

say "Пользователь $APP и каталоги"
if ! id "$APP" >/dev/null 2>&1; then
  useradd --system --create-home --home-dir "$APP_DIR" --shell /bin/bash "$APP"
fi
install -d -o "$APP" -g www-data -m 0750 "$APP_DIR"
install -d -o "$APP" -g "$APP" -m 0755 "$APP_DIR/releases"
install -d -o "$APP" -g "$APP" -m 0750 "$APP_DIR/shared" "$APP_DIR/shared/storage" \
  "$APP_DIR/shared/storage/logs" "$APP_DIR/shared/storage/media" "$APP_DIR/shared/failed"
install -d -o "$APP" -g "$APP" -m 0700 "$APP_DIR/shared/storage/backups"

say "PostgreSQL: база и роль $APP"
ENV_FILE="$APP_DIR/shared/.env"
if [[ -f "$ENV_FILE" ]]; then
  DB_PASS=$(grep -E '^DB_PASS=' "$ENV_FILE" | cut -d= -f2-)
else
  DB_PASS=$(openssl rand -hex 24)
fi
if ! sudo -u postgres psql -tAc "SELECT 1 FROM pg_roles WHERE rolname='$APP'" | grep -q 1; then
  sudo -u postgres psql -qc "CREATE ROLE $APP LOGIN PASSWORD '$DB_PASS'"
fi
if ! sudo -u postgres psql -tAc "SELECT 1 FROM pg_database WHERE datname='$APP'" | grep -q 1; then
  sudo -u postgres createdb -O "$APP" -E UTF8 "$APP"
fi
# У соседнего проекта нет доступа к нашей базе.
sudo -u postgres psql -qc "REVOKE CONNECT ON DATABASE $APP FROM PUBLIC"

say "Файл настроек $ENV_FILE"
# До выпуска сертификата сайт открывается по http://IP; deploy/https.sh переключит APP_URL на https://домен.
if [[ ! -f "$ENV_FILE" ]]; then
  cat > "$ENV_FILE" <<EOF
APP_ENV=prod
APP_URL=http://$PUBLIC_IP
APP_DEBUG=0
SITE_LANG=ru

DB_HOST=127.0.0.1
DB_PORT=5432
DB_NAME=$APP
DB_USER=$APP
DB_PASS=$DB_PASS

JWT_SECRET=$(openssl rand -hex 32)
JWT_TTL_SECONDS=43200
AUTH_COOKIE_SECURE=0
AUTH_COOKIE_SAMESITE=Lax

UPLOAD_MAX_BYTES=10485760
UPLOAD_MAX_IMAGE_BYTES=5242880
UPLOAD_MAX_VIDEO_BYTES=10485760
ADMIN_EMAILS=$EMAIL
MAIL_FROM=noreply@${DOMAIN:-example.com}
PAYMENTS_MODE=emulator
PAYMENT_WEBHOOK_SECRET=$(openssl rand -hex 32)

LOG_LEVEL=info
LOG_KEEP_DAYS=30
BACKUP_KEEP_DAYS=14
TICK_SHARDS=1

WS_ENABLED=1
WS_HOST=127.0.0.1
WS_PORT=8091
WS_PUBLIC_URL=/ws
EOF
  echo "Создан. Пароли сгенерированы и лежат только на сервере."
else
  echo "Уже есть — значения не меняю, только дописываю недостающие ключи."
fi
# Ключи, появившиеся в новых версиях, дописываются в существующий .env.
for kv in TICK_SHARDS=1 WS_ENABLED=1 WS_HOST=127.0.0.1 WS_PORT=8091 WS_PUBLIC_URL=/ws; do
  grep -qE "^${kv%%=*}=" "$ENV_FILE" || echo "$kv" >> "$ENV_FILE"
done
chown "$APP:$APP" "$ENV_FILE"; chmod 600 "$ENV_FILE"

# Что знает скрипт выкладки (deploy/release.sh).
cat > "$APP_DIR/shared/deploy.env" <<EOF
FPM_SERVICE=$FPM_SERVICE
PHP_BIN=/usr/bin/php$PHP_VERSION
SERVER_NAME=$SERVER_NAME
REPO=$REPO
BRANCH=$BRANCH
EOF
chown "$APP:$APP" "$APP_DIR/shared/deploy.env"

say "Пул php-fpm $APP"
cat > "/etc/php/$PHP_VERSION/fpm/pool.d/$APP.conf" <<EOF
[$APP]
user = $APP
group = $APP
listen = /run/php/$APP-fpm.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = dynamic
pm.max_children = $FPM_CHILDREN
pm.start_servers = 3
pm.min_spare_servers = 2
pm.max_spare_servers = 6
pm.max_requests = 1000
request_terminate_timeout = 60s
php_admin_value[open_basedir] = $APP_DIR:/tmp
php_admin_value[error_log] = $APP_DIR/shared/storage/logs/php-error.log
php_admin_flag[log_errors] = on
php_admin_flag[display_errors] = off
php_admin_value[upload_max_filesize] = 12M
php_admin_value[post_max_size] = 14M
php_admin_value[memory_limit] = 128M
php_admin_flag[expose_php] = off
EOF
systemctl enable --now "$FPM_SERVICE" >/dev/null
systemctl reload "$FPM_SERVICE"

say "Сервис WebSocket (запустится, когда в коде появится bin/ws.php)"
cat > "/etc/systemd/system/$APP-ws.service" <<EOF
[Unit]
Description=Моностейн: WebSocket-сервер
After=network.target postgresql.service
ConditionPathExists=$APP_DIR/current/bin/ws.php

[Service]
User=$APP
Group=$APP
WorkingDirectory=$APP_DIR/current
ExecStart=/usr/bin/php$PHP_VERSION $APP_DIR/current/bin/ws.php
Restart=always
RestartSec=3
NoNewPrivileges=true
ProtectSystem=full
PrivateTmp=true

[Install]
WantedBy=multi-user.target
EOF
systemctl daemon-reload
systemctl enable "$APP-ws" >/dev/null 2>&1 || true

say "Права деплоя: перезапуск только своих сервисов"
cat > "/etc/sudoers.d/$APP" <<EOF
$APP ALL=(root) NOPASSWD: /usr/bin/systemctl reload $FPM_SERVICE, /usr/bin/systemctl restart $APP-ws, /usr/bin/systemctl start $APP-ws
EOF
chmod 440 "/etc/sudoers.d/$APP"
visudo -cf "/etc/sudoers.d/$APP" >/dev/null

say "Nginx: сайт $SERVER_NAME"
VHOST=/etc/nginx/sites-available/$APP.conf
cat > "$VHOST" <<'EOF'
map $http_upgrade $monostain_connection_upgrade {
  default upgrade;
  ''      close;
}

server {
  # Сервер выделен под Моностейн: отвечаем на любой адрес, в том числе по IP до обновления DNS.
  listen 80 default_server;
  listen [::]:80 default_server;
  server_name __SERVER_NAMES__;
  # Один адрес сайта: WebSocket сверяет Origin с APP_URL, поэтому www уводим на основной домен.
  if ($host = www.__SERVER_NAME__) {
    return 301 $scheme://__SERVER_NAME__$request_uri;
  }
  root /srv/monostain/current/public;
  index index.php;
  client_max_body_size 14m;
  server_tokens off;

  access_log /var/log/nginx/monostain.access.log;
  error_log /var/log/nginx/monostain.error.log;

  gzip on;
  gzip_types text/css application/javascript application/json image/svg+xml application/manifest+json;

  add_header X-Content-Type-Options nosniff always;
  add_header Referrer-Policy strict-origin-when-cross-origin always;

  # Service worker и манифест не кэшировать надолго: иначе обновления приложения застрянут.
  location = /sw.js {
    add_header Cache-Control "no-cache";
    try_files $uri =404;
  }
  location = /manifest.webmanifest {
    default_type application/manifest+json;
    add_header Cache-Control "no-cache";
    try_files $uri =404;
  }

  # WebSocket-сервер (bin/ws.php, сервис monostain-ws).
  location /ws {
    proxy_pass http://127.0.0.1:8091;
    proxy_http_version 1.1;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection $monostain_connection_upgrade;
    proxy_set_header Host $host;
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header X-Forwarded-Proto $scheme;
    proxy_read_timeout 3600s;
    proxy_send_timeout 3600s;
  }

  location / {
    try_files $uri /index.php?$query_string;
  }

  location ~ \.php$ {
    try_files $fastcgi_script_name =404;
    include fastcgi_params;
    # realpath: после переключения симлинка current PHP сразу видит новый релиз.
    fastcgi_param SCRIPT_FILENAME $realpath_root$fastcgi_script_name;
    fastcgi_param DOCUMENT_ROOT $realpath_root;
    fastcgi_pass unix:/run/php/monostain-fpm.sock;
    fastcgi_read_timeout 60s;
  }

  location ~ /\. {
    deny all;
  }
}
EOF
SERVER_NAMES=$SERVER_NAME
if [[ -n "$DOMAIN" ]]; then SERVER_NAMES="$DOMAIN www.$DOMAIN $PUBLIC_IP"; fi
sed -i "s/__SERVER_NAMES__/$SERVER_NAMES/; s/__SERVER_NAME__/$SERVER_NAME/g" "$VHOST"
ln -sfn "$VHOST" "/etc/nginx/sites-enabled/$APP.conf"
# Стандартная заглушка nginx тоже претендует на default_server — убираем её (сервер выделенный).
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl reload nginx

say "Cron: тик партий и ночная копия базы"
cat > "/etc/cron.d/$APP" <<EOF
# Моностейн. Время сервера — UTC (04:15 UTC = 07:15 МСК).
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
* * * * * $APP [ -f $APP_DIR/current/deploy/tick-cron.sh ] && bash $APP_DIR/current/deploy/tick-cron.sh 2>>$APP_DIR/shared/storage/logs/cron.log
15 4 * * * $APP [ -f $APP_DIR/current/bin/backup.php ] && $PHP_BIN $APP_DIR/current/bin/backup.php >/dev/null 2>>$APP_DIR/shared/storage/logs/cron.log
EOF
chmod 644 "/etc/cron.d/$APP"

say "Файрвол: SSH, HTTP, HTTPS"
ufw allow OpenSSH >/dev/null
ufw allow 'Nginx Full' >/dev/null
if ufw status | grep -q "Status: active"; then
  echo "ufw уже включён — добавлены только правила для SSH, 80 и 443."
else
  # Не включаем файрвол, если на сервере слушают другие внешние порты: их мог открыть второй проект.
  OTHER_PORTS=$(ss -tlnH | awk '{print $4}' | grep -vE '^(127\.|\[::1\]|\[::ffff:127\.)' \
    | sed -E 's/.*:([0-9]+)$/\1/' | grep -vxE '22|80|443' | sort -un | tr '\n' ' ' || true)
  if [[ -n "$OTHER_PORTS" ]]; then
    warn "ufw не включён: открыты другие порты ($OTHER_PORTS), возможно, это второй проект. Включите вручную, разрешив их: ufw allow <порт>; ufw enable"
  else
    ufw --force enable >/dev/null
  fi
fi
ufw status | head -8

# Команды от пользователя monostain не должны стартовать из /root, куда у него нет доступа.
cd /
say "Код из GitHub ($REPO, ветка $BRANCH)"
SRC=$(mktemp -d /tmp/monostain-src.XXXXXX)
trap 'rm -rf -- "$SRC"' EXIT
curl -fsSL --retry 3 "https://codeload.github.com/$REPO/tar.gz/refs/heads/$BRANCH" | tar -xz --strip-components=1 -C "$SRC"
chmod 755 "$SRC"

say "Автообновление из GitHub раз в 10 минут"
cat > "/etc/systemd/system/$APP-update.service" <<EOF
[Unit]
Description=Моностейн: выкладка новых коммитов из GitHub
After=network-online.target postgresql.service
Wants=network-online.target
ConditionPathExists=$APP_DIR/current/deploy/update.sh

[Service]
Type=oneshot
User=$APP
Group=$APP
ExecStart=/bin/bash $APP_DIR/current/deploy/update.sh
TimeoutStartSec=15min
EOF
cat > "/etc/systemd/system/$APP-update.timer" <<EOF
[Unit]
Description=Моностейн: проверка обновлений раз в 10 минут

[Timer]
OnBootSec=1min
OnUnitInactiveSec=10min

[Install]
WantedBy=timers.target
EOF

say "HTTPS: сертификат выпустится сам, как только DNS укажет на сервер"
install -m 0755 "$SRC/deploy/https.sh" "/usr/local/sbin/$APP-https"
install -d -m 0755 /etc/$APP
cat > "/etc/$APP/https.env" <<EOF
DOMAIN=$DOMAIN
EMAIL=$EMAIL
PUBLIC_IP=$PUBLIC_IP
ENV_FILE=$ENV_FILE
EOF
cat > "/etc/systemd/system/$APP-https.service" <<EOF
[Unit]
Description=Моностейн: выпуск сертификата HTTPS, когда DNS готов
After=network-online.target nginx.service

[Service]
Type=oneshot
ExecStart=/usr/local/sbin/$APP-https
EOF
cat > "/etc/systemd/system/$APP-https.timer" <<EOF
[Unit]
Description=Моностейн: проверка DNS и HTTPS каждые 5 минут

[Timer]
OnBootSec=2min
OnUnitInactiveSec=5min

[Install]
WantedBy=timers.target
EOF
systemctl daemon-reload

say "Выкладка последней версии из GitHub"
# Повторный запуск установки — явная просьба попробовать снова, поэтому забываем прошлые неудачи.
find "$APP_DIR/shared/failed" -type f -delete 2>/dev/null || true
sudo -u "$APP" bash "$SRC/deploy/update.sh" || warn "Выкладка не удалась, подробности: $APP_DIR/shared/storage/logs/deploy.log"

ADMIN_FILE=/root/$APP-admin.txt
ADMIN_PASS=""
if [[ -L "$APP_DIR/current" && ! -f "$ADMIN_FILE" ]]; then
  say "Администратор $EMAIL"
  ADMIN_PASS=$(openssl rand -base64 18 | tr -d '/+=' | cut -c1-16)
  sudo -u "$APP" "$PHP_BIN" "$APP_DIR/current/bin/seed_admin.php" "$EMAIL" "$ADMIN_PASS"
  umask 077; printf 'Вход на сайт: %s\nПароль: %s\n' "$EMAIL" "$ADMIN_PASS" > "$ADMIN_FILE"
fi

systemctl enable --now "$APP-update.timer" >/dev/null 2>&1
if [[ -n "$DOMAIN" ]]; then
  systemctl enable --now "$APP-https.timer" >/dev/null 2>&1
  "/usr/local/sbin/$APP-https" || true
fi
systemctl start "$APP-ws" 2>/dev/null || true

say "Готово"
SITE=$(grep -E '^APP_URL=' "$ENV_FILE" | cut -d= -f2-)
echo "Сайт: $SITE"
if [[ -n "$ADMIN_PASS" ]]; then
  echo "Администратор: $EMAIL, пароль: $ADMIN_PASS"
  echo "(пароль сохранён в $ADMIN_FILE — смените его после входа и никому не пересылайте)"
elif [[ -f "$ADMIN_FILE" ]]; then
  echo "Данные администратора: cat $ADMIN_FILE"
fi
echo "Автообновление включено: новые коммиты в $BRANCH появятся на сайте в течение 10 минут."
echo "Журнал выкладок: $APP_DIR/shared/storage/logs/deploy.log"
IPV6=$(ip -6 addr show scope global 2>/dev/null | awk '/inet6/ && !/deprecated/ {sub("/.*","",$2); print $2; exit}')
if [[ -n "$IPV6" && -n "$DOMAIN" ]]; then
  echo "IPv6 сервера для AAAA-записей @ и www (необязательно): $IPV6"
fi
if [[ -n "$DOMAIN" && "$SITE" != https://* ]]; then
  echo
  warn "HTTPS ещё не включён: $DOMAIN пока не указывает на $PUBLIC_IP."
  warn "Добавьте у регистратора A-записи @ и www → $PUBLIC_IP. Сертификат выпустится сам в течение 5 минут после обновления DNS."
fi
