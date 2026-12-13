<?php
declare(strict_types=1);

namespace Stain\Repositories;

use PDO;

/** Полученные достижения игроков. */
final class AchievementRepository
{
    public function __construct(private readonly PDO $pdo) {}

    /** Выдать; true — если раньше не было. */
    public function grant(int $userId, string $code, ?string $gameId): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO user_achievements (user_id, code, game_id) VALUES (:u, :c, :g) ON CONFLICT DO NOTHING'
        );
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':c', $code);
        $stmt->bindValue(':g', $gameId, $gameId === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->execute();
        return $stmt->rowCount() > 0;
    }

    /** @return array<string,int> code => unix time */
    public function forUser(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT code, EXTRACT(EPOCH FROM earned_at)::bigint AS at FROM user_achievements WHERE user_id = :u');
        $stmt->execute(['u' => $userId]);
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $out[(string) $r['code']] = (int) $r['at'];
        }
        return $out;
    }

    /** @return list<string> полученные в этой партии */
    public function forGame(int $userId, string $gameId): array
    {
        $stmt = $this->pdo->prepare('SELECT code FROM user_achievements WHERE user_id = :u AND game_id = :g ORDER BY earned_at');
        $stmt->execute(['u' => $userId, 'g' => $gameId]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    /** Сколько игроков получили каждое достижение (для редкости). @return array<string,int> */
    public function counts(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT code, COUNT(*) AS n FROM user_achievements GROUP BY code')->fetchAll() ?: [] as $r) {
            $out[(string) $r['code']] = (int) $r['n'];
        }
        return $out;
    }
}
