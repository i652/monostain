<?php
declare(strict_types=1);

use Stain\Services\GameService;
use Stain\Services\MatchService;

/** Подбор рейтинговой очереди и лиги — чистые функции, без БД. */
final class MatchTest
{
    public static function run(): void
    {
        self::testFourStartImmediately();
        self::testPairWaitsThenStarts();
        self::testRatingWindowGrows();
        self::testClosestRatingsGrouped();
        self::testLeagues();
        self::testEloSymmetric();
    }

    private static function assertTrue(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('MatchTest: ' . $msg);
        }
    }

    private static function q(int $id, int $rating, int $waited): array
    {
        return ['user_id' => $id, 'rating' => $rating, 'waited' => $waited];
    }

    private static function testFourStartImmediately(): void
    {
        $g = MatchService::pickGroups([self::q(1, 1000, 0), self::q(2, 1020, 0), self::q(3, 990, 0), self::q(4, 1050, 0), self::q(5, 1010, 0)]);
        self::assertTrue(count($g) === 1 && count($g[0]) === 4, 'четверо близких — сразу партия');
        self::assertTrue(!in_array(4, $g[0], true), 'дальний по рейтингу остаётся ждать');
    }

    private static function testPairWaitsThenStarts(): void
    {
        self::assertTrue(MatchService::pickGroups([self::q(1, 1000, 10), self::q(2, 1000, 5)]) === [], 'двое не стартуют сразу');
        self::assertTrue(MatchService::pickGroups([self::q(1, 1000, 25), self::q(2, 1000, 5), self::q(3, 1000, 1)]) === [[1, 2, 3]], 'трое — после 20 секунд');
        self::assertTrue(MatchService::pickGroups([self::q(1, 1000, MatchService::WAIT_FOR_2), self::q(2, 1000, 0)]) === [[1, 2]], 'двое — после 40 секунд');
    }

    private static function testRatingWindowGrows(): void
    {
        self::assertTrue(MatchService::pickGroups([self::q(1, 1000, 41), self::q(2, 1600, 0)]) === [], 'окно 100+410 не достаёт до 1600');
        self::assertTrue(MatchService::pickGroups([self::q(1, 1000, 60), self::q(2, 1600, 0)]) === [[1, 2]], 'через минуту окно 700');
        self::assertTrue(MatchService::window(1000) === MatchService::WINDOW_MAX, 'окно ограничено');
    }

    private static function testClosestRatingsGrouped(): void
    {
        $queue = [self::q(1, 1000, 30), self::q(2, 1500, 30), self::q(3, 1010, 10), self::q(4, 1480, 10), self::q(5, 1020, 5), self::q(6, 1490, 5)];
        $g = MatchService::pickGroups($queue);
        self::assertTrue($g === [[1, 3, 5], [2, 6, 4]], 'две тройки по силе: ' . json_encode($g));
    }

    private static function testLeagues(): void
    {
        self::assertTrue(MatchService::league(1000)['code'] === 'bronze', 'новичок в бронзе');
        $s = MatchService::league(1175);
        self::assertTrue($s['code'] === 'silver' && $s['next'] === 1250 && $s['progress'] === 50, 'серебро, полпути до золота');
        $m = MatchService::league(2100);
        self::assertTrue($m['code'] === 'master' && $m['next'] === null && $m['progress'] === 100, 'мастер — высшая');
    }

    private static function testEloSymmetric(): void
    {
        [$w, $l] = GameService::eloPair(1000, 1000);
        self::assertTrue($w === 16 && $l === -16, 'равные: ±16');
        [$w2] = GameService::eloPair(1000, 1400);
        self::assertTrue($w2 > 16, 'победа над сильным дороже');
    }
}
