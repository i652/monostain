# Архитектура игры

Коротко: сервер хранит всё состояние партии одним JSON-документом и сам применяет правила. Клиент присылает намерения («бросить», «купить», «пойти налево») и рисует то, что вернул сервер.

## Слои

| Слой | Файлы | Что делает |
|---|---|---|
| Правила | `src/Game/Engine.php` | Чистый движок без БД и времени «из воздуха»: `create()`, `apply()`, `tick()`, `view()`. Покрыт `tests/EngineTest.php`. |
| Поле | `src/Game/Board.php` | Формат поля-графа, нормализация клеток, проверка `validate()`, встроенные поля `classic()` и `crossroads()` (своя раскладка, `BUILTIN_VERSION` — при смене `bin/migrate.php` перезаписывает их в базе). Колоды «Сюрприз» (`chance`) и «Фонд» (`chest`) — `Engine::deck()`. |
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
- `Board::routeErrors()` (правила маршрута, решение владельца): основной путь по первым выходам идёт по часовой стрелке (знак площади многоугольника, ось y вниз), нет петель в обход «Старта» (граф без старта — без циклов), самый короткий круг через «Старт» не короче половины основного. `Board::publishErrors()` = `validate()` + `routeErrors()`: проверяется при сохранении с публикацией/отправкой на проверку, при одобрении поля и во флаге `valid` списка полей (лобби показывает только такие поля). `Engine::create()` требует только `validate()`, поэтому старые поля и начатые партии доигрываются. Редактор повторяет правила в `board-editor.js` (`routeErrors`).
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
- `act`: можно строить, закладывать, торговаться; `end_turn` (или повторный бросок за дубль). Если живому игроку решать нечего (не на что строить и нечего выкупить из залога), `toPhase('act')` ставит `auto_end` и короткий таймер (`Engine::AUTO_END_SECONDS` = 4 с, после карточки `AUTO_END_CARD_SECONDS` = 7 с); по нему `tick()` завершает ход без пометки «пропуск». Команда `hold` («Не спешить») снимает `auto_end` и возвращает обычный таймер.
- `last_card`: последняя вытянутая карточка (`n`, `player`, `round`, `deck`, `deck_name`, `text`, `delta` — изменение денег по игрокам, `debt` — если не хватило наличных); клиент показывает её в блоке хода до конца хода.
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
| GET | `/api/v1/shop` | Витрина: предметы, надетое, подписка, сезон, заказы. |
| POST | `/api/v1/shop/orders` · GET `/api/v1/shop/orders/{id}` | Создать заказ / статус заказа. |
| POST | `/api/v1/shop/equip` | Надеть предмет `{code}`. |
| POST | `/api/v1/payments/webhook/{provider}` | Вебхук платёжного провайдера (без JWT, подпись `X-Signature`). |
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

Команды: `roll`, `pay_bail`, `use_jail_card`, `choose_path{to}`, `buy`, `decline`, `bid{amount}`, `pass`, `pay_debt`, `bankrupt`, `build{pos}`, `sell_house{pos}`, `mortgage{pos}`, `unmortgage{pos}`, `end_turn`, `hold`, `trade_offer{to(player id), give[], get[], give_cash, get_cash}`, `trade_accept{id}`, `trade_decline{id}`, `trade_cancel{id}`, `resign`.

## Рейтинг

`users.rating` (старт 1000). Меняется только в рейтинговых партиях (`games.settings.ranked`, их создаёт очередь): победитель (или вся команда) «выигрывает» по Эло (K = 32) у каждого другого человека. Код — `GameService::applyRating()` и `eloPair()`; каждое изменение — строка `rating_events` (лидеры недели, «+N» в снимке `rating` законченной партии).

Очередь: `match_queue` (одна строка на игрока, `game_id` заполняется при подборе и удаляется, когда игрок забрал партию). `MatchService::status()` при каждом опросе вызывает `match(mode)`: транзакция, `pg_advisory_xact_lock(hashtext('match:'||mode))`, удаление устаревших, `pickGroups()` по строкам `FOR UPDATE`, `GameService::createRankedGame()` (создать, посадить, `startLocked()`). Лиги — `MatchService::LEAGUES` / `league()`.

## Модерация

