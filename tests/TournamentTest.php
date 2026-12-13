<?php
declare(strict_types=1);

use Stain\Services\TournamentService;

/** Рассадка и расписание турниров — чистые функции. */
final class TournamentTest
{
    public static function run(): void
    {
        foreach (range(2, 32) as $n) {
            $ids = range(1, $n);
            $tables = TournamentService::seat($ids);
            $sizes = array_map('count', $tables);
            self::assertTrue(array_sum($sizes) === $n, "все {$n} игроков рассажены");
            self::assertTrue(max($sizes) <= 4 && ($n === 2 || min($sizes) >= 2) && max($sizes) - min($sizes) <= 1, "столы ровные для {$n}: " . implode(',', $sizes));
            $merged = array_merge(...$tables);
            sort($merged);
            self::assertTrue($merged === $ids, "никто не потерян и не повторён ({$n})");
            // Турнир сходится к финалу за конечное число кругов.
            $left = $n;
            for ($round = 1; $round < 10 && count(TournamentService::seat(range(1, $left))) > 1; $round++) {
                $left = array_sum(array_map(static fn($t) => TournamentService::advancing(count($t)), TournamentService::seat(range(1, $left))));
            }
            self::assertTrue($round < 10 && $left >= 2, "турнир на {$n} доходит до финала");
        }
        // Сильнейшие (1..4) за разными столами, когда столов 4.
        $tables = TournamentService::seat(range(1, 16));
        foreach ($tables as $t) {
            self::assertTrue(count(array_intersect($t, [1, 2, 3, 4])) === 1, 'сильные разведены');
        }
        self::assertTrue(TournamentService::seat([7]) === [], 'одного не сажают');
        // Расписание: суббота и воскресенье 18:00 по Москве.
        $slots = TournamentService::weeklySlots(new \DateTimeImmutable('2026-12-16 12:00:00', new \DateTimeZone('UTC')));
        self::assertTrue($slots[0]['starts_at']->format('Y-m-d H:i') === '2026-12-19 18:00' && $slots[0]['mode'] === 'classic', 'суббота 18:00');
        self::assertTrue($slots[1]['starts_at']->format('Y-m-d H:i') === '2026-12-20 18:00' && $slots[1]['mode'] === 'blitz', 'воскресенье 18:00');
        self::assertTrue($slots[0]['key'] !== $slots[1]['key'], 'ключи расписания различны');
        $sunday = TournamentService::weeklySlots(new \DateTimeImmutable('2026-12-20 20:00:00', new \DateTimeZone('Europe/Moscow')));
        self::assertTrue($sunday[0]['starts_at']->format('Y-m-d') === '2026-12-19', 'воскресенье относится к той же неделе');
    }

    private static function assertTrue(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('TournamentTest: ' . $msg);
        }
    }
}
