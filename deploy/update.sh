#!/usr/bin/env bash
# Автообновление из GitHub. Запускается таймером monostain-update раз в 10 минут от пользователя monostain.
# Сверяет последний коммит ветки (REPO, BRANCH из shared/deploy.env) с текущим релизом; если есть новый —
# скачивает архив коммита и выкладывает его через deploy/release.sh (тесты → миграции → переключение → проверка).
# Коммит, на котором выкладка упала, помечается в shared/failed/ и больше не пробуется — ждём следующий.
set -euo pipefail

APP_DIR=/srv/monostain
LOG="$APP_DIR/shared/storage/logs/deploy.log"
# shellcheck disable=SC1091
source "$APP_DIR/shared/deploy.env"
REPO=${REPO:-i652/monostain}
BRANCH=${BRANCH:-main}

# Запуск из чужой папки (например, /root под sudo) ломает find и php: работаем из своей.
cd "$APP_DIR"
exec 9>"$APP_DIR/shared/update.lock"
flock -n 9 || exit 0

SHA=$(git ls-remote "https://github.com/$REPO.git" "refs/heads/$BRANCH" | cut -f1)
if ! [[ "$SHA" =~ ^[0-9a-f]{40}$ ]]; then
  echo "$(date -Is) не удалось узнать последний коммит $REPO@$BRANCH" | tee -a "$LOG" >&2
  exit 1
fi

CUR=""
if [[ -L "$APP_DIR/current" ]]; then CUR=$(basename "$(readlink -f "$APP_DIR/current")"); fi
[[ "$SHA" == "$CUR" ]] && exit 0
[[ -f "$APP_DIR/shared/failed/$SHA" ]] && exit 0

REL="$APP_DIR/releases/$SHA"
mkdir -p "$APP_DIR/shared/failed"
{
  echo "=== $(date -Is) выкладка $SHA (было: ${CUR:-нет})"
  rm -rf -- "$REL"
  mkdir -p "$REL"
  if curl -fsSL --retry 3 "https://codeload.github.com/$REPO/tar.gz/$SHA" | tar -xz --strip-components=1 -C "$REL" \
    && bash "$REL/deploy/release.sh" "$SHA"; then
    echo "=== $(date -Is) успешно: $SHA"
  else
    echo "=== $(date -Is) ошибка: коммит $SHA пропущен, сайт остался на ${CUR:-прежней версии}"
    touch "$APP_DIR/shared/failed/$SHA"
    if [[ "$(readlink -f "$APP_DIR/current" 2>/dev/null)" != "$REL" ]]; then rm -rf -- "$REL"; fi
    exit 1
  fi
} 2>&1 | tee -a "$LOG"
