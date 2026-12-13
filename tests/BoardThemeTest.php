<?php
declare(strict_types=1);

use Stain\Game\Board;
use Stain\Game\BoardThemes;
use Stain\Game\Engine;

final class BoardThemeTest
{
    public static function run(): void
    {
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

    private static function assertTrue(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('BoardThemeTest: ' . $msg);
        }
    }
}
