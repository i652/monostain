<?php
declare(strict_types=1);

namespace Stain\Game;

/**
 * Игровой движок: чистые правила без БД.
 *
 * Использование:
 *   $state = Engine::create($board, $players, $rules, $seed, $now);
 *   $e = new Engine($state, $now); $e->apply($playerId, ['action' => 'roll']);
 *   $state = $e->state(); $events = $e->events();
 *
 * Фазы: roll → (branch) → buy | auction | debt → act → (следующий игрок) … → finished.
 */
final class Engine
{
    public const BAIL = 50;
    public const MAX_HOUSES = 5; // 5 = отель
    private const LOG_SIZE = 80;
    private const HISTORY_SIZE = 120;
    /** Пауза перед автозавершением хода, когда делать нечего (секунды). */
    public const AUTO_END_SECONDS = 4;
    /** То же после карточки «Сюрприза»/«Фонда» — чтобы успеть прочитать. */
    public const AUTO_END_CARD_SECONDS = 7;

    private array $s;
    private array $events = [];
    private int $now;
    /** В этом действии вытянута карточка — пауза перед автозавершением длиннее. */
    private bool $cardDrawn = false;
    /** @var int[] заданные кубики для тестов */
    private array $forcedDice = [];

    private int $rollNoAtStart;

    public function __construct(array $state, int $now)
    {
        $this->s = $state;
        $this->now = $now;
        $this->rollNoAtStart = (int) ($state['roll_no'] ?? 0);
    }

    /** Номер последнего броска на момент создания экземпляра (для записи бросков). */
    public function rollNoAtStart(): int
    {
        return $this->rollNoAtStart;
    }

    // ------------------------------------------------------------------ создание

    /**
     * @param array $players [['id'=>int,'name'=>string,'bot'=>bool], ...] в порядке мест
     * @param array $rules   start_cash, salary, turn_seconds, duration_minutes, auction, double_rent
     */
    public static function create(array $board, array $players, array $rules, string $seed, int $now): array
    {
        $errors = Board::validate($board);
        if ($errors !== []) {
            throw new GameError('Поле не готово к игре: ' . implode('; ', $errors));
        }
        if (count($players) < 2) {
            throw new GameError('Для игры нужно минимум два участника (можно с ботами)');
        }
        $rules = self::normalizeRules($rules);
        if (!empty($rules['teams']) && count($players) !== 4) {
            throw new GameError('В командной игре ровно четыре участника (можно с ботами)');
        }
        $start = Board::findType($board, 'go');
        $list = [];
        foreach (array_values($players) as $i => $p) {
            $list[] = [
                'id' => (int) $p['id'],
                'name' => (string) $p['name'],
                'bot' => (bool) ($p['bot'] ?? false),
                'color' => $i,
                // Команды 2×2: места через одного — 0 и 2 против 1 и 3.
                'team' => !empty($rules['teams']) ? $i % 2 : null,
                'cash' => $rules['start_cash'],
                'pos' => $start,
                'from' => null,
                'jail' => 0,
                'jail_cards' => 0,
                'doubles' => 0,
                'out' => false,
                'afk' => 0,
                // Косметика (фишка, кубики, тема поля). На правила не влияет.
                'skin' => is_array($p['skin'] ?? null) ? array_intersect_key($p['skin'], ['glyph' => 1, 'dice' => 1, 'theme' => 1, 'token' => 1, 'club' => 1]) : null,
            ];
        }
        $state = [
            'v' => 1,
            'board' => $board,
            'rules' => $rules,
            'players' => $list,
            'turn' => 0,
            'round' => 1,
            'phase' => 'roll',
            'pending' => null,
            'dice' => null,
            'roll_no' => 0,
            'rng_no' => 0,
            'props' => [],
            'decks' => [],
            'trades' => [],
            'next_trade' => 1,
            'deadline' => $now + $rules['turn_seconds'],
            'started_at' => $now,
            'ends_at' => $rules['duration_minutes'] > 0 ? $now + $rules['duration_minutes'] * 60 : null,
            'winner' => null,
            'seed' => $seed,
            'seed_hash' => FairDice::commitment($seed),
            'last_action' => $now,
            'log' => [],
            'history' => [],
            'income' => [],
            'top_rent' => null,
        ];
        $e = new self($state, $now);
        $e->s['decks'] = ['chance' => $e->shuffledDeck('chance'), 'chest' => $e->shuffledDeck('chest')];
        $e->log('start', 'Партия началась ({mode}). Первым ходит {p}.', ['mode' => self::MODES[$rules['mode']]['title'], 'p' => $list[0]['name']]);
        if ($rules['deal_props'] > 0) {
            $e->dealProperties((int) $rules['deal_props']);
        }
        $e->recordHistory();
        return $e->s;
    }

    /**
     * Версии правил. preset — значения по умолчанию (создатель стола может поменять капитал, время и длительность),
     * fixed — механика версии, которую не переопределить.
     */
    public const MODES = [
        'classic' => [
            'title' => 'Классика',
            'desc' => 'Дома и отели, аукцион за отказ от покупки, двойная аренда за собранную группу.',
            'preset' => [],
            'fixed' => ['build' => true, 'buy_direct' => true, 'deal_props' => 0, 'max_rounds' => 0, 'rent_scale' => 'classic'],
        ],
        'blitz' => [
            'title' => 'Блиц',
            'desc' => 'Каждому на старте по две случайные улицы, зарплата 300, не дольше 25 кругов, дальше побеждает самый богатый.',
            'preset' => ['salary' => 300, 'turn_seconds' => 30, 'duration_minutes' => 30],
            'fixed' => ['build' => true, 'buy_direct' => true, 'deal_props' => 2, 'max_rounds' => 25, 'rent_scale' => 'classic'],
        ],
        'landlord' => [
            'title' => 'Рантье',
            'desc' => 'Строить нельзя, зато аренда растёт с каждой улицей группы: одна — двойная, две — как с домом, вся группа — как с тремя домами.',
            'preset' => [],
            'fixed' => ['build' => false, 'buy_direct' => true, 'deal_props' => 0, 'max_rounds' => 0, 'rent_scale' => 'group'],
        ],
        'teams' => [
            'title' => 'Команды 2×2',
            'desc' => 'Четыре игрока, две команды через одного. Союзнику аренду не платят, группы собираются на двоих, деньги можно передать. Побеждает команда.',
            'preset' => [],
            'fixed' => ['build' => true, 'buy_direct' => true, 'deal_props' => 0, 'max_rounds' => 0, 'rent_scale' => 'classic', 'teams' => true],
        ],
        'credit' => [
            'title' => 'Кредит',
            'desc' => 'Банк даёт займы по 500, всего до 1500. На каждом проходе «Старта» списывается 10% долга. Займ спасает от банкротства, но уменьшает капитал.',
            'preset' => [],
            'fixed' => ['build' => true, 'buy_direct' => true, 'deal_props' => 0, 'max_rounds' => 0, 'rent_scale' => 'classic', 'loans' => true],
        ],
        'nojail' => [
            'title' => 'Без тюрьмы',
            'desc' => 'Тюрьмы нет: вместо неё штраф 100 в банк и конец хода. Партия без простоев.',
            'preset' => [],
            'fixed' => ['build' => true, 'buy_direct' => true, 'deal_props' => 0, 'max_rounds' => 0, 'rent_scale' => 'classic', 'jail' => false],
        ],
        'speed' => [
            'title' => 'Скорость',
            'desc' => 'Третий кубик от 1 до 3 добавляется к ходу: круги проходятся быстрее, зарплата капает чаще.',
            'preset' => ['turn_seconds' => 45],
            'fixed' => ['build' => true, 'buy_direct' => true, 'deal_props' => 0, 'max_rounds' => 0, 'rent_scale' => 'classic', 'speed_die' => true],
        ],
        'auction' => [
            'title' => 'Торги',
            'desc' => 'Ничего не продаётся по цене с карточки: каждая свободная клетка сразу уходит с аукциона. Капитал на старте 2000.',
            'preset' => ['start_cash' => 2000],
            'fixed' => ['build' => true, 'buy_direct' => false, 'deal_props' => 0, 'max_rounds' => 0, 'rent_scale' => 'classic', 'auction' => true],
        ],
    ];

    public static function normalizeRules(array $r): array
    {
        $mode = isset(self::MODES[$r['mode'] ?? '']) ? (string) $r['mode'] : 'classic';
        $r += self::MODES[$mode]['preset'];
        $rules = [
            'mode' => $mode,
            'start_cash' => max(100, min(100000, (int) ($r['start_cash'] ?? 1500))),
            'salary' => max(0, min(10000, (int) ($r['salary'] ?? 200))),
            'turn_seconds' => max(15, min(600, (int) ($r['turn_seconds'] ?? 60))),
            'branch_seconds' => max(5, min(120, (int) ($r['branch_seconds'] ?? 12))),
            'duration_minutes' => max(0, min(600, (int) ($r['duration_minutes'] ?? 0))),
            'auction' => (bool) ($r['auction'] ?? true),
            'double_rent' => (bool) ($r['double_rent'] ?? true),
            // Редкие происшествия (НЛО, землетрясение…): по умолчанию включены, создатель стола может выключить.
            'incidents' => (bool) ($r['incidents'] ?? true),
            'bot_level' => in_array($r['bot_level'] ?? 'normal', ['easy', 'normal', 'hard'], true) ? (string) ($r['bot_level'] ?? 'normal') : 'normal',
        ];
        $rules = self::MODES[$mode]['fixed'] + $rules;
        // Событие недели правит классику поверх версии правил.
        $event = (string) ($r['event'] ?? '');
        if ($mode === 'classic' && $event !== '' && WeeklyEvent::find($event) !== null) {
            $rules = array_merge($rules, WeeklyEvent::find($event)['rules'], ['event' => $event]);
        }
        return $rules;
    }

    /** Один и тот же игрок или союзник по команде. */
    public function allies(int $a, int $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $ta = $this->s['players'][$a]['team'] ?? null;
        return $ta !== null && $ta === ($this->s['players'][$b]['team'] ?? null);
    }

    /** Подарок союзнику в командной игре. */
    private function gift(int $pi, int $to, int $amount): void
    {
        if (empty($this->s['rules']['teams'])) {
            throw new GameError('Передавать деньги можно только в командной игре');
        }
        if (!isset($this->s['players'][$to]) || $to === $pi || !$this->allies($pi, $to) || $this->s['players'][$to]['out']) {
            throw new GameError('Деньги можно передать только союзнику в игре');
        }
        if ($this->s['phase'] === 'debt' && (int) $this->s['pending']['debtor'] === $pi) {
            throw new GameError('Сначала рассчитайтесь с долгом');
        }
        if ($amount < 1 || $amount > $this->s['players'][$pi]['cash']) {
            throw new GameError('Столько денег нет');
        }
        $this->s['players'][$pi]['cash'] -= $amount;
        $this->s['players'][$to]['cash'] += $amount;
        $this->event('pay', ['from' => $pi, 'to' => $to, 'amount' => $amount]);
        $this->log('gift', '{p} передаёт {n} союзнику {to}.', ['p' => $this->s['players'][$pi]['name'], 'n' => $amount, 'to' => $this->s['players'][$to]['name']]);
    }

    public const LOAN_STEP = 500;
    public const LOAN_MAX = 1500;

    /** «Кредит»: займ 500 в свой ход или когда в долгах. */
    private function takeLoan(int $pi, bool $isTurn): void
    {
        if (empty($this->s['rules']['loans'])) {
            throw new GameError('Займы есть только в версии «Кредит»');
        }
        $debtor = $this->s['phase'] === 'debt' && (int) $this->s['pending']['debtor'] === $pi;
        if (!$debtor && !($isTurn && in_array($this->s['phase'], ['roll', 'act'], true))) {
            throw new GameError('Взять займ можно в свой ход или чтобы рассчитаться с долгом');
        }
        $loan = (int) ($this->s['players'][$pi]['loan'] ?? 0);
        if ($loan + self::LOAN_STEP > self::LOAN_MAX) {
            throw new GameError('Банк больше не даёт: предел займов ' . self::LOAN_MAX);
        }
        $this->s['players'][$pi]['loan'] = $loan + self::LOAN_STEP;
        $this->s['players'][$pi]['cash'] += self::LOAN_STEP;
        $this->log('loan', '{p} берёт займ {n} (долг банку {debt}).', ['p' => $this->s['players'][$pi]['name'], 'n' => self::LOAN_STEP, 'debt' => $loan + self::LOAN_STEP]);
    }

