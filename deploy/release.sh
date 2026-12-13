#!/usr/bin/env bash
# Выкладка релиза на сервере. Запускает deploy/update.sh (от пользователя monostain),
# после того как распаковал код в /srv/monostain/releases/<sha>:
#   bash /srv/monostain/releases/<sha>/deploy/release.sh <sha>
# Шаги: тесты → общие .env и storage → миграции → переключение current → reload php-fpm и WebSocket → проверка → чистка.
# Если сайт после переключения не отвечает, current возвращается на прошлый релиз.
set -euo pipefail

APP_DIR=/srv/monostain
KEEP=5
SHA="${1:?нужен sha релиза}"
REL="$APP_DIR/releases/$SHA"
[[ -d "$REL" ]] || { echo "Нет каталога $REL" >&2; exit 1; }
cd "$REL"
# shellcheck disable=SC1091
source "$APP_DIR/shared/deploy.env"
PHP_BIN=${PHP_BIN:-php}

echo "==> Релиз $SHA"
if [[ -f "$REL/tests/run.php" ]]; then
  echo "==> Тесты"
  (cd "$REL" && "$PHP_BIN" tests/run.php) | tail -1
fi
ln -sfn "$APP_DIR/shared/.env" "$REL/.env"
rm -rf "$REL/storage"
ln -sfn "$APP_DIR/shared/storage" "$REL/storage"

echo "==> Проверка синтаксиса PHP"
find "$REL/src" "$REL/bin" "$REL/public" -name '*.php' -print0 | xargs -0 -n1 -P4 "$PHP_BIN" -l >/dev/null

# Ключи Web Push создаются один раз на сервер: новые ключи отписали бы все браузеры.
if [[ -f "$REL/bin/vapid.php" ]] && ! grep -qE '^VAPID_PUBLIC_KEY=.+' "$APP_DIR/shared/.env"; then
  echo "==> Ключи VAPID для Web Push"
  "$PHP_BIN" "$REL/bin/vapid.php" >> "$APP_DIR/shared/.env"
fi

echo "==> Миграции"
"$PHP_BIN" "$REL/bin/migrate.php"

PREV=""
if [[ -L "$APP_DIR/current" ]]; then PREV=$(readlink -f "$APP_DIR/current"); fi

switch_to() {
  ln -sfn "$1" "$APP_DIR/current.tmp"
  mv -Tf "$APP_DIR/current.tmp" "$APP_DIR/current"
  sudo -n /usr/bin/systemctl reload "$FPM_SERVICE"
  if [[ -f "$APP_DIR/current/bin/ws.php" ]]; then
    sudo -n /usr/bin/systemctl restart monostain-ws
  fi
}

echo "==> Переключение current"
switch_to "$REL"

echo "==> Проверка /api/v1/health"
APP_URL=$(grep -E '^APP_URL=' "$APP_DIR/shared/.env" | cut -d= -f2-)
SCHEME=${APP_URL%%://*}
PORT=80; [[ "$SCHEME" == https ]] && PORT=443
CODE=000
for _ in 1 2 3 4 5 6; do
  sleep 2
  CODE=$(curl -sk -o /dev/null -w '%{http_code}' --resolve "$SERVER_NAME:$PORT:127.0.0.1" \
    "$SCHEME://$SERVER_NAME/api/v1/health" || true)
  # Запасной путь: по http на localhost (если https ещё не настроен или адрес в .env устарел).
  if ! [[ "$CODE" =~ ^(200|503)$ ]]; then
    CODE2=$(curl -s -o /dev/null -w '%{http_code}' -H "Host: $SERVER_NAME" http://127.0.0.1/api/v1/health || true)
    [[ "$CODE2" =~ ^(200|503)$ ]] && CODE=$CODE2
  fi
  # 503 — база жива, но есть зависшие партии (обычно не работает cron): сам код при этом исправен.
  [[ "$CODE" =~ ^(200|503)$ ]] && break
done
echo "health: $CODE"
if ! [[ "$CODE" =~ ^(200|503)$ ]]; then
  if [[ -n "$PREV" && "$PREV" != "$REL" ]]; then
    echo "Сайт не отвечает, возвращаю $PREV" >&2
    switch_to "$PREV"
  fi
  exit 1
fi

echo "==> Чистка: оставляю $KEEP последних релизов"
cd "$APP_DIR/releases"
CUR=$(basename "$(readlink -f "$APP_DIR/current")")
ls -1t | { grep -vx "$CUR" || true; } | tail -n +"$KEEP" | xargs -r rm -rf
echo "==> Готово: $SHA"
