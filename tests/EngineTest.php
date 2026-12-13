<?php
declare(strict_types=1);

use Stain\Game\Board;
use Stain\Game\Bot;
use Stain\Game\Engine;
use Stain\Game\FairDice;
use Stain\Game\GameError;

final class EngineTest
{
    private const T0 = 1_800_000_000;

    public static function run(): void
    {
        self::testAdvice();
        self::testBoardsValid();
        self::testRollMovesAndOffersPurchase();
        self::testOnlyCurrentPlayerMayRoll();
        self::testRentIsChargedAutomatically();
        self::testBranchPausesAndChoosingContinues();
        self::testBranchDirections();
        self::testDebtAndBankruptcyFinishesGame();
        self::testTradeNeedsTargetConsent();
        self::testAuctionAfterDecline();
        self::testEvenBuilding();
        self::testThreeDoublesSendToJail();
        self::testDurationLimitFinishes();
        self::testFairDiceDeterministic();
        self::testBotProposesGroupTrade();
        self::testEloRating();
        self::testAfkAutopilotIsConservative();
        self::testRuleModes();
        self::testTeams();
        self::testCreditNoJailSpeed();
        self::testBotLevels();
        self::testDiceRecordsMatchFairDice();
        self::testQuestSelection();
        self::testBotSimulation();
        self::testCardShownAndTurnAutoEnds();
    }

    private static function testAfkAutopilotIsConservative(): void
    {
        // Два человека; первый не отвечает. Автоход не покупает и не строит за него, после трёх пропущенных ходов — выбывает.
        $e = self::newGame();
        $t = self::T0;
        for ($i = 0; $i < 200 && !$e->state()['players'][0]['out']; $i++) {
            $s = $e->state();
            if ($s['phase'] === 'finished') {
                break;
            }
            if ($e->responsibleIndex() === 1 && $s['phase'] !== 'auction') {
                $e->apply(102, \Stain\Game\Bot::fallback($s, 1));
                continue;
            }
            $t = max($t, (int) $s['deadline']) + 1;
            $e = new Engine($e->state(), $t);
            $e->tick();
        }
        $s = $e->state();
        self::assertTrue($s['players'][0]['out'], 'выбыл после трёх пропущенных ходов');
        self::assertTrue(($s['players'][0]['stats']['buys'] ?? 0) === 0 && ($s['players'][0]['stats']['builds'] ?? 0) === 0, 'автоход не тратит деньги игрока');
        $rolls = count(array_filter($s['log'], static fn($l) => $l['k'] === 'dice' && str_starts_with($l['m'], $s['players'][0]['name'])));
        self::assertTrue($rolls >= 2, 'до выбывания успел пропустить несколько ходов, а не один');
    }