`ModerationService` + `ModerationRepository`. Жалоба `POST /api/v1/reports {game_id, player_id, reason, comment}` (только участник на живого соперника). Решение `POST /api/v1/moderation/reports/{id} {decision, note}` закрывает разом все открытые жалобы на игрока по этой партии и при наказании создаёт `sanctions`. Апелляция `POST /api/v1/moderation/sanctions/{id}/appeal {text}`, ответ `…/appeal-decision {accept, answer}` (accept → `revoked_at`). Проверки: `GameService::assertCanPlay()` в `createGame`/`joinOpen`/`MatchService::join`, `assertCanChat()` в `postChat`. Сроки показываются по Москве.

## Боты-торговцы

`Bot::tradeMove()` в фазе действий: если боту не хватает ровно одной улицы группы, он предлагает владельцу обмен (встречная улица + доплата так, чтобы бот-партнёр счёл сделку выгодной). Одно открытое предложение, не чаще раза в два раунда, через два раунда без ответа отзывает. За людей по таймеру не торгует.

## Магазин и платежи

Всё, что продаётся, — оформление: фишки (знак на фишке), кубики, темы поля (видит только владелец), рамки профиля, подписка «Моностейн+» (30 дней: эксклюзивная косметика и двойной опыт сезона) и пропуск сезона (платная дорожка наград). На правила и исход партии ничего не влияет.

- Каталог и цены — `src/Shop/Catalog.php` (копейки). Клиент присылает только код предмета.
- «Предложения недели» — `Catalog::weeklyOffers()` (по `WEEKLY_PICK` предметов каждого вида, по кругу, смена в понедельник 00:00 по Москве) и `Catalog::priceNow()` (скидка `WEEKLY_DISCOUNT`, рубли на 9). Витрина отдаёт `offers {resets_at, codes}`, у предметов — `source` (shop|default|plus|reward), `offer`, `discount`, `price_full_text`; у сезона — `next_reward`.
- `src/Services/ShopService.php`, таблицы `shop_orders`, `payment_events`, `ledger_entries`, `user_items`, `season_progress`, поля `users.equipped`, `users.plus_until`.
- Цепочка: `POST /api/v1/shop/orders {item_code, idempotency_key}` → заказ `pending` → страница провайдера → вебхук `POST /api/v1/payments/webhook/{provider}` с заголовком `X-Signature` (HMAC-SHA256 тела) → в одной транзакции: проверка подписи, дедупликация по `event_id`, блокировка заказа, сверка суммы и валюты, статус `paid`, записи `payment` и `grant` в журнал, начисление.
- Эмулятор (`PAYMENTS_MODE=emulator`): страница `/pay/emulator/{order}` — карта или СБП, тестовые карты и шаг 3-D Secure; исход решает чистый `Shop\PaymentEmulator::outcome()`, затем `ShopService::emulatorComplete` формирует подписанный вебхук (`payment.succeeded|failed|cancelled` с `method`, `reason`) и прогоняет его тем же `handleWebhook`, что и настоящий.
- Чеки: `shop_receipts (order_id, kind income|income_return, payload)` пишутся в обработчике вебхука (`buildReceipt`: продавец-ИП из `Legal`, «Без НДС», «Услуга», «Полный расчёт»); страница `/shop/receipt/{id}/{kind}` — владельцу заказа и админу.
- Возврат: `Shop\Refunds::quote()` (чистые правила) → `POST /api/v1/shop/orders/{id}/refund` ставит `refund_status=requested`; админ в `/panel/payments` → `decideRefund`: отказ — `declined` с комментарием, согласие — вебхук `refund.succeeded` → `applyRefund` (заказ `refunded`, запись журнала, чек возврата, `revokeItem` / `shortenPlus` / `revokePass`). Для ЮKassa заменить только «страницу оплаты» и отправку возврата.
- Защиты: цена только с сервера; повтор вебхука — `duplicate`; сумма не совпала — заказ `failed`; заказ виден только владельцу; надеть можно только доступный предмет, а при старте партии оформление ещё раз сверяется с владением.
- Сезон: опыт за законченные партии (40, +60 за победу, +20 за игру с людьми, ×2 с подпиской), уровень каждые 200 опыта, награды по уровням — бесплатные и за пропуск.

## Версии правил

