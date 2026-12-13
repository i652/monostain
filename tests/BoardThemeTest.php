<?php
declare(strict_types=1);

use Stain\Game\Board;
use Stain\Game\BoardThemes;
use Stain\Game\Engine;

final class BoardThemeTest
{
    public static function run(): void
    {
        self::layouts();
        $en = require dirname(__DIR__) . '/lang/en.php';
        $classicKinds = [
            'chance' => array_column(Engine::deck('chance'), 'kind'),
            'chest' => array_column(Engine::deck('chest'), 'kind'),
        ];
        foreach (BoardThemes::THEMES as $code => $t) {
            $b = Board::themed($code);
            self::assertTrue(Board::validate($b) === [], "{$code}: поле проходит проверку");
            self::assertTrue(($b['theme'] ?? '') === $code, "{$code}: код темы в поле");
            self::assertTrue(count(array_filter($b['links'], fn($outs) => count($outs) > 1)) >= 3, "{$code}: есть перекрёстки");
            $names = array_column($b['cells'], 'name');
            foreach ($b['cells'] as $pos => $c) {
                self::assertTrue($c['name'] !== Board::defaultName($c['type']) || in_array($c['type'], ['chance', 'chest'], true) && $c['name'] === $t[$c['type']], "{$code}: у клетки {$pos} своё название");
            }
            $ownable = array_filter($b['cells'], fn($c) => in_array($c['type'], Board::OWNABLE, true));
            self::assertTrue(count(array_unique(array_column($ownable, 'name'))) === count($ownable), "{$code}: названия собственности не повторяются");
            foreach (['chance', 'chest'] as $type) {
                $deck = BoardThemes::deck($code, $type);
                self::assertTrue(array_column($deck, 'kind') === $classicKinds[$type], "{$code}/{$type}: те же виды карточек, что в обычной колоде");
                foreach ($deck as $card) {
                    self::assertTrue(isset($en[$card['text']]), "{$code}: перевод карточки «{$card['text']}»");
                }
                self::assertTrue(isset($en[$t[$type]]), "{$code}: перевод колоды {$t[$type]}");
            }
            foreach (array_unique($names) as $n) {
                self::assertTrue(isset($en[$n]), "{$code}: перевод клетки «{$n}»");
            }
            self::assertTrue(isset($en[$t['title']]), "{$code}: перевод названия поля");
            $l = BoardThemes::labels($code);
            self::assertTrue(($b['labels'] ?? null) === $l && count($l['rail']) === 4, "{$code}: подписи типов в поле");
            foreach (Board::TYPES as $type) {
                self::assertTrue(isset($l['types'][$type]), "{$code}: подпись типа {$type}");
            }
            foreach (array_merge(array_values($l['types']), $l['rail'], [$l['util_one'], $l['in_jail'], $l['you_jail']]) as $k) {
                self::assertTrue(isset($en[$k]), "{$code}: перевод подписи «{$k}»");
            }

            // Боты доигрывают, карточки берутся из колоды темы.
            $players = [['id' => 1, 'name' => 'Бот1', 'bot' => true], ['id' => 2, 'name' => 'Бот2', 'bot' => true], ['id' => 3, 'name' => 'Бот3', 'bot' => true]];
            $now = 1_800_000_000;
            $state = Engine::create($b, $players, ['mode' => 'classic', 'turn_seconds' => 30, 'duration_minutes' => 0], "theme-{$code}", $now);
            $themed = false;
            for ($step = 0; $step < 8000 && $state['phase'] !== 'finished'; $step++) {
                $now += 2;
                $x = new Engine($state, $now);
                $x->tick();
                $state = $x->state();
                foreach ($state['log'] as $l) {
                    if (($l['f'] ?? '') === '{deck} для {p}: {text}' && in_array($l['a']['deck'], [$t['chance'], $t['chest']], true)) {
                        $themed = true;
                    }
                    self::assertTrue(($l['f'] ?? '') !== 'Сюрприз для {p}: {text}' && ($l['f'] ?? '') !== 'Фонд для {p}: {text}', "{$code}: обычные карточки не попадаются");
                }
            }
            self::assertTrue($state['phase'] === 'finished', "{$code}: боты доигрывают партию");
            self::assertTrue($themed, "{$code}: выпадают карточки темы");
        }
    }

