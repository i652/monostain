<?php
declare(strict_types=1);

use Stain\I18n;

/** Языки: выбор языка, подстановки, множественное число, перевод данных и полнота словаря журнала партии. */
final class I18nTest
{
    public static function run(): void
    {
        self::assertTrue(I18n::detect(null, 'ru-RU,ru;q=0.9,en;q=0.8') === 'ru', 'русский браузер — ru');
        self::assertTrue(I18n::detect(null, 'en-US,en;q=0.9') === 'en', 'английский браузер — en');
        self::assertTrue(I18n::detect(null, 'uk-UA') === 'ru', 'украинский браузер — ru');
        self::assertTrue(I18n::detect('en', 'ru-RU') === 'en', 'cookie важнее браузера');
        self::assertTrue(I18n::detect('de', null) === 'ru', 'неизвестный язык и пустой заголовок — ru');

        self::assertTrue(I18n::t('Ход игрока {p}.', ['p' => 'Аня'], 'ru') === 'Ход игрока Аня.', 'подстановка в русском');
        self::assertTrue(I18n::t('Ход игрока {p}.', ['p' => 'Аня'], 'en') === "Аня's turn.", 'подстановка в английском');
        self::assertTrue(I18n::t('{p} на клетке «{cell}».', ['p' => 'Bob', 'cell' => 'Липовая ул.'], 'en') === 'Bob lands on «Linden St.».', 'название клетки переводится как параметр');
        self::assertTrue(I18n::t('Нет такой строки', [], 'en') === 'Нет такой строки', 'без перевода — русский текст');
        self::assertTrue(I18n::plural(21, 'круг', 'круга', 'кругов', 'ru') === 'круг' && I18n::plural(12, 'круг', 'круга', 'кругов', 'ru') === 'кругов', 'русское множественное');
        self::assertTrue(I18n::plural(21, 'круг', 'круга', 'кругов', 'en') === 'rounds' && I18n::plural(1, 'круг', 'круга', 'кругов', 'en') === 'round', 'английское множественное');

        $tree = I18n::tree(['name' => 'Липовая ул.', 'text' => 'Классика', 'tag' => 'СВ', 'log' => [['m' => 'Партия окончена.', 'f' => 'Победитель: {p}!']]], 'en');
        self::assertTrue($tree['name'] === 'Linden St.', 'данные переводятся');
        self::assertTrue($tree['text'] === 'Классика', 'тексты игроков не трогаем');
        self::assertTrue($tree['tag'] === 'СВ', 'короткие строки не трогаем');
        self::assertTrue($tree['log'][0]['f'] === 'Победитель: {p}!', 'шаблон журнала остаётся ключом');
        self::assertTrue(I18n::tree(['name' => 'Липовая ул.'], 'ru')['name'] === 'Липовая ул.', 'русский без изменений');

        // Каждая запись журнала партии переведена, и метки {x} в переводе те же.
        $dict = I18n::dict('en');
        $src = (string) file_get_contents(dirname(__DIR__) . '/src/Game/Engine.php');
        preg_match_all("/->log\\('[a-z]+', (.*?), \\[/", $src, $m);
        $templates = [];
        foreach ($m[1] as $expr) {
            preg_match_all("/'((?:[^'\\\\]|\\\\.)*\\{[a-z]+\\}(?:[^'\\\\]|\\\\.)*)'/u", $expr, $t);
            foreach ($t[1] as $tpl) {
                $templates[] = $tpl;
            }
        }
        self::assertTrue(count($templates) > 40, 'шаблоны журнала найдены');
        foreach ($templates as $tpl) {
            self::assertTrue(isset($dict[$tpl]), 'есть перевод: ' . $tpl);
        }
        foreach ($dict as $ru => $en) {
            preg_match_all('/\{[a-z0-9]+\}/', (string) $ru, $a);
            preg_match_all('/\{[a-z0-9]+\}/', (string) $en, $b);
            $x = $a[0];
            $y = $b[0];
            sort($x);
            sort($y);
            self::assertTrue($x === $y, 'метки совпадают: ' . $ru);
        }
    }

    private static function assertTrue(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('I18nTest: ' . $msg);
        }
    }
}