    private function repayLoan(int $pi, int $amount, bool $isTurn): void
    {
        $loan = (int) ($this->s['players'][$pi]['loan'] ?? 0);
        if ($loan <= 0) {
            throw new GameError('Займа нет');
        }
        if (!$isTurn || !in_array($this->s['phase'], ['roll', 'act'], true)) {
            throw new GameError('Гасить займ можно в свой ход');
        }
        $amount = $amount > 0 ? min($amount, $loan) : $loan;
        if ($amount > $this->s['players'][$pi]['cash']) {
            throw new GameError('Не хватает денег');
        }
        $this->s['players'][$pi]['cash'] -= $amount;
        $this->s['players'][$pi]['loan'] = $loan - $amount;
        $this->log('loan', $loan - $amount > 0 ? '{p} гасит займ на {n}, осталось {left}.' : '{p} гасит займ на {n}.', ['p' => $this->s['players'][$pi]['name'], 'n' => $amount, 'left' => $loan - $amount]);
    }

    /** Значение правила с запасным для партий, начатых до появления версий. */
    private function rule(string $key): mixed
    {
        return $this->s['rules'][$key] ?? self::MODES['classic']['fixed'][$key] ?? null;
    }

    public function state(): array
    {
        return $this->s;
    }

    public function events(): array
    {
        return $this->events;
    }

    /** Только для тестов: следующие значения кубиков. */
    public function forceDice(int ...$values): void
    {
        $this->forcedDice = array_merge($this->forcedDice, $values);
    }

    // ------------------------------------------------------------------ команды

    /** Применяет команду игрока. Бросает GameError при нарушении правил. */
    public function apply(int $playerId, array $cmd): void
    {
        if ($this->s['phase'] === 'finished') {
            throw new GameError('Партия уже закончилась');
        }
        $pi = $this->playerIndex($playerId);
        if ($pi < 0) {
            throw new GameError('Вы не участник этой партии');
        }
        if ($this->s['players'][$pi]['out']) {
            throw new GameError('Вы выбыли из партии');
        }
        $action = (string) ($cmd['action'] ?? '');
        $isTurn = $pi === $this->s['turn'];
        if ($isTurn) {
            $this->s['players'][$pi]['afk'] = 0;
        }

        switch ($action) {
            case 'roll':
                $this->requireTurn($isTurn, 'roll');
                $this->doRoll($pi);
                break;
            case 'pay_bail':
                $this->requireTurn($isTurn, 'roll');
                $this->payBail($pi);
                break;
            case 'use_jail_card':
                $this->requireTurn($isTurn, 'roll');
                $this->useJailCard($pi);
                break;
            case 'choose_path':
                $this->requireTurn($isTurn, 'branch');
                $this->choosePath($pi, (int) ($cmd['to'] ?? -1));
                break;
            case 'buy':
                $this->requireTurn($isTurn, 'buy');
                $this->buy($pi);
                break;
            case 'decline':
                $this->requireTurn($isTurn, 'buy');
                $this->declineBuy($pi);
                break;
            case 'bid':
                $this->bid($pi, (int) ($cmd['amount'] ?? 0));
                break;
            case 'pass':
                $this->passAuction($pi);
                break;
            case 'pay_debt':
                $this->requireTurn($pi === ($this->s['pending']['debtor'] ?? -1), 'debt');
                $this->payDebt();
                break;
            case 'loan':
                $this->takeLoan($pi, $isTurn);
                break;
            case 'repay':
                $this->repayLoan($pi, (int) ($cmd['amount'] ?? 0), $isTurn);
                break;
            case 'bankrupt':
                $this->requireTurn($pi === ($this->s['pending']['debtor'] ?? -1), 'debt');
                $this->bankrupt($pi);
                break;
            case 'build':
                $this->build($pi, (int) ($cmd['pos'] ?? -1), $isTurn);
                break;
            case 'sell_house':
                $this->sellHouse($pi, (int) ($cmd['pos'] ?? -1));
                break;
            case 'mortgage':
                $this->mortgage($pi, (int) ($cmd['pos'] ?? -1));
                break;
            case 'unmortgage':
                $this->unmortgage($pi, (int) ($cmd['pos'] ?? -1));
                break;
            case 'end_turn':
                $this->requireTurn($isTurn, 'act');
                $this->endTurn();
                break;
            case 'hold':
                // «Не спешить»: отменить автозавершение и вернуть обычный таймер хода.
                $this->requireTurn($isTurn, 'act');
                unset($this->s['auto_end']);
                $this->s['deadline'] = $this->now + $this->s['rules']['turn_seconds'];
                break;
            case 'trade_offer':
                $this->tradeOffer($pi, $cmd);
                break;
            case 'gift':
                $this->gift($pi, $this->playerIndex((int) ($cmd['to'] ?? 0)), (int) ($cmd['amount'] ?? 0));
                break;
            case 'trade_accept':
                $this->tradeRespond($pi, (int) ($cmd['id'] ?? 0), true);
                break;
            case 'trade_decline':
                $this->tradeRespond($pi, (int) ($cmd['id'] ?? 0), false);
                break;
            case 'trade_cancel':
                $this->tradeCancel($pi, (int) ($cmd['id'] ?? 0));
                break;
            case 'resign':
                $this->resign($pi);
                break;
            default:
                throw new GameError('Неизвестное действие');
        }
        $this->s['last_action'] = $this->now;
    }

    /**
     * Ход сервера: боты, истёкшие таймеры, конец партии по времени.
     * Делает не больше одного действия за вызов, чтобы клиенты успевали показать анимацию.
     * @return bool было ли действие
     */
    public function tick(int $minPauseSeconds = 1): bool
    {
        if ($this->s['phase'] === 'finished') {
            return false;
        }
        if ($this->now < (int) ($this->s['hold_until'] ?? 0)) {
            return false; // идёт представление происшествия
        }
        $botReady = $this->now - (int) $this->s['last_action'] >= $minPauseSeconds;
        $timedOut = $this->now >= (int) $this->s['deadline'];

        // Ответы ботов на обмены.
        foreach ($this->s['trades'] as $id => $t) {
            if ($t['status'] === 'open' && $this->s['players'][$t['to']]['bot'] && $botReady) {
                $this->tradeRespond($t['to'], (int) $id, Bot::acceptTrade($this->s, $t));
                $this->s['last_action'] = $this->now;
                return true;
            }
        }

        if ($this->s['phase'] === 'auction') {
            $a = $this->s['pending'];
            foreach ($a['active'] as $pi) {
                if ($this->s['players'][$pi]['bot'] && $a['bidder'] !== $pi && $botReady) {
                    $amount = Bot::auctionBid($this->s, $pi);
                    $amount > 0 ? $this->bid($pi, $amount) : $this->passAuction($pi);
                    $this->s['last_action'] = $this->now;
                    return true;
                }
            }
            if ($timedOut) {
                $this->finishAuction();
                $this->s['last_action'] = $this->now;
                return true;
            }
            return false;
        }

        $actor = $this->responsibleIndex();
        $p = $this->s['players'][$actor];
        if ($timedOut && !$p['bot'] && $this->s['phase'] === 'act' && !empty($this->s['auto_end']) && $actor === $this->s['turn']) {
            // Делать было нечего — ход завершается сам, без пометки «пропуск».
            $this->endTurn();
            $this->s['last_action'] = $this->now;
            return true;
        }
        if (($p['bot'] && $botReady) || $timedOut) {
            if (!$p['bot'] && $timedOut) {
                // Пропуск считаем один раз за ход — по таймауту броска; таймауты внутри хода не добавляют.
                if ($this->s['phase'] === 'roll') {
                    $this->s['players'][$actor]['afk']++;
                }
                $this->log('afk', '{p} не успел походить — действие выполнено автоматически.', ['p' => $p['name']]);
                if ($this->s['players'][$actor]['afk'] >= 3) {
                    $this->log('afk', '{p} пропустил три хода подряд и выбывает.', ['p' => $p['name']]);
                    $this->resign($actor, 'afk');
                    $this->s['last_action'] = $this->now;
                    return true;
                }
            }
            $afkHuman = !$p['bot'];
            $afk = (int) $this->s['players'][$actor]['afk'];
            // За человека, который не успел, не тратим его деньги: не строим и не покупаем,
            // только завершаем ход; в долгах и на развилках действуем как бот (заложить, выбрать путь).
            $cmd = $afkHuman && in_array($this->s['phase'], ['act', 'buy'], true)
                ? Bot::fallback($this->s, $actor)
                : Bot::decide($this->s, $actor);
            try {
                $this->apply($p['id'], $cmd);
            } catch (GameError) {
                // Бот ошибся — делаем самое безопасное действие фазы.
                $this->apply($p['id'], Bot::fallback($this->s, $actor));
            }
            if ($afkHuman) {
                // apply() обнуляет счётчик как за живой ход — возвращаем, чтобы три пропуска подряд работали.
                $this->s['players'][$actor]['afk'] = $afk;
            }
            return true;
        }
        return false;
    }

    /** Кто должен действовать сейчас (индекс игрока). */
    public function responsibleIndex(): int
    {
        if ($this->s['phase'] === 'debt') {
            return (int) $this->s['pending']['debtor'];
        }
        return (int) $this->s['turn'];
    }

    // ------------------------------------------------------------------ ход

    private function doRoll(int $pi): void
    {
        $d1 = $this->nextDie();
        $d2 = $this->nextDie();
        $this->s['dice'] = [$d1, $d2];
        $p = &$this->s['players'][$pi];
        $double = $d1 === $d2;
        $this->event('dice', ['player' => $pi, 'dice' => [$d1, $d2]]);

        if ($p['jail'] > 0) {
            if ($double) {
                $p['jail'] = 0;
                $p['doubles'] = 0;
                $this->log('jail', '{p} выбросил дубль {d1}+{d2} и выходит из тюрьмы.', ['p' => $p['name'], 'd1' => $d1, 'd2' => $d2], ['pi' => $pi, 'pos' => (int) $p['pos'], 'free' => 1]);
                unset($p);
                $this->startMove($pi, $d1 + $d2, false);
                return;
            }
            $p['jail']++;
            if ($p['jail'] > 3) {
                $p['jail'] = 0;
                $name = $p['name'];
                unset($p);
                $this->log('jail', '{p} отсидел три хода, платит залог {n} и ходит.', ['p' => $name, 'n' => self::BAIL], ['pi' => $pi, 'pos' => (int) $this->s['players'][$pi]['pos'], 'free' => 1, 'n' => -self::BAIL]);
                $this->charge($pi, null, self::BAIL, 'залог', ['type' => 'move', 'steps' => $d1 + $d2]);
                if ($this->s['phase'] !== 'debt') {
                    $this->startMove($pi, $d1 + $d2, false);
                }
                return;
            }
            $this->log('jail', '{p}: {d1}+{d2}, не дубль. Остаётся в тюрьме (попытка {try} из 3).', ['p' => $p['name'], 'd1' => $d1, 'd2' => $d2, 'try' => $p['jail'] - 1]);
            unset($p);
            $this->toPhase('act');
            return;
        }

        $extra = 0;
        if (!empty($this->s['rules']['speed_die'])) {
            $extra = ($this->nextDie() - 1) % 3 + 1; // третий кубик 1–3, на дубль не влияет
            $this->s['dice'][] = $extra;
        }
        if ($double) {
            $p['doubles']++;
            if ($p['doubles'] >= 3) {
                $p['doubles'] = 0;
                $name = $p['name'];
                unset($p);
                $this->log('jail', '{p} выбросил три дубля подряд и отправляется в тюрьму.', ['p' => $name]);
                $this->sendToJail($pi);
                $this->toPhase('act');
                return;
            }
        } else {
            $p['doubles'] = 0;
        }
        $this->log('dice', $double ? '{p} бросает {dice} — дубль!' : '{p} бросает {dice}.', ['p' => $p['name'], 'dice' => "{$d1}+{$d2}" . ($extra ? "+{$extra}" : '')], ['pi' => $pi, 'pos' => (int) $p['pos'], 'double' => $double ? 1 : 0]);
        unset($p);
        $this->startMove($pi, $d1 + $d2 + $extra, $double);
    }

