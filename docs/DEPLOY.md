# Деплой на VPS

Сервер: Ubuntu 24.04, `80.64.24.36` (Санкт-Петербург), домен `monostain.ru` (`www.monostain.ru` перенаправляется на него). Код выкладывается сам при каждом push в `main`: GitHub Actions прогоняет тесты, отправляет архив коммита на сервер по SSH, применяет миграции и переключает сайт на новую версию. Если после переключения сайт не отвечает, возвращается прошлая версия.

## Как устроено на сервере

Проект изолирован, чтобы рядом спокойно жил второй сайт:

| Что | Где |
|---|---|
| Системный пользователь | `monostain` (без пароля, вход только ключом деплоя) |
| Код | `/srv/monostain/releases/<коммит>`, текущая версия — симлинк `/srv/monostain/current`, хранятся 5 последних |
| Настройки | `/srv/monostain/shared/.env` (пароли сгенерированы на сервере, в git их нет) |
| Логи, копии базы, загрузки | `/srv/monostain/shared/storage/{logs,backups,media}` |
| PHP | последняя версия из `ppa:ondrej/php`, свой пул php-fpm `monostain` (сокет `/run/php/monostain-fpm.sock`, `open_basedir` только на `/srv/monostain`) |
| Nginx | `/etc/nginx/sites-available/monostain.conf`, логи `/var/log/nginx/monostain.*.log` |
| PostgreSQL 16 | база и роль `monostain`, доступ только с самого сервера |
| Cron | `/etc/cron.d/monostain`: `deploy/tick-cron.sh` раз в минуту (запускает `bin/tick.php` по числу долей `TICK_SHARDS`), `bin/backup.php` в 04:15 UTC (07:15 МСК) |
| WebSocket | сервис `monostain-ws` (`bin/ws.php`, 127.0.0.1:8091, в nginx — `/ws`; в `.env` — `WS_ENABLED=1`, `WS_PUBLIC_URL=/ws`). Сервер сверяет Origin с `APP_URL`: при смене домена поправьте `APP_URL` в `.env` и выполните `systemctl restart monostain-ws` |
| Web Push | ключи VAPID дописываются в `shared/.env` при первой выкладке и дальше не меняются (смена отписала бы все браузеры); рассылку делает тот же `tick.php` |
| Файрвол | ufw: открыты только SSH, 80 и 443 |

Пользователь `monostain` может через sudo только перезапустить свой пул php-fpm и свой WebSocket-сервис — больше ничего.

## Что сделать один раз (руками)

Пароли и приватные ключи никуда не пересылайте, в том числе в чат: они нужны только на вашем Mac, на сервере и в секретах GitHub.

### 1. Домен monostain.ru

Когда регистрация домена пройдёт, в панели регистратора (раздел DNS) добавьте две A-записи:

| Имя | Тип | Значение |
|---|---|---|
| `@` (сам `monostain.ru`) | A | `80.64.24.36` |
| `www` | A | `80.64.24.36` |
| `@` | AAAA | IPv6-адрес сервера из конца вывода `provision.sh` (строка «IPv6 для AAAA-записей») |
| `www` | AAAA | тот же IPv6-адрес |

Хостер выдал подсеть `2a0a:2b41:2:8762::/64`, а в AAAA нужен конкретный адрес сервера из неё — его печатает скрипт подготовки. Без AAAA сайт всё равно работает по IPv4; но не указывайте адрес наугад: Let's Encrypt проверяет домен в первую очередь по IPv6 и при неверном адресе не выдаст сертификат.

Обновление DNS занимает от минут до пары часов. Проверить можно на Mac: `dig +short monostain.ru` должен ответить `80.64.24.36`. Если домен ещё не готов, шаг 3 можно выполнить и без него: уберите `--domain` и `--email`, сайт откроется по `http://80.64.24.36`. Когда DNS заработает, запустите скрипт ещё раз уже с `--domain monostain.ru` — он выпустит сертификат HTTPS. Адрес сайта и защищённые cookie в `.env` скрипт тогда переключит на `https://monostain.ru` сам.

### 2. Ключ деплоя (на Mac, в Терминале)

```bash
ssh-keygen -t ed25519 -N "" -C github-deploy-monostain -f ~/.ssh/monostain_deploy
cat ~/.ssh/monostain_deploy.pub
```

Вторая команда покажет публичный ключ (`ssh-ed25519 AAAA… github-deploy-monostain`) — он понадобится в шаге 3. Файл без `.pub` — приватный, он пойдёт только в GitHub.

### 3. Подготовка сервера

Зайдите на сервер (пароль root — из письма хостера, кнопка «Сбросить и отправить на почту»):

```bash
ssh root@80.64.24.36
```

На сервере:

```bash
curl -fsSL https://raw.githubusercontent.com/i652/monostain/main/deploy/provision.sh -o provision.sh
bash provision.sh --domain monostain.ru --email ваша@почта.ru --deploy-key "ssh-ed25519 AAAA… github-deploy-monostain"
```

Без домена — просто уберите `--domain` и `--email`. Скрипт работает 3–5 минут. В конце он напечатает строку вида `80.64.24.36 ssh-ed25519 AAAA…` — скопируйте её для шага 4.

Если DNS ещё не обновился, скрипт предупредит — запустите ту же команду позже, сертификат выпустится. Повторный запуск ничего не ломает: база, пароли и `.env` остаются.

### 4. Секреты в GitHub