    private static function testRuleModes(): void
    {
        $mk = static fn(string $mode, array $extra = []) => new Engine(
            Engine::create(Board::classic(), [['id' => 101, 'name' => 'И1'], ['id' => 102, 'name' => 'И2']], ['mode' => $mode] + $extra, 'mode-seed', self::T0),
            self::T0 + 1
        );
        // Неизвестная версия — классика; старые партии без mode читаются как классика.
        self::assertTrue(Engine::normalizeRules(['mode' => 'xxx'])['mode'] === 'classic', 'неизвестная версия → классика');
        self::assertTrue(Engine::normalizeRules(['mode' => 'auction'])['start_cash'] === 2000, 'пресет «Торгов»: 2000');
        self::assertTrue(Engine::normalizeRules(['mode' => 'auction', 'start_cash' => 1000])['start_cash'] === 1000, 'создатель меняет капитал');
        self::assertTrue(Engine::normalizeRules(['mode' => 'auction', 'auction' => false])['auction'] === true, 'аукцион в «Торгах» не выключить');

        // Блиц: по две улицы каждому, без полной группы, конец после 25 кругов.
        $e = $mk('blitz');
        $s = $e->state();
        $owned = [0 => 0, 1 => 0];
        foreach ($s['props'] as $pr) {
            $owned[$pr['owner']]++;
        }
        self::assertTrue($owned === [0 => 2, 1 => 2], 'Блиц: по две улицы на старте');
        foreach ([0, 1] as $pi) {
            foreach (array_unique(array_map(fn($pos) => $s['board']['cells'][$pos]['group'], array_keys(array_filter($s['props'], fn($p) => $p['owner'] === $pi)))) as $g) {
                self::assertTrue(!$e->ownsGroup($pi, (int) $g), 'Блиц: целую группу не раздаём');
            }
        }
        $s['round'] = 25;
        $s['turn'] = 1;
        $s['phase'] = 'act';
        $s['pending'] = ['type' => 'turn', 'double' => false];
        $e = new Engine($s, self::T0 + 5);
        $e->apply(102, ['action' => 'end_turn']);
        self::assertTrue($e->state()['phase'] === 'finished', 'Блиц: после 25 кругов победа по капиталу');

        // Рантье: строить нельзя, аренда ×2 / ×8.
        $e = $mk('landlord');
        $e->forceDice(1, 3);
        $e->apply(101, ['action' => 'roll']);
        $e->apply(101, ['action' => 'buy']); // Рябиновая (4), группа 0 = {1, 2, 4}
        self::assertTrue($e->rent(4) === self::R(4, 0) * 2, 'Рантье: одна улица — ×2');
        $s = $e->state();
        $s['props'][1] = ['owner' => 0, 'houses' => 0, 'mortgaged' => false];
        $s['props'][2] = ['owner' => 0, 'houses' => 0, 'mortgaged' => false];
        $e = new Engine($s, self::T0 + 2);
        self::assertTrue($e->rent(4) === self::R(4, 3), 'Рантье: вся группа — как с тремя домами');
        self::expectError(fn() => $e->apply(101, ['action' => 'build', 'pos' => 4]), 'Рантье: строить нельзя');

        // Торги: свободная клетка сразу уходит с аукциона, купить по цене нельзя.
        $e = $mk('auction');
        $e->forceDice(1, 3);
        $e->apply(101, ['action' => 'roll']);
        $s = $e->state();
        self::assertTrue($s['phase'] === 'auction' && (int) $s['pending']['pos'] === 4, 'Торги: сразу аукцион');
        self::expectError(fn() => $e->apply(101, ['action' => 'buy']), 'Торги: прямая покупка запрещена');

        // Каждая версия доигрывается ботами.
        foreach (array_diff(array_keys(Engine::MODES), ['teams']) as $mode) {
            $done = 0;
            for ($g = 0; $g < 6; $g++) {
                $players = [];
                for ($i = 1; $i <= 2 + $g % 3; $i++) {
                    $players[] = ['id' => $i, 'name' => "Бот{$i}", 'bot' => true];
                }
                $now = self::T0;
                $state = Engine::create($g % 2 ? Board::crossroads() : Board::classic(), $players, ['mode' => $mode, 'turn_seconds' => 30, 'duration_minutes' => 0], "m-{$mode}-{$g}", $now);
                for ($step = 0; $step < 8000 && $state['phase'] !== 'finished'; $step++) {
                    $now += 2;
                    $x = new Engine($state, $now);
                    $x->tick();
                    $state = $x->state();
                }
                $done += $state['phase'] === 'finished' ? 1 : 0;
            }
            self::assertTrue($done >= 5, "версия {$mode}: боты доигрывают ({$done} из 6)");
        }
    }

    private static function testTeams(): void
    {
        $pl = [];
        for ($i = 1; $i <= 4; $i++) {
            $pl[] = ['id' => 100 + $i, 'name' => "И{$i}"];
        }
        self::expectError(fn() => Engine::create(Board::classic(), array_slice($pl, 0, 3), ['mode' => 'teams'], 't', self::T0), 'команды: нужно ровно четверо');
        $s = Engine::create(Board::classic(), $pl, ['mode' => 'teams'], 'teams-seed', self::T0);
        self::assertTrue(array_column($s['players'], 'team') === [0, 1, 0, 1], 'команды через одного');
        // Союзник не платит аренду; группа на двоих считается собранной.
        $s['props'][1] = ['owner' => 2, 'houses' => 0, 'mortgaged' => false];
        $s['props'][2] = ['owner' => 2, 'houses' => 0, 'mortgaged' => false];
        $s['props'][4] = ['owner' => 0, 'houses' => 0, 'mortgaged' => false];
        $e = new Engine($s, self::T0 + 1);
        self::assertTrue($e->ownsGroup(0, 0) && $e->ownsGroup(2, 0) && !$e->ownsGroup(1, 0), 'группа собрана командой');
        self::assertTrue($e->rent(4) === self::R(4, 0) * 2, 'двойная аренда за командную группу');
        $e->forceDice(1, 3);
        $e->apply(101, ['action' => 'roll']); // И1 на своей клетке 4
        $e->apply(101, ['action' => 'end_turn']);
        $e->forceDice(3, 1);
        $e->apply(102, ['action' => 'roll']); // И2 (команда Б) на клетке 4 — платит
        self::assertTrue($e->state()['players'][1]['cash'] === 1500 - self::R(4, 0) * 2, 'сопернику аренда');
        $e->apply(102, ['action' => 'end_turn']);
        $e->forceDice(1, 3);
        $e->apply(103, ['action' => 'roll']); // И3 — союзник владельца
        self::assertTrue($e->state()['players'][2]['cash'] === 1500, 'союзнику аренды нет');
        // Подарок союзнику, но не сопернику.
        $before = $e->state()['players'][0]['cash'];
        $e->apply(103, ['action' => 'gift', 'to' => 101, 'amount' => 200]);
        self::assertTrue($e->state()['players'][2]['cash'] === 1300 && $e->state()['players'][0]['cash'] === $before + 200, 'деньги переданы союзнику');
        self::expectError(fn() => $e->apply(103, ['action' => 'gift', 'to' => 102, 'amount' => 10]), 'сопернику дарить нельзя');
        // Победа команды: выбывает вся команда Б.
        $s = $e->state();
        $s['players'][1]['out'] = true;
        $e = new Engine($s, self::T0 + 9);
        $e->apply(104, ['action' => 'resign']);
        $s = $e->state();
        self::assertTrue($s['phase'] === 'finished' && $s['winner_team'] === 0, 'побеждает команда А');
        self::assertTrue(\Stain\Services\GameService::isWinner($s, 2) && !\Stain\Services\GameService::isWinner($s, 1), 'союзник победителя тоже победил');
        // Боты доигрывают командную партию.
        $done = 0;
        for ($g = 0; $g < 6; $g++) {
            $bots = array_map(static fn($p) => $p + ['bot' => true], $pl);
            $now = self::T0;
            $st = Engine::create($g % 2 ? Board::crossroads() : Board::classic(), $bots, ['mode' => 'teams'], "tm-{$g}", $now);
            for ($k = 0; $k < 10000 && $st['phase'] !== 'finished'; $k++) {
                $now += 2;
                $x = new Engine($st, $now);
                $x->tick();
                $st = $x->state();
            }
            $done += $st['phase'] === 'finished' ? 1 : 0;
        }
        self::assertTrue($done >= 5, "командные партии ботов доходят до конца ({$done} из 6)");
    }

