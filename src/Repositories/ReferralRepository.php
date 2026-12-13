<?php
declare(strict_types=1);

namespace Stain\Repositories;

use PDO;

/** Приглашения друзей. */
final class ReferralRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function codeOf(int $userId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT ref_code FROM users WHERE id = :u');
        $stmt->execute(['u' => $userId]);
        $c = $stmt->fetchColumn();
        return $c === false || $c === null ? null : (string) $c;
    }

    public function setCode(int $userId, string $code): bool
    {
        $stmt = $this->pdo->prepare('UPDATE users SET ref_code = :c WHERE id = :u AND ref_code IS NULL');
        try {
            $stmt->execute(['c' => $code, 'u' => $userId]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23505') {
                return false; // такой код уже у другого — попробуем другой
            }
            throw $e;
        }
        return $stmt->rowCount() > 0;
    }

    public function userByCode(string $code): ?int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM users WHERE ref_code = :c');
        $stmt->execute(['c' => $code]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function attach(int $refereeId, int $referrerId): bool
    {
        $stmt = $this->pdo->prepare('INSERT INTO referrals (referee_id, referrer_id) VALUES (:e, :r) ON CONFLICT DO NOTHING');
        $stmt->execute(['e' => $refereeId, 'r' => $referrerId]);
        return $stmt->rowCount() > 0;
    }

    /** Неоплаченная связь новичка (под блокировкой). */
    public function pendingFor(int $refereeId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM referrals WHERE referee_id = :e AND rewarded_at IS NULL FOR UPDATE');
        $stmt->execute(['e' => $refereeId]);
        return $stmt->fetch() ?: null;
    }

    public function markRewarded(int $refereeId): void
    {
        $this->pdo->prepare('UPDATE referrals SET rewarded_at = NOW() WHERE referee_id = :e')->execute(['e' => $refereeId]);
    }

    /** Доигранные партии новичка: законченные, от $minRounds кругов. */
    public function qualifiedGames(int $userId, int $minRounds): int
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM games g JOIN game_players p ON p.game_id = g.id AND p.user_id = :u
             WHERE g.status = 'finished' AND COALESCE((g.state->>'round')::int, 0) >= :r"
        );
        $stmt->execute(['u' => $userId, 'r' => $minRounds]);
        return (int) $stmt->fetchColumn();
    }

    public function rewardedThisMonth(int $referrerId): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM referrals WHERE referrer_id = :r AND rewarded_at > NOW() - INTERVAL '30 days'");
        $stmt->execute(['r' => $referrerId]);
        return (int) $stmt->fetchColumn();
    }

    public function stats(int $referrerId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT COUNT(*) AS invited, COUNT(rewarded_at) AS rewarded FROM referrals WHERE referrer_id = :r'
        );
        $stmt->execute(['r' => $referrerId]);
        $row = $stmt->fetch() ?: ['invited' => 0, 'rewarded' => 0];
        return ['invited' => (int) $row['invited'], 'rewarded' => (int) $row['rewarded']];
    }

    public function createdAt(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT EXTRACT(EPOCH FROM created_at)::bigint FROM users WHERE id = :u');
        $stmt->execute(['u' => $userId]);
        return (int) $stmt->fetchColumn();
    }
}
