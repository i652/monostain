#!/usr/bin/env bash
# Подготовка чистого Ubuntu 24.04 под Моностейн. Запускать от root на сервере.
# Повторный запуск безопасен: уже созданное не пересоздаётся, пароль БД и .env не меняются.
#
#   curl -fsSL https://raw.githubusercontent.com/i652/monostain/main/deploy/provision.sh -o provision.sh
#   bash provision.sh --domain example.ru --email you@example.ru --deploy-key "ssh-ed25519 AAAA... github-deploy"
#
# Параметры:
#   --domain D       домен сайта (без него сайт откроется по IP сервера, без HTTPS)
#   --email E        почта для Let's Encrypt (нужна для HTTPS)
#   --deploy-key K   ПУБЛИЧНЫЙ ключ, с которым GitHub Actions заходит на сервер
#   --php X.Y        версия PHP (по умолчанию — самая новая из ppa:ondrej/php)
#   --fpm-children N сколько PHP-процессов держит пул (по умолчанию по памяти)
#
# Проект изолирован, чтобы рядом жил второй сайт: свой системный пользователь monostain,
# каталог /srv/monostain, свой пул php-fpm и сокет, свой vhost nginx, своя база и роль PostgreSQL.
set -euo pipefail

APP=monostain
APP_DIR=/srv/$APP
DOMAIN=""
EMAIL=""
DEPLOY_KEY=""
PHP_VERSION=""
FPM_CHILDREN=""

while [[ $# -gt 0 ]]; do
  case "$1" in
    --domain) DOMAIN="${2:-}"; shift 2 ;;
    --email) EMAIL="${2:-}"; shift 2 ;;
    --deploy-key) DEPLOY_KEY="${2:-}"; shift 2 ;;
    --php) PHP_VERSION="${2:-}"; shift 2 ;;
    --fpm-children) FPM_CHILDREN="${2:-}"; shift 2 ;;
    *) echo "Неизвестный параметр: $1" >&2; exit 1 ;;
  esac
done

[[ $EUID -eq 0 ]] || { echo "Запустите от root" >&2; exit 1; }
say() { printf '\n\033[1;32m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m!!  %s\033[0m\n' "$*"; }