`Engine::MODES[mode] = {title, desc, preset, fixed}`. `normalizeRules()` накладывает preset под значения создателя и fixed поверх: `build` (можно ли строить), `buy_direct` (false — сразу аукцион при попадании на свободную клетку), `deal_props` (раздача улиц на старте через `dealProperties()` с детерминированным ГСЧ партии), `max_rounds` (проверка в `endTurn` после смены хода → `finishByCapital`), `rent_scale` (`classic` | `group`). Флаги версий: `loans` (команды `loan`/`repay`, `players[i].loan`, проценты в `stepTo` на «Старте», `netWorth` вычитает долг), `jail` = false (`sendToJail` берёт штраф до 100), `speed_die` (третий кубик `(nextDie()-1)%3+1` в `dice[2]`). Командная версия (`teams`): `players[i].team = i % 2`, `allies()`, `ownsGroup()` считает улицы союзника, `land()` не берёт аренду с союзника, команда `gift {to: id игрока, amount}`, конец — когда в игре остаётся одна команда (`winner_team`), `GameService::isWinner()` для рейтинга и опыта. Читать через `rule()`, чтобы старые состояния без ключей работали как классика. Клиент прячет кнопки стройки при `rules.build === false` и показывает таблицу аренды «Рантье».

## Эффекты на поле и происшествия

- Запись журнала может нести `x` — данные для анимации: `pos` (клетка), `pi` (игрок), `to` (второй игрок), `n` (сумма), плюс признаки (`h` — этаж постройки, `sold`, `bid`, `on`, `free`, `deck`, `cells`, `code`). Клиент `public/assets/board-fx.js` (стили `fx.css`) проигрывает эффект по свежим записям; слой `g.ms-fx` поверх фишек создаёт `board-render.js`.
- Происшествия: `Engine::INCIDENTS`, `incidentRoll($seed, $round)`; результат пишется в `state.incidents[] = {round, code}`, запись журнала `k = incident`. Временные правила: `festival {group, round}`, `taxfree = round`, `closed {type, round}`. `hold_until` — пауза ботов на представление. `/api/v1/game/{id}/dice` отдаёт `incidents` для проверки в `dice-check.js`.

## Проверка кубиков

`GameService::persist` добавляет в событие `engine` поле `dice_rec = Engine::diceRecord($state, $engine->rollNoAtStart())` — номер последнего броска и значения, если в этом шаге бросали. `GameRepository::listDiceRecords` отдаёт их по порядку (старые события с `frame` тоже читаются). `public/assets/dice-check.js` повторяет `FairDice::die`: HMAC-SHA256(key = seed, msg = "n:0:attempt"), первые 4 байта big-endian, отбрасывание ≥ floor(2^32−1 / 6)·6; третий кубик «Скорости» = (d−1) mod 3 + 1.

## Задания сезона

`Catalog::QUESTS_DAILY/QUESTS_WEEKLY` и `Catalog::activeQuests()` (период `d:YYYY-MM-DD` / `w:YYYY-Www` по Москве, выбор ежедневных — сортировка по md5 дня, игрока и кода). `Engine::stat()` пишет счётчики в `players[i].stats`; `GameService::awardSeasonXp` при завершении партии передаёт их в `ShopService::progressQuests`, который увеличивает `quest_progress` (с потолком на цели) и один раз начисляет опыт.

## Серия входов

`ShopService::streakView()` / `claimStreak()`, `ShopRepository::claimStreakDay()` (upsert с `WHERE last_day < today` — повторная отметка не проходит даже при гонке). Награда `streakXp(day)` по `Catalog::STREAK_XP`, день — `Catalog::QUEST_TZ`.

## WebSocket

`bin/ws.php` слушает `WS_HOST:WS_PORT`, держит `LISTEN ms_game` и рассылает `{"t":"game","id":…}` подписчикам партии. `GameRepository::notifyGame()` вызывается из `saveGameState`, `setGameStatus`, `bumpVersion`, `createChatMessage`. Ходы ботов и таймеры по-прежнему делает `bin/tick.php`; их сохранение тоже даёт сигнал. Клиент включает сокет по `<meta name="ms-ws">`.

## Итоги партии

