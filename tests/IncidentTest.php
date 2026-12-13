<?php
declare(strict_types=1);

use Stain\Game\Board;
use Stain\Game\Engine;

/** Редкие происшествия: честный выбор из зерна, понятные последствия, боты переживают любое. */
final class IncidentTest
{
    private const T0 = 1_800_000_000;

    public static function run(): void
    {
        self::testRollIsDeterministicAndRare();
        self::testUfoPaysOwner();
        self::testQuakeKeepsCapital();
        self::testFestivalDoublesRentForOneRound();
        self::testFairAndTaxHoliday();
        self::testTreasureAuditClosures();
        self::testRuleOffAndLimit();
        self::testBotsSurviveIncidents();
    }

    private static function testRollIsDeterministicAndRare(): void
    {
        $hits = 0;
        $rounds = 0;
        $gamesWithIncident = 0;
        $codes = [];
        for ($g = 0; $g < 1500; $g++) {
            $seed = "seed-{$g}";
            $any = false;
            for ($r = 1; $r <= 30; $r++) {
                $c = Engine::incidentRoll($seed, $r);
                self::assertTrue($c === Engine::incidentRoll($seed, $r), 'тот же круг — тот же результат');
                if ($r < Engine::INCIDENT_FROM_ROUND) {
                    self::assertTrue($c === null, 'в первых кругах тихо');
                    continue;
                }
                $rounds++;
                if ($c !== null) {
                    $hits++;
                    $any = true;
                    $codes[$c] = true;
                    self::assertTrue(isset(Engine::INCIDENTS[$c]), 'код из списка');
                }
            }
            $gamesWithIncident += $any ? 1 : 0;
        }
        $rate = $hits / $rounds;
        self::assertTrue($rate > 0.008 && $rate < 0.017, 'частота около 1 из 80 кругов: ' . $rate);
        // Партия в 30 кругов: происшествие примерно в каждой третьей.
        $share = $gamesWithIncident / 1500;
        self::assertTrue($share > 0.2 && $share < 0.4, 'примерно раз в несколько партий: ' . $share);
        self::assertTrue(count($codes) === count(Engine::INCIDENTS), 'выпадают все виды');
    }

    /** Партия, где сейчас последний ход круга: end_turn первого… второго игрока откроет новый круг. */
    private static function game(array $rules = [], int $n = 2): Engine
    {
        $players = [];
        for ($i = 1; $i <= $n; $i++) {
            $players[] = ['id' => 100 + $i, 'name' => "И{$i}"];
        }
        $state = Engine::create(Board::classic(), $players, $rules + ['incidents' => true], 'incident-seed', self::T0);
        $state['turn'] = $n - 1;
        $state['phase'] = 'act';
        $state['pending'] = ['type' => 'turn', 'double' => false];
        $state['round'] = 5;
        return new Engine($state, self::T0 + 10);
    }

    private static function endRound(Engine $e, string $code, int $n = 2): Engine
    {
        $e->forceIncident($code);
        $e->apply(100 + $n, ['action' => 'end_turn']);
        return $e;
    }

    private static function lastIncident(array $s): array
    {
        foreach (array_reverse($s['log']) as $l) {
            if ($l['k'] === 'incident') {
                return $l;
            }
        }
        throw new \RuntimeException('IncidentTest: нет записи о происшествии');
    }

    private static function testUfoPaysOwner(): void
    {
        // Все улицы у первого игрока — корову обязательно украдут с его клетки.
        $e = self::game();
        $s = $e->state();
        foreach ($s['board']['cells'] as $pos => $c) {
            if ($c['type'] === 'property') {
                $s['props'][$pos] = ['owner' => 0, 'houses' => 0, 'mortgaged' => false];
            }
        }
        $cash = $s['players'][0]['cash'];
        $e = self::endRound(new Engine($s, self::T0 + 10), 'ufo');
        $s = $e->state();
        $l = self::lastIncident($s);
        self::assertTrue($s['players'][0]['cash'] === $cash + Engine::INCIDENT_UFO_PAY, 'страховка за корову владельцу');
        self::assertTrue($s['board']['cells'][$l['x']['pos']]['type'] === 'property' && $l['x']['pi'] === 0, 'клетка и игрок для анимации');
        self::assertTrue($s['round'] === 6 && $s['turn'] === 0 && $s['phase'] === 'roll', 'круг начался как обычно');
        self::assertTrue($s['hold_until'] === self::T0 + 10 + Engine::INCIDENT_PAUSE, 'пауза на представление');
        self::assertTrue((new Engine($s, self::T0 + 12))->tick() === false, 'во время представления сервер ждёт');
        self::assertTrue($s['incidents'] === [['round' => 6, 'code' => 'ufo']], 'происшествие записано');
    }