    private function payBail(int $pi): void
    {
        $p = &$this->s['players'][$pi];
        if ($p['jail'] <= 0) {
            throw new GameError('Вы не в тюрьме');
        }
        if ($p['cash'] < self::BAIL) {
            throw new GameError('Не хватает денег на залог');
        }
        $p['cash'] -= self::BAIL;
        $p['jail'] = 0;
        $this->log('jail', '{p} платит залог {n} и выходит из тюрьмы.', ['p' => $p['name'], 'n' => self::BAIL], ['pi' => $pi, 'pos' => (int) $p['pos'], 'free' => 1, 'n' => -self::BAIL]);
        $this->event('cash', ['player' => $pi, 'delta' => -self::BAIL]);
    }

    private function useJailCard(int $pi): void
    {
        $p = &$this->s['players'][$pi];
        if ($p['jail'] <= 0 || $p['jail_cards'] <= 0) {
            throw new GameError('Нет карточки освобождения или вы не в тюрьме');
        }
        $p['jail_cards']--;
        $p['jail'] = 0;
        $this->log('jail', '{p} использует карточку освобождения.', ['p' => $p['name']], ['pi' => $pi, 'pos' => (int) $p['pos'], 'free' => 1]);
    }

    private function startMove(int $pi, int $steps, bool $double): void
    {
        $this->s['pending'] = ['type' => 'move', 'steps' => $steps, 'double' => $double, 'path' => []];
        $this->continueMove($pi);
    }

    /** Двигает фишку по шагам; на развилке ставит паузу. */
    private function continueMove(int $pi): void
    {
        $board = $this->s['board'];
        $pending = &$this->s['pending'];
        $p = &$this->s['players'][$pi];
        while ($pending['steps'] > 0) {
            $outs = $board['links'][$p['pos']] ?? [];
            if (count($outs) > 1) {
                $options = [];
                foreach ($outs as $to) {
                    $options[] = [
                        'to' => $to,
                        'dir' => $this->direction($p['from'], $p['pos'], $to),
                        'land' => $this->previewLanding($to, $pending['steps'] - 1),
                    ];
                }
                $pending['options'] = $options;
                $this->event('move', ['player' => $pi, 'path' => $pending['path']]);
                $pending['path'] = [];
                unset($pending, $p);
                $this->s['phase'] = 'branch';
                $this->s['deadline'] = $this->now + $this->s['rules']['branch_seconds'];
                $this->log('branch', '{p} на развилке «{cell}», осталось шагов: {n}.', ['p' => $this->s['players'][$pi]['name'], 'cell' => $board['cells'][$this->s['players'][$pi]['pos']]['name'], 'n' => $this->s['pending']['steps']]);
                return;
            }
            $this->stepTo($pi, (int) $outs[0]);
            $pending['steps']--;
        }
        $this->event('move', ['player' => $pi, 'path' => $pending['path']]);
        $double = (bool) $pending['double'];
        unset($pending, $p);
        $this->s['pending'] = ['type' => 'turn', 'double' => $double];
        $this->land($pi);
    }

    private function stepTo(int $pi, int $to): void
    {
        $p = &$this->s['players'][$pi];
        $p['from'] = $p['pos'];
        $p['pos'] = $to;
        $this->s['pending']['path'][] = $to;
        if ($this->s['board']['cells'][$to]['type'] === 'go' && $this->s['rules']['salary'] > 0) {
            $p['cash'] += $this->s['rules']['salary'];
            $this->log('salary', '{p} проходит «Старт» и получает {n}.', ['p' => $p['name'], 'n' => $this->s['rules']['salary']], ['pi' => $pi, 'pos' => $to, 'n' => (int) $this->s['rules']['salary']]);
            if (($p['loan'] ?? 0) > 0) {
                $interest = min(max(0, $p['cash']), (int) ceil($p['loan'] / 10));
                $p['cash'] -= $interest;
                $this->log('loan', '{p} платит банку {n} процентов по займу.', ['p' => $p['name'], 'n' => $interest]);
            }
        }
    }

    private function choosePath(int $pi, int $to): void
    {
        $pending = $this->s['pending'];
        $allowed = array_column($pending['options'] ?? [], 'to');
        if (!in_array($to, $allowed, true)) {
            throw new GameError('Туда с этой клетки не пройти');
        }
        unset($this->s['pending']['options']);
        $this->stat($pi, 'forks');
        $this->s['phase'] = 'moving';
        $this->stepTo($pi, $to);
        $this->s['pending']['steps']--;
        $this->continueMove($pi);
    }

    /** Куда приведёт путь при выборе «по умолчанию» на всех следующих развилках. */
    private function previewLanding(int $from, int $steps): int
    {
        $pos = $from;
        for ($i = 0; $i < $steps; $i++) {
            $pos = (int) ($this->s['board']['links'][$pos][0] ?? $pos);
        }
        return $pos;
    }

    /** left / straight / right относительно направления движения (ось y вниз). */
    private function direction(?int $prev, int $cur, int $next): string
    {
        $c = $this->s['board']['cells'];
        if ($prev === null || !isset($c[$prev])) {
            return 'straight';
        }
        $inX = $c[$cur]['x'] - $c[$prev]['x'];
        $inY = $c[$cur]['y'] - $c[$prev]['y'];
        $outX = $c[$next]['x'] - $c[$cur]['x'];
        $outY = $c[$next]['y'] - $c[$cur]['y'];
        $cross = $inX * $outY - $inY * $outX;
        if ($cross > 0) {
            return 'right';
        }
        if ($cross < 0) {
            return 'left';
        }
        return 'straight';
    }

    private function land(int $pi): void
    {
        $p = $this->s['players'][$pi];
        $pos = $p['pos'];
        $cell = $this->s['board']['cells'][$pos];
        $this->log('land', '{p} на клетке «{cell}».', ['p' => $p['name'], 'cell' => $cell['name']], ['pi' => $pi, 'pos' => (int) $pos]);
        switch ($cell['type']) {
            case 'property':
            case 'railroad':
            case 'utility':
                $prop = $this->s['props'][$pos] ?? null;
                if ($prop === null) {
                    $this->s['phase'] = 'buy';
                    $this->s['pending']['pos'] = $pos;
                    $this->s['deadline'] = $this->now + $this->s['rules']['turn_seconds'];
                    if (!$this->rule('buy_direct')) {
                        $this->log('auction', '«{cell}» выставляется на торги.', ['cell' => $cell['name']], ['pos' => (int) $pos]);
                        $this->declineBuy($pi, true);
                    }
                    return;
                }
                if ($prop['owner'] !== $pi && $this->allies($pi, (int) $prop['owner'])) {
                    $this->log('land', 'Клетка союзника — аренды нет.');
                    $this->toPhase('act');
                    return;
                }
                if ($prop['owner'] !== $pi && !$prop['mortgaged'] && !$this->s['players'][$prop['owner']]['out']) {
                    $rent = $this->rent($pos);
                    $owner = (int) $prop['owner'];
                    if ($rent === 0) {
                        $this->log('land', 'Происшествие: за «{cell}» в этом круге платить не нужно.', ['cell' => $cell['name']], ['pi' => $pi, 'pos' => (int) $pos]);
                        $this->toPhase('act');
                        return;
                    }
                    $this->s['income'][$owner][$pos] = ($this->s['income'][$owner][$pos] ?? 0) + $rent;
                    if ($rent > (int) ($this->s['top_rent']['amount'] ?? 0)) {
                        $this->s['top_rent'] = ['pos' => $pos, 'amount' => $rent, 'from' => $pi, 'to' => (int) $prop['owner'], 'round' => $this->s['round']];
                    }
                    $this->charge($pi, $prop['owner'], $rent, 'аренда «' . $cell['name'] . '»');
                    return;
                }
                $this->toPhase('act');
                return;
            case 'tax':
                if ((int) ($this->s['taxfree'] ?? 0) === (int) $this->s['round']) {
                    $this->log('pay', 'Налоговые каникулы: {p} ничего не платит.', ['p' => $p['name']], ['pi' => $pi, 'pos' => (int) $pos, 'n' => 0]);
                    $this->toPhase('act');
                    return;
                }
                $this->charge($pi, null, $cell['tax'], $cell['name']);
                return;
            case 'chance':
            case 'chest':
                $this->drawCard($pi, $cell['type']);
                return;
            case 'go_to_jail':
                $this->sendToJail($pi);
                $this->toPhase('act');
                return;
            default:
                $this->toPhase('act');
        }
    }

    private function sendToJail(int $pi): void
    {
        $jail = Board::findType($this->s['board'], 'jail');
        $p = &$this->s['players'][$pi];
        if (($this->s['rules']['jail'] ?? true) === false) {
            // «Без тюрьмы»: штраф сколько есть (до 100), фишка остаётся, ход заканчивается.
            $fine = min(100, max(0, $p['cash']));
            $p['cash'] -= $fine;
            $p['doubles'] = 0;
            $this->s['pending'] = ['type' => 'turn', 'double' => false];
            $this->log('jail', '{p} вместо тюрьмы платит штраф {n}.', ['p' => $p['name'], 'n' => $fine], ['pi' => $pi, 'pos' => (int) $p['pos'], 'n' => -$fine]);
            return;
        }
        if ($jail < 0) {
            return;
        }
        $p['pos'] = $jail;
        $p['from'] = null;
        $p['jail'] = 1;
        $p['doubles'] = 0;
        $this->s['pending'] = ['type' => 'turn', 'double' => false];
        $this->event('teleport', ['player' => $pi, 'to' => $jail]);
        $this->log('jail', '{p} отправляется в тюрьму.', ['p' => $p['name']], ['pi' => $pi, 'pos' => $jail]);
    }

    /** Переход в фазу $phase для текущего игрока (с таймером хода). */
    private function toPhase(string $phase): void
    {
        $this->s['phase'] = $phase;
        $this->s['deadline'] = $this->now + $this->s['rules']['turn_seconds'];
        unset($this->s['auto_end']);
        if ($phase === 'act' && $this->nothingToDo((int) $this->s['turn'])) {
            // Ход сделан, решать нечего: короткая пауза (показать итог) и ход завершится сам.
            $this->s['auto_end'] = true;
            $pause = $this->cardDrawn ? self::AUTO_END_CARD_SECONDS : self::AUTO_END_SECONDS;
            $this->s['deadline'] = min($this->s['deadline'], $this->now + $pause);
        }
    }

    /**
     * У живого игрока в фазе действий нет полезных ходов: строить не на что
     * и выкупать из залога нечего (или не хватает денег). Сделки не в счёт —
     * для них есть кнопка «Не спешить».
     */
    private function nothingToDo(int $pi): bool
    {
        $p = $this->s['players'][$pi] ?? null;
        if ($p === null || $p['bot'] || $p['out']) {
            return false;
        }
        $cash = (int) $p['cash'];
        foreach ($this->s['props'] as $pos => $prop) {
            if ($prop['owner'] !== $pi) {
                continue;
            }
            $cell = $this->s['board']['cells'][$pos];
            if ($prop['mortgaged']) {
                if ($cash >= self::unmortgageCost((int) $cell['price'])) {
                    return false;
                }
                continue;
            }
            if ($cell['type'] !== 'property' || !$this->rule('build') || $prop['houses'] >= self::MAX_HOUSES
                || $cash < (int) $cell['house'] || !$this->ownsGroup($pi, (int) $cell['group'])) {
                continue;
            }
            $min = PHP_INT_MAX;
            foreach ($this->groupCells((int) $cell['group']) as $g) {
                if ($this->s['props'][$g]['mortgaged']) {
                    continue 2;
                }
                $min = min($min, $this->s['props'][$g]['houses']);
            }
            if ($prop['houses'] <= $min) {
                return false;
            }
        }
        return true;
    }

