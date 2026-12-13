# Архитектура игры

Коротко: сервер хранит всё состояние партии одним JSON-документом и сам применяет правила. Клиент присылает намерения («бросить», «купить», «пойти налево») и рисует то, что вернул сервер.

## Слои

| Слой | Файлы | Что делает |
|---|---|---|
| Правила | `src/Game/Engine.php` | Чистый движок без БД и времени «из воздуха»: `create()`, `apply()`, `tick()`, `view()`. Покрыт `tests/EngineTest.php`. |
| Поле | `src/Game/Board.php` | Формат поля-графа, нормализация клеток, проверка `validate()`, встроенные поля `classic()` и `crossroads()`. |
| Боты | `src/Game/Bot.php` | Решения бота по текущей фазе; вызывается из `Engine::tick()`. |
| Кубики | `src/Game/FairDice.php` | Честные кубики: commit–reveal (HMAC-SHA256 от зерна). |
| Сервис | `src/Services/GameService.php` | Транзакции, блокировка партии, сохранение состояния, лобби, приглашения, чат, поля. |
| Хранилище | `src/Repositories/GameRepository.php`, `schema.sql` | PostgreSQL. |
| HTTP | `src/App.php`, `src/AppRouteRegistration.php` | Страницы и JSON API. |
| Клиент | `public/assets/board-render.js`, `game.js`, `lobby.js`, `board-editor.js`, `game.css` | Отрисовка SVG-поля, комната, лобби, редактор. Без сборки и зависимостей. |

## Поле-граф

```
board = {
  cells: { pos: { type, name, price, rent[], group, house, tax, x, y } },
  links: { pos: [to, to2, ...] }   // первый выход — путь по умолчанию
}
```

- Типы клеток: `go`, `property`, `railroad`, `utility`, `chance`, `chest`, `tax`, `jail`, `go_to_jail`, `free`.
- `x`, `y` — координаты на сетке до 31×31; по ним рисуется поле и считается направление поворота.
- Развилка — клетка с двумя и более выходами. Слияние — клетка с несколькими входами.
- `Board::validate()`: не меньше 8 клеток, ровно один «Старт», есть «Тюрьма» при наличии «В тюрьму», нет двух клеток в одной точке, нет тупиков, каждая клетка достижима от старта и с неё можно вернуться к старту.
- В БД: клетки в `game_board_cells` (`rent_rules` = `{table, building_cost, tax}`, `extra_json` = `{x, y, group}`), связи в `game_board_links (board_template_id, from_position, to_position, ord)`.

## Состояние партии

`games.state` (JSONB) + `games.version` (растёт на каждом изменении) + `games.tick_at` (когда серверу пора действовать самому).

Главные поля: `board`, `rules`, `players[] {id, name, bot, color, cash, pos, from, jail, jail_cards, doubles, out, afk}`, `turn`, `round`, `phase`, `pending`, `dice`, `props {pos: {owner, houses, mortgaged}}`, `trades {id: {...}}`, `deadline`, `ends_at`, `winner`, `seed`, `seed_hash`, `log[]`.

`Engine::view()` убирает зерно и колоды (зерно раскрывается после конца партии), добавляет `me`, `now`, капитал игроков и список доступных действий `actions`.

### Фазы

```
roll → (branch)* → buy | auction | debt | act → act → следующий игрок … → finished
```

- `branch`: фишка стоит на развилке, в `pending.options` варианты `{to, dir: left|straight|right, land}`, где `land` — куда приведёт путь по умолчанию после поворота. Таймер `branch_seconds`, по истечении — первый выход.
- `buy`: свободная собственность; отказ запускает аукцион (если включён).
- `auction`: ставки от 10, шаг 10; закрывается, когда остался только лидер или никого.
- `debt`: не хватает денег; игрок продаёт дома, закладывает имущество, платит или объявляет банкротство.
- `act`: можно строить, закладывать, торговаться; `end_turn` (или повторный бросок за дубль).
- Лимит партии `duration_minutes` (необязательный): по истечении в конце хода побеждает самый богатый по капиталу.

### Таймеры и боты

`Engine::tick()` делает не больше одного действия за вызов с паузой не меньше секунды — чтобы клиенты успевали показать анимацию. Бот ходит сам; у человека по таймеру выполняется действие по умолчанию, три пропуска подряд — выбывание.

Отдельного демона нет (shared-хостинг): `GameService::poll()` при опросе видит `tick_at <= now()` и выполняет `tick` в транзакции с `SELECT … FOR UPDATE`. На VPS это можно заменить воркером или WebSocket-сервером без смены движка.

