<?php
declare(strict_types=1);

use Stain\Game\Achievements;
use Stain\Game\Board;
use Stain\Game\Engine;

/** Достижения: проверки над итоговым состоянием партии. */
final class AchievementTest
{
    public static function run(): void
    {
        $players = [];
        for ($i = 1; $i <= 4; $i++) {
            $players[] = ['id' => $i, 'name' => "Бот{$i}", 'bot' => true];
        }
        $now = 1_800_000_000;
        $s = Engine::create(Board::classic(), $players, ['turn_seconds' => 30], 'ach-1', $now);
        for ($k = 0; $k < 8000 && $s['phase'] !== 'finished'; $k++) {
            $now += 2;
            $e = new Engine($s, $now);
            $e->tick();
            $s = $e->state();
        }
        self::assertTrue($s['phase'] === 'finished' && $s['winner'] !== null, 'партия доиграна');
        $w = (int) $s['winner'];
        $loser = ($w + 1) % 4;
        $win = Achievements::forGame($s, $w, ['ranked' => true, 'humans' => 4, 'event' => 'sprint', 'played' => 10, 'wins' => 1]);
        foreach (['first_win', 'ranked_win', 'online_win', 'sprinter', 'regular'] as $c) {
            self::assertTrue(in_array($c, $win, true), "победителю — {$c}");
        }
        self::assertTrue(!in_array('veteran', $win, true) && !in_array('winner10', $win, true), 'вехи не раньше времени');
        $lose = Achievements::forGame($s, $loser, ['ranked' => true, 'humans' => 4, 'played' => 3]);
        self::assertTrue(array_intersect($lose, ['first_win', 'ranked_win', 'online_win', 'comeback', 'regular']) === [], 'проигравшему побед не дают');
        foreach (array_merge($win, $lose) as $c) {
            self::assertTrue(isset(Achievements::LIST[$c]), "код {$c} описан");
        }

        // Квартал отелей и монополист: рисуем владения вручную.
        $t = $s;
        $t['players'][0]['out'] = false;
        $t['props'] = [];
        $e = new Engine($t, $now);
        $groups = [];
        foreach ($t['board']['cells'] as $pos => $c) {
            if ($c['type'] === 'property') {
                $groups[$c['group']][] = $pos;
            }
        }
        $gi = 0;
        foreach ($groups as $g => $cells) {
            if ($gi++ >= 3) {
                break;
            }
            foreach ($cells as $pos) {
                $t['props'][$pos] = ['owner' => 0, 'houses' => $gi === 1 ? 5 : 0, 'mortgaged' => false];
            }
        }
        $t['top_rent'] = ['pos' => 1, 'amount' => 1200, 'from' => 1, 'to' => 0, 'round' => 9];
        $t['players'][0]['stats'] = ['forks' => 10, 'trades' => 3];
        $a = Achievements::forGame($t, 0, []);
        foreach (['hotel_block', 'monopolist', 'big_rent', 'pathfinder', 'negotiator'] as $c) {
            self::assertTrue(in_array($c, $a, true), "нарисованное состояние даёт {$c}");
        }
        $t['props'][$groups[array_key_first($groups)][0]]['houses'] = 4;
        self::assertTrue(!in_array('hotel_block', Achievements::forGame($t, 0, []), true), 'без отеля на одной улице — нет квартала');
        // Камбэк: после 5-го круга был беднейшим и победил.
        $t['winner'] = 0;
        $t['history'] = [['r' => 3, 'w' => [100, 900, 900]], ['r' => 7, 'w' => [200, 900, 800]], ['r' => 9, 'w' => [3000, 0, 100]]];
        self::assertTrue(in_array('comeback', Achievements::forGame($t, 0, []), true), 'камбэк засчитан');
        $t['history'] = [['r' => 3, 'w' => [100, 900, 900]], ['r' => 7, 'w' => [1000, 900, 800]]];
        self::assertTrue(!in_array('comeback', Achievements::forGame($t, 0, []), true), 'беднейшим только до 5-го круга — не камбэк');
    }

    private static function assertTrue(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('AchievementTest: ' . $msg);
        }
    }
}