    private function endTurn(): void
    {
        $pi = $this->s['turn'];
        $p = $this->s['players'][$pi];
        $double = (bool) ($this->s['pending']['double'] ?? false);
        if ($double && $p['jail'] === 0 && !$p['out']) {
            $this->s['pending'] = null;
            $this->toPhase('roll');
            $this->log('turn', '{p} бросает ещё раз за дубль.', ['p' => $p['name']]);
            return;
        }
        if ($this->s['ends_at'] !== null && $this->now >= $this->s['ends_at']) {
            $this->finishByCapital();
            return;
        }
        $this->advanceTurn();
        $maxRounds = (int) $this->rule('max_rounds');
        if ($maxRounds > 0 && $this->s['round'] > $maxRounds && $this->s['phase'] !== 'finished') {
            $this->log('finish', 'Сыграно {n} кругов.', ['n' => $maxRounds]);
            $this->finishByCapital();
        }
    }

    private function advanceTurn(): void
    {
        $n = count($this->s['players']);
        $i = $this->s['turn'];
        $newRound = false;
        for ($k = 1; $k <= $n; $k++) {
            $j = ($i + $k) % $n;
            if (!$this->s['players'][$j]['out']) {
                if ($j <= $i) {
                    $this->s['round']++;
                    $this->recordHistory();
                    $newRound = true;
                }
                $this->s['turn'] = $j;
                break;
            }
        }
        $this->s['pending'] = null;
        $this->s['dice'] = null;
        $this->s['players'][$this->s['turn']]['doubles'] = 0;
        $incident = $newRound && $this->maybeIncident();
        $this->toPhase('roll');
        if ($incident) {
            // Дать всем досмотреть представление: боты ждут, таймер хода начинается после него.
            $this->s['hold_until'] = $this->now + self::INCIDENT_PAUSE;
            $this->s['deadline'] += self::INCIDENT_PAUSE;
        }
        $this->event('turn', ['player' => $this->s['turn']]);
        $this->log('turn', 'Ход игрока {p}.', ['p' => $this->s['players'][$this->s['turn']]['name']]);
    }

    // ------------------------------------------------------------------ редкие происшествия

    /** Шанс происшествия в начале круга: 1 из INCIDENT_CHANCE, с INCIDENT_FROM_ROUND-го круга, не больше INCIDENT_MAX за партию. */
    public const INCIDENT_CHANCE = 80;
    public const INCIDENT_FROM_ROUND = 3;
    public const INCIDENT_MAX = 2;
    /** Пауза на представление (секунды): боты не ходят, таймер хода сдвигается. */
    public const INCIDENT_PAUSE = 6;
    /** Номера «бросков» происшествий: 1 000 000 + круг — отдельный ряд, кубики его не задевают. */
    public const INCIDENT_BASE = 1000000;
    public const INCIDENT_UFO_PAY = 150;
    public const INCIDENT_FAIR_GIFT = 100;
    /** Порядок важен: по нему выбирается происшествие (проверка в dice-check.js). */
    public const INCIDENTS = [
        'ufo' => 'НЛО украло корову',
        'quake' => 'Землетрясение',
        'festival' => 'Фестиваль',
        'fair' => 'Ярмарка Мишки',
        'taxfree' => 'Налоговые каникулы',
        'treasure' => 'Клад',
        'audit' => 'Налоговая проверка',
        'blackout' => 'Блэкаут',
        'flood' => 'Наводнение',
    ];
    public const INCIDENT_TREASURE = 200;
    /** Проверка: самый богатый отдаёт банку 10% наличных, не больше 300 (только из наличных — без долгов). */
    public const INCIDENT_AUDIT_MAX = 300;

    /** @var string|null для тестов: следующее происшествие в начале круга */
    private ?string $forcedIncident = null;

    /** Только для тестов: в начале следующего круга случится $code. */
    public function forceIncident(string $code): void
    {
        $this->forcedIncident = $code;
    }

    /**
     * Какое происшествие выпадает в начале круга $round (или null). Считается из зерна партии,
     * как кубики: HMAC-SHA256(seed, "1000000+round:2:…") — выпало ли (1 из INCIDENT_CHANCE),
     * ":3:" — какое из INCIDENTS, ":4:" — место (клетка или группа). После партии проверяется по раскрытому зерну.
     */
    public static function incidentRoll(string $seed, int $round): ?string
    {
        if ($round < self::INCIDENT_FROM_ROUND) {
            return null;
        }
        $n = self::INCIDENT_BASE + $round;
        if (FairDice::die($seed, $n, 2, self::INCIDENT_CHANCE) !== 1) {
            return null;
        }
        $codes = array_keys(self::INCIDENTS);
        return $codes[FairDice::die($seed, $n, 3, count($codes)) - 1];
    }

    private function maybeIncident(): bool
    {
        $round = (int) $this->s['round'];
        $code = $this->forcedIncident;
        $this->forcedIncident = null;
        if ($code === null) {
            if (empty($this->s['rules']['incidents']) || count($this->s['incidents'] ?? []) >= self::INCIDENT_MAX) {
                return false;
            }
            $code = self::incidentRoll((string) $this->s['seed'], $round);
        }
        if ($code === null || !isset(self::INCIDENTS[$code])) {
            return false;
        }
        $pick = fn(int $count): int => $count > 0 ? FairDice::die((string) $this->s['seed'], self::INCIDENT_BASE + $round, 4, $count) - 1 : 0;
        $cells = $this->s['board']['cells'];
        $streets = [];
        foreach ($cells as $pos => $c) {
            if ($c['type'] === 'property') {
                $streets[] = (int) $pos;
            }
        }
        sort($streets);
        $fx = ['code' => $code, 'round' => $round];
        switch ($code) {
            case 'ufo':
                // Корова пасётся на случайной улице; страховка — владельцу, если он есть.
                $pos = $streets[$pick(count($streets))] ?? (int) Board::findType($this->s['board'], 'go');
                $owner = $this->s['props'][$pos]['owner'] ?? null;
                $fx['pos'] = $pos;
                if ($owner !== null && !$this->s['players'][$owner]['out']) {
                    $this->s['players'][$owner]['cash'] += self::INCIDENT_UFO_PAY;
                    $fx += ['pi' => (int) $owner, 'n' => self::INCIDENT_UFO_PAY];
                    $this->log('incident', 'Внезапно! Прилетело НЛО и украло корову с клетки «{cell}». Страховая выплатила {p} {n}.', ['cell' => $cells[$pos]['name'], 'p' => $this->s['players'][$owner]['name'], 'n' => self::INCIDENT_UFO_PAY], $fx);
                } else {
                    $this->log('incident', 'Внезапно! Прилетело НЛО и украло корову с клетки «{cell}». Корова была ничья — платить некому.', ['cell' => $cells[$pos]['name']], $fx);
                }
                break;
            case 'quake':
                // Отели осыпаются до четырёх домов, страховая возвращает цену одного дома: капитал не меняется.
                $hit = [];
                foreach ($this->s['props'] as $pos => $prop) {
                    if ((int) $prop['houses'] !== self::MAX_HOUSES) {
                        continue;
                    }
                    $this->s['props'][$pos]['houses'] = self::MAX_HOUSES - 1;
                    $refund = (int) $cells[$pos]['house'];
                    $this->s['players'][$prop['owner']]['cash'] += $refund;
                    $hit[] = (int) $pos;
                }
                sort($hit);
                $fx['cells'] = $hit;
                if ($hit === []) {
                    $this->log('incident', 'Землетрясение! Высоких отелей ещё нет — пострадала только посуда.', [], $fx);
                } else {
                    $names = array_map(static fn(int $pos) => '«' . $cells[$pos]['name'] . '»', $hit);
                    $this->log('incident', 'Землетрясение! Отели рухнули до четырёх домов ({list}), но страховая покрыла расходы: владельцы получили цену дома.', ['list' => implode(', ', $names)], $fx);
                }
                break;
            case 'festival':
                $groups = array_values(array_unique(array_map(static fn(int $pos) => (int) $cells[$pos]['group'], $streets)));
                sort($groups);
                $g = $groups[$pick(count($groups))] ?? 0;
                $this->s['festival'] = ['group' => $g, 'round' => $round];
                $list = $this->groupCells($g);
                $fx += ['group' => $g, 'cells' => $list];
                $names = array_map(static fn(int $pos) => '«' . $cells[$pos]['name'] . '»', $list);
                $this->log('incident', 'Фестиваль на улицах {list}! До конца круга аренда там двойная.', ['list' => implode(', ', $names)], $fx);
                break;
            case 'fair':
                foreach ($this->s['players'] as $i => $p) {
                    if (!$p['out']) {
                        $this->s['players'][$i]['cash'] += self::INCIDENT_FAIR_GIFT;
                    }
                }
                $fx['n'] = self::INCIDENT_FAIR_GIFT;
                $this->log('incident', 'Мишка устроил ярмарку и раздал подарки: каждый игрок получает {n}.', ['n' => self::INCIDENT_FAIR_GIFT], $fx);
                break;
            case 'taxfree':
                $this->s['taxfree'] = $round;
                $taxes = [];
                foreach ($cells as $pos => $c) {
                    if ($c['type'] === 'tax') {
                        $taxes[] = (int) $pos;
                    }
                }
                $fx['cells'] = $taxes;
                $this->log('incident', 'Налоговые каникулы! До конца круга налоги не берутся.', [], $fx);
                break;
            case 'treasure':
                $alive = array_keys(array_filter($this->s['players'], static fn($p) => !$p['out']));
                $pi = $alive[$pick(count($alive))];
                $this->s['players'][$pi]['cash'] += self::INCIDENT_TREASURE;
                $fx += ['pi' => $pi, 'n' => self::INCIDENT_TREASURE];
                $this->log('incident', 'Мишка копал огород и нашёл клад! Находку получает {p}: {n}.', ['p' => $this->s['players'][$pi]['name'], 'n' => self::INCIDENT_TREASURE], $fx);
                break;
            case 'audit':
                // Кто богаче всех по наличным (при равенстве — раньше по месту), отдаёт банку 10%.
                $rich = null;
                foreach ($this->s['players'] as $i => $p) {
                    if (!$p['out'] && ($rich === null || $p['cash'] > $this->s['players'][$rich]['cash'])) {
                        $rich = $i;
                    }
                }
                $fine = min(self::INCIDENT_AUDIT_MAX, intdiv(max(0, (int) $this->s['players'][$rich]['cash']), 10));
                $this->s['players'][$rich]['cash'] -= $fine;
                $fx += ['pi' => $rich, 'n' => -$fine];
                $this->log('incident', 'Налоговая проверка! Самый богатый, {p}, доплачивает банку {n}.', ['p' => $this->s['players'][$rich]['name'], 'n' => $fine], $fx);
                break;
            case 'blackout':
            case 'flood':
                $type = $code === 'blackout' ? 'utility' : 'railroad';
                $this->s['closed'] = ['type' => $type, 'round' => $round];
                $list = [];
                foreach ($cells as $pos => $c) {
                    if ($c['type'] === $type) {
                        $list[] = (int) $pos;
                    }
                }
                $fx['cells'] = $list;
                $this->log('incident', $code === 'blackout'
                    ? 'Блэкаут! До конца круга компании не берут плату.'
                    : 'Наводнение! Вокзалы и порты закрыты до конца круга — платить за них не нужно.', [], $fx);
                break;
        }
        $this->s['incidents'][] = ['round' => $round, 'code' => $code];
        $this->event('incident', ['code' => $code, 'round' => $round]);
        return true;
    }

    /** Группа с фестивалем в текущем круге (двойная аренда) или null. */
    public static function festivalGroup(array $s): ?int
    {
        $f = $s['festival'] ?? null;
        return is_array($f) && (int) $f['round'] === (int) $s['round'] ? (int) $f['group'] : null;
    }

    // ------------------------------------------------------------------ покупка и аукцион

