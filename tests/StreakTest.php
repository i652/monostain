<?php
declare(strict_types=1);

use Stain\Services\ShopService;
use Stain\Shop\Catalog;

/** Награды серии входов. */
final class StreakTest
{
    public static function run(): void
    {
        $ok = ShopService::streakXp(1) === Catalog::STREAK_XP[0]
            && ShopService::streakXp(7) === 150
            && ShopService::streakXp(8) === Catalog::STREAK_XP[0]
            && ShopService::streakXp(14) === 150
            && ShopService::streakXp(0) === Catalog::STREAK_XP[0];
        if (!$ok) {
            throw new \RuntimeException('StreakTest: награды серии по дням');
        }
    }
}