    private static function testCreditNoJailSpeed(): void
    {
        $mk = static fn(string $mode) => new Engine(
            Engine::create(Board::classic(), [['id' => 101, 'name' => 'И1'], ['id' => 102, 'name' => 'И2']], ['mode' => $mode], 'm3-seed', self::T0),
            self::T0 + 1
        );
        // Кредит: займы до 1500, капитал уменьшается, проценты на «Старте», погашение.
        $e = $mk('credit');
        self::expectError(fn() => $mk('classic')->apply(101, ['action' => 'loan']), 'займ только в «Кредите»');
        $e->apply(101, ['action' => 'loan']);
        $e->apply(101, ['action' => 'loan']);
        $e->apply(101, ['action' => 'loan']);
        self::expectError(fn() => $e->apply(101, ['action' => 'loan']), 'предел займов');
        $s = $e->state();
        self::assertTrue($s['players'][0]['cash'] === 3000 && $s['players'][0]['loan'] === 1500 && $e->netWorth(0) === 1500, 'займ: деньги есть, капитал прежний');
        $e->apply(101, ['action' => 'repay', 'amount' => 1000]);
        self::assertTrue($e->state()['players'][0]['loan'] === 500 && $e->state()['players'][0]['cash'] === 2000, 'частичное погашение');
        $s = $e->state();
        $s['players'][0]['pos'] = 38;
        $e = new Engine($s, self::T0 + 2);
        $e->forceDice(1, 2); // 38 → 1 через «Старт»
        $e->apply(101, ['action' => 'roll']);
        self::assertTrue($e->state()['players'][0]['cash'] === 2000 + 200 - 50, 'проценты 10% на «Старте»');

        // Без тюрьмы: «В тюрьму» — штраф 100, фишка на месте, ход закончен.
        $e = $mk('nojail');
        $s = $e->state();
        $s['players'][0]['pos'] = 27;
        $e = new Engine($s, self::T0 + 2);
        $e->forceDice(1, 2); // 27 → 30 «В тюрьму»
        $e->apply(101, ['action' => 'roll']);
        $s = $e->state();
        self::assertTrue($s['players'][0]['jail'] === 0 && $s['players'][0]['pos'] === 30 && $s['players'][0]['cash'] === 1400, 'без тюрьмы: штраф 100');

        // Скорость: третий кубик 1–3 добавляется к ходу.
        $e = $mk('speed');
        $e->forceDice(1, 2, 5); // третий кубик: (5-1)%3+1 = 2
        $e->apply(101, ['action' => 'roll']);
        $s = $e->state();
        self::assertTrue($s['dice'] === [1, 2, 2] && $s['players'][0]['pos'] === 5, 'скорость: 1+2+2 = 5 клеток');
    }

    private static function testBotLevels(): void
    {
        self::assertTrue(Engine::normalizeRules(['bot_level' => 'zzz'])['bot_level'] === 'normal', 'неизвестный уровень → обычный');
        $mk = static function (string $level): array {
            $s = Engine::create(Board::classic(), [['id' => 1, 'name' => 'Б1', 'bot' => true], ['id' => 2, 'name' => 'Б2', 'bot' => true]], ['bot_level' => $level], 'lvl', self::T0);
            // Б2 владеет Береговой (7); Б1 стоит на Речной (8) — покупка не даст сопернику собрать группу.
            $s['props'][7] = ['owner' => 1, 'houses' => 0, 'mortgaged' => false];
            $s['phase'] = 'buy';
            $s['pending'] = ['type' => 'turn', 'pos' => 8, 'double' => false];
            $s['players'][0]['cash'] = 200; // после покупки 90: меньше запаса обычного бота
            return $s;
        };
        self::assertTrue(Bot::decide($mk('normal'), 0)['action'] === 'decline', 'обычный бот бережёт запас');
        self::assertTrue(Bot::decide($mk('hard'), 0)['action'] === 'buy', 'сильный перехватывает улицу из группы соперника');
        $s = $mk('easy');
        $s['players'][0]['cash'] = 1000;
        self::assertTrue(Bot::decide($s, 0)['action'] === 'buy' && Bot::tradeMove($s, 0) === null, 'лёгкий покупает при большом запасе и не торгует');
        $s['players'][0]['cash'] = 300;
        self::assertTrue(Bot::decide($s, 0)['action'] === 'decline', 'лёгкий осторожничает');
        // Автоход за человека не зависит от уровня ботов.
        $s['players'][0]['bot'] = false;
        self::assertTrue(Bot::level($s, 0) === 'normal', 'за человека — обычный уровень');
    }