`Engine::recordHistory()` вызывается при создании, на каждом новом круге (`advanceTurn`) и в `finish`; точка — `{r: круг, w: [капитал по игрокам]}`. Аренда копится в `income[владелец][клетка]`, рекорд — `top_rent`. `Engine::view` отдаёт эти поля только для законченной партии. Окно рисует `game.js` (`openSummary`).

## Турниры

`TournamentService` (+ `TournamentRepository`, таблицы `tournaments`, `tournament_players`, `tournament_games`). Чистые функции: `seat()` (рассадка), `advancing()`, `weeklySlots()`. `bin/tick.php` вызывает `ensureWeekly()` при запуске и `process()` каждую секунду: под `SELECT … FOR UPDATE` турнир стартует (`GameService::createTournamentGame`, `settings.tournament`) или, когда все партии круга закончены, ранжирует столы через `Engine::placings` и открывает следующий круг либо подводит итоги (`ShopService::awardTournament`).

## Клубы

`ClubService` + `ClubRepository` (таблицы `clubs`, `club_members` — PK по `user_id`, то есть один клуб на игрока, `club_requests`). API: `POST /api/v1/clubs` (создать), `/api/v1/clubs/leave`, `/api/v1/clubs/{id}/(join|cancel|update|kick|role|request|delete)`. Тег за столом: `GameService::setClubTags()` добавляет `skin.club` при старте партии (Engine пропускает этот ключ в состояние).

## Быстрые реакции

`POST /api/v1/game/{id}/react {code}` → `GameService::postReaction` (список `REACTIONS`, пауза `REACTION_PAUSE`). Запись — строка чата `kind='react'`; `visibleChat` отдаёт `kind`, клиент показывает всплывающий эмодзи (`S.pops`) и не считает реакцию непрочитанным сообщением.

## События недели

`WeeklyEvent::current()` выбирает событие по номеру недели (МСК). `createGame` с `event: true` строит правила через `WeeklyEvent::rules()` → `Engine::normalizeRules(['mode'=>'classic','event'=>код])`; поправка применяется после `fixed` версии правил, поэтому переживает повторную нормализацию. `settings.event` хранит код, неделю и название; `awardSeasonXp` добавляет бонус при `round >= MIN_ROUNDS`.

## Достижения

`Achievements::forGame($state, $pi, $ctx)` — чистая проверка; `GameService::awardSeasonXp` вызывает её для каждого человека и `grantAchievements` (таблица `user_achievements`, PK user+code, опыт только за новое). Турнир выдаёт `champion` из `TournamentService::awardPrizes`. Снимок законченной партии несёт `achievements` — новые для зрителя-участника.

## Приглашения

`ReferralService` + `ReferralRepository` (`users.ref_code`, таблица `referrals`, PK по новичку). `App::attachReferral` вызывается в обоих путях регистрации; `GameService::awardSeasonXp` вызывает `checkReward` для каждого человека в конце партии.

## Состояние и нагрузка

`StatusService::snapshot()` — метрики для `/panel/status` и `GET /api/v1/admin/status`; `StatusService::beat()` — пульс в `app_heartbeats` из `bin/tick.php` и `bin/ws.php`; `Log::recentErrors()` читает хвост журнала. `GameRepository::listDueGameIds($limit, $shard, $shards)` делит партии по `hashtext(id) % N`.

## Сезоны

`Catalog::season()` — текущий сезон по дате; `Catalog::SEASONS[code]` — даты, уровни, пропуск и награды. `ShopService::ownedSet` берёт награды всех сезонов из `season_progress` (`ShopRepository::seasonsOf`), `seasonView` отдаёт текущий сезон и `archive`. Новый сезон — новая запись в `SEASONS` и предметы в `items()`; миграции не нужны.

## Праздники

`Holiday::LIST[code] = {title, desc, starts, ends, rules, track: {партий => предмет}}`. Идущий праздник заменяет событие недели (`WeeklyEvent::current()` с `holiday: true`), партия создаётся тем же `event: true`, `settings.event.holiday` отмечает её. После партии от `WeeklyEvent::MIN_ROUNDS` кругов `GameService` вызывает `ShopService::progressHoliday()` — счётчик в `holiday_progress` и выдача предметов дорожки (`source = 'holiday'`). Лобби получает `event.progress` (`holidayView`) и `upcoming` для анонса.

