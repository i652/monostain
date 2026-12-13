#!/usr/bin/env bash
# Запускается cron раз в минуту: столько процессов bin/tick.php, сколько долей в TICK_SHARDS (.env).
# Каждая доля держит свой lock-файл, поэтому наложение запусков безопасно.
set -uo pipefail
APP_DIR=/srv/monostain
cd "$APP_DIR" || exit 1
SHARDS=$(grep -E '^TICK_SHARDS=' "$APP_DIR/shared/.env" 2>/dev/null | tail -1 | cut -d= -f2 | tr -dc '0-9')
SHARDS=${SHARDS:-1}
PHP_BIN=$(grep -E '^PHP_BIN=' "$APP_DIR/shared/deploy.env" 2>/dev/null | cut -d= -f2)
PHP_BIN=${PHP_BIN:-php}
(( SHARDS < 1 )) && SHARDS=1
(( SHARDS > 16 )) && SHARDS=16
for (( i = 0; i < SHARDS; i++ )); do
  "$PHP_BIN" "$APP_DIR/current/bin/tick.php" 55 "$i" >/dev/null &
done
wait
