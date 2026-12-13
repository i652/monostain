#!/usr/bin/env bash
# Выпуск сертификата HTTPS, как только DNS домена указывает на сервер. Запускается таймером
# monostain-https каждые 5 минут от root (установлен в /usr/local/sbin/monostain-https).
# Когда сертификат уже стоит и сайт переключён на https, ничего не делает. Продление — штатный таймер certbot.
set -uo pipefail
# shellcheck disable=SC1091
source /etc/monostain/https.env   # DOMAIN, EMAIL, PUBLIC_IP, ENV_FILE
[[ -n "${DOMAIN:-}" ]] || exit 0
VHOST=/etc/nginx/sites-available/monostain.conf

if [[ -d "/etc/letsencrypt/live/$DOMAIN" ]] && grep -q ssl_certificate "$VHOST" \
  && grep -q "^APP_URL=https://$DOMAIN$" "$ENV_FILE"; then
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

if certbot --nginx "${NAMES[@]}" --cert-name "$DOMAIN" --expand --non-interactive --agree-tos \
  "${EMAIL_ARGS[@]}" --redirect --keep-until-expiring; then
  # WebSocket сверяет Origin с APP_URL, cookie только по https.
  sed -i -E "s|^APP_URL=.*|APP_URL=https://$DOMAIN|; s|^AUTH_COOKIE_SECURE=.*|AUTH_COOKIE_SECURE=1|" "$ENV_FILE"
  systemctl restart monostain-ws 2>/dev/null || true
  echo "HTTPS включён: https://$DOMAIN"
else
  echo "certbot не смог выпустить сертификат, повторю через 5 минут" >&2
  exit 1
fi
