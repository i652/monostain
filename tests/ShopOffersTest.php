<?php
declare(strict_types=1);

use Stain\Shop\Catalog;

/** Каталог магазина и «Предложения недели»: ротация, скидка, цена на сервере. Без БД. */
final class ShopOffersTest
{
    public static function run(): void
    {
        $tz = new \DateTimeZone(Catalog::QUEST_TZ);
        $sale = Catalog::forSale();
        self::ok(count($sale) >= 60, 'каталог расширен: продаётся не меньше 60 предметов');
        foreach (Catalog::items() as $code => $it) {
            self::ok(str_starts_with($code, $it['kind'] === 'subscription' ? 'plus_' : ($it['kind'] === 'pass' ? 'pass_' : $it['kind'] . '_')), "код по виду: {$code}");
            if (in_array($it['kind'], ['dice', 'theme', 'frame'], true)) {
                self::ok(($it['style'] ?? '') !== '', "у {$code} есть стиль");
            }
        }

        // Неделя по Москве: воскресенье 23:59 и понедельник 00:01 — разные подборки.
        $sun = Catalog::weeklyOffers(new \DateTimeImmutable('2026-12-13 23:59', $tz));
        $mon = Catalog::weeklyOffers(new \DateTimeImmutable('2026-12-14 00:01', $tz));
        $mon2 = Catalog::weeklyOffers(new \DateTimeImmutable('2026-12-20 12:00', $tz));
        self::ok($sun['resets_at'] === '2026-12-14T00:00:00+03:00', 'таймер до понедельника 00:00 по Москве');
        self::ok($mon['codes'] === $mon2['codes'], 'внутри недели подборка одна');
        self::ok(array_intersect($sun['codes'], $mon['codes']) === [], 'соседние недели не повторяются');
        self::ok(count($mon['codes']) === array_sum(Catalog::WEEKLY_PICK) && count(array_unique($mon['codes'])) === count($mon['codes']), 'шесть разных предметов');
        $kinds = array_count_values(array_map(static fn(string $c): string => $sale[$c]['kind'], $mon['codes']));
        self::ok($kinds === Catalog::WEEKLY_PICK, 'по видам как в WEEKLY_PICK');

        // За полный круг ротации в витрину попадает каждый продаваемый предмет.
        $seen = [];
        $t = new \DateTimeImmutable('2027-01-04 10:00', $tz);
        for ($w = 0; $w < 30; $w++) {
            foreach (Catalog::weeklyOffers($t->modify("+{$w} weeks"))['codes'] as $c) {
                $seen[$c] = true;
            }
        }
        self::ok(count($seen) === count($sale), 'за 30 недель показан весь каталог');

        // Скидка: цена ниже полной, рубли без копеек, оканчиваются на 9.
        foreach ($sale as $it) {
            $p = Catalog::offerPrice($it['price']);
            self::ok($p < $it['price'] && $p % 100 === 0 && intdiv($p, 100) % 10 === 9, 'скидочная цена ' . $it['price'] . ' → ' . $p);
            self::ok($p >= intdiv($it['price'] * 60, 100), 'скидка не больше 40%: ' . $it['price']);
        }
        $now = new \DateTimeImmutable('2026-12-14 12:00', $tz);
        $offer = Catalog::weeklyOffers($now)['codes'][0];
        self::ok(Catalog::priceNow($offer, $now) === Catalog::offerPrice($sale[$offer]['price']), 'предмет недели — со скидкой');
        $other = array_values(array_diff(array_keys($sale), Catalog::weeklyOffers($now)['codes']))[0];
        self::ok(Catalog::priceNow($other, $now) === $sale[$other]['price'], 'остальное — по полной цене');
        self::ok(Catalog::priceNow('token_compass', $now) === null && Catalog::priceNow('token_classic', $now) === null, 'награды и стандартные не продаются');
    }

    private static function ok(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('ShopOffersTest: ' . $msg);
        }
    }
}