Откройте [Settings → Secrets and variables → Actions](https://github.com/i652/monostain/settings/secrets/actions) → **New repository secret** и создайте три секрета:

| Имя | Значение |
|---|---|
| `DEPLOY_HOST` | `80.64.24.36` |
| `DEPLOY_SSH_KEY` | содержимое приватного ключа: на Mac `pbcopy < ~/.ssh/monostain_deploy`, затем вставить в поле (вместе со строками `-----BEGIN…`/`-----END…`) |
| `DEPLOY_KNOWN_HOSTS` | строка из конца вывода `provision.sh` |

### 5. Первая выкладка

[Actions → «Тесты и деплой»](https://github.com/i652/monostain/actions/workflows/deploy.yml) → **Run workflow** → `main`. Дальше всё выкладывается само после каждого push в `main`.

### 6. Администратор

На сервере (под root), подставив свою почту и пароль:

```bash
sudo -u monostain php /srv/monostain/current/bin/seed_admin.php ваша@почта.ru 'НадёжныйПароль'
nano /srv/monostain/shared/.env   # ADMIN_EMAILS=ваша@почта.ru
```

`seed_admin.php` заодно создаёт встроенные поля. `.env` читается при каждом запросе, перезапуск не нужен.

### 6а. (Необязательно) вход через VK ID и Яндекс ID

1. VK ID: [id.vk.com/about/business](https://id.vk.com/about/business) → создать приложение «Веб», доверенный Redirect URL `https://monostain.ru/auth/oauth/vk/callback`, базовый домен `monostain.ru`. Скопировать ID приложения и защищённый ключ.
2. Яндекс ID: [oauth.yandex.ru](https://oauth.yandex.ru/client/new) → платформа «Веб-сервисы», Redirect URI `https://monostain.ru/auth/oauth/yandex/callback`, доступы «Доступ к логину, имени и фамилии» и «Доступ к адресу электронной почты». Скопировать ClientID и Client secret.
3. Дописать в `/srv/monostain/shared/.env`:

```
VKID_CLIENT_ID=...
VKID_CLIENT_SECRET=...
YANDEX_CLIENT_ID=...
YANDEX_CLIENT_SECRET=...
```

Кнопки «Войти через …» появятся сразу, перезапуск не нужен. Пока ключей нет, кнопки скрыты.

### 7. (Желательно) вход на сервер по ключу вместо пароля

На Mac: `ssh-copy-id root@80.64.24.36`. Когда вход без пароля заработает, на сервере в `/etc/ssh/sshd_config.d/10-nopassword.conf` впишите `PasswordAuthentication no` и выполните `systemctl reload ssh`.

## Каждый день

- **Выкладка** — push или merge в `main`. Ход выкладки — во вкладке Actions. Пока секреты не заданы, шаг выкладки пропускается с пометкой, тесты всё равно идут.
- **Откат** — проще всего `git revert` и push. Срочно, руками на сервере:
  ```bash
  ls -1t /srv/monostain/releases            # вторая строка — прошлая версия
  sudo -u monostain ln -sfn /srv/monostain/releases/<коммит> /srv/monostain/current
  systemctl reload 'php*-fpm'
  ```
  Миграции только добавляют, поэтому старый код работает с новой схемой.
- **Логи** — `/srv/monostain/shared/storage/logs/` (`app-*.log`, `php-error.log`, `cron.log`) и `/var/log/nginx/monostain.error.log`.
- **Здоровье** — `https://monostain.ru/api/v1/health`: 200 — всё хорошо, 503 — есть зависшие партии или молчит `bin/tick.php` (проверьте cron) либо `monostain-ws`. Удобно подключить к внешнему мониторингу (UptimeRobot и т. п.).
- **Состояние** — `https://monostain.ru/panel/status` (только администратор): игроки онлайн, партии, фоновые процессы, база, ошибки за час.
- **Нагрузка** — `php bin/loadtest.php 200 60` (на рабочей базе — только с `--force` и в тихое время; тестовые партии удаляются сами). Если партий с ботами больше ~250 одновременно, поставьте в `/srv/monostain/shared/.env` `TICK_SHARDS=2` — со следующей минуты cron сам запустит вторую долю, править cron не нужно.

## Резервные копии

Каждую ночь `bin/backup.php` кладёт `monostain-*.dump` в `/srv/monostain/shared/storage/backups` и хранит 14 дней. Копия на том же сервере не спасёт от его потери, поэтому:

1. включите автобэкапы диска во вкладке «Бекапы» в панели хостера;
2. время от времени забирайте копии себе: `scp 'root@80.64.24.36:/srv/monostain/shared/storage/backups/*.dump' ~/Backups/`.

Восстановление: `sudo -u monostain pg_restore --clean --if-exists -h 127.0.0.1 -U monostain -d monostain файл.dump` (пароль — `DB_PASS` из `.env`).

## Второй проект на этом же сервере

Повторите ту же схему под своим именем: отдельный пользователь, каталог `/srv/<имя>`, пул php-fpm со своим сокетом, свой vhost со своим доменом, своя база и роль. Общие только nginx, PostgreSQL и PHP. Порт 8091 занят WebSocket Моностейна.

## Файлы

- `deploy/provision.sh` — подготовка сервера (root, один раз и при изменениях инфраструктуры).
- `deploy/release.sh` — выкладка релиза (запускается из Actions от `monostain`).
- `.github/workflows/deploy.yml` — тесты и выкладка.
