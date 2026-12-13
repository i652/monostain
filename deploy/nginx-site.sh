#!/usr/bin/env bash
# Конфиг nginx Моностейна целиком из этого скрипта (certbot его не правит, поэтому повторная установка
# ничего не ломает). Установлен в /usr/local/sbin/monostain-nginx, вызывают install.sh и monostain-https.
#   - сертификата ещё нет: сайт на порту 80 по домену и по IP (default_server);
#   - сертификат есть: порт 80 уводит всё на https://домен, сайт обслуживает 443.
# В обоих случаях /.well-known/acme-challenge/ отдаётся из /var/www/letsencrypt (выпуск и продление).
set -euo pipefail
# shellcheck disable=SC1091
source /etc/monostain/https.env   # DOMAIN, PUBLIC_IP
SNIP=/etc/nginx/snippets/monostain-app.conf
VHOST=/etc/nginx/sites-available/monostain.conf
ACME=/var/www/letsencrypt
CERT="/etc/letsencrypt/live/${DOMAIN:-none}"
install -d -m 0755 "$ACME" /etc/nginx/snippets

cat > "$SNIP" <<'EOF'
# Общая часть сайта Моностейн (подключается в server-блоки monostain.conf).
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
EOF

ACME_LOC="  location ^~ /.well-known/acme-challenge/ {
    root $ACME;
    default_type text/plain;
  }"

{
  cat <<'EOF'
# Создано monostain-nginx (deploy/nginx-site.sh). Не правьте руками: перезапишется при установке.
map $http_upgrade $monostain_connection_upgrade {
  default upgrade;
  ''      close;
}
EOF
  if [[ -n "${DOMAIN:-}" && -f "$CERT/fullchain.pem" ]]; then
    SSL_OPTS=""
    [[ -f /etc/letsencrypt/options-ssl-nginx.conf ]] && SSL_OPTS="  include /etc/letsencrypt/options-ssl-nginx.conf;"
    [[ -f /etc/letsencrypt/ssl-dhparams.pem ]] && SSL_OPTS="$SSL_OPTS
  ssl_dhparam /etc/letsencrypt/ssl-dhparams.pem;"
    cat <<EOF

# Порт 80: всё — на https://$DOMAIN (кроме проверок Let's Encrypt).
server {
  listen 80 default_server;
  listen [::]:80 default_server;
  server_name _;
$ACME_LOC
  location / {
    return 301 https://$DOMAIN\$request_uri;
  }
}

server {
  listen 443 ssl default_server;
  listen [::]:443 ssl default_server;
  server_name $DOMAIN www.$DOMAIN;
  ssl_certificate $CERT/fullchain.pem;
  ssl_certificate_key $CERT/privkey.pem;
$SSL_OPTS
  # Один адрес сайта: WebSocket сверяет Origin с APP_URL, поэтому www и IP уводим на основной домен.
  if (\$host != $DOMAIN) {
    return 301 https://$DOMAIN\$request_uri;
  }
$ACME_LOC
  include $SNIP;
}
EOF
  else
    NAMES="${PUBLIC_IP:-_}"
    [[ -n "${DOMAIN:-}" ]] && NAMES="$DOMAIN www.$DOMAIN $NAMES"
    cat <<EOF

# Сертификата пока нет: сайт по http на любом адресе (сервер выделен под Моностейн).
server {
  listen 80 default_server;
  listen [::]:80 default_server;
  server_name $NAMES;
$( [[ -n "${DOMAIN:-}" ]] && printf '  if ($host = www.%s) {\n    return 301 http://%s$request_uri;\n  }' "$DOMAIN" "$DOMAIN" )
$ACME_LOC
  include $SNIP;
}
EOF
  fi
} > "$VHOST.new"
mv "$VHOST.new" "$VHOST"
ln -sfn "$VHOST" /etc/nginx/sites-enabled/monostain.conf
# Стандартная заглушка nginx тоже претендует на default_server — убираем её (сервер выделенный).
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl reload nginx 2>/dev/null || systemctl restart nginx
