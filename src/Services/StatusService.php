<?php
declare(strict_types=1);

namespace Stain\Services;

use PDO;
use Stain\Log;

/** Состояние сервиса для администратора: игроки, партии, фоновые процессы, база, ошибки. */
final class StatusService
{
    /** Через сколько секунд без пульса процесс считается остановленным. */
    public const STALE = ['tick' => 180, 'ws' => 120];

    public function __construct(private readonly PDO $pdo) {}

    public static function beat(PDO $pdo, string $name, array $info = []): void
    {
        $stmt = $pdo->prepare(
            'INSERT INTO app_heartbeats (name, at, info) VALUES (:n, NOW(), :i)
             ON CONFLICT (name) DO UPDATE SET at = NOW(), info = EXCLUDED.info'
        );
        $stmt->execute(['n' => $name, 'i' => json_encode($info, JSON_UNESCAPED_UNICODE)]);
    }

    /** @return array<string,array{age:int,stale:bool,info:array}> */
    public function heartbeats(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT name, EXTRACT(EPOCH FROM NOW() - at)::int AS age, info FROM app_heartbeats')->fetchAll() ?: [] as $r) {
            $name = (string) $r['name'];
            $age = (int) $r['age'];
            $out[$name] = ['age' => $age, 'stale' => $age > (self::STALE[$name] ?? 300), 'info' => json_decode((string) $r['info'], true) ?: []];
        }
        return $out;
    }

    public function snapshot(): array
    {
        $one = fn(string $sql): int => (int) $this->pdo->query($sql)->fetchColumn();
        $t = microtime(true);
        $this->pdo->query('SELECT 1')->fetchColumn();
        $dbMs = (int) round((microtime(true) - $t) * 1000);
        $tables = $this->pdo->query(
            "SELECT relname AS name, pg_total_relation_size(relid) AS bytes FROM pg_catalog.pg_statio_user_tables ORDER BY 2 DESC LIMIT 6"
        )->fetchAll() ?: [];
        return [
            'time' => gmdate('c'),
            'players' => [
                'online' => $one("SELECT COUNT(*) FROM users WHERE last_seen_at > NOW() - INTERVAL '2 minutes'"),
                'day' => $one("SELECT COUNT(*) FROM users WHERE last_seen_at > NOW() - INTERVAL '1 day'"),
                'registered_today' => $one("SELECT COUNT(*) FROM users WHERE created_at > date_trunc('day', NOW())"),
                'total' => $one('SELECT COUNT(*) FROM users'),
                'in_queue' => $one('SELECT COUNT(*) FROM match_queue'),
            ],
            'games' => [
                'active' => $one("SELECT COUNT(*) FROM games WHERE status = 'active'"),
                'active_live' => $one("SELECT COUNT(*) FROM games WHERE status = 'active' AND updated_at > NOW() - INTERVAL '10 minutes'"),
                'waiting' => $one("SELECT COUNT(*) FROM games WHERE status = 'waiting'"),
                'finished_today' => $one("SELECT COUNT(*) FROM games WHERE status = 'finished' AND finished_at > date_trunc('day', NOW())"),
                'overdue' => $one("SELECT COUNT(*) FROM games WHERE status = 'active' AND tick_at < NOW() - INTERVAL '2 minutes'"),
                'tournaments_running' => $one("SELECT COUNT(*) FROM tournaments WHERE status = 'running'"),
            ],
            'shop' => [
                'paid_today' => $one("SELECT COUNT(*) FROM shop_orders WHERE status = 'paid' AND paid_at > date_trunc('day', NOW())"),
                'revenue_today_kop' => $one("SELECT COALESCE(SUM(amount_kop), 0) FROM shop_orders WHERE status = 'paid' AND paid_at > date_trunc('day', NOW())"),
                'pending' => $one("SELECT COUNT(*) FROM shop_orders WHERE status = 'pending' AND created_at > NOW() - INTERVAL '1 day'"),
            ],
            'push' => [
                'subscriptions' => $one('SELECT COUNT(*) FROM push_subscriptions'),
                'queued' => $one('SELECT COUNT(*) FROM push_queue'),
            ],
            'db' => [
                'ping_ms' => $dbMs,
                'size_bytes' => $one('SELECT pg_database_size(current_database())'),
                'connections' => $one('SELECT COUNT(*) FROM pg_stat_activity WHERE datname = current_database()'),
                'tables' => array_map(static fn($r) => ['name' => (string) $r['name'], 'bytes' => (int) $r['bytes']], $tables),
            ],
            'heartbeats' => $this->heartbeats(),
            'errors' => Log::recentErrors(3600, 10),
            'php' => ['version' => PHP_VERSION, 'memory_peak' => memory_get_peak_usage(true)],
        ];
    }
}