    private function buy(int $pi): void
    {
        $pos = (int) $this->s['pending']['pos'];
        $cell = $this->s['board']['cells'][$pos];
        $p = &$this->s['players'][$pi];
        if ($p['cash'] < $cell['price']) {
            throw new GameError('Не хватает денег. Можно заложить имущество или отказаться — тогда будет аукцион');
        }
        $p['cash'] -= $cell['price'];
        $this->s['props'][$pos] = ['owner' => $pi, 'houses' => 0, 'mortgaged' => false];
        $this->event('buy', ['player' => $pi, 'pos' => $pos, 'price' => $cell['price']]);
        $this->stat($pi, 'buys');
        $this->log('buy', '{p} покупает «{cell}» за {n}.', ['p' => $p['name'], 'cell' => $cell['name'], 'n' => $cell['price']], ['pi' => $pi, 'pos' => $pos, 'n' => -(int) $cell['price']]);
        unset($p);
        $this->toPhase('act');
    }

    private function declineBuy(int $pi, bool $forced = false): void
    {
        $pos = (int) $this->s['pending']['pos'];
        $cell = $this->s['board']['cells'][$pos];
        if (!$forced && !$this->rule('buy_direct')) {
            throw new GameError('В этой версии всё продаётся с аукциона');
        }
        if (!$this->s['rules']['auction']) {
            $this->log('buy', '{p} отказывается от «{cell}».', ['p' => $this->s['players'][$pi]['name'], 'cell' => $cell['name']]);
            $this->toPhase('act');
            return;
        }
        $active = [];
        foreach ($this->s['players'] as $i => $p) {
            if (!$p['out'] && $p['cash'] > 0) {
                $active[] = $i;
            }
        }
        $this->s['pending'] = array_merge($this->s['pending'], ['pos' => $pos, 'bid' => 0, 'bidder' => null, 'active' => $active]);
        $this->s['phase'] = 'auction';
        $this->s['deadline'] = $this->now + 15;
        $this->log('auction', '«{cell}» уходит на аукцион. Стартовая цена 10.', ['cell' => $cell['name']], ['pos' => $pos]);
        if (count($active) === 0) {
            $this->finishAuction();
        }
    }

    private function bid(int $pi, int $amount): void
    {
        if ($this->s['phase'] !== 'auction') {
            throw new GameError('Сейчас нет аукциона');
        }
        $a = &$this->s['pending'];
        if (!in_array($pi, $a['active'], true)) {
            throw new GameError('Вы уже вышли из этого аукциона');
        }
        $min = max(10, $a['bid'] + 10);
        if ($amount < $min) {
            throw new GameError("Ставка должна быть не меньше {$min}");
        }
        if ($amount > $this->s['players'][$pi]['cash']) {
            throw new GameError('Ставка больше ваших денег');
        }
        $a['bid'] = $amount;
        $a['bidder'] = $pi;
        unset($a);
        $this->s['deadline'] = $this->now + 10;
        $this->log('auction', '{p} ставит {n}.', ['p' => $this->s['players'][$pi]['name'], 'n' => $amount], ['pi' => $pi, 'pos' => (int) $this->s['pending']['pos'], 'bid' => $amount]);
        $this->maybeCloseAuction();
    }

    private function passAuction(int $pi): void
    {
        if ($this->s['phase'] !== 'auction') {
            throw new GameError('Сейчас нет аукциона');
        }
        $a = &$this->s['pending'];
        if (!in_array($pi, $a['active'], true)) {
            throw new GameError('Вы уже вышли из этого аукциона');
        }
        if ($a['bidder'] === $pi) {
            throw new GameError('Ваша ставка лидирует');
        }
        $a['active'] = array_values(array_diff($a['active'], [$pi]));
        unset($a);
        $this->log('auction', '{p} пасует.', ['p' => $this->s['players'][$pi]['name']]);
        $this->maybeCloseAuction();
    }

    private function maybeCloseAuction(): void
    {
        $a = $this->s['pending'];
        $others = array_diff($a['active'], [$a['bidder']]);
        if ($others === [] || ($a['active'] === [])) {
            $this->finishAuction();
        }
    }

    private function finishAuction(): void
    {
        $a = $this->s['pending'];
        $pos = (int) $a['pos'];
        $cell = $this->s['board']['cells'][$pos];
        if ($a['bidder'] !== null && $this->s['players'][$a['bidder']]['cash'] >= $a['bid']) {
            $w = $a['bidder'];
            $this->s['players'][$w]['cash'] -= $a['bid'];
            $this->s['props'][$pos] = ['owner' => $w, 'houses' => 0, 'mortgaged' => false];
            $this->event('buy', ['player' => $w, 'pos' => $pos, 'price' => $a['bid']]);
            $this->stat($w, 'buys');
            $this->stat($w, 'auctions');
            $this->log('auction', '{p} выигрывает аукцион: «{cell}» за {n}.', ['p' => $this->s['players'][$w]['name'], 'cell' => $cell['name'], 'n' => $a['bid']], ['pi' => $w, 'pos' => $pos, 'n' => -(int) $a['bid'], 'sold' => 1]);
        } else {
            $this->log('auction', 'Никто не купил «{cell}».', ['cell' => $cell['name']]);
        }
        $this->s['pending'] = ['type' => 'turn', 'double' => (bool) ($a['double'] ?? false)];
        $this->toPhase('act');
    }

    // ------------------------------------------------------------------ деньги и долги

    /**
     * Списывает $amount с игрока $pi в пользу $to (null = банк).
     * Если денег не хватает — фаза долга, после оплаты продолжится $then.
     */
    private function charge(int $pi, ?int $to, int $amount, string $reason, ?array $then = null): void
    {
        $p = &$this->s['players'][$pi];
        if ($p['cash'] >= $amount) {
            $p['cash'] -= $amount;
            if ($to !== null) {
                $this->s['players'][$to]['cash'] += $amount;
                $this->stat($to, 'earned', $amount);
            }
            $this->event('pay', ['from' => $pi, 'to' => $to, 'amount' => $amount]);
            if ($to !== null && preg_match('/^аренда «(.*)»$/u', $reason, $rm) === 1) {
                $this->log('pay', '{p} платит {n} игроку {to} (аренда «{cell}»).', ['p' => $p['name'], 'n' => $amount, 'to' => $this->s['players'][$to]['name'], 'cell' => $rm[1]], ['pi' => $pi, 'to' => $to, 'pos' => (int) $p['pos'], 'n' => $amount, 'rent' => 1]);
            } else {
                $this->log('pay', $to !== null ? '{p} платит {n} игроку {to} ({reason}).' : '{p} платит {n} ({reason}).', ['p' => $p['name'], 'n' => $amount, 'to' => $to !== null ? $this->s['players'][$to]['name'] : '', 'reason' => $reason], ['pi' => $pi, 'to' => $to, 'pos' => (int) $p['pos'], 'n' => $amount]);
            }
            unset($p);
            if ($then === null && in_array($this->s['phase'], ['roll', 'moving', 'branch', 'buy', 'debt', 'paying'], true)) {
                $this->toPhase('act');
            }
            return;
        }
        $this->log('debt', '{p} должен {n} ({reason}), а на руках {cash}. Нужно заложить имущество или продать дома.', ['p' => $p['name'], 'n' => $amount, 'reason' => preg_replace('/^аренда «(.*)»$/u', 'аренда', $reason) ?? $reason, 'cash' => $p['cash']]);
        unset($p);
        $this->s['phase'] = 'debt';
        $this->s['pending'] = [
            'type' => 'debt',
            'debtor' => $pi,
            'to' => $to,
            'amount' => $amount,
            'reason' => $reason,
            'then' => $then,
            'double' => (bool) ($this->s['pending']['double'] ?? false),
        ];
        $this->s['deadline'] = $this->now + $this->s['rules']['turn_seconds'];
    }

    private function payDebt(): void
    {
        $d = $this->s['pending'];
        $pi = (int) $d['debtor'];
        if ($this->s['players'][$pi]['cash'] < $d['amount']) {
            throw new GameError('Денег всё ещё не хватает');
        }
        $this->s['pending'] = ['type' => 'turn', 'double' => $d['double']];
        $this->s['phase'] = 'paying';
        $this->charge($pi, $d['to'], (int) $d['amount'], (string) $d['reason'], $d['then']);
        $this->resumeAfterDebt($pi, $d['then']);
    }

    private function resumeAfterDebt(int $pi, ?array $then): void
    {
        if ($then !== null && ($then['type'] ?? '') === 'move') {
            $this->startMove($pi, (int) $then['steps'], false);
            return;
        }
        $this->toPhase('act');
    }

    private function bankrupt(int $pi): void
    {
        $d = $this->s['pending'];
        $to = $d['to'] ?? null;
        $this->eliminate($pi, $to);
        if ($this->s['phase'] === 'finished') {
            return;
        }
        if ($this->s['turn'] === $pi) {
            $this->advanceTurn();
        } else {
            $this->s['pending'] = ['type' => 'turn', 'double' => (bool) ($d['double'] ?? false)];
            $this->toPhase('act');
        }
    }

    /** @param string $how как выбыл: resign — сдался сам, afk — пропустил три хода подряд */
    private function resign(int $pi, string $how = 'resign'): void
    {
        $wasTurn = $this->s['turn'] === $pi;
        $phase = $this->s['phase'];
        $this->log('out', '{p} сдаётся.', ['p' => $this->s['players'][$pi]['name']]);
        $this->eliminate($pi, null, $how);
        if ($this->s['phase'] === 'finished') {
            return;
        }
        if ($phase === 'auction') {
            $this->s['pending']['active'] = array_values(array_diff($this->s['pending']['active'], [$pi]));
            if ($this->s['pending']['bidder'] === $pi) {
                $this->s['pending']['bidder'] = null;
                $this->s['pending']['bid'] = 0;
            }
            $this->maybeCloseAuction();
            if ($wasTurn && $this->s['phase'] === 'act') {
                $this->advanceTurn();
            }
            return;
        }
        if ($wasTurn || ($phase === 'debt' && (int) ($this->s['pending']['debtor'] ?? -1) === $pi)) {
            if ($wasTurn) {
                $this->advanceTurn();
            } else {
                $this->s['pending'] = ['type' => 'turn', 'double' => false];
                $this->toPhase('act');
            }
        }
    }

    /** Выбывание: имущество кредитору (или банку), игрок вне игры. Круг и причина — для карточки в «Моих играх». */
    private function eliminate(int $pi, ?int $to, string $how = 'bankrupt'): void
    {
        $p = &$this->s['players'][$pi];
        $cash = max(0, $p['cash']);
        foreach ($this->s['props'] as $pos => $prop) {
            if ($prop['owner'] !== $pi) {
                continue;
            }
            $cell = $this->s['board']['cells'][$pos];
            $cash += intdiv($prop['houses'] * $cell['house'], 2);
            if ($to !== null) {
                $this->s['props'][$pos] = ['owner' => $to, 'houses' => 0, 'mortgaged' => $prop['mortgaged']];
            } else {
                unset($this->s['props'][$pos]);
            }
        }
        if ($to !== null) {
            $this->s['players'][$to]['cash'] += $cash;
            $this->s['players'][$to]['jail_cards'] += $p['jail_cards'];
        }
        $p['cash'] = 0;
        $p['jail_cards'] = 0;
        $p['out'] = true;
        $p['out_round'] = (int) $this->s['round'];
        $p['out_how'] = $how;
        $name = $p['name'];
        unset($p);
        foreach ($this->s['trades'] as $id => $t) {
            if ($t['status'] === 'open' && ($t['from'] === $pi || $t['to'] === $pi)) {
                $this->s['trades'][$id]['status'] = 'cancelled';
            }
        }
        $this->event('out', ['player' => $pi]);
        $this->log('out', $to !== null ? '{p} выбывает, имущество переходит игроку {to}.' : '{p} выбывает.', ['p' => $name, 'to' => $to !== null ? $this->s['players'][$to]['name'] : ''], ['pi' => $pi, 'to' => $to, 'pos' => (int) $this->s['players'][$pi]['pos']]);
        $alive = array_keys(array_filter($this->s['players'], static fn($x) => !$x['out']));
        if (!empty($this->s['rules']['teams'])) {
            $teams = array_unique(array_map(fn(int $i) => $this->s['players'][$i]['team'], $alive));
            if (count($teams) <= 1) {
                $this->finish($alive[0] ?? null);
            }
            return;
        }
        if (count($alive) <= 1) {
            $this->finish($alive[0] ?? null);
        }
    }

