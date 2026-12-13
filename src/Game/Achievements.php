<?php
declare(strict_types=1);

namespace Stain\Game;

/**
 * Достижения: редкие моменты партии и вехи игрока. Проверки — чистые функции над итоговым состоянием.
 * Опыт сезона за достижение начисляется один раз.
 */
final class Achievements
{
    public const LIST = [
        'first_win' => ['title' => 'Первая победа', 'desc' => 'Выиграйте любую партию', 'icon' => '🏁', 'xp' => 50],
        'hotel_block' => ['title' => 'Квартал отелей', 'desc' => 'Закончите партию с отелями на всех улицах одной группы', 'icon' => '🏨', 'xp' => 100],
        'monopolist' => ['title' => 'Монополист', 'desc' => 'Закончите партию с тремя собранными группами', 'icon' => '🎩', 'xp' => 100],
        'big_rent' => ['title' => 'Крупный куш', 'desc' => 'Получите аренду 1000 или больше за один раз', 'icon' => '💰', 'xp' => 60],
        'comeback' => ['title' => 'Камбэк', 'desc' => 'Победите, побывав после 5-го круга самым бедным за столом', 'icon' => '🔄', 'xp' => 120],
        'pathfinder' => ['title' => 'Следопыт', 'desc' => 'Выберите путь на развилке 10 раз за партию', 'icon' => '🧭', 'xp' => 40],
        'negotiator' => ['title' => 'Переговорщик', 'desc' => 'Заключите 3 сделки за одну партию', 'icon' => '🤝', 'xp' => 50],
        'ranked_win' => ['title' => 'В зачёт', 'desc' => 'Выиграйте рейтинговую партию', 'icon' => '⭐', 'xp' => 60],
        'online_win' => ['title' => 'Лучший за столом', 'desc' => 'Обыграйте трёх живых соперников', 'icon' => '👑', 'xp' => 80],
        'sprinter' => ['title' => 'Спринтер', 'desc' => 'Выиграйте партию события «Спринт»', 'icon' => '⏱️', 'xp' => 60],
        'regular' => ['title' => 'Завсегдатай', 'desc' => 'Сыграйте 10 партий', 'icon' => '🎲', 'xp' => 40],
        'veteran' => ['title' => 'Ветеран', 'desc' => 'Сыграйте 100 партий', 'icon' => '🎖️', 'xp' => 200],
        'winner10' => ['title' => 'Десять побед', 'desc' => 'Выиграйте 10 партий', 'icon' => '🥇', 'xp' => 100],
        'champion' => ['title' => 'Чемпион', 'desc' => 'Выиграйте турнир выходного дня', 'icon' => '🏆', 'xp' => 150],
    ];

    /**
     * Достижения игрока $pi за законченную партию.
     * @param array{ranked?:bool,humans?:int,event?:?string,played?:int,wins?:int} $ctx played и wins — уже с этой партией
     * @return list<string>
     */
    public static function forGame(array $s, int $pi, array $ctx = []): array
    {
        $out = [];
        $won = self::won($s, $pi);
        $e = new Engine($s, time());
        if ($won) {
            $out[] = 'first_win';
            if (!empty($ctx['ranked'])) {
                $out[] = 'ranked_win';
            }
            if (($ctx['humans'] ?? 1) >= 4) {
                $out[] = 'online_win';
            }
            if (($ctx['event'] ?? null) === 'sprint') {
                $out[] = 'sprinter';
            }
            if (self::wasPoorest($s, $pi)) {
                $out[] = 'comeback';
            }
        }
        if (!$s['players'][$pi]['out']) {
            $groups = [];
            foreach ($s['board']['cells'] as $c) {
                if (($c['type'] ?? '') === 'property' && isset($c['group'])) {
                    $groups[(int) $c['group']] = true;
                }
            }
            $full = 0;
            $hotels = false;
            foreach (array_keys($groups) as $g) {
                if (!$e->ownsGroup($pi, $g)) {
                    continue;
                }
                $full++;
                $all = true;
                foreach ($e->groupCells($g) as $pos) {
                    if ((int) ($s['props'][$pos]['houses'] ?? 0) < 5) {
                        $all = false;
                    }
                }
                $hotels = $hotels || $all;
            }
            if ($hotels) {
                $out[] = 'hotel_block';
            }
            if ($full >= 3) {
                $out[] = 'monopolist';
            }
        }
        if (($s['top_rent']['to'] ?? null) === $pi && (int) $s['top_rent']['amount'] >= 1000) {
            $out[] = 'big_rent';
        }
        $st = $s['players'][$pi]['stats'] ?? [];
        if ((int) ($st['forks'] ?? 0) >= 10) {
            $out[] = 'pathfinder';
        }
        if ((int) ($st['trades'] ?? 0) >= 3) {
            $out[] = 'negotiator';
        }
        $played = (int) ($ctx['played'] ?? 0);
        $wins = (int) ($ctx['wins'] ?? 0);
        if ($played >= 10) {
            $out[] = 'regular';
        }
        if ($played >= 100) {
            $out[] = 'veteran';
        }
        if ($wins >= 10) {
            $out[] = 'winner10';
        }
        return $out;
    }

    private static function won(array $s, int $pi): bool
    {
        if ($s['winner'] === null) {
            return false;
        }
        $team = $s['players'][$s['winner']]['team'] ?? null;
        return $s['winner'] === $pi || ($team !== null && ($s['players'][$pi]['team'] ?? null) === $team);
    }

    /** После 5-го круга хотя бы раз был беднейшим из оставшихся в игре (при 3+ игроках). */
    private static function wasPoorest(array $s, int $pi): bool
    {
        foreach ($s['history'] ?? [] as $pt) {
            if ($pt['r'] <= 5) {
                continue;
            }
            $alive = array_filter($pt['w'], static fn($v) => $v > 0);
            if (count($alive) >= 3 && isset($alive[$pi]) && $alive[$pi] === min($alive)) {
                return true;
            }
        }
        return false;
    }
}