Чтобы партии шли и без открытых вкладок, cron раз в минуту запускает `bin/tick.php`: скрипт ~55 секунд раз в секунду делает шаг всем партиям с `tick_at <= now()` (`GameService::tickDueGames()`). Параллельные запуски безопасны: файловая блокировка плюс блокировка строки партии.

## API

Все ответы JSON. Авторизация — JWT в HttpOnly-cookie `stain_auth` (или `Authorization: Bearer`).

| Метод | Путь | Что делает |
|---|---|---|
| POST | `/api/v1/game` | Создать партию: `board_template_id, max_players, bots, turn_seconds, duration_minutes, start_cash, auction, is_public`. Если все места кроме создателя — боты, партия стартует сразу. |
| GET | `/api/v1/game/mine` | Партии игрока, в которые можно вернуться: `{id, status, board, my_turn}`. |
| POST | `/api/v1/game/quick` | Быстрая игра: свободный открытый стол или новая партия с тремя ботами (лимит 60 минут). |
| GET | `/api/v1/game/open` | Открытые столы. |
| POST | `/api/v1/game/join` | Войти по токену приглашения `{token}`. |
| POST | `/api/v1/game/{id}/join` · `start` · `leave` | Сесть за стол, начать (создатель), выйти до старта. |
| POST | `/api/v1/game/{id}/invites` | Ссылка-приглашение `{nickname?}` → `{url}`. |
| GET | `/api/v1/game/{id}/state?v=&chat=` | Опрос: `{changed:false}` или снимок `{version, status, state|lobby, chat[]}`. |
| POST | `/api/v1/game/{id}/commands` | Команда `{action, ...}` (см. ниже) → новый снимок. Ошибка правил → 422 с текстом. |
| POST | `/api/v1/game/{id}/chat` | Сообщение `{message, to_player_id?}`; мат заменяется звёздочками (`ChatFilter`). |
| POST | `/api/v1/boards`, `/api/v1/boards/{id}` | Сохранить поле из редактора (админ). Публикация невалидного поля запрещена. |
| POST | `/api/v1/boards/simulate` | Тест-прогон поля ботами без БД: длина партий и посещаемость клеток. |

Команды: `roll`, `pay_bail`, `use_jail_card`, `choose_path{to}`, `buy`, `decline`, `bid{amount}`, `pass`, `pay_debt`, `bankrupt`, `build{pos}`, `sell_house{pos}`, `mortgage{pos}`, `unmortgage{pos}`, `end_turn`, `trade_offer{to(player id), give[], get[], give_cash, get_cash}`, `trade_accept{id}`, `trade_decline{id}`, `trade_cancel{id}`, `resign`.

## Рейтинг

`users.rating` (старт 1000). При конце партии, где было не меньше двух людей, победитель «выигрывает» по Эло (K = 32) у каждого другого человека; боты не учитываются. Код — `GameService::applyRating()` и `eloPair()`.

## Боты-торговцы

`Bot::tradeMove()` в фазе действий: если боту не хватает ровно одной улицы группы, он предлагает владельцу обмен (встречная улица + доплата так, чтобы бот-партнёр счёл сделку выгодной). Одно открытое предложение, не чаще раза в два раунда, через два раунда без ответа отзывает. За людей по таймеру не торгует.

## Клиент

- `board-render.js` (`window.MSBoard`): рисует поле в SVG по координатам клеток; стрелки только там, где они несут смысл (развилки, слияния, дальние переходы); анимирует фишки по кратчайшему пути по связям; подсветка маршрутов с номерами шагов.
- `game.js`: опрос раз в секунду (реже в фоне), одна главная кнопка действия, карточка развилки с маршрутами (клавиши 1/2, пробел — главное действие), аукцион, долг, имущество, сделки, чат, правила с проверкой честности кубиков в браузере (SHA-256 зерна).
- `active-game.js`: плашка «Вернуться в партию» на страницах сайта.
- `lobby.js`: быстрая игра, открытые столы (обновление раз в 5 с), форма своей партии с превью полей.
- `board-editor.js`: инструменты «Путь», «Выбор», «Стереть», заготовка-кольцо, свойства клетки, порядок выходов (★ — путь по умолчанию), живая проверка, отмена (Ctrl+Z), черновик в `localStorage`, тест-прогон с тепловой картой.

## Локальный запуск без Docker

```bash
export DB_HOST=127.0.0.1 DB_PORT=5432 DB_NAME=ms DB_USER=postgres DB_PASS=... APP_ENV=dev
php bin/migrate.php && php bin/seed_admin.php admin@example.com StrongPass123!
php -S 127.0.0.1:8090 -t public bin/dev-router.php
php tests/run.php
```
