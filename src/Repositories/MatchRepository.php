<?php
declare(strict_types=1);

namespace Stain\Repositories;

use PDO;

/** Очередь рейтингового поиска. */
final class MatchRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function find(int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT user_id, mode, rating, game_id, EXTRACT(EPOCH FROM NOW() - joined_at)::int AS waited
             FROM match_queue WHERE user_id = :u'
        );
        $stmt->execute(['u' => $userId]);
        return $stmt->fetch() ?: null;
    }

    /** Встать в очередь (или перезапустить поиск с новым режимом). */
    public function enqueue(int $userId, string $mode, int $rating): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO match_queue (user_id, mode, rating) VALUES (:u, :m, :r)
             ON CONFLICT (user_id) DO UPDATE SET mode = EXCLUDED.mode, rating = EXCLUDED.rating,
                 joined_at = NOW(), seen_at = NOW(), game_id = NULL'
        );
        $stmt->execute(['u' => $userId, 'm' => $mode, 'r' => $rating]);
    }

    public function touch(int $userId): void
    {
        $this->pdo->prepare('UPDATE match_queue SET seen_at = NOW() WHERE user_id = :u')->execute(['u' => $userId]);
    }

    /** Выйти из поиска; найденную партию не трогаем. */
    public function leave(int $userId): void
    {
        $this->pdo->prepare('DELETE FROM match_queue WHERE user_id = :u AND game_id IS NULL')->execute(['u' => $userId]);
    }

    public function remove(int $userId): void
    {
        $this->pdo->prepare('DELETE FROM match_queue WHERE user_id = :u')->execute(['u' => $userId]);
    }

    /** Ищущие давно не опрашивали очередь (закрыли вкладку) — убираем; найденные партии храним час. */
    public function dropStale(int $seconds): void
    {
        $stmt = $this->pdo->prepare(
            "DELETE FROM match_queue
             WHERE (game_id IS NULL AND seen_at < NOW() - make_interval(secs => :s))
                OR (game_id IS NOT NULL AND seen_at < NOW() - INTERVAL '1 hour')"
        );
        $stmt->bindValue(':s', $seconds, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** Ищущие в режиме, старшие первыми; строки блокируются до конца транзакции. */
    public function lockWaiting(string $mode): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT user_id, rating, EXTRACT(EPOCH FROM NOW() - joined_at)::int AS waited
             FROM match_queue WHERE mode = :m AND game_id IS NULL
             ORDER BY joined_at, user_id FOR UPDATE'
        );
        $stmt->execute(['m' => $mode]);
        return array_map(static fn(array $r): array => [
            'user_id' => (int) $r['user_id'], 'rating' => (int) $r['rating'], 'waited' => (int) $r['waited'],
        ], $stmt->fetchAll() ?: []);
    }

    /** @param list<int> $userIds */
    public function assign(array $userIds, string $gameId): void
    {
        $stmt = $this->pdo->prepare('UPDATE match_queue SET game_id = :g, seen_at = NOW() WHERE user_id = :u');
        foreach ($userIds as $u) {
            $stmt->execute(['g' => $gameId, 'u' => $u]);
        }
    }

    /** Сколько ищут в каждом режиме. */
    public function countsByMode(): array
    {
        $rows = $this->pdo->query('SELECT mode, COUNT(*)::int AS n FROM match_queue WHERE game_id IS NULL GROUP BY mode')->fetchAll() ?: [];
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['mode']] = (int) $r['n'];
        }
        return $out;
    }

    /** Транзакционная блокировка на режим: два подбора одного режима не идут параллельно. */
    public function lockMode(string $mode): void
    {
        $this->pdo->prepare('SELECT pg_advisory_xact_lock(hashtext(:k))')->execute(['k' => 'match:' . $mode]);
    }
}