    private static function testQuakeKeepsCapital(): void
    {
        $e = self::game();
        $s = $e->state();
        foreach ([1, 3] as $pos) {
            $s['props'][$pos] = ['owner' => 1, 'houses' => 5, 'mortgaged' => false];
        }
        $s['props'][6] = ['owner' => 0, 'houses' => 3, 'mortgaged' => false];
        $before = (new Engine($s, self::T0))->netWorth(1);
        $cash = $s['players'][1]['cash'];
        $e = self::endRound(new Engine($s, self::T0 + 10), 'quake');
        $s = $e->state();
        self::assertTrue($s['props'][1]['houses'] === 4 && $s['props'][3]['houses'] === 4, 'отели осыпались до четырёх домов');
        self::assertTrue($s['props'][6]['houses'] === 3, 'дома не тронуты');
        $house = $s['board']['cells'][1]['house'] + $s['board']['cells'][3]['house'];
        self::assertTrue($s['players'][1]['cash'] === $cash + $house, 'страховая вернула цену дома за каждый отель');
        self::assertTrue($e->netWorth(1) >= $before, 'капитал владельца не пострадал');
        self::assertTrue(self::lastIncident($s)['x']['cells'] === [1, 3], 'клетки для анимации');
    }

    private static function testFestivalDoublesRentForOneRound(): void
    {
        $e = self::game();
        $s = $e->state();
        foreach ($s['board']['cells'] as $pos => $c) {
            if ($c['type'] === 'property') {
                $s['props'][$pos] = ['owner' => 0, 'houses' => 0, 'mortgaged' => false];
            }
        }
        $s['rules']['double_rent'] = false;
        $e = self::endRound(new Engine($s, self::T0 + 10), 'festival');
        $s = $e->state();
        $g = Engine::festivalGroup($s);
        self::assertTrue($g !== null, 'фестиваль идёт в этом круге');
        $cells = $e->groupCells($g);
        $pos = $cells[0];
        self::assertTrue($e->rent($pos) === 2 * $s['board']['cells'][$pos]['rent'][0], 'аренда на фестивале двойная');
        $other = 0;
        foreach ($s['board']['cells'] as $p => $c) {
            if ($c['type'] === 'property' && (int) $c['group'] !== $g) {
                $other = $p;
                break;
            }
        }
        self::assertTrue($e->rent($other) === $s['board']['cells'][$other]['rent'][0], 'остальные улицы как обычно');
        $s['round']++;
        self::assertTrue(Engine::festivalGroup($s) === null && (new Engine($s, self::T0))->rent($pos) === $s['board']['cells'][$pos]['rent'][0], 'со следующего круга — обычная аренда');
    }

    private static function testFairAndTaxHoliday(): void
    {
        $e = self::game([], 3);
        $cash = array_column($e->state()['players'], 'cash');
        $e = self::endRound($e, 'fair', 3);
        foreach ($e->state()['players'] as $i => $p) {
            self::assertTrue($p['cash'] === $cash[$i] + Engine::INCIDENT_FAIR_GIFT, 'ярмарка: подарок каждому');
        }

        $e = self::endRound(self::game(), 'taxfree');
        $s = $e->state();
        $tax = Board::findType($s['board'], 'tax');
        $s['players'][0]['pos'] = $tax - 2;
        $cash = $s['players'][0]['cash'];
        $e = new Engine($s, self::T0 + 20);
        $e->forceDice(1, 1);
        $e->apply(101, ['action' => 'roll']);
        $s = $e->state();
        self::assertTrue($s['players'][0]['pos'] === $tax && $s['players'][0]['cash'] === $cash, 'в налоговые каникулы налог не берётся');
    }

    private static function testTreasureAuditClosures(): void
    {
        $e = self::game([], 3);
        $sum = array_sum(array_column($e->state()['players'], 'cash'));
        $e = self::endRound($e, 'treasure', 3);
        $s = $e->state();
        $l = self::lastIncident($s);
        self::assertTrue(array_sum(array_column($s['players'], 'cash')) === $sum + Engine::INCIDENT_TREASURE, 'клад достался одному');
        self::assertTrue($s['players'][$l['x']['pi']]['cash'] === 1500 + Engine::INCIDENT_TREASURE, 'и это игрок из записи');

        $e = self::game([], 3);
        $s = $e->state();
        $s['players'][1]['cash'] = 2000;
        $e = self::endRound(new Engine($s, self::T0 + 10), 'audit', 3);
        self::assertTrue($e->state()['players'][1]['cash'] === 1800, 'самый богатый отдаёт 10%');
        $s['players'][1]['cash'] = 9000;
        $e = self::endRound(new Engine($s, self::T0 + 10), 'audit', 3);
        self::assertTrue($e->state()['players'][1]['cash'] === 9000 - Engine::INCIDENT_AUDIT_MAX, 'но не больше потолка');

        foreach (['blackout' => 'utility', 'flood' => 'railroad'] as $code => $type) {
            $e = self::game();
            $s = $e->state();
            $pos = Board::findType($s['board'], $type);
            $s['props'][$pos] = ['owner' => 1, 'houses' => 0, 'mortgaged' => false];
            $e = self::endRound(new Engine($s, self::T0 + 10), $code);
            $s = $e->state();
            self::assertTrue($e->rent($pos) === 0, $code . ': плата не берётся');
            $s['players'][0]['pos'] = $pos - 2;
            $cash = $s['players'][0]['cash'];
            $e = new Engine($s, self::T0 + 20);
            $e->forceDice(1, 1);
            $e->apply(101, ['action' => 'roll']);
            self::assertTrue($e->state()['players'][0]['cash'] === $cash && $e->state()['phase'] !== 'debt', $code . ': проход бесплатный');
            $s['round']++;
            self::assertTrue((new Engine($s, self::T0))->rent($pos) > 0, $code . ': со следующего круга как обычно');
        }
    }

