#!/usr/bin/env bash
# Выпуск сертификата HTTPS, как только DNS домена указывает на сервер. Запускается таймером
# monostain-https каждые 5 минут от root (установлен в /usr/local/sbin/monostain-https).
# Когда сертификат уже стоит и сайт переключён на https, ничего не делает. Продление — штатный таймер certbot.
set -uo pipefail
# shellcheck disable=SC1091
source /etc/monostain/https.env   # DOMAIN, EMAIL, PUBLIC_IP, ENV_FILE
[[ -n "${DOMAIN:-}" ]] || exit 0
VHOST=/etc/nginx/sites-available/monostain.conf

switch_to_https() {
  # Конфиг nginx пишет только monostain-nginx; certbot его не трогает.
  /usr/local/sbin/monostain-nginx
  # WebSocket сверяет Origin с APP_URL, cookie только по https.
  if ! grep -q "^APP_URL=https://$DOMAIN$" "$ENV_FILE"; then
    sed -i -E "s|^APP_URL=.*|APP_URL=https://$DOMAIN|; s|^AUTH_COOKIE_SECURE=.*|AUTH_COOKIE_SECURE=1|" "$ENV_FILE"
    systemctl restart monostain-ws 2>/dev/null || true
  fi
  echo "HTTPS включён: https://$DOMAIN"
}

# Сертификат, выпущенный раньше плагином nginx, продлеваем через webroot: плагин при продлении
# переписал бы наш конфиг nginx.
fix_renewal() {
  local f="/etc/letsencrypt/renewal/$DOMAIN.conf"
  [[ -f "$f" ]] || return 0
  grep -q '^authenticator = webroot' "$f" && return 0
  sed -i -E '/^installer = /d; s|^authenticator = .*|authenticator = webroot\nwebroot_path = /var/www/letsencrypt,\nrenew_hook = systemctl reload nginx|' "$f"
  printf '\n[[webroot_map]]\n%s = /var/www/letsencrypt\nwww.%s = /var/www/letsencrypt\n' "$DOMAIN" "$DOMAIN" >> "$f"
  echo "Продление сертификата переведено на webroot"
}

if [[ -f "/etc/letsencrypt/live/$DOMAIN/fullchain.pem" ]]; then
  fix_renewal
  if grep -q ssl_certificate "$VHOST" && grep -q "^APP_URL=https://$DOMAIN$" "$ENV_FILE"; then
    exit 0
  fi
  switch_to_https
  exit 0
fi

A=$(getent ahostsv4 "$DOMAIN" | awk 'NR==1 {print $1}')
if [[ "$A" != "$PUBLIC_IP" ]]; then
  echo "DNS: $DOMAIN → ${A:-нет записи}, ждём $PUBLIC_IP"
  exit 0
fi
# Если есть AAAA-запись не на этот сервер, Let's Encrypt проверит по IPv6 и не выдаст сертификат.
AAAA=$(getent ahostsv6 "$DOMAIN" | awk '{print $1}' | grep -v '^::ffff:' | head -1)
if [[ -n "$AAAA" ]] && ! ip -6 addr show scope global | grep -qw "inet6 $AAAA"; then
  echo "DNS: AAAA-запись $DOMAIN → $AAAA не принадлежит серверу. Исправьте или удалите её у регистратора."
  exit 0
fi

NAMES=(-d "$DOMAIN")
if [[ "$(getent ahostsv4 "www.$DOMAIN" | awk 'NR==1 {print $1}')" == "$PUBLIC_IP" ]]; then
  NAMES+=(-d "www.$DOMAIN")
fi
EMAIL_ARGS=(--register-unsafely-without-email)
if [[ -n "${EMAIL:-}" ]]; then EMAIL_ARGS=(-m "$EMAIL"); fi

if certbot certonly --webroot -w /var/www/letsencrypt "${NAMES[@]}" --cert-name "$DOMAIN" --expand \
  --non-interactive --agree-tos "${EMAIL_ARGS[@]}" --keep-until-expiring \
  --deploy-hook "systemctl reload nginx"; then
  switch_to_https
else
  echo "certbot не смог выпустить сертификат, повторю через 5 минут" >&2
  exit 1
fi
