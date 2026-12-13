<?php
declare(strict_types=1);

use Stain\Game\Board;
use Stain\Game\Engine;
use Stain\Game\Holiday;
use Stain\Game\WeeklyEvent;
use Stain\Shop\Catalog;

/** Праздники: календарь, замена события недели, правила партии и дорожка наград. */
final class HolidayTest
{
    public static function run(): void
    {
        $tz = new \DateTimeZone('Europe/Moscow');
        $at = static fn(string $s): \DateTimeImmutable => new \DateTimeImmutable($s, $tz);
        self::assertTrue(Holiday::current($at('2026-12-19 23:59')) === null, 'до ярмарки праздника нет');
        self::assertTrue((Holiday::current($at('2026-12-20 00:00'))['code'] ?? '') === 'newyear27', 'ярмарка с 20 декабря');
        self::assertTrue((Holiday::current($at('2027-01-12 23:59'))['code'] ?? '') === 'newyear27', '12 января — последний день');
        self::assertTrue(Holiday::current($at('2027-01-13 00:00')) === null, '13 января ярмарка закончилась');
        self::assertTrue(Holiday::current($at('2027-01-12 12:00'))['ends_at'] === $at('2027-01-13 00:00')->getTimestamp(), 'конец — полночь после последнего дня');
        self::assertTrue((Holiday::upcoming($at('2026-12-14 12:00'))['code'] ?? '') === 'newyear27', 'анонс за неделю');
        self::assertTrue(Holiday::upcoming($at('2026-12-01 12:00')) === null, 'раньше недели анонса нет');

        $ev = WeeklyEvent::current($at('2026-12-25 15:00'));
        self::assertTrue(!empty($ev['holiday']) && $ev['code'] === 'newyear27', 'праздник заменяет событие недели');
        self::assertTrue(empty(WeeklyEvent::current($at('2026-12-16 15:00'))['holiday']), 'вне праздника — событие недели');

        foreach (Holiday::LIST as $code => $h) {
            $rules = WeeklyEvent::rules($code, ['turn_seconds' => 30]);
            foreach ($h['rules'] as $k => $v) {
                self::assertTrue($rules[$k] === $v, "{$code}: правило {$k}");
            }
            self::assertTrue(($rules['event'] ?? '') === $code, "{$code}: код события в правилах");
            foreach ($h['track'] as $item) {
                $it = Catalog::item($item);
                self::assertTrue($it !== null && $it['price'] === null, "{$code}: награда {$item} есть в каталоге и не продаётся");
            }
            // Партию праздника доигрывают боты.
            $players = [['id' => 1, 'name' => 'Б1', 'bot' => true], ['id' => 2, 'name' => 'Б2', 'bot' => true], ['id' => 3, 'name' => 'Б3', 'bot' => true]];
            $now = 1_800_000_000;
            $state = Engine::create(Board::classic(), $players, $rules + ['duration_minutes' => 0], 'h-' . $code, $now);
            self::assertTrue($state['players'][0]['cash'] >= 0, "{$code}: партия создана");
            for ($step = 0; $step < 8000 && $state['phase'] !== 'finished'; $step++) {
                $now += 2;
                $x = new Engine($state, $now);
                $x->tick();
                $state = $x->state();
            }
            self::assertTrue($state['phase'] === 'finished', "{$code}: боты доигрывают");
        }

        self::assertTrue(Holiday::rewardsFor('newyear27', 0) === [], '0 партий — без наград');
        self::assertTrue(Holiday::rewardsFor('newyear27', 3) === ['token_snowflake', 'dice_snow'], '3 партии — две награды');
        self::assertTrue(count(Holiday::rewardsFor('newyear27', 99)) === 4, 'вся дорожка');
        self::assertTrue(Holiday::rewardsFor('nope', 5) === [], 'неизвестный праздник');
    }

    private static function assertTrue(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('HolidayTest: ' . $msg);
        }
    }
}