    /** Блиц: раздаёт каждому по $k случайных улиц, не собирая никому целую группу. */
    private function dealProperties(int $k): void
    {
        $free = [];
        foreach ($this->s['board']['cells'] as $pos => $c) {
            if ($c['type'] === 'property') {
                $free[] = $pos;
            }
        }
        foreach (array_keys($this->s['players']) as $pi) {
            $got = [];
            for ($n = 0; $n < $k && $free !== []; $n++) {
                for ($try = 0; $try < 20; $try++) {
                    $idx = $this->rand(0, count($free) - 1);
                    $pos = $free[$idx];
                    $this->s['props'][$pos] = ['owner' => $pi, 'houses' => 0, 'mortgaged' => false];
                    if (!$this->ownsGroup($pi, (int) $this->s['board']['cells'][$pos]['group']) || $try === 19) {
                        break;
                    }
                    unset($this->s['props'][$pos]);
                }
                array_splice($free, $idx, 1);
                $got[] = $this->s['board']['cells'][$pos]['name'];
            }
            $this->log('deal', '{p} получает: {list}.', ['p' => $this->s['players'][$pi]['name'], 'list' => implode(', ', $got)]);
        }
    }

    private function finishByCapital(): void
    {
        $best = null;
        $bestWorth = -1;
        foreach ($this->s['players'] as $i => $p) {
            if ($p['out']) {
                continue;
            }
            $w = $this->netWorth($i);
            if ($w > $bestWorth) {
                $bestWorth = $w;
                $best = $i;
            }
        }
        if (!empty($this->s['rules']['teams'])) {
            $sum = [0 => 0, 1 => 0];
            foreach ($this->s['players'] as $i => $p) {
                if (!$p['out']) {
                    $sum[$p['team']] += $this->netWorth($i);
                }
            }
            $team = $sum[1] > $sum[0] ? 1 : 0;
            foreach ($this->s['players'] as $i => $p) {
                if (!$p['out'] && $p['team'] === $team) {
                    $best = $i;
                    break;
                }
            }
            $this->log('finish', 'Партия окончена по времени. Капитал команд: {a} и {b}.', ['a' => $sum[0], 'b' => $sum[1]]);
            $this->finish($best);
            return;
        }
        $this->log('finish', 'Партия окончена по времени. Побеждает самый богатый.');
        $this->finish($best);
    }

    /** Капитал всех игроков на начало круга — для мест выбывших в итогах. Длинные партии прореживаются. */
    private function recordHistory(): void
    {
        $row = [];
        foreach ($this->s['players'] as $i => $p) {
            $row[] = $p['out'] ? 0 : $this->netWorth($i);
        }
        $h = $this->s['history'] ?? [];
        if ($h !== [] && $h[count($h) - 1]['r'] === (int) $this->s['round']) {
            array_pop($h);
        }
        $h[] = ['r' => (int) $this->s['round'], 'w' => $row];
        if (count($h) > self::HISTORY_SIZE) {
            $last = array_pop($h);
            $h = array_values(array_filter($h, static fn($k) => $k % 2 === 0, ARRAY_FILTER_USE_KEY));
            $h[] = $last;
        }
        $this->s['history'] = $h;
    }

    private function finish(?int $winner): void
    {
        $this->recordHistory();
        $this->s['phase'] = 'finished';
        $this->s['winner'] = $winner;
        $this->s['pending'] = null;
        $this->s['deadline'] = PHP_INT_MAX;
        $this->event('finish', ['winner' => $winner]);
        if ($winner !== null && !empty($this->s['rules']['teams'])) {
            $team = $this->s['players'][$winner]['team'];
            $this->s['winner_team'] = $team;
            $names = array_column(array_filter($this->s['players'], static fn($p) => $p['team'] === $team), 'name');
            $this->log('finish', 'Побеждает команда: {names}!', ['names' => implode(' & ', $names)], ['pi' => $winner]);
            return;
        }
        $this->log('finish', $winner !== null ? 'Победитель: {p}!' : 'Партия окончена.', $winner !== null ? ['p' => $this->s['players'][$winner]['name']] : [], ['pi' => $winner]);
    }

    /**
     * Места игроков в законченной партии (индексы, лучший первым): победитель (и его команда),
     * затем оставшиеся по капиталу, затем выбывшие — кто дольше продержался, тот выше.
     * @return list<int>
     */
    public static function placings(array $s): array
    {
        $e = new self($s, time());
        $alive = [];
        foreach ($s['history'] ?? [] as $k => $pt) {
            foreach ($pt['w'] as $i => $w) {
                if ($w > 0) {
                    $alive[$i] = $k;
                }
            }
        }
        $keys = [];
        foreach ($s['players'] as $i => $p) {
            $won = $s['winner'] === $i || (isset($s['winner_team']) && $p['team'] === $s['winner_team']) ? 1 : 0;
            $keys[$i] = [$won, $p['out'] ? 0 : 1, $p['out'] ? 0 : $e->netWorth($i), $alive[$i] ?? -1, -$i];
        }
        $idx = array_keys($s['players']);
        usort($idx, static fn(int $a, int $b): int => $keys[$b] <=> $keys[$a]);
        return $idx;
    }

    public function netWorth(int $pi): int
    {
        $w = $this->s['players'][$pi]['cash'] - (int) ($this->s['players'][$pi]['loan'] ?? 0);
        foreach ($this->s['props'] as $pos => $prop) {
            if ($prop['owner'] === $pi) {
                $c = $this->s['board']['cells'][$pos];
                $w += $prop['mortgaged'] ? intdiv($c['price'], 2) : $c['price'];
                $w += $prop['houses'] * $c['house'];
            }
        }
        return $w;
    }

    // ------------------------------------------------------------------ рента

    public function rent(int $pos): int
    {
        $cell = $this->s['board']['cells'][$pos];
        $prop = $this->s['props'][$pos];
        $owner = $prop['owner'];
        $closed = $this->s['closed'] ?? null;
        if (is_array($closed) && (int) $closed['round'] === (int) $this->s['round'] && $closed['type'] === $cell['type']) {
            return 0; // блэкаут или наводнение
        }
        if ($cell['type'] === 'railroad') {
            $n = $this->countOwned($owner, 'railroad');
            return $cell['rent'][min(3, max(0, $n - 1))];
        }
        if ($cell['type'] === 'utility') {
            $n = $this->countOwned($owner, 'utility');
            $sum = array_sum($this->s['dice'] ?? [3, 4]);
            return $sum * ($n >= 2 ? $cell['rent'][1] : $cell['rent'][0]);
        }
        $fest = self::festivalGroup($this->s) === (int) $cell['group'] ? 2 : 1;
        $h = (int) $prop['houses'];
        if ($h > 0) {
            return $cell['rent'][$h] * $fest;
        }
        $base = $cell['rent'][0] * $fest;
        if ($this->rule('rent_scale') === 'group') {
            $group = $this->groupCells((int) $cell['group']);
            $mine = count(array_filter($group, fn(int $g): bool => ($this->s['props'][$g]['owner'] ?? null) === $owner));
            // Без построек аренда берётся из той же карточки: вся группа — как с тремя домами, две улицы — как с одним, одна — двойная.
            return $mine >= count($group) ? (int) $cell['rent'][3] * $fest : ($mine >= 2 ? (int) $cell['rent'][1] * $fest : $base * 2);
        }
        if ($this->s['rules']['double_rent'] && $this->ownsGroup($owner, (int) $cell['group'])) {
            $base *= 2;
        }
        return $base;
    }

    private function countOwned(int $owner, string $type): int
    {
        $n = 0;
        foreach ($this->s['props'] as $pos => $prop) {
            if ($prop['owner'] === $owner && !$prop['mortgaged'] && $this->s['board']['cells'][$pos]['type'] === $type) {
                $n++;
            }
        }
        return $n;
    }

    /** @return int[] позиции улиц группы */
    public function groupCells(int $group): array
    {
        $out = [];
        foreach ($this->s['board']['cells'] as $pos => $c) {
            if ($c['type'] === 'property' && (int) $c['group'] === $group) {
                $out[] = (int) $pos;
            }
        }
        return $out;
    }

    public function ownsGroup(int $owner, int $group): bool
    {
        $cells = $this->groupCells($group);
        if ($cells === []) {
            return false;
        }
        foreach ($cells as $pos) {
            $o = $this->s['props'][$pos]['owner'] ?? null;
            // В командной игре группа считается собранной, если все улицы у команды.
            if ($o === null || !$this->allies($owner, (int) $o)) {
                return false;
            }
        }
        return true;
    }

    // ------------------------------------------------------------------ постройки и залог

    private function ownedBy(int $pi, int $pos): array
    {
        $prop = $this->s['props'][$pos] ?? null;
        if ($prop === null || $prop['owner'] !== $pi) {
            throw new GameError('Это не ваша клетка');
        }
        return $prop;
    }

    private function build(int $pi, int $pos, bool $isTurn): void
    {
        if (!$this->rule('build')) {
            throw new GameError('В этой версии строить нельзя');
        }
        if (!$isTurn || !in_array($this->s['phase'], ['roll', 'act'], true)) {
            throw new GameError('Строить можно только в свой ход');
        }
        $prop = $this->ownedBy($pi, $pos);
        $cell = $this->s['board']['cells'][$pos];
        if ($cell['type'] !== 'property') {
            throw new GameError('Строить можно только на улицах');
        }
        if (!$this->ownsGroup($pi, (int) $cell['group'])) {
            throw new GameError('Сначала соберите всю цветовую группу');
        }
        $minHouses = PHP_INT_MAX;
        foreach ($this->groupCells((int) $cell['group']) as $g) {
            if ($this->s['props'][$g]['mortgaged']) {
                throw new GameError('В группе есть заложенная улица');
            }
            $minHouses = min($minHouses, $this->s['props'][$g]['houses']);
        }
        if ($prop['houses'] >= self::MAX_HOUSES) {
            throw new GameError('Здесь уже отель');
        }
        if ($prop['houses'] > $minHouses) {
            throw new GameError('Стройте равномерно: сначала на других улицах группы');
        }
        if ($this->s['players'][$pi]['cash'] < $cell['house']) {
            throw new GameError('Не хватает денег на постройку');
        }
        $this->s['players'][$pi]['cash'] -= $cell['house'];
        $this->s['props'][$pos]['houses']++;
        $h = $this->s['props'][$pos]['houses'];
        $this->event('build', ['player' => $pi, 'pos' => $pos, 'houses' => $h]);
        $this->stat($pi, 'builds');
        $this->log('build', $h === 5 ? '{p} строит отель на «{cell}» за {n}.' : '{p} строит дом на «{cell}» за {n}.', ['p' => $this->s['players'][$pi]['name'], 'cell' => $cell['name'], 'n' => $cell['house']], ['pi' => $pi, 'pos' => $pos, 'h' => $h, 'n' => -(int) $cell['house']]);
    }

    private function sellHouse(int $pi, int $pos): void
    {
        $prop = $this->ownedBy($pi, $pos);
        $cell = $this->s['board']['cells'][$pos];
        if ($prop['houses'] <= 0) {
            throw new GameError('На этой улице нет построек');
        }
        $maxHouses = 0;
        foreach ($this->groupCells((int) $cell['group']) as $g) {
            $maxHouses = max($maxHouses, $this->s['props'][$g]['houses'] ?? 0);
        }
        if ($prop['houses'] < $maxHouses) {
            throw new GameError('Продавайте равномерно: сначала на других улицах группы');
        }
        $refund = intdiv($cell['house'], 2);
        $this->s['props'][$pos]['houses']--;
        $this->s['players'][$pi]['cash'] += $refund;
        $this->event('build', ['player' => $pi, 'pos' => $pos, 'houses' => $this->s['props'][$pos]['houses']]);
        $this->log('build', '{p} продаёт постройку на «{cell}» за {n}.', ['p' => $this->s['players'][$pi]['name'], 'cell' => $cell['name'], 'n' => $refund], ['pi' => $pi, 'pos' => $pos, 'sell' => 1, 'n' => $refund]);
    }