## Языки

Исходный язык — русский. `src/I18n.php` выбирает язык (cookie `ms_lang` → Accept-Language → ru) и переводит по словарю `lang/en.php`, где ключ — русская строка-шаблон с метками `{x}`. PHP: `__('Ход {n}', ['n' => 3])`, в шаблонах `__h()` (с экранированием). Клиент: `layout.php` встраивает словарь в `<script id="ms-i18n">` (только для en), `public/assets/i18n.js` даёт `T(s, params)` и `TP(n, one, few, many)`; строковые параметры тоже ищутся в словаре (названия клеток). Ответы API и JSON в шаблонах проходят через `I18n::tree()`: строка длиной от 3 символов, целиком совпавшая с ключом, заменяется (кроме ключей `f`, `a`, `m`, `text`, `nickname`, `about`). Журнал движка: `log($kind, $template, $params)` хранит `m` (готовый русский текст), `f` и `a` — клиент показывает `T(f, a)`. Новая строка интерфейса = обёртка в `__()`/`T()` + перевод в `lang/en.php`; `tests/I18nTest.php` проверяет шаблоны журнала и метки.

## Тематические поля

`BoardThemes::THEMES[код]` — название, имена колод, названия клеток по позициям и колоды `chance`/`chest` (те же виды карточек, что у обычных). `Board::themed()` берёт форму темы (`layout` + `transform`) из `Board::LAYOUTS`, накладывает названия и пишет `board.theme`.

Формы полей. Все тематические поля — те же 57 клеток «Города с развилками» (типы, цены, группы по позициям), но своё кольцо и свои дорожки внутри: `corner` (уголок «Г»), `tee` (буква «Т»), `zigzag`, `bridge` («Н» из двух аллей с перемычкой) и их повороты (`transform` r90 / r180 / r270; зеркал нет — они развернули бы ход против часовой). Раскладка задаётся ходами `L/R/U/D` от старта: `ring` — 40 ходов по кольцу, `chains` — дорожки `[откуда, ходы, клетки, куда]`; первый выход развилки — путь по умолчанию. `tests/BoardThemeTest.php` проверяет: связи только между соседними клетками, нет перекрёстка «+» (у клетки не больше трёх связанных соседей), три развилки, самый короткий круг через «Старт» не короче 20 клеток, все поля разной формы. Сам «Город с развилками» остаётся с перекрёстком «+». При смене раскладок поднимать `Board::BUILTIN_VERSION`: `bin/migrate.php` перепишет встроенные поля, а начатые партии доигрываются на своей копии поля. Шаблон поля хранит код в `game_board_templates.theme`; `GameService::loadBoard()` добавляет `theme` и `art` (если есть `public/assets/boards/{код}.svg|webp|png`). Иллюстрацию SVG `board-render.js` не кладёт под клетки целиком: разбирает её на рисунки (группы верхнего уровня с `transform`), ищет пустые места сетки (`artSpots`: прямоугольники без клеток со стороной от 2 клеток, от крупных к мелким) и ставит крупные рисунки в крупные места на подложке цвета фона иллюстрации. Рисунок, которому не хватило места, не показывается. Растровая картинка (webp/png) по-прежнему лежит во внутренней области под клетками. Движок выбирает колоду по `board.theme` и остаётся без БД.

## Вход через VK ID и Яндекс ID

`OAuthService` (провайдеры включаются переменными `VKID_CLIENT_ID`, `YANDEX_CLIENT_ID` и их `*_SECRET`). `/auth/oauth/{vk|yandex}` ставит подписанную HMAC cookie `ms_oauth` (provider, state, PKCE verifier, `back`, id для привязки, срок 10 минут) и уводит к провайдеру; `/callback` сверяет state, меняет code на токен, читает профиль и находит или создаёт пользователя через `user_identities(provider, subject)`. Почта не используется для слияния: занятая или пустая заменяется на `{provider}-{id}@oauth.monostain.invalid`. Переход по `back` — только на свой путь (`safeBack`). HTTP-транспорт подменяется в тестах (`tests/OAuthTest.php`, SQLite в памяти).

Гость по `/game/{id}?invite=…` получает `invite_landing.php` (превью стола, og-теги, формы входа со скрытым `back`); после входа `renderGameRoom` сажает его за стол по приглашению. Картинка ссылок — `public/assets/og.png` из `bin/og_image.php`.

