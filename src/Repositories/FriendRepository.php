<?php
declare(strict_types=1);

namespace Stain\Repositories;

use PDO;

final class FriendRepository
{
    public function __construct(private readonly PDO $pdo) {}

    /** Связь в любую сторону: ['requester_id', 'addressee_id', 'status'] или null. */
    public function find(int $a, int $b): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT requester_id, addressee_id, status FROM friendships
             WHERE (requester_id = :a AND addressee_id = :b) OR (requester_id = :b2 AND addressee_id = :a2)'
        );
        $stmt->execute(['a' => $a, 'b' => $b, 'a2' => $a, 'b2' => $b]);
        return $stmt->fetch() ?: null;
    }

    public function request(int $from, int $to): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO friendships (requester_id, addressee_id) VALUES (:f, :t) ON CONFLICT DO NOTHING');
        $stmt->execute(['f' => $from, 't' => $to]);
    }

    public function accept(int $requester, int $addressee): bool
    {
        $stmt = $this->pdo->prepare("UPDATE friendships SET status = 'accepted' WHERE requester_id = :r AND addressee_id = :a AND status = 'pending'");
        $stmt->execute(['r' => $requester, 'a' => $addressee]);
        return $stmt->rowCount() === 1;
    }

    public function remove(int $a, int $b): void
    {
        $stmt = $this->pdo->prepare(
            'DELETE FROM friendships WHERE (requester_id = :a AND addressee_id = :b) OR (requester_id = :b2 AND addressee_id = :a2)'
        );
        $stmt->execute(['a' => $a, 'b' => $b, 'a2' => $a, 'b2' => $b]);
    }

    public function countFor(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM friendships WHERE requester_id = :u OR addressee_id = :u2');
        $stmt->execute(['u' => $userId, 'u2' => $userId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Все связи пользователя с данными второй стороны: ник, рейтинг, был ли недавно, в какой партии сейчас.
     * dir: in — входящая заявка, out — исходящая, friend — дружба.
     */
    public function listFor(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT u.id, u.nickname, u.rating, u.last_seen_at,
                    (u.last_seen_at > NOW() - INTERVAL '2 minutes') AS online,
                    CASE WHEN f.status = 'accepted' THEN 'friend' WHEN f.requester_id = :me THEN 'out' ELSE 'in' END AS dir,
                    (SELECT g.id FROM game_players p JOIN games g ON g.id = p.game_id
                      WHERE p.user_id = u.id AND g.status IN ('active', 'waiting') AND g.is_public = TRUE
                      ORDER BY g.created_at DESC LIMIT 1) AS game_id,
                    (SELECT g.status FROM game_players p JOIN games g ON g.id = p.game_id
                      WHERE p.user_id = u.id AND g.status IN ('active', 'waiting') AND g.is_public = TRUE
                      ORDER BY g.created_at DESC LIMIT 1) AS game_status
             FROM friendships f
             JOIN users u ON u.id = CASE WHEN f.requester_id = :me2 THEN f.addressee_id ELSE f.requester_id END
             WHERE f.requester_id = :me3 OR f.addressee_id = :me4
             ORDER BY (u.last_seen_at > NOW() - INTERVAL '2 minutes') DESC NULLS LAST, u.nickname"
        );
        $stmt->execute(['me' => $userId, 'me2' => $userId, 'me3' => $userId, 'me4' => $userId]);
        return $stmt->fetchAll() ?: [];
    }

    /** Отмечает активность не чаще раза в минуту. */
    public function touch(int $userId): void
    {
        $stmt = $this->pdo->prepare("UPDATE users SET last_seen_at = NOW() WHERE id = :id AND (last_seen_at IS NULL OR last_seen_at < NOW() - INTERVAL '60 seconds')");
        $stmt->execute(['id' => $userId]);
    }

    /** Люди из партии, кроме $userId (без ботов). */
    public function humansOfGame(string $gameId, int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT DISTINCT user_id FROM game_players WHERE game_id = :g AND user_id IS NOT NULL AND is_bot = FALSE AND user_id <> :u');
        $stmt->execute(['g' => $gameId, 'u' => $userId]);
        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }
}
