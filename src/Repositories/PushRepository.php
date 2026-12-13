<?php
declare(strict_types=1);

namespace Stain\Repositories;

use PDO;

final class PushRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** Подписка привязывается к последнему вошедшему на этом устройстве. */
    public function save(int $userId, string $endpoint, string $p256dh, string $auth): void
    {
        $this->pdo->prepare(
            'INSERT INTO push_subscriptions (user_id, endpoint, p256dh, auth) VALUES (:u, :e, :p, :a)
             ON CONFLICT (endpoint) DO UPDATE SET user_id = EXCLUDED.user_id, p256dh = EXCLUDED.p256dh, auth = EXCLUDED.auth'
        )->execute(['u' => $userId, 'e' => $endpoint, 'p' => $p256dh, 'a' => $auth]);
    }

    public function delete(int $userId, string $endpoint): void
    {
        $this->pdo->prepare('DELETE FROM push_subscriptions WHERE user_id = :u AND endpoint = :e')->execute(['u' => $userId, 'e' => $endpoint]);
    }

    public function deleteById(int $id): void
    {
        $this->pdo->prepare('DELETE FROM push_subscriptions WHERE id = :id')->execute(['id' => $id]);
    }

    public function countFor(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM push_subscriptions WHERE user_id = :u');
        $stmt->execute(['u' => $userId]);
        return (int) $stmt->fetchColumn();
    }

    public function subscriptionsFor(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, endpoint, p256dh, auth FROM push_subscriptions WHERE user_id = :u ORDER BY id DESC LIMIT 5');
        $stmt->execute(['u' => $userId]);
        return $stmt->fetchAll() ?: [];
    }

    /** @param list<int> $userIds — у кого вообще есть подписки (чтобы не ставить в очередь лишнее) */
    public function subscribedAmong(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $userIds));
        return array_map('intval', $this->pdo->query("SELECT DISTINCT user_id FROM push_subscriptions WHERE user_id IN ({$in})")->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /** Поставить уведомление; если такое уже ждёт — не сдвигаем срок. */
    public function enqueue(int $userId, string $kind, string $ref, array $payload, int $delaySeconds): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO push_queue (user_id, kind, ref, payload, due_at)
             VALUES (:u, :k, :r, CAST(:p AS JSONB), NOW() + make_interval(secs => :d))
             ON CONFLICT (user_id, kind, ref) DO NOTHING'
        );
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':k', $kind);
        $stmt->bindValue(':r', $ref);
        $stmt->bindValue(':p', json_encode($payload, JSON_UNESCAPED_UNICODE));
        $stmt->bindValue(':d', $delaySeconds, PDO::PARAM_INT);
        $stmt->execute();
    }

    /** Забрать созревшие уведомления (строки удаляются; параллельные обработчики не пересекаются). */
    public function takeDue(int $limit = 50): array
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM push_queue WHERE (user_id, kind, ref) IN (
                SELECT user_id, kind, ref FROM push_queue WHERE due_at <= NOW() ORDER BY due_at LIMIT :l FOR UPDATE SKIP LOCKED
             ) RETURNING user_id, kind, ref, payload,
               (SELECT last_seen_at > NOW() - INTERVAL \'60 seconds\' FROM users WHERE id = push_queue.user_id) AS online,
               (SELECT lang FROM users WHERE id = push_queue.user_id) AS lang'
        );
        $stmt->bindValue(':l', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /** Не чаще раза в $seconds на один повод: true — можно слать, и отметка обновлена. */
    public function markSent(int $userId, string $kind, string $ref, int $seconds): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO push_sent (user_id, kind, ref) VALUES (:u, :k, :r)
             ON CONFLICT (user_id, kind, ref) DO UPDATE SET sent_at = NOW()
             WHERE push_sent.sent_at < NOW() - make_interval(secs => :s)
             RETURNING 1'
        );
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':k', $kind);
        $stmt->bindValue(':r', $ref);
        $stmt->bindValue(':s', $seconds, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchColumn() !== false;
    }
}