    private function mortgage(int $pi, int $pos): void
    {
        $prop = $this->ownedBy($pi, $pos);
        $cell = $this->s['board']['cells'][$pos];
        if ($prop['mortgaged']) {
            throw new GameError('Уже заложено');
        }
        if ($cell['type'] === 'property') {
            foreach ($this->groupCells((int) $cell['group']) as $g) {
                if (($this->s['props'][$g]['houses'] ?? 0) > 0) {
                    throw new GameError('Сначала продайте постройки в этой группе');
                }
            }
        }
        $credit = intdiv($cell['price'], 2);
        $this->s['props'][$pos]['mortgaged'] = true;
        $this->s['players'][$pi]['cash'] += $credit;
        $this->event('mortgage', ['player' => $pi, 'pos' => $pos, 'on' => true]);
        $this->log('mortgage', '{p} закладывает «{cell}» и получает {n}.', ['p' => $this->s['players'][$pi]['name'], 'cell' => $cell['name'], 'n' => $credit], ['pi' => $pi, 'pos' => $pos, 'on' => 1, 'n' => $credit]);
    }

    public static function unmortgageCost(int $price): int
    {
        return (int) ceil(intdiv($price, 2) * 1.1);
    }

    private function unmortgage(int $pi, int $pos): void
    {
        $prop = $this->ownedBy($pi, $pos);
        $cell = $this->s['board']['cells'][$pos];
        if (!$prop['mortgaged']) {
            throw new GameError('Клетка не заложена');
        }
        if ($this->s['phase'] === 'debt' && (int) $this->s['pending']['debtor'] === $pi) {
            throw new GameError('Сначала рассчитайтесь с долгом');
        }
        $cost = self::unmortgageCost($cell['price']);
        if ($this->s['players'][$pi]['cash'] < $cost) {
            throw new GameError("Нужно {$cost}, чтобы выкупить из залога");
        }
        $this->s['players'][$pi]['cash'] -= $cost;
        $this->s['props'][$pos]['mortgaged'] = false;
        $this->event('mortgage', ['player' => $pi, 'pos' => $pos, 'on' => false]);
        $this->log('mortgage', '{p} выкупает «{cell}» из залога за {n}.', ['p' => $this->s['players'][$pi]['name'], 'cell' => $cell['name'], 'n' => $cost], ['pi' => $pi, 'pos' => $pos, 'on' => 0, 'n' => -$cost]);
    }

    // ------------------------------------------------------------------ обмены

    private function tradeOffer(int $pi, array $cmd): void
    {
        $to = $this->playerIndex((int) ($cmd['to'] ?? 0));
        if ($to < 0 || $to === $pi || $this->s['players'][$to]['out']) {
            throw new GameError('Выберите другого игрока для сделки');
        }
        $t = [
            'from' => $pi,
            'to' => $to,
            'give' => array_values(array_unique(array_map('intval', (array) ($cmd['give'] ?? [])))),
            'get' => array_values(array_unique(array_map('intval', (array) ($cmd['get'] ?? [])))),
            'give_cash' => max(0, (int) ($cmd['give_cash'] ?? 0)),
            'get_cash' => max(0, (int) ($cmd['get_cash'] ?? 0)),
            'status' => 'open',
            'at' => $this->now,
            'round' => $this->s['round'],
        ];
        if ($t['give'] === [] && $t['get'] === [] ) {
            throw new GameError('В сделке должна быть хотя бы одна клетка');
        }
        $open = array_filter($this->s['trades'], static fn($x) => $x['status'] === 'open' && $x['from'] === $pi);
        if (count($open) >= 3) {
            throw new GameError('Не больше трёх открытых предложений одновременно');
        }
        $this->validateTrade($t);
        $id = $this->s['next_trade']++;
        $this->s['trades'][$id] = $t;
        // Храним только последние 20 сделок.
        if (count($this->s['trades']) > 20) {
            $this->s['trades'] = array_slice($this->s['trades'], -20, null, true);
        }
        $this->event('trade', ['id' => $id, 'status' => 'open']);
        $this->log('trade', '{p} предлагает сделку игроку {to}.', ['p' => $this->s['players'][$pi]['name'], 'to' => $this->s['players'][$to]['name']]);
    }

    private function validateTrade(array $t): void
    {
        foreach ([[$t['give'], $t['from']], [$t['get'], $t['to']]] as [$list, $owner]) {
            foreach ($list as $pos) {
                if (($this->s['props'][$pos]['owner'] ?? null) !== $owner) {
                    throw new GameError('В сделке клетка, которой у владельца уже нет');
                }
                $cell = $this->s['board']['cells'][$pos];
                if ($cell['type'] === 'property') {
                    foreach ($this->groupCells((int) $cell['group']) as $g) {
                        if (($this->s['props'][$g]['houses'] ?? 0) > 0) {
                            throw new GameError("Сначала продайте дома в группе «{$cell['name']}»");
                        }
                    }
                }
            }
        }
        if ($this->s['players'][$t['from']]['cash'] < $t['give_cash']) {
            throw new GameError('У предлагающего не хватает денег на доплату');
        }
        if ($this->s['players'][$t['to']]['cash'] < $t['get_cash']) {
            throw new GameError('У второй стороны не хватает денег на доплату');
        }
    }

    private function tradeRespond(int $pi, int $id, bool $accept): void
    {
        $t = $this->s['trades'][$id] ?? null;
        if ($t === null || $t['status'] !== 'open') {
            throw new GameError('Сделка уже закрыта');
        }
        if ($t['to'] !== $pi) {
            throw new GameError('Отвечать на сделку может только тот, кому она предложена');
        }
        if (!$accept) {
            $this->s['trades'][$id]['status'] = 'declined';
            $this->event('trade', ['id' => $id, 'status' => 'declined']);
            $this->log('trade', '{p} отклоняет сделку.', ['p' => $this->s['players'][$pi]['name']]);
            return;
        }
        $this->validateTrade($t);
        foreach ($t['give'] as $pos) {
            $this->s['props'][$pos]['owner'] = $t['to'];
        }
        foreach ($t['get'] as $pos) {
            $this->s['props'][$pos]['owner'] = $t['from'];
        }
        $this->s['players'][$t['from']]['cash'] += $t['get_cash'] - $t['give_cash'];
        $this->s['players'][$t['to']]['cash'] += $t['give_cash'] - $t['get_cash'];
        $this->s['trades'][$id]['status'] = 'accepted';
        $this->stat($t['from'], 'trades');
        $this->stat($t['to'], 'trades');
        $this->event('trade', ['id' => $id, 'status' => 'accepted']);
        $this->log('trade', '{p} принимает сделку от {from}.', ['p' => $this->s['players'][$pi]['name'], 'from' => $this->s['players'][$t['from']]['name']], ['pi' => $pi, 'to' => (int) $t['from'], 'cells' => array_values(array_map('intval', array_merge($t['give'], $t['get'])))]);
    }

    private function tradeCancel(int $pi, int $id): void
    {
        $t = $this->s['trades'][$id] ?? null;
        if ($t === null || $t['status'] !== 'open' || $t['from'] !== $pi) {
            throw new GameError('Эту сделку нельзя отменить');
        }
        $this->s['trades'][$id]['status'] = 'cancelled';
        $this->event('trade', ['id' => $id, 'status' => 'cancelled']);
    }

    // ------------------------------------------------------------------ карточки

    public static function deck(string $type): array
    {
        // «Сюрприз» (chance) и «Фонд» (chest): свои тексты и суммы.
        if ($type === 'chance') {
            return [
                ['text' => 'Попутный ветер: перейдите на «Старт».', 'kind' => 'move_type', 'cell' => 'go'],
                ['text' => 'Успеваете на электричку: пройдите до ближайшего вокзала.', 'kind' => 'move_type', 'cell' => 'railroad'],
                ['text' => 'Вызвали мастера: пройдите до ближайшей компании.', 'kind' => 'move_type', 'cell' => 'utility'],
                ['text' => 'Забыли ключи: вернитесь на 3 клетки назад.', 'kind' => 'back', 'n' => 3],
                ['text' => 'Ваше фото победило в конкурсе: 60.', 'kind' => 'money', 'amount' => 60],
                ['text' => 'Встали под знаком «Остановка запрещена»: штраф 20.', 'kind' => 'money', 'amount' => -20],
                ['text' => 'Ваш стартап купили: 140.', 'kind' => 'money', 'amount' => 140],
                ['text' => 'Капремонт: по 30 за каждый дом и 90 за отель.', 'kind' => 'repairs', 'house' => 30, 'hotel' => 90],
                ['text' => 'Угощаете всех кофе: заплатите каждому игроку по 40.', 'kind' => 'pay_each', 'amount' => 40],
                ['text' => 'Попались на камеру: отправляйтесь в тюрьму.', 'kind' => 'jail'],
                ['text' => 'Хороший адвокат: карточка освобождения из тюрьмы, её можно сохранить.', 'kind' => 'jail_card'],
                ['text' => 'Зелёная волна: пройдите на 4 клетки вперёд.', 'kind' => 'forward', 'n' => 4],
            ];
        }
        return [
            ['text' => 'Годовая премия: перейдите на «Старт».', 'kind' => 'move_type', 'cell' => 'go'],
            ['text' => 'Нашли клад на даче: 180.', 'kind' => 'money', 'amount' => 180],
            ['text' => 'Разбили телефон: ремонт 60.', 'kind' => 'money', 'amount' => -60],
            ['text' => 'Продали старый велосипед: 40.', 'kind' => 'money', 'amount' => 40],
            ['text' => 'Кешбэк за год: 90.', 'kind' => 'money', 'amount' => 90],
            ['text' => 'Вернули переплату за свет: 30.', 'kind' => 'money', 'amount' => 30],
            ['text' => 'Выигрыш в лотерею: 110.', 'kind' => 'money', 'amount' => 110],
            ['text' => 'Новоселье: каждый игрок дарит вам 15.', 'kind' => 'collect_each', 'amount' => 15],
            ['text' => 'Штраф за шумную вечеринку: 80.', 'kind' => 'money', 'amount' => -80],
            ['text' => 'Курсы программирования: 70.', 'kind' => 'money', 'amount' => -70],
            ['text' => 'Ремонт дорог у ваших домов: по 35 за дом и 120 за отель.', 'kind' => 'repairs', 'house' => 35, 'hotel' => 120],
            ['text' => 'Неоплаченные штрафы: отправляйтесь в тюрьму.', 'kind' => 'jail'],
            ['text' => 'Связи в мэрии: карточка освобождения из тюрьмы, её можно сохранить.', 'kind' => 'jail_card'],
        ];
    }

    /** Колода партии: у тематического поля своя, иначе обычная. */
    private function deckCards(string $type): array
    {
        return BoardThemes::deck((string) ($this->s['board']['theme'] ?? ''), $type) ?? self::deck($type);
    }

    private function shuffledDeck(string $type): array
    {
        $order = array_keys($this->deckCards($type));
        for ($i = count($order) - 1; $i > 0; $i--) {
            $j = $this->rand(0, $i);
            [$order[$i], $order[$j]] = [$order[$j], $order[$i]];
        }
        return $order;
    }

    private function drawCard(int $pi, string $type): void
    {
        $this->cardDrawn = true;
        $cashBefore = array_map(static fn($p) => (int) $p['cash'], $this->s['players']);
        $this->s['card_no'] = (int) ($this->s['card_no'] ?? 0) + 1;
        $no = $this->s['card_no'];
        $this->applyCard($pi, $type);
        // Карточка для показа всем: текст и кому сколько изменилось (после всех последствий).
        if (($this->s['last_card']['n'] ?? 0) === $no) {
            $delta = [];
            foreach ($this->s['players'] as $i => $p) {
                $d = (int) $p['cash'] - $cashBefore[$i];
                if ($d !== 0) {
                    $delta[$i] = $d;
                }
            }
            $this->s['last_card']['delta'] = $delta;
            if ($this->s['phase'] === 'debt' && (int) ($this->s['pending']['debtor'] ?? -1) === $pi) {
                $this->s['last_card']['debt'] = (int) $this->s['pending']['amount'];
            }
        }
    }

