<?php
declare(strict_types=1);

use Stain\Game\Board;
use Stain\Game\Engine;
use Stain\Game\WeeklyEvent;

/** События недели: смена по понедельникам и каждая поправка правил играбельна до конца. */
final class EventTest
{
    public static function run(): void
    {
        $tz = new \DateTimeZone('Europe/Moscow');
        $sun = WeeklyEvent::current(new \DateTimeImmutable('2026-12-13 23:59', $tz));
        $mon = WeeklyEvent::current(new \DateTimeImmutable('2026-12-14 00:00', $tz));
        $wed = WeeklyEvent::current(new \DateTimeImmutable('2026-12-16 15:00', $tz));
        self::assertTrue($sun['code'] !== $mon['code'] && $mon['code'] === $wed['code'], 'событие меняется в понедельник 00:00 МСК');
        self::assertTrue($mon['ends_at'] === (new \DateTimeImmutable('2026-12-21 00:00', $tz))->getTimestamp(), 'конец события — следующий понедельник');
        $seen = [];
        for ($w = 0; $w < count(WeeklyEvent::EVENTS); $w++) {
            $seen[WeeklyEvent::current((new \DateTimeImmutable('2027-01-06 12:00', $tz))->modify('+' . $w . ' weeks'))['code']] = true;
        }
        self::assertTrue(count($seen) === count(WeeklyEvent::EVENTS), 'за N недель проходят все события');

        foreach (array_keys(WeeklyEvent::EVENTS) as $k => $code) {
            $rules = WeeklyEvent::rules($code, ['turn_seconds' => 30, 'mode' => 'teams', 'start_cash' => 99999]);
            self::assertTrue($rules['mode'] === 'classic' && $rules['turn_seconds'] === 30, "{$code}: классика, время хода сохранено");
            foreach (WeeklyEvent::EVENTS[$code]['rules'] as $key => $v) {
                self::assertTrue($rules[$key] === $v, "{$code}: поправка {$key} применена");
            }
            if (!isset(WeeklyEvent::EVENTS[$code]['rules']['start_cash'])) {
                self::assertTrue($rules['start_cash'] === 1500, "{$code}: стартовый капитал из запроса не подменяет событие");
            }
            $players = [];
            for ($i = 1; $i <= 4; $i++) {
                $players[] = ['id' => $i, 'name' => "Бот{$i}", 'bot' => true];
            }
            $now = 1_800_000_000;
            $s = Engine::create(Board::classic(), $players, $rules, "event-{$code}", $now);
            if ($code === 'deal') {
                self::assertTrue(count($s['props']) === 8, 'раздача: по две улицы каждому');
            }
            for ($step = 0; $step < 8000 && $s['phase'] !== 'finished'; $step++) {
                $now += 2;
                $e = new Engine($s, $now);
                $e->tick();
                $s = $e->state();
            }
            self::assertTrue($s['phase'] === 'finished', "{$code}: партия ботов доходит до конца");
            if ($code === 'sprint') {
                self::assertTrue($s['round'] <= 26, 'спринт: не дольше 25 кругов');
            }
        }
    }

    private static function assertTrue(bool $cond, string $msg): void
    {
        if (!$cond) {
            throw new \RuntimeException('EventTest: ' . $msg);
        }
    }
}
