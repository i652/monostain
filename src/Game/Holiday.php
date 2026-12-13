<?php
declare(strict_types=1);

namespace Stain\Game;

/**
 * Праздники: календарь сезонных ярмарок. Пока праздник идёт, он заменяет событие недели в лобби:
 * свои правила партии и дорожка бесплатных наград за доигранные партии ярмарки.
 * Даты — по Москве, включительно; ends — последний день.
 */
final class Holiday
{
    public const TZ = 'Europe/Moscow';
    /** За сколько дней до начала лобби показывает анонс. */
    public const TEASER_DAYS = 7;

    public const LIST = [
        'newyear27' => [
            'title' => 'Новогодняя ярмарка',
            'desc' => 'Праздничная премия: 300 за проход «Старта» и 2000 на старте. Доигрывайте партии ярмарки — под ёлкой зимние награды.',
            'starts' => '2026-12-20', 'ends' => '2027-01-12',
            'rules' => ['salary' => 300, 'start_cash' => 2000],
            'track' => [1 => 'token_snowflake', 3 => 'dice_snow', 6 => 'frame_garland', 10 => 'theme_winter'],
        ],
        'spring27' => [
            'title' => 'Весенняя оттепель',
            'desc' => 'Каждому на старте по одной случайной улице и 250 за проход «Старта». Доигрывайте партии оттепели и собирайте весенние награды.',
            'starts' => '2027-03-01', 'ends' => '2027-03-10',
            'rules' => ['deal_props' => 1, 'salary' => 250],
            'track' => [1 => 'token_blossom', 3 => 'dice_thaw', 6 => 'frame_bloom'],
        ],
    ];

    /** Текущий момент; вне боевого режима можно подменить: HOLIDAY_DATE=2026-12-25. */
    public static function now(): \DateTimeImmutable
    {
        if (\Stain\Config::get('APP_ENV', 'production') !== 'production' && \Stain\Config::get('HOLIDAY_DATE', '') !== '') {
            return new \DateTimeImmutable(\Stain\Config::get('HOLIDAY_DATE', '') . ' 12:00', new \DateTimeZone(self::TZ));
        }
        return new \DateTimeImmutable();
    }

    private static function day(?\DateTimeImmutable $now): string
    {
        return ($now ?? self::now())->setTimezone(new \DateTimeZone(self::TZ))->format('Y-m-d');
    }

    private static function withMeta(string $code): array
    {
        $h = self::LIST[$code];
        $tz = new \DateTimeZone(self::TZ);
        return ['code' => $code, 'holiday' => true,
            'starts_at' => (new \DateTimeImmutable($h['starts'] . ' 00:00', $tz))->getTimestamp(),
            'ends_at' => (new \DateTimeImmutable($h['ends'] . ' 00:00', $tz))->modify('+1 day')->getTimestamp()] + $h;
    }

    /** Идущий праздник или null. */
    public static function current(?\DateTimeImmutable $now = null): ?array
    {
        $day = self::day($now);
        foreach (self::LIST as $code => $h) {
            if ($day >= $h['starts'] && $day <= $h['ends']) {
                return self::withMeta($code);
            }
        }
        return null;
    }

    /** Ближайший праздник, до которого не больше TEASER_DAYS дней (анонс), или null. */
    public static function upcoming(?\DateTimeImmutable $now = null): ?array
    {
        $day = self::day($now);
        $limit = (new \DateTimeImmutable($day, new \DateTimeZone(self::TZ)))->modify('+' . self::TEASER_DAYS . ' days')->format('Y-m-d');
        foreach (self::LIST as $code => $h) {
            if ($h['starts'] > $day && $h['starts'] <= $limit) {
                return self::withMeta($code);
            }
        }
        return null;
    }

    /** Предметы дорожки, заработанные за $games доигранных партий праздника. @return list<string> */
    public static function rewardsFor(string $code, int $games): array
    {
        $out = [];
        foreach (self::LIST[$code]['track'] ?? [] as $need => $item) {
            if ($games >= $need) {
                $out[] = $item;
            }
        }
        return $out;
    }
}