    private function applyCard(int $pi, string $type): void
    {
        if (($this->s['decks'][$type] ?? []) === []) {
            $this->s['decks'][$type] = $this->shuffledDeck($type);
        }
        $idx = array_shift($this->s['decks'][$type]);
        $card = $this->deckCards($type)[$idx] ?? $this->deckCards($type)[0];
        $p = &$this->s['players'][$pi];
        $theme = (string) ($this->s['board']['theme'] ?? '');
        $this->event('card', ['player' => $pi, 'deck' => $type, 'deck_name' => BoardThemes::deckName($theme, $type), 'text' => $card['text']]);
        $this->s['last_card'] = [
            'n' => (int) $this->s['card_no'],
            'player' => $pi,
            'round' => (int) $this->s['round'],
            'deck' => $type,
            'deck_name' => BoardThemes::exists($theme) ? BoardThemes::deckName($theme, $type) : ($type === 'chance' ? 'Сюрприз' : 'Фонд'),
            'text' => $card['text'],
            'delta' => [],
        ];
        if (BoardThemes::exists($theme)) {
            $this->log('card', '{deck} для {p}: {text}', ['deck' => BoardThemes::deckName($theme, $type), 'p' => $p['name'], 'text' => $card['text']], ['pi' => $pi, 'pos' => (int) $p['pos'], 'deck' => $type]);
        } else {
            $this->log('card', $type === 'chance' ? 'Сюрприз для {p}: {text}' : 'Фонд для {p}: {text}', ['p' => $p['name'], 'text' => $card['text']], ['pi' => $pi, 'pos' => (int) $p['pos'], 'deck' => $type]);
        }
        switch ($card['kind']) {
            case 'money':
                if ($card['amount'] >= 0) {
                    $p['cash'] += $card['amount'];
                    unset($p);
                    $this->toPhase('act');
                } else {
                    unset($p);
                    $this->charge($pi, null, -$card['amount'], 'карточка');
                }
                return;
            case 'repairs':
                $sum = 0;
                foreach ($this->s['props'] as $prop) {
                    if ($prop['owner'] === $pi) {
                        $sum += $prop['houses'] === 5 ? $card['hotel'] : $prop['houses'] * $card['house'];
                    }
                }
                unset($p);
                $sum > 0 ? $this->charge($pi, null, $sum, 'ремонт') : $this->toPhase('act');
                return;
            case 'collect_each':
                foreach ($this->s['players'] as $i => $o) {
                    if ($i !== $pi && !$o['out']) {
                        $amt = min($card['amount'], max(0, $o['cash']));
                        $this->s['players'][$i]['cash'] -= $amt;
                        $p['cash'] += $amt;
                    }
                }
                unset($p);
                $this->toPhase('act');
                return;
            case 'pay_each':
                $others = array_filter($this->s['players'], static fn($o, $i) => $i !== $pi && !$o['out'], ARRAY_FILTER_USE_BOTH);
                $total = $card['amount'] * count($others);
                unset($p);
                if ($this->s['players'][$pi]['cash'] >= $total) {
                    foreach (array_keys($others) as $i) {
                        $this->s['players'][$i]['cash'] += $card['amount'];
                    }
                    $this->s['players'][$pi]['cash'] -= $total;
                    $this->toPhase('act');
                } else {
                    // Не хватает наличных — долг банку на всю сумму (упрощение правил).
                    $this->charge($pi, null, $total, 'выплата игрокам');
                }
                return;
            case 'jail':
                unset($p);
                $this->sendToJail($pi);
                $this->toPhase('act');
                return;
            case 'jail_card':
                $p['jail_cards']++;
                unset($p);
                $this->toPhase('act');
                return;
            case 'move_type':
                unset($p);
                $target = $this->nearestOfType($this->s['players'][$pi]['pos'], $card['cell']);
                if ($target < 0) {
                    $this->toPhase('act');
                    return;
                }
                $this->walkTo($pi, $target);
                return;
            case 'forward':
                unset($p);
                $this->s['pending'] = ['type' => 'move', 'steps' => $card['n'], 'double' => (bool) ($this->s['pending']['double'] ?? false), 'path' => []];
                $this->continueMove($pi);
                return;
            case 'back':
                $pos = $p['pos'];
                for ($i = 0; $i < $card['n']; $i++) {
                    $pos = $this->predecessor($pos);
                }
                $p['pos'] = $pos;
                $p['from'] = null;
                unset($p);
                $this->event('teleport', ['player' => $pi, 'to' => $pos]);
                $this->land($pi);
                return;
        }
        unset($p);
        $this->toPhase('act');
    }

    /** Идёт по основному маршруту (первые выходы) до клетки; получает зарплату за «Старт». */
    private function walkTo(int $pi, int $target): void
    {
        $double = (bool) ($this->s['pending']['double'] ?? false);
        $this->s['pending'] = ['type' => 'move', 'steps' => 0, 'double' => $double, 'path' => []];
        $guard = 0;
        while ($this->s['players'][$pi]['pos'] !== $target && $guard++ < 500) {
            $this->stepTo($pi, (int) $this->s['board']['links'][$this->s['players'][$pi]['pos']][0]);
        }
        $this->event('move', ['player' => $pi, 'path' => $this->s['pending']['path']]);
        $this->s['pending'] = ['type' => 'turn', 'double' => $double];
        $this->land($pi);
    }

    /** Ближайшая клетка типа $type по основному маршруту (вперёд). */
    private function nearestOfType(int $from, string $type): int
    {
        $pos = $from;
        $n = count($this->s['board']['cells']);
        for ($i = 0; $i < $n + 1; $i++) {
            $pos = (int) $this->s['board']['links'][$pos][0];
            if ($this->s['board']['cells'][$pos]['type'] === $type) {
                return $pos;
            }
        }
        return -1;
    }

    private function predecessor(int $pos): int
    {
        foreach ($this->s['board']['links'] as $from => $outs) {
            if (($outs[0] ?? null) === $pos) {
                return (int) $from;
            }
        }
        foreach ($this->s['board']['links'] as $from => $outs) {
            if (in_array($pos, $outs, true)) {
                return (int) $from;
            }
        }
        return $pos;
    }

    // ------------------------------------------------------------------ служебное

    private function requireTurn(bool $ok, string $phase): void
    {
        if (!$ok) {
            throw new GameError('Сейчас не ваш ход');
        }
        if ($this->s['phase'] !== $phase) {
            throw new GameError('Сейчас это действие недоступно');
        }
    }

    public function playerIndex(int $playerId): int
    {
        foreach ($this->s['players'] as $i => $p) {
            if ($p['id'] === $playerId) {
                return $i;
            }
        }
        return -1;
    }

    private function nextDie(): int
    {
        if ($this->forcedDice !== []) {
            return array_shift($this->forcedDice);
        }
        $this->s['roll_no']++;
        return FairDice::die($this->s['seed'], $this->s['roll_no'], 0);
    }

    private function rand(int $min, int $max): int
    {
        $this->s['rng_no']++;
        return $min + (FairDice::die($this->s['seed'], -$this->s['rng_no'], 1, $max - $min + 1) - 1);
    }

    private function event(string $type, array $data): void
    {
        $this->events[] = ['type' => $type] + $data;
    }

    /** Счётчики для заданий сезона: buys, auctions, builds, forks, trades, earned. */
    private function stat(int $pi, string $key, int $n = 1): void
    {
        $this->s['players'][$pi]['stats'][$key] = ($this->s['players'][$pi]['stats'][$key] ?? 0) + $n;
    }

    /**
     * Запись броска для проверки честности после партии: номер последнего броска и выпавшие значения.
     * null — в этом шаге кубики не бросались.
     */
    public static function diceRecord(array $s, int $rollNoBefore): ?array
    {
        if ((int) $s['roll_no'] === $rollNoBefore || !$s['dice']) {
            return null;
        }
        return ['rn' => (int) $s['roll_no'], 'dice' => $s['dice']];
    }

    /**
     * Запись журнала: m — готовый русский текст, f/a — шаблон и параметры для перевода на клиенте.
     * @param array<string, scalar> $params
     */
    private function log(string $kind, string $text, array $params = [], ?array $fx = null): void
    {
        $entry = ['t' => $this->now, 'k' => $kind, 'm' => $text];
        if ($fx !== null) {
            // Данные для анимации на клетке: pos — клетка, pi — игрок, to — второй игрок, n — сумма.
            $entry['x'] = $fx;
        }
        if ($params !== []) {
            $repl = [];
            foreach ($params as $k => $v) {
                $repl['{' . $k . '}'] = (string) $v;
            }
            $entry['m'] = strtr($text, $repl);
            $entry['f'] = $text;
            $entry['a'] = $params;
        }
        $this->s['log'][] = $entry;
        if (count($this->s['log']) > self::LOG_SIZE) {
            $this->s['log'] = array_slice($this->s['log'], -self::LOG_SIZE);
        }
    }

    /**
     * Состояние для показа игроку: без сида, с доступными действиями.
     */
    public static function view(array $s, ?int $viewerPlayerId): array
    {
        $e = new self($s, time());
        $me = $viewerPlayerId !== null ? $e->playerIndex($viewerPlayerId) : -1;
        $out = $s;
        unset($out['seed'], $out['decks'], $out['rng_no']);
        if ($s['phase'] === 'finished') {
            $out['seed'] = $s['seed'];
        } else {
            // История капитала (для мест выбывших) и доходы улиц нужны только в итогах — не гоняем их в каждом опросе.
            unset($out['history'], $out['income'], $out['top_rent']);
        }
        $out['me'] = $me;
        $out['now'] = time();
        foreach ($out['players'] as $i => $p) {
            $out['players'][$i]['worth'] = $e->netWorth($i);
        }
        $out['trades'] = array_filter($s['trades'], static fn($t) => $t['status'] === 'open' || $t['at'] > time() - 30);
        $out['actions'] = $me >= 0 ? $e->actionsFor($me) : [];
        return $out;
    }

    /** Список доступных действий (для кнопок клиента). */
    public function actionsFor(int $pi): array
    {
        $s = $this->s;
        $p = $s['players'][$pi];
        if ($s['phase'] === 'finished' || $p['out']) {
            return [];
        }
        $a = [];
        $isTurn = $s['turn'] === $pi;
        if ($isTurn) {
            switch ($s['phase']) {
                case 'roll':
                    $a[] = 'roll';
                    if ($p['jail'] > 0) {
                        if ($p['cash'] >= self::BAIL) {
                            $a[] = 'pay_bail';
                        }
                        if ($p['jail_cards'] > 0) {
                            $a[] = 'use_jail_card';
                        }
                    }
                    break;
                case 'branch':
                    $a[] = 'choose_path';
                    break;
                case 'buy':
                    $a[] = 'decline';
                    if ($p['cash'] >= $s['board']['cells'][$s['pending']['pos']]['price']) {
                        $a[] = 'buy';
                    }
                    break;
                case 'act':
                    $a[] = 'end_turn';
                    if (!empty($s['auto_end'])) {
                        $a[] = 'hold';
                    }
                    break;
            }
        }
        if (!empty($s['rules']['loans']) && (int) ($p['loan'] ?? 0) + self::LOAN_STEP <= self::LOAN_MAX
            && (($isTurn && in_array($s['phase'], ['roll', 'act'], true)) || ($s['phase'] === 'debt' && (int) $s['pending']['debtor'] === $pi))) {
            $a[] = 'loan';
        }
        if ((int) ($p['loan'] ?? 0) > 0 && $isTurn && in_array($s['phase'], ['roll', 'act'], true) && $p['cash'] > 0) {
            $a[] = 'repay';
        }
        if ($s['phase'] === 'debt' && (int) $s['pending']['debtor'] === $pi) {
            $a[] = 'bankrupt';
            if ($p['cash'] >= $s['pending']['amount']) {
                $a[] = 'pay_debt';
            }
        }
        if ($s['phase'] === 'auction' && in_array($pi, $s['pending']['active'], true)) {
            $a[] = 'bid';
            if ($s['pending']['bidder'] !== $pi) {
                $a[] = 'pass';
            }
        }
        $a[] = 'trade_offer';
        $a[] = 'resign';
        return $a;
    }
}