    /** Раскладки: те же клетки, что у «Города с развилками», но своя форма без перекрёстка «+». */
    private static function layouts(): void
    {
        $base = Board::crossroads();
        $strip = static fn(array $cells): array => array_map(static fn($c) => array_diff_key($c, ['x' => 1, 'y' => 1]), $cells);
        $shapes = [];
        foreach (BoardThemes::THEMES as $code => $t) {
            self::assertTrue(isset(Board::LAYOUTS[$t['layout'] ?? '']), "{$code}: у темы своя раскладка");
            $b = Board::themed($code);
            $l = $t['layout'];
            self::assertTrue(Board::validate($b) === [], "{$code}: раскладка {$l} проходит проверку");
            self::assertTrue($strip(Board::layout($l)['cells']) === $strip($base['cells']), "{$l}: клетки, цены и группы как у «Города с развилками»");
            $near = [];
            foreach ($b['links'] as $from => $outs) {
                foreach ($outs as $to) {
                    $a = $b['cells'][$from];
                    $c = $b['cells'][$to];
                    self::assertTrue(abs($a['x'] - $c['x']) + abs($a['y'] - $c['y']) === 1, "{$code}: связь {$from}→{$to} между соседними клетками");
                    $near[$from][$to] = $near[$to][$from] = true;
                }
            }
            // Перекрёстка «+» нет: у клетки не больше трёх связанных соседей (повороты «Г» и развилки «Т»).
            foreach ($near as $pos => $n) {
                self::assertTrue(count($n) <= 3, "{$code}: клетка {$pos} — не перекрёсток «+»");
            }
            self::assertTrue(count(array_filter($b['links'], fn($o) => count($o) > 1)) >= 3, "{$code}: три развилки");
            // Самый короткий круг не короче 20 клеток — зарплата за «Старт» не чаще, чем в «Городе с развилками».
            self::assertTrue(Board::shortestLap($b['links'], 0) >= 20, "{$code}: круг через короткие пути не короче 20 клеток");
            self::assertTrue(Board::routeErrors($b) === [], "{$code}: по часовой, без петель в обход старта: " . implode('; ', Board::routeErrors($b)));
            $shapes[$code] = self::shape($b);
        }
        self::assertTrue(count(array_unique($shapes)) === count($shapes), 'все тематические поля разной формы');
        self::assertTrue(!in_array(self::shape($base), $shapes, true), 'тематические поля не повторяют «+»');
        self::routeRules();
    }

    /** Правила маршрута: только по часовой, без петель в обход «Старта», без слишком короткого круга. */
    private static function routeRules(): void
    {
        foreach (['classic' => Board::classic(), 'crossroads' => Board::crossroads()] as $name => $b) {
            self::assertTrue(Board::routeErrors($b) === [], "{$name}: правила маршрута");
        }
        $has = static fn(array $errors, string $needle): bool => array_filter($errors, static fn($e) => str_contains($e, $needle)) !== [];
        // Против часовой: то же кольцо, связи развёрнуты.
        $ccw = Board::classic();
        foreach ($ccw['links'] as $from => $outs) {
            $ccw['links'][$from] = [($from + 39) % 40];
        }
        self::assertTrue(Board::validate($ccw) === [] && $has(Board::routeErrors($ccw), 'против часовой'), 'кольцо против часовой не публикуется');
        // Петля в обход старта: с улицы 12 можно вернуться на 11 и ходить кругами.
        $loop = Board::classic();
        $loop['links'][12][] = 11;
        self::assertTrue($has(Board::publishErrors($loop), 'Петля в обход'), 'петля в обход старта не публикуется');
        // Слишком короткий круг: с вокзала 5 сразу на 35 — круг 11 клеток из 40.
        $cut = Board::classic();
        $cut['links'][5][] = 35;
        self::assertTrue(Board::validate($cut) === [] && $has(Board::routeErrors($cut), 'короткий путь'), 'слишком короткий круг не публикуется');
        // Развилка «вперёд» с кругом не короче половины — можно.
        $ok = Board::classic();
        $ok['links'][5][] = 25;
        self::assertTrue(Board::routeErrors($ok) === [], 'короткий путь в половину круга разрешён');
    }

    private static function shape(array $b): string
    {
        $xy = array_map(static fn($c) => $c['x'] . ':' . $c['y'], $b['cells']);
        sort($xy);
        return implode(',', $xy);
    }

    private static function assertTrue(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('BoardThemeTest: ' . $msg);
        }
    }
}
