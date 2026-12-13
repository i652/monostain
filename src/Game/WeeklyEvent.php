<?php
declare(strict_types=1);

namespace Stain\Game;

/**
 * События недели: временное правило для обычных партий, меняется каждый понедельник в 00:00 по Москве.
 * Партия события — по классическим правилам с одной поправкой; за доигранную (от 5 кругов) — бонус опыта.
 */
final class WeeklyEvent
{
    public const TZ = 'Europe/Moscow';
    public const BONUS_XP = 40;
    public const MIN_ROUNDS = 5;

    public const EVENTS = [
        'salary' => ['title' => 'Двойная зарплата', 'desc' => 'За круг через «Старт» — 400 вместо 200. Деньги быстрее, стройки раньше.', 'rules' => ['salary' => 400]],
        'rich' => ['title' => 'Богатый старт', 'desc' => 'Каждый начинает с 3000. Первые круги — гонка за улицами.', 'rules' => ['start_cash' => 3000]],
        'deal' => ['title' => 'Раздача', 'desc' => 'В начале партии каждому достаются по две случайные улицы. Торгуйтесь сразу!', 'rules' => ['deal_props' => 2]],
        'auction' => ['title' => 'Неделя торгов', 'desc' => 'Купить по цене нельзя — каждая свободная улица уходит с аукциона.', 'rules' => ['buy_direct' => false, 'auction' => true]],
        'sprint' => ['title' => 'Спринт', 'desc' => 'Ровно 25 кругов и 2000 на старте. Побеждает самый богатый.', 'rules' => ['max_rounds' => 25, 'start_cash' => 2000]],
    ];

    /** Описание события по коду: недельное или праздничное. */
    public static function find(string $code): ?array
    {
        return self::EVENTS[$code] ?? Holiday::LIST[$code] ?? null;
    }

    /**
     * Событие в лобби на момент $now: code, title, desc, rules, week, ends_at (unix).
     * Пока идёт праздник (Holiday), он заменяет событие недели (holiday = true).
     */
    public static function current(?\DateTimeImmutable $now = null): array
    {
        $now = ($now ?? Holiday::now())->setTimezone(new \DateTimeZone(self::TZ));
        $holiday = Holiday::current($now);
        if ($holiday !== null) {
            return ['week' => (int) $now->format('o') * 100 + (int) $now->format('W')] + $holiday;
        }
        $week = (int) $now->format('o') * 100 + (int) $now->format('W');
        $codes = array_keys(self::EVENTS);
        // Номер недели от фиксированной точки — порядок не зависит от смены года.
        $index = intdiv($now->modify('monday this week')->setTime(0, 0)->getTimestamp() + 4 * 86400, 7 * 86400) % count($codes);
        $code = $codes[$index];
        $ends = $now->modify('monday next week')->setTime(0, 0);
        return ['code' => $code, 'week' => $week, 'ends_at' => $ends->getTimestamp()] + self::EVENTS[$code];
    }

    /** Правила партии события: классика + поправка события. */
    public static function rules(string $code, array $base = []): array
    {
        if (self::find($code) === null) {
            throw new \InvalidArgumentException('Неизвестное событие');
        }
        return Engine::normalizeRules(['mode' => 'classic', 'event' => $code] + array_intersect_key($base, array_flip(['turn_seconds', 'duration_minutes', 'bot_level', 'incidents'])));
    }
}