    private static function testRuleOffAndLimit(): void
    {
        self::assertTrue(Engine::normalizeRules([])['incidents'] === true, 'по умолчанию включены');
        self::assertTrue(Engine::normalizeRules(['incidents' => false])['incidents'] === false, 'создатель стола может выключить');
        // Зерно, где происшествие выпадает в 6-м круге.
        $seed = null;
        for ($g = 0; $seed === null; $g++) {
            if (Engine::incidentRoll("s{$g}", 6) !== null) {
                $seed = "s{$g}";
            }
        }
        foreach ([true, false] as $on) {
            $state = Engine::create(Board::classic(), [['id' => 1, 'name' => 'А'], ['id' => 2, 'name' => 'Б']], ['incidents' => $on], $seed, self::T0);
            $state['turn'] = 1;
            $state['phase'] = 'act';
            $state['pending'] = ['type' => 'turn', 'double' => false];
            $state['round'] = 5;
            $e = new Engine($state, self::T0 + 5);
            $e->apply(2, ['action' => 'end_turn']);
            $n = count($e->state()['incidents'] ?? []);
            self::assertTrue($n === ($on ? 1 : 0), $on ? 'выпало по зерну' : 'выключено — ничего не происходит');
            if ($on) {
                self::assertTrue($e->state()['incidents'][0]['code'] === Engine::incidentRoll($seed, 6), 'вид совпадает с проверкой по зерну');
            }
        }
        // Старые партии без правила — без происшествий.
        $state = Engine::create(Board::classic(), [['id' => 1, 'name' => 'А'], ['id' => 2, 'name' => 'Б']], [], $seed, self::T0);
        unset($state['rules']['incidents']);
        $state['turn'] = 1;
        $state['phase'] = 'act';
        $state['pending'] = ['type' => 'turn', 'double' => false];
        $state['round'] = 5;
        $e = new Engine($state, self::T0 + 5);
        $e->apply(2, ['action' => 'end_turn']);
        self::assertTrue(empty($e->state()['incidents']), 'у старых партий правила нет — тихо');
        // Не больше двух за партию.
        $state['rules']['incidents'] = true;
        $state['incidents'] = [['round' => 3, 'code' => 'fair'], ['round' => 4, 'code' => 'ufo']];
        $e = new Engine($state, self::T0 + 5);
        $e->apply(2, ['action' => 'end_turn']);
        self::assertTrue(count($e->state()['incidents']) === Engine::INCIDENT_MAX, 'лимит за партию');
    }

    private static function testBotsSurviveIncidents(): void
    {
        // Боты играют, а происшествие случается в начале каждого круга: партии доходят до конца без сбоев.
        $codes = array_keys(Engine::INCIDENTS);
        $finished = 0;
        foreach ([Board::classic(), Board::crossroads()] as $bi => $board) {
            for ($g = 0; $g < 6; $g++) {
                $players = [];
                for ($i = 1; $i <= 2 + $g % 4; $i++) {
                    $players[] = ['id' => $i, 'name' => "Бот{$i}", 'bot' => true];
                }
                $now = self::T0;
                $state = Engine::create($board, $players, ['turn_seconds' => 30], "inc-{$bi}-{$g}", $now);
                $seen = 0;
                for ($step = 0; $step < 8000 && $state['phase'] !== 'finished'; $step++) {
                    $now += 2;
                    $e = new Engine($state, $now);
                    $e->forceIncident($codes[($state['round'] + $g) % count($codes)]);
                    $e->tick();
                    $state = $e->state();
                    foreach ($state['players'] as $p) {
                        if (!$p['out'] && $p['cash'] < 0) {
                            throw new \RuntimeException('IncidentTest: отрицательный баланс у ' . $p['name']);
                        }
                    }
                    $seen = count($state['incidents'] ?? []);
                }
                self::assertTrue($seen > 5, 'происшествия случались: ' . $seen);
                $finished += $state['phase'] === 'finished' ? 1 : 0;
            }
        }
        self::assertTrue($finished >= 10, 'боты доигрывают партии с происшествиями: ' . $finished);
    }

    private static function assertTrue(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('IncidentTest: ' . $msg);
        }
    }
}
