<?php
declare(strict_types=1);

namespace Stain\Http;

use PDO;
use Stain\Exceptions\TooManyRequestsException;

/**
 * Ограничение частоты запросов на PostgreSQL (без Redis — подходит для shared-хостинга).
 * Фиксированное окно: на ключ не больше $limit обращений за $windowSeconds.
 */
final class RateLimiter
{
    public function __construct(private readonly PDO $pdo) {}

    /** @throws TooManyRequestsException */
    public function hit(string $key, int $limit, int $windowSeconds): void
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO rate_limits (bucket, window_start, hits) VALUES (:k, NOW(), 1)
             ON CONFLICT (bucket) DO UPDATE SET
               hits = CASE WHEN rate_limits.window_start <= NOW() - make_interval(secs => :w) THEN 1 ELSE rate_limits.hits + 1 END,
               window_start = CASE WHEN rate_limits.window_start <= NOW() - make_interval(secs => :w2) THEN NOW() ELSE rate_limits.window_start END
             RETURNING hits, GREATEST(1, CEIL(EXTRACT(EPOCH FROM (window_start + make_interval(secs => :w3) - NOW()))))::int AS retry"
        );
        $stmt->execute(['k' => substr($key, 0, 120), 'w' => $windowSeconds, 'w2' => $windowSeconds, 'w3' => $windowSeconds]);
        $row = $stmt->fetch();
        if ($row !== false && (int) $row['hits'] > $limit) {
            throw new TooManyRequestsException((int) $row['retry']);
        }
        // Изредка чистим старые окна.
        if (random_int(1, 500) === 1) {
            $this->pdo->exec("DELETE FROM rate_limits WHERE window_start < NOW() - INTERVAL '1 day'");
        }
    }
}
