<?php
declare(strict_types=1);

use Stain\Shop\Catalog;

/** Сезоны: смена по датам, награды и пропуски описаны в каталоге. */
final class SeasonTest
{
    public static function run(): void
    {
        $tz = new \DateTimeZone('Europe/Moscow');
        self::assertTrue(Catalog::season(new \DateTimeImmutable('2026-12-13', $tz))['code'] === 's1', 'декабрь 2026 — сезон 1');
        self::assertTrue(Catalog::season(new \DateTimeImmutable('2027-03-31 23:59', $tz))['code'] === 's1', '31 марта — ещё сезон 1');
        self::assertTrue(Catalog::season(new \DateTimeImmutable('2027-04-01 00:00', $tz))['code'] === 's2', '1 апреля — сезон 2');
        self::assertTrue(Catalog::season(new \DateTimeImmutable('2027-07-01 00:00', $tz))['code'] === 's3', '1 июля — сезон 3');
        foreach (Catalog::SEASONS as $s) {
            foreach ($s['rewards'] as [, $item]) {
                $it = Catalog::item($item);
                // Стиль кубиков, рамки и темы должен быть описан в CSS (рамки — в site.css: они и в шапке сайта).
                if (in_array($it['kind'], ['dice', 'frame', 'theme'], true)) {
                    $css = (string) file_get_contents(dirname(__DIR__) . '/public/assets/' . ($it['kind'] === 'theme' ? 'tokens.css' : ($it['kind'] === 'frame' ? 'site.css' : 'game.css')));
                    $cls = $it['kind'] === 'theme' ? '.ms-theme-' . $it['style'] : '.ms-' . ($it['kind'] === 'dice' ? 'die' : 'frame') . '--' . $it['style'];
                    self::assertTrue(str_contains($css, $cls . ' '), "{$item}: есть стиль {$cls}");
                }
            }
        }
        self::assertTrue(Catalog::season(new \DateTimeImmutable('2020-01-01', $tz))['code'] === 's1', 'до первого — первый');
        self::assertTrue(Catalog::season(new \DateTimeImmutable('2030-01-01', $tz))['code'] === array_key_last(Catalog::SEASONS), 'после последнего — последний');
        $prevEnd = '';
        foreach (Catalog::SEASONS as $code => $s) {
            self::assertTrue($s['code'] === $code && $s['starts'] <= $s['ends'] && $s['starts'] > $prevEnd, "{$code}: даты по порядку без наложений");
            $prevEnd = $s['ends'];
            $pass = Catalog::item($s['pass_item']);
            self::assertTrue($pass !== null && $pass['kind'] === 'pass' && $pass['price'] > 0, "{$code}: пропуск есть в каталоге");
            self::assertTrue(Catalog::seasonByPass($s['pass_item'])['code'] === $code, "{$code}: сезон находится по пропуску");
            foreach ($s['rewards'] as $lvl => [$track, $item]) {
                $it = Catalog::item($item);
                self::assertTrue($it !== null && $it['price'] === null && in_array($track, ['free', 'pass'], true) && $lvl <= $s['levels'], "{$code}: награда {$item} не продаётся и описана");
            }
            self::assertTrue(Catalog::levelFor(999999, $s) === $s['levels'] && Catalog::levelFor(-5, $s) === 0, "{$code}: уровни в границах");
        }
    }

    private static function assertTrue(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('SeasonTest: ' . $msg);
        }
    }
}