    private static function testDiceRecordsMatchFairDice(): void
    {
        // Записи бросков пересчитываются из раскрытого seed по номеру броска.
        $state = Engine::create(Board::crossroads(), [['id' => 1, 'name' => 'Б1', 'bot' => true], ['id' => 2, 'name' => 'Б2', 'bot' => true]], ['mode' => 'speed'], 'replay-seed', self::T0);
        $recs = [];
        $now = self::T0;
        for ($i = 0; $i < 300 && $state['phase'] !== 'finished'; $i++) {
            $now += 2;
            $e = new Engine($state, $now);
            if ($e->tick()) {
                $state = $e->state();
                $r = Engine::diceRecord($state, $e->rollNoAtStart());
                if ($r !== null) {
                    $recs[] = $r;
                }
            }
        }
        $prev = 0;
        $checked = 0;
        foreach ($recs as $f) {
            $from = $f['rn'] - count($f['dice']) + 1;
            self::assertTrue($from === $prev + 1, 'броски записаны без пропусков');
            foreach ($f['dice'] as $k => $v) {
                $d = \Stain\Game\FairDice::die($state['seed'], $from + $k, 0);
                self::assertTrue(($k === 2 ? ($d - 1) % 3 + 1 : $d) === $v, 'бросок совпадает с пересчётом');
                $checked++;
            }
            $prev = $f['rn'];
        }
        self::assertTrue($checked > 30, 'записано достаточно бросков');
    }

    private static function testQuestSelection(): void
    {
        $now = new \DateTimeImmutable('2026-12-13 20:59:00 UTC'); // 23:59 по Москве, воскресенье
        $a = \Stain\Shop\Catalog::activeQuests(7, $now);
        self::assertTrue(array_keys($a) === ['d:2026-12-13', 'w:2026-W50'], 'период по Москве');
        self::assertTrue(count($a['d:2026-12-13']) === \Stain\Shop\Catalog::DAILY_PICK, 'три ежедневных');
        self::assertTrue($a === \Stain\Shop\Catalog::activeQuests(7, $now), 'выбор детерминирован');
        $b = \Stain\Shop\Catalog::activeQuests(7, $now->modify('+2 minutes'));
        self::assertTrue(array_keys($b) === ['d:2026-12-14', 'w:2026-W51'], 'после полуночи — новый день и неделя');
    }

    private static function testEloRating(): void
    {
        [$w, $l] = \Stain\Services\GameService::eloPair(1000, 1000);
        self::assertTrue($w === 16 && $l === -16, 'равные рейтинги: ±16');
        [$w2] = \Stain\Services\GameService::eloPair(1400, 1000);
        [$w3] = \Stain\Services\GameService::eloPair(1000, 1400);
        self::assertTrue($w2 < 16 && $w3 > 16, 'фаворит получает меньше, андердог больше');
    }

    /** Боту не хватает одной улицы группы — он предлагает обмен с доплатой, и другой бот соглашается. */
    private static function testBotProposesGroupTrade(): void
    {
        $board = Board::classic();
        $players = [['id' => 1, 'name' => 'Бот1', 'bot' => true], ['id' => 2, 'name' => 'Бот2', 'bot' => true]];
        $s = Engine::create($board, $players, [], 'trade-seed', self::T0);
        // Голубая группа: 7 и 8. У бота 1 — клетка 7, у бота 2 — клетка 8.
        $s['props'][7] = ['owner' => 0, 'houses' => 0, 'mortgaged' => false];
        $s['props'][8] = ['owner' => 1, 'houses' => 0, 'mortgaged' => false];
        $s['phase'] = 'act';
        $s['pending'] = ['type' => 'turn', 'double' => false];
        $cmd = Bot::decide($s, 0);
        self::assertTrue(($cmd['action'] ?? '') === 'trade_offer' && $cmd['get'] === [8] && $cmd['to'] === 2, 'бот предлагает обмен для сбора группы');
        $e = new Engine($s, self::T0 + 5);
        $e->apply(1, $cmd);
        $e = new Engine($e->state(), self::T0 + 7);
        $e->tick();
        $st = $e->state();
        self::assertTrue($st['props'][8]['owner'] === 0, 'второй бот принимает выгодную сделку');
        // Повторно сразу не предлагает.
        $st['phase'] = 'act';
        self::assertTrue(Bot::tradeMove($st, 0) === null, 'бот не спамит предложениями');
    }