## Аналитика

`src/Services/AnalyticsService.php` считает отчёт прямо из `users`, `game_players`/`games` и оплаченных `shop_orders` (без отдельных таблиц событий): ряды по дням через `generate_series` в часовом поясе Europe/Moscow, когорты по дню регистрации, воронку и денежные метрики. Страница `/panel/analytics?days=7|30|90` (`templates/analytics.php` + `public/assets/analytics.js`) рисует данные, встроенные в JSON на странице; доступ — роль admin.

## Web Push

`GameService::persist` ставит в `push_queue` «ваш ход» для людей с ожидающим действием; `createInvite` — «друг зовёт». `bin/tick.php` вызывает `PushService::deliverDue`, который перед отправкой «вашего хода» ещё раз проверяет, что ход всё ещё за игроком и игрок не онлайн. Включается при заданных `VAPID_PUBLIC_KEY` и `VAPID_PRIVATE_PEM`; клиент видит ключ в `<meta name="ms-push-key">`.

## Эксплуатация

- `Stain\Log`: JSON Lines в `storage/logs/app-YYYY-MM-DD.log` (или `error_log`, если каталог недоступен). У каждого запроса `X-Request-Id`; он же в ответе 500 (`request_id`). Ключи вроде password/token/cookie/signature в контексте заменяются на `***`. Пишутся: 500-е ошибки, сбой запуска, сбой шага партии в cron, завершение партии, вебхуки оплаты, неверные подписи, 429 и CSRF-отказы.
- `bin/backup.php`: `pg_dump -Fc` или, без него, PHP-выгрузка `COPY` всех постоянных таблиц в порядке внешних ключей в одной транзакции REPEATABLE READ; ротация копий и журналов.
- `GET /api/v1/health`: `SELECT 1` и число активных партий с `tick_at` старше 2 минут; 503, если такие есть.
- `tickDueGames` ловит ошибку отдельной партии, пишет в журнал и откладывает её на минуту.
- Автоход за человека по таймауту: в фазах «покупка» и «действия» только отказ/конец хода (деньги не тратятся); пропуск считается раз за ход (таймаут броска), после трёх подряд — выбывание.

## Защита запросов

`App::guardRequest()` до маршрутизации:
- CSRF: для POST/PUT/PATCH/DELETE с cookie-авторизацией `Origin` (или `Referer`) должен совпадать с `HTTP_HOST` или `APP_URL`. Запросы с `Authorization: Bearer` и вебхуки провайдера не проверяются (у них нет cookie / есть подпись).
- Лимиты: `src/Http/RateLimiter.php`, фиксированное окно в таблице `rate_limits` (UNLOGGED). Правила — массив в `guardRequest()`: путь, лимит, окно, ключ (пользователь или IP). Превышение → 429 и `Retry-After`.

## Клиент

PWA: манифест и `sw.js` в корне `public/`, `pwa.js` регистрирует SW. Кэшируется только оформление (`/assets/`), страницы и API — всегда из сети, чтобы не показать устаревшее состояние партии; офлайн — `offline.html`.

Сигналы хода: `turn-signal.js` подключается на всех страницах для вошедших; `game.js` вызывает `MSTurnSignal.notify('turn'|'trade'|'start')`, `active-game.js` — `turn`/`invite`. Настройки рисует `signal-settings.js` в `#ms-signal-panel` (комната) и `#ms-signal-settings` (профиль).

- `board-render.js` (`window.MSBoard`): рисует поле в SVG по координатам клеток; стрелки только там, где они несут смысл (развилки, слияния, дальние переходы); анимирует фишки по кратчайшему пути по связям; подсветка маршрутов с номерами шагов.
- `game.js`: опрос раз в секунду (реже в фоне), одна главная кнопка действия, карточка развилки с маршрутами (клавиши 1/2, пробел — главное действие), аукцион (отдельный попап `renderAuction`, открывается сам у всех), долг, имущество, сделки, чат, правила с проверкой честности кубиков в браузере (SHA-256 зерна).
- `shop.js`: магазин, сезон, подписка; покупка ведёт на страницу оплаты, после возврата ждёт вебхук.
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
