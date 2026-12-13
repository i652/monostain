<?php
declare(strict_types=1);

namespace Stain\Services;

use PDO;

/**
 * Аналитика для владельца: регистрации и активные игроки по дням, удержание по когортам,
 * воронка «регистрация → первая партия → 3 партии → покупка», доходы магазина. Дни — по Москве.
 */
final class AnalyticsService
{
    public const PERIODS = [7, 30, 90];
    private const TZ = 'Europe/Moscow';

    public function __construct(private readonly PDO $pdo) {}

    public function report(int $days): array
    {
        $days = in_array($days, self::PERIODS, true) ? $days : 30;
        $tz = self::TZ;
        $q = function (string $sql, array $p = []): array {
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($p);
            return $stmt->fetchAll() ?: [];
        };
        $since = "date_trunc('day', NOW() AT TIME ZONE '{$tz}') - make_interval(days => :d - 1)";

        // Ряды по дням: регистрации, игравшие (начали партию в этот день), сыгранные партии, выручка.
        $series = $q(
            "WITH days AS (SELECT generate_series({$since}, date_trunc('day', NOW() AT TIME ZONE '{$tz}'), INTERVAL '1 day')::date AS day)
             SELECT d.day::text AS day,
               (SELECT COUNT(*) FROM users u WHERE (u.created_at AT TIME ZONE '{$tz}')::date = d.day) AS registered,
               (SELECT COUNT(DISTINCT p.user_id) FROM game_players p JOIN games g ON g.id = p.game_id
                 WHERE p.user_id IS NOT NULL AND (g.started_at AT TIME ZONE '{$tz}')::date = d.day) AS players,
               (SELECT COUNT(*) FROM games g WHERE g.status = 'finished' AND (g.finished_at AT TIME ZONE '{$tz}')::date = d.day) AS games,
               (SELECT COALESCE(SUM(o.amount_kop), 0) FROM shop_orders o WHERE o.status = 'paid' AND (o.paid_at AT TIME ZONE '{$tz}')::date = d.day) AS revenue_kop
             FROM days d ORDER BY d.day",
            ['d' => $days]
        );

        // Удержание: доля когорты, начавшая партию ровно через 1, 7 и 30 дней после регистрации.
        $cohorts = $q(
            "WITH c AS (SELECT id, (created_at AT TIME ZONE '{$tz}')::date AS day FROM users
                        WHERE created_at AT TIME ZONE '{$tz}' >= {$since}),
                  act AS (SELECT DISTINCT p.user_id, (g.started_at AT TIME ZONE '{$tz}')::date AS day
                          FROM game_players p JOIN games g ON g.id = p.game_id WHERE p.user_id IS NOT NULL AND g.started_at IS NOT NULL)
             SELECT c.day::text AS day, COUNT(*) AS size,
               COUNT(*) FILTER (WHERE EXISTS (SELECT 1 FROM act a WHERE a.user_id = c.id AND a.day = c.day + 1)) AS d1,
               COUNT(*) FILTER (WHERE EXISTS (SELECT 1 FROM act a WHERE a.user_id = c.id AND a.day = c.day + 7)) AS d7,
               COUNT(*) FILTER (WHERE EXISTS (SELECT 1 FROM act a WHERE a.user_id = c.id AND a.day = c.day + 30)) AS d30,
               (CURRENT_DATE - c.day) AS age
             FROM c GROUP BY c.day ORDER BY c.day DESC",
            ['d' => $days]
        );

        // Воронка для зарегистрированных за период.
        $funnel = $q(
            "WITH u AS (SELECT id FROM users WHERE created_at AT TIME ZONE '{$tz}' >= {$since}),
                  played AS (SELECT p.user_id, COUNT(*) FILTER (WHERE g.status = 'finished') AS fin, COUNT(*) AS total
                             FROM game_players p JOIN games g ON g.id = p.game_id WHERE p.user_id IN (SELECT id FROM u) GROUP BY p.user_id),
                  paid AS (SELECT DISTINCT user_id FROM shop_orders WHERE status = 'paid' AND user_id IN (SELECT id FROM u))
             SELECT (SELECT COUNT(*) FROM u) AS registered,
                    (SELECT COUNT(*) FROM played WHERE total > 0) AS first_game,
                    (SELECT COUNT(*) FROM played WHERE fin >= 3) AS three_games,
                    (SELECT COUNT(*) FROM paid) AS paid",
            ['d' => $days]
        )[0] ?? ['registered' => 0, 'first_game' => 0, 'three_games' => 0, 'paid' => 0];

        // Доходы по товарам и платящие.
        $items = $q(
            "SELECT item_code, COUNT(*) AS n, SUM(amount_kop) AS kop FROM shop_orders
             WHERE status = 'paid' AND paid_at AT TIME ZONE '{$tz}' >= {$since}
             GROUP BY item_code ORDER BY kop DESC LIMIT 10",
            ['d' => $days]
        );
        $payers = (int) ($q(
            "SELECT COUNT(DISTINCT user_id) AS n FROM shop_orders WHERE status = 'paid' AND paid_at AT TIME ZONE '{$tz}' >= {$since}",
            ['d' => $days]
        )[0]['n'] ?? 0);
        $active = (int) ($q(
            "SELECT COUNT(DISTINCT p.user_id) AS n FROM game_players p JOIN games g ON g.id = p.game_id
             WHERE p.user_id IS NOT NULL AND g.started_at AT TIME ZONE '{$tz}' >= {$since}",
            ['d' => $days]
        )[0]['n'] ?? 0);
        $revenue = array_sum(array_map(static fn($r) => (int) $r['revenue_kop'], $series));

        $catalog = \Stain\Shop\Catalog::items();
        return [
            'days' => $days,
            'periods' => self::PERIODS,
            'series' => array_map(static fn($r) => [
                'day' => (string) $r['day'], 'registered' => (int) $r['registered'], 'players' => (int) $r['players'],
                'games' => (int) $r['games'], 'revenue' => intdiv((int) $r['revenue_kop'], 100),
            ], $series),
            'cohorts' => array_map(static fn($r) => [
                'day' => (string) $r['day'], 'size' => (int) $r['size'], 'age' => (int) $r['age'],
                'd1' => (int) $r['d1'], 'd7' => (int) $r['d7'], 'd30' => (int) $r['d30'],
            ], $cohorts),
            'funnel' => array_map('intval', $funnel),
            'revenue' => intdiv($revenue, 100),
            'payers' => $payers,
            'active' => $active,
            'arppu' => $payers > 0 ? intdiv($revenue, 100 * $payers) : 0,
            'conversion' => $active > 0 ? round($payers * 100 / $active, 1) : 0,
            'items' => array_map(static fn($r) => [
                'code' => (string) $r['item_code'], 'title' => (string) ($catalog[$r['item_code']]['title'] ?? $r['item_code']),
                'count' => (int) $r['n'], 'revenue' => intdiv((int) $r['kop'], 100),
            ], $items),
        ];
    }
}