    /** Рента клетки классического поля: [без домов, 1–4 дома, отель]. */
    private static function R(int $pos, int $i): int
    {
        return (int) Board::classic()['cells'][$pos]['rent'][$i];
    }

    private static function assertTrue(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('EngineTest: ' . $msg);
        }
    }

    private static function expectError(callable $fn, string $msg): void
    {
        try {
            $fn();
        } catch (GameError) {
            return;
        }
        throw new \RuntimeException('EngineTest: ожидалась ошибка — ' . $msg);
    }

    private static function testAdvice(): void
    {
        $s = Engine::create(Board::classic(), [['id' => 1, 'name' => 'Я', 'bot' => false], ['id' => 2, 'name' => 'Бот', 'bot' => true]], [], 'adv', self::T0);
        $s['phase'] = 'buy';
        $s['pending'] = ['type' => 'turn', 'pos' => 2, 'double' => false];
        $s['props'][1] = ['owner' => 0, 'houses' => 0, 'mortgaged' => false];
        $s['props'][4] = ['owner' => 0, 'houses' => 0, 'mortgaged' => false];
        $a = Bot::advice($s, 0);
        self::assertTrue(($a['action'] ?? '') === 'buy' && str_contains($a['text'], 'группу'), 'совет: брать улицу, собирающую группу');
        unset($s['props'][1], $s['props'][4]);
        $s['players'][0]['cash'] = 100;
        self::assertTrue((Bot::advice($s, 0)['action'] ?? '') === 'decline', 'совет: беречь запас');
        $s['players'][0]['cash'] = 50;
        self::assertTrue(str_contains(Bot::advice($s, 0)['text'], 'не хватает'), 'совет: денег не хватает');
        self::assertTrue(Bot::advice($s, 1) === null, 'не свой ход — без совета');
        $s['phase'] = 'act';
        $s['pending'] = null;
        self::assertTrue((Bot::advice($s, 0)['action'] ?? '') === 'end_turn', 'совет в конце хода');
    }

    private static function newGame(?array $board = null, int $n = 2, array $rules = []): Engine
    {
        $players = [];
        for ($i = 1; $i <= $n; $i++) {
            $players[] = ['id' => 100 + $i, 'name' => "И{$i}"];
        }
        $state = Engine::create($board ?? Board::classic(), $players, $rules, 'test-seed', self::T0);
        return new Engine($state, self::T0 + 1);
    }

    private static function testBoardsValid(): void
    {
        self::assertTrue(Board::validate(Board::classic()) === [], 'классическая доска валидна');
        self::assertTrue(Board::validate(Board::crossroads()) === [], 'доска с развилками валидна: ' . implode(';', Board::validate(Board::crossroads())));
        $broken = Board::classic();
        $broken['links'][39] = [];
        self::assertTrue(Board::validate($broken) !== [], 'тупик находится');
        // Короткое кольцо в обход «Старта» (назад с 5 на 3) — нельзя: ходим только вперёд.
        $loop = Board::classic();
        $loop['links'][5] = [6, 3];
        self::assertTrue(Board::loopWithoutStart($loop['links'], 0) !== null, 'круг в обход старта находится');
        self::assertTrue(Board::loopWithoutStart(Board::crossroads()['links'], 0) === null, 'на поле с развилками все круги через старт');
    }

    private static function testRollMovesAndOffersPurchase(): void
    {
        $e = self::newGame();
        $e->forceDice(1, 3);
        $e->apply(101, ['action' => 'roll']);
        $s = $e->state();
        self::assertTrue($s['players'][0]['pos'] === 4, 'фишка на клетке 4');
        self::assertTrue($s['phase'] === 'buy', 'предложена покупка');
        $e->apply(101, ['action' => 'buy']);
        $s = $e->state();
        self::assertTrue($s['props'][4]['owner'] === 0 && $s['players'][0]['cash'] === 1430, 'куплено за 70');
        self::assertTrue($s['phase'] === 'act', 'после покупки — завершение хода');
        $e->apply(101, ['action' => 'end_turn']);
        self::assertTrue($e->state()['turn'] === 1, 'ход перешёл');
    }

    private static function testOnlyCurrentPlayerMayRoll(): void
    {
        $e = self::newGame();
        self::expectError(fn() => $e->apply(102, ['action' => 'roll']), 'чужой бросок');
        self::expectError(fn() => $e->apply(999, ['action' => 'roll']), 'не участник');
        self::expectError(fn() => $e->apply(101, ['action' => 'end_turn']), 'конец хода до броска');
    }

    private static function testRentIsChargedAutomatically(): void
    {
        $e = self::newGame();
        $e->forceDice(1, 3, 1, 3);
        $e->apply(101, ['action' => 'roll']);
        $e->apply(101, ['action' => 'buy']);
        $e->apply(101, ['action' => 'end_turn']);
        $e->apply(102, ['action' => 'roll']);
        $s = $e->state();
        $r = self::R(4, 0);
        self::assertTrue($s['players'][1]['cash'] === 1500 - $r && $s['players'][0]['cash'] === 1430 + $r, 'рента списана автоматически');
        self::assertTrue($s['players'][0]['stats'] === ['buys' => 1, 'earned' => $r], 'счётчики: покупка и полученная аренда');
        self::assertTrue($s['phase'] === 'act', 'после ренты можно закончить ход');
    }

    private static function testBranchPausesAndChoosingContinues(): void
    {
        $e = self::newGame(Board::crossroads());
        $e->forceDice(2, 4); // 6 шагов: на 5-й клетке развилка, остался 1
        $e->apply(101, ['action' => 'roll']);
        $s = $e->state();
        self::assertTrue($s['phase'] === 'branch' && $s['players'][0]['pos'] === 5, 'пауза на развилке 5');
        self::assertTrue($s['pending']['steps'] === 1, 'остался 1 шаг');
        $tos = array_column($s['pending']['options'], 'to');
        self::assertTrue($tos === [6, 40], 'варианты: по краю и в центр');
        self::expectError(fn() => $e->apply(101, ['action' => 'choose_path', 'to' => 7]), 'недопустимый путь');
        $e->apply(101, ['action' => 'choose_path', 'to' => 40]);
        $s = $e->state();
        self::assertTrue($s['players'][0]['pos'] === 40 && $s['phase'] === 'buy', 'свернул в центр и встал на «Проспект Мира»');
        self::assertTrue(($s['players'][0]['stats']['forks'] ?? 0) === 1, 'выбор пути засчитан для заданий');
    }

    private static function testBranchDirections(): void
    {
        $e = self::newGame(Board::crossroads());
        $e->forceDice(3, 4);
        $e->apply(101, ['action' => 'roll']);
        $dirs = array_column($e->state()['pending']['options'], 'dir', 'to');
        // Идём по нижнему краю влево (x уменьшается); вверх к центру — это поворот направо.
        self::assertTrue($dirs[6] === 'straight' && $dirs[40] === 'right', 'направления на развилке: ' . json_encode($dirs));
    }

    private static function testDebtAndBankruptcyFinishesGame(): void
    {
        $e = self::newGame(null, 2, ['start_cash' => 100]);
        $e->forceDice(2, 4); // 6 — городской сбор 120, денег 100
        $e->apply(101, ['action' => 'roll']);
        $s = $e->state();
        self::assertTrue($s['phase'] === 'debt' && $s['pending']['amount'] === 120, 'долг за налог');
        self::expectError(fn() => $e->apply(101, ['action' => 'pay_debt']), 'оплата без денег');
        $e->apply(101, ['action' => 'bankrupt']);
        $s = $e->state();
        self::assertTrue($s['phase'] === 'finished' && $s['winner'] === 1, 'второй игрок победил');
    }

    private static function testTradeNeedsTargetConsent(): void
    {
        $e = self::newGame();
        $e->forceDice(1, 3);
        $e->apply(101, ['action' => 'roll']);
        $e->apply(101, ['action' => 'buy']);
        $e->apply(101, ['action' => 'trade_offer', 'to' => 102, 'give' => [4], 'get_cash' => 100]);
        $id = array_key_last($e->state()['trades']);
        self::expectError(fn() => $e->apply(101, ['action' => 'trade_accept', 'id' => $id]), 'принять свою сделку');
        $e->apply(102, ['action' => 'trade_accept', 'id' => $id]);
        $s = $e->state();
        self::assertTrue($s['props'][4]['owner'] === 1 && $s['players'][0]['cash'] === 1530, 'сделка проведена с согласия второй стороны');
    }

    private static function testAuctionAfterDecline(): void
    {
        $e = self::newGame(null, 3);
        $e->forceDice(1, 3);
        $e->apply(101, ['action' => 'roll']);
        $e->apply(101, ['action' => 'decline']);
        self::assertTrue($e->state()['phase'] === 'auction', 'аукцион');
        $e->apply(102, ['action' => 'bid', 'amount' => 30]);
        self::expectError(fn() => $e->apply(103, ['action' => 'bid', 'amount' => 35]), 'ставка меньше шага');
        $e->apply(103, ['action' => 'pass']);
        $e->apply(101, ['action' => 'pass']);
        $s = $e->state();
        self::assertTrue($s['props'][4]['owner'] === 1 && $s['players'][1]['cash'] === 1470, 'аукцион выиграл второй за 30');
        self::assertTrue($s['phase'] === 'act' && $s['turn'] === 0, 'ход вернулся первому');
    }

    private static function testEvenBuilding(): void
    {
        $e = self::newGame();
        $s = $e->state();
        foreach ([1, 2, 4] as $pos) {
            $s['props'][$pos] = ['owner' => 0, 'houses' => 0, 'mortgaged' => false];
        }
        $e = new Engine($s, self::T0 + 2);
        $e->apply(101, ['action' => 'build', 'pos' => 1]);
        self::expectError(fn() => $e->apply(101, ['action' => 'build', 'pos' => 1]), 'неравномерная застройка');
        $e->apply(101, ['action' => 'build', 'pos' => 2]);
        $e->apply(101, ['action' => 'build', 'pos' => 4]);
        self::assertTrue($e->state()['props'][4]['houses'] === 1, 'дом построен');
        self::assertTrue($e->rent(4) === self::R(4, 1), 'рента с одним домом');
        self::expectError(fn() => $e->apply(102, ['action' => 'build', 'pos' => 4]), 'строит не владелец');
    }

    private static function testThreeDoublesSendToJail(): void
    {
        $e = self::newGame();
        $e->forceDice(1, 1, 2, 2, 3, 3);
        $e->apply(101, ['action' => 'roll']); // 2 — Кленовая
        if ($e->state()['phase'] === 'buy') {
            $e->apply(101, ['action' => 'buy']);
        }
        $e->apply(101, ['action' => 'end_turn']);
        self::assertTrue($e->state()['turn'] === 0 && $e->state()['phase'] === 'roll', 'дубль — бросок ещё раз');
        $e->apply(101, ['action' => 'roll']);
        if ($e->state()['phase'] === 'buy') {
            $e->apply(101, ['action' => 'buy']);
        }
        if ($e->state()['phase'] !== 'act') {
            return;
        }
        $e->apply(101, ['action' => 'end_turn']);
        $e->apply(101, ['action' => 'roll']);
        $s = $e->state();
        self::assertTrue($s['players'][0]['jail'] > 0 && $s['players'][0]['pos'] === 10, 'три дубля — тюрьма');
    }

    private static function testDurationLimitFinishes(): void
    {
        $state = Engine::create(Board::classic(), [['id' => 1, 'name' => 'А'], ['id' => 2, 'name' => 'Б']], ['duration_minutes' => 1], 's', self::T0);
        $e = new Engine($state, self::T0 + 120);
        $e->forceDice(1, 3);
        $e->apply(1, ['action' => 'roll']);
        $e->apply(1, ['action' => 'decline']);
        $e->apply(2, ['action' => 'pass']);
        $e->apply(1, ['action' => 'pass']);
        $e->apply(1, ['action' => 'end_turn']);
        $s = $e->state();
        self::assertTrue($s['phase'] === 'finished' && $s['winner'] !== null, 'по истечении времени победил самый богатый');
    }

    private static function testFairDiceDeterministic(): void
    {
        $seed = 'abc';
        $a = [FairDice::die($seed, 1, 0), FairDice::die($seed, 2, 0)];
        $b = [FairDice::die($seed, 1, 0), FairDice::die($seed, 2, 0)];
        self::assertTrue($a === $b, 'кубики воспроизводимы по сиду');
        $counts = array_fill(1, 6, 0);
        for ($i = 1; $i <= 6000; $i++) {
            $counts[FairDice::die('x', $i, 0)]++;
        }
        self::assertTrue(min($counts) > 850 && max($counts) < 1150, 'распределение кубиков равномерное: ' . json_encode($counts));
    }

    /** Партии только ботами: нет исключений, деньги не уходят в минус, игра заканчивается. */
    private static function testBotSimulation(): void
    {
        $finished = 0;
        foreach ([Board::classic(), Board::crossroads()] as $bi => $board) {
            for ($g = 0; $g < 15; $g++) {
                $players = [];
                $n = 2 + ($g % 7);
                for ($i = 1; $i <= $n; $i++) {
                    $players[] = ['id' => $i, 'name' => "Бот{$i}", 'bot' => true];
                }
                $now = self::T0;
                $state = Engine::create($board, $players, ['turn_seconds' => 30], "sim-{$bi}-{$g}", $now);
                for ($step = 0; $step < 6000 && $state['phase'] !== 'finished'; $step++) {
                    $now += 2;
                    $e = new Engine($state, $now);
                    $e->tick();
                    $state = $e->state();
                    foreach ($state['players'] as $p) {
                        if (!$p['out'] && $p['cash'] < 0) {
                            throw new \RuntimeException('EngineTest: отрицательный баланс у ' . $p['name']);
                        }
                    }
                    if (in_array($state['phase'], ['paying', 'moving'], true)) {
                        throw new \RuntimeException("EngineTest: партия застряла в промежуточной фазе {$state['phase']}");
                    }
                }
                if ($state['phase'] === 'finished') {
                    $finished++;
                    // Итоги: график капитала по кругам и доходы улиц.
                    $h = $state['history'];
                    self::assertTrue(count($h) >= 2 && count($h) <= 121 && $h[0]['r'] === 1 && count($h[0]['w']) === $n, 'история капитала записана');
                    self::assertTrue($h[count($h) - 1]['r'] === $state['round'], 'последняя точка — конец партии');
                    $rounds = array_column($h, 'r');
                    $sorted = $rounds;
                    sort($sorted);
                    self::assertTrue($rounds === array_values(array_unique($sorted)), 'круги идут по возрастанию без повторов');
                    if (!empty($state['income'])) {
                        $tr = $state['top_rent'];
                        self::assertTrue($tr['amount'] <= $state['income'][$tr['to']][$tr['pos']], 'самая дорогая аренда учтена в доходах владельца');
                    }
                    $pl = Engine::placings($state);
                    self::assertTrue(count($pl) === $n && ($state['winner'] === null || $pl[0] === $state['winner']), 'победитель на первом месте');
                    $view = Engine::view($state, 1);
                    self::assertTrue(isset($view['history']), 'итоги видны после финиша');
                }
            }
        }
        self::assertTrue($finished >= 25, "партии ботов доходят до конца (закончено {$finished} из 30)");
        unset($finished);
        $view = Engine::view(self::newGame(Board::classic())->state(), 101);
        self::assertTrue(!isset($view['history']) && !isset($view['income']), 'во время партии итоги не отдаются');
        // Бот на развилке выбирает существующий путь.
        $e = self::newGame(Board::crossroads());
        $e->forceDice(3, 4);
        $e->apply(101, ['action' => 'roll']);
        $to = Bot::bestPath($e->state(), 0);
        self::assertTrue(in_array($to, [6, 40], true), 'бот выбирает допустимый путь');
    }

    private static function testCardShownAndTurnAutoEnds(): void
    {
        // «Угощаете всех кофе»: карточка видна в состоянии с итогом по деньгам, ход завершается сам.
        $e = self::newGame();
        $st = $e->state();
        $st['players'][0]['pos'] = 6;
        $st['decks']['chance'] = [8];
        $e = new Engine($st, self::T0 + 1);
        $e->forceDice(1, 2);
        $e->apply(101, ['action' => 'roll']);
        $s = $e->state();
        self::assertTrue($s['players'][0]['pos'] === 9 && $s['phase'] === 'act', 'на «Сюрпризе», фаза действий');
        self::assertTrue(($s['last_card']['text'] ?? '') === 'Угощаете всех кофе: заплатите каждому игроку по 40.', 'текст карточки в состоянии');
        self::assertTrue($s['last_card']['deck_name'] === 'Сюрприз' && $s['last_card']['player'] === 0, 'колода и игрок');
        self::assertTrue($s['last_card']['delta'] === [0 => -40, 1 => 40], 'итог карточки по деньгам: ' . json_encode($s['last_card']['delta']));
        self::assertTrue(!empty($s['auto_end']) && $s['deadline'] === self::T0 + 1 + Engine::AUTO_END_CARD_SECONDS, 'делать нечего — автозавершение после паузы');
        self::assertTrue(in_array('hold', Engine::view($s, 101)['actions'], true), 'можно попросить не спешить');

        $e2 = new Engine($s, self::T0 + 2);
        self::assertTrue(!$e2->tick(), 'до конца паузы ход не завершается');
        $e2 = new Engine($s, $s['deadline']);
        self::assertTrue($e2->tick(), 'по таймеру ход завершён');
        $s2 = $e2->state();
        self::assertTrue($s2['turn'] === 1 && $s2['phase'] === 'roll' && $s2['players'][0]['afk'] === 0, 'ход перешёл без пометки «пропуск»');
        self::assertTrue(empty($s2['auto_end']), 'флаг сброшен');

        // «Не спешить» — обычный таймер хода.
        $e3 = new Engine($s, self::T0 + 3);
        $e3->apply(101, ['action' => 'hold']);
        $s3 = $e3->state();
        self::assertTrue(empty($s3['auto_end']) && $s3['deadline'] === self::T0 + 3 + $s3['rules']['turn_seconds'], 'автозавершение отменено');

        // Есть на что строить — ход не завершается сам.
        $e = self::newGame();
        $st = $e->state();
        foreach ($e->groupCells(0) as $pos) {
            $st['props'][$pos] = ['owner' => 0, 'houses' => 0, 'mortgaged' => false];
        }
        $st['players'][0]['pos'] = 10;
        $e = new Engine($st, self::T0 + 1);
        $e->forceDice(6, 4); // 20 — «Отдых», ничего не происходит
        $e->apply(101, ['action' => 'roll']);
        $s = $e->state();
        self::assertTrue($s['phase'] === 'act' && empty($s['auto_end']), 'можно строить — решает игрок');

        // Пустая клетка без вариантов — автозавершение с короткой паузой.
        $e = self::newGame();
        $st = $e->state();
        $st['players'][0]['pos'] = 10;
        $e = new Engine($st, self::T0 + 1);
        $e->forceDice(6, 4);
        $e->apply(101, ['action' => 'roll']);
        $s = $e->state();
        self::assertTrue(!empty($s['auto_end']) && $s['deadline'] === self::T0 + 1 + Engine::AUTO_END_SECONDS, 'пустая клетка — короткая пауза');
    }
}