export DEBIAN_FRONTEND=noninteractive
PUBLIC_IP=$(curl -fsS4 --max-time 5 https://api.ipify.org 2>/dev/null || hostname -I | awk '{print $1}')
SERVER_NAME=${DOMAIN:-$PUBLIC_IP}

say "Пакеты системы"
apt-get update -q
apt-get install -yq software-properties-common ca-certificates curl gnupg cron ufw \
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
  "php$PHP_VERSION-mbstring" "php$PHP_VERSION-curl"
# В новых версиях opcache встроен и отдельного пакета нет.
apt-get install -yq "php$PHP_VERSION-opcache" 2>/dev/null || true
update-alternatives --set php "/usr/bin/php$PHP_VERSION" >/dev/null 2>&1 || true
for ext in pdo_pgsql mbstring curl openssl; do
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
  "$APP_DIR/shared/storage/logs" "$APP_DIR/shared/storage/media"
install -d -o "$APP" -g "$APP" -m 0700 "$APP_DIR/shared/storage/backups" "$APP_DIR/.ssh"
if [[ -n "$DEPLOY_KEY" ]]; then
  [[ "$DEPLOY_KEY" == ssh-* ]] || { echo "--deploy-key должен быть публичным ключом (ssh-ed25519 ...)" >&2; exit 1; }
  touch "$APP_DIR/.ssh/authorized_keys"
  grep -qF "$DEPLOY_KEY" "$APP_DIR/.ssh/authorized_keys" || echo "restrict $DEPLOY_KEY" >> "$APP_DIR/.ssh/authorized_keys"
  chown "$APP:$APP" "$APP_DIR/.ssh/authorized_keys"; chmod 600 "$APP_DIR/.ssh/authorized_keys"
fi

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
SCHEME=http
if [[ -n "$DOMAIN" ]]; then SCHEME=https; fi
if [[ ! -f "$ENV_FILE" ]]; then
  cat > "$ENV_FILE" <<EOF
APP_ENV=prod
APP_URL=$SCHEME://$SERVER_NAME
APP_DEBUG=0
SITE_LANG=ru

DB_HOST=127.0.0.1
DB_PORT=5432
DB_NAME=$APP
DB_USER=$APP
DB_PASS=$DB_PASS

JWT_SECRET=$(openssl rand -hex 32)
JWT_TTL_SECONDS=43200
AUTH_COOKIE_SECURE=$([[ $SCHEME == https ]] && echo 1 || echo 0)
AUTH_COOKIE_SAMESITE=Lax

UPLOAD_MAX_BYTES=10485760
UPLOAD_MAX_IMAGE_BYTES=5242880
UPLOAD_MAX_VIDEO_BYTES=10485760
ADMIN_EMAILS=${EMAIL:-admin@example.com}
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
SERVER_NAME=$SERVER_NAME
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
  listen 80;
  listen [::]:80;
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
if [[ -n "$DOMAIN" ]]; then SERVER_NAMES="$DOMAIN www.$DOMAIN"; fi
sed -i "s/__SERVER_NAMES__/$SERVER_NAMES/; s/__SERVER_NAME__/$SERVER_NAME/g" "$VHOST"
ln -sfn "$VHOST" "/etc/nginx/sites-enabled/$APP.conf"
nginx -t
systemctl reload nginx

say "Cron: тик партий и ночная копия базы"
cat > "/etc/cron.d/$APP" <<EOF
# Моностейн. Время сервера — UTC (04:15 UTC = 07:15 МСК).
SHELL=/bin/bash
PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin
* * * * * $APP [ -f $APP_DIR/current/deploy/tick-cron.sh ] && bash $APP_DIR/current/deploy/tick-cron.sh 2>>$APP_DIR/shared/storage/logs/cron.log
15 4 * * * $APP [ -f $APP_DIR/current/bin/backup.php ] && php $APP_DIR/current/bin/backup.php >/dev/null 2>>$APP_DIR/shared/storage/logs/cron.log
EOF
chmod 644 "/etc/cron.d/$APP"

say "Файрвол: SSH, HTTP, HTTPS"
ufw allow OpenSSH >/dev/null
ufw allow 'Nginx Full' >/dev/null
ufw --force enable >/dev/null
ufw status | head -8

if [[ -n "$DOMAIN" && -n "$EMAIL" ]]; then
  say "HTTPS для $DOMAIN"
  RESOLVED=$(getent ahostsv4 "$DOMAIN" | awk 'NR==1 {print $1}')
  if [[ "$RESOLVED" == "$PUBLIC_IP" ]]; then
    CERT_NAMES=(-d "$DOMAIN")
    if [[ "$(getent ahostsv4 "www.$DOMAIN" | awk 'NR==1 {print $1}')" == "$PUBLIC_IP" ]]; then
      CERT_NAMES+=(-d "www.$DOMAIN")
    else
      warn "www.$DOMAIN не указывает на сервер — сертификат только для $DOMAIN."
    fi
    certbot --nginx "${CERT_NAMES[@]}" --cert-name "$DOMAIN" --expand --non-interactive --agree-tos -m "$EMAIL" --redirect --keep-until-expiring
    # Сайт переехал с IP на домен: адрес и защищённые cookie в .env, WebSocket сверяет Origin с APP_URL.
    sed -i -E "s|^APP_URL=.*|APP_URL=https://$DOMAIN|; s|^AUTH_COOKIE_SECURE=.*|AUTH_COOKIE_SECURE=1|" "$ENV_FILE"
    systemctl restart "$APP-ws" 2>/dev/null || true
  else
    warn "Домен $DOMAIN указывает на '${RESOLVED:-никуда}', а сервер — $PUBLIC_IP."
    warn "Настройте DNS (A-запись) и запустите скрипт ещё раз с теми же параметрами — сертификат выпустится."
  fi
fi

say "Готово"
cat <<EOF
PHP $PHP_VERSION, пул: $FPM_CHILDREN процессов, сайт: http://$SERVER_NAME
Каталог: $APP_DIR (релизы в releases/, текущий — current, настройки — shared/.env)

Для секрета DEPLOY_KNOWN_HOSTS в GitHub скопируйте строку ниже целиком:
----------------------------------------------------------------
$PUBLIC_IP $(cut -d' ' -f1,2 /etc/ssh/ssh_host_ed25519_key.pub)
----------------------------------------------------------------
EOF
IPV6=$(ip -6 addr show scope global 2>/dev/null | awk '/inet6/ && !/deprecated/ {sub("/.*","",$2); print $2; exit}')
if [[ -n "$IPV6" ]]; then
  echo "IPv6 для AAAA-записей домена: $IPV6"
else
  warn "Глобального IPv6 на сервере нет — AAAA-записи не добавляйте (или включите IPv6 в панели хостера)."
fi
if [[ -z "$DEPLOY_KEY" ]] && ! [[ -s "$APP_DIR/.ssh/authorized_keys" ]]; then
  warn "Ключ деплоя не задан: перезапустите с --deploy-key \"ssh-ed25519 ...\""
fi
