<?php
declare(strict_types=1);

namespace Stain\Repositories;

use PDO;

/** Турниры: расписание, участники, столы по кругам. */
final class TournamentRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function create(string $title, string $mode, string $startsAt, int $maxPlayers, ?string $weeklyKey): ?int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO tournaments (title, mode, starts_at, max_players, weekly_key) VALUES (:t, :m, :s, :x, :k)
             ON CONFLICT (weekly_key) DO NOTHING RETURNING id'
        );
        $stmt->execute(['t' => $title, 'm' => $mode, 's' => $startsAt, 'x' => $maxPlayers, 'k' => $weeklyKey]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function find(int $id, bool $lock = false): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT *, EXTRACT(EPOCH FROM starts_at)::bigint AS starts_ts FROM tournaments WHERE id = :id' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    /** Ближайшие, идущие и недавно законченные. */
    public function listForPage(): array
    {
        return $this->pdo->query(
            "SELECT t.*, EXTRACT(EPOCH FROM t.starts_at)::bigint AS starts_ts,
                    (SELECT COUNT(*) FROM tournament_players p WHERE p.tournament_id = t.id) AS players
             FROM tournaments t
             WHERE t.status IN ('registration', 'running')
                OR (t.status IN ('finished', 'cancelled') AND t.starts_at > NOW() - INTERVAL '14 days')
             ORDER BY CASE t.status WHEN 'running' THEN 0 WHEN 'registration' THEN 1 ELSE 2 END,
                      CASE WHEN t.status IN ('finished', 'cancelled') THEN -EXTRACT(EPOCH FROM t.starts_at) ELSE EXTRACT(EPOCH FROM t.starts_at) END
             LIMIT 20"
        )->fetchAll() ?: [];
    }

    /** id турниров, которые пора начать или продвинуть. */
    public function dueIds(): array
    {
        return array_map('intval', $this->pdo->query(
            "SELECT id FROM tournaments WHERE status = 'running' OR (status = 'registration' AND starts_at <= NOW()) ORDER BY id"
        )->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    public function setStatus(int $id, string $status, int $round): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE tournaments SET status = :s, round = :r, finished_at = CASE WHEN :s2 IN ('finished', 'cancelled') THEN NOW() ELSE finished_at END WHERE id = :id"
        );
        $stmt->execute(['s' => $status, 's2' => $status, 'r' => $round, 'id' => $id]);
    }

    public function register(int $id, int $userId): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO tournament_players (tournament_id, user_id, rating)
             SELECT :t, u.id, u.rating FROM users u WHERE u.id = :u
             ON CONFLICT DO NOTHING'
        );
        $stmt->execute(['t' => $id, 'u' => $userId]);
        return $stmt->rowCount() > 0;
    }

    public function unregister(int $id, int $userId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM tournament_players WHERE tournament_id = :t AND user_id = :u');
        $stmt->execute(['t' => $id, 'u' => $userId]);
    }

    public function players(int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.user_id, p.rating, p.out_round, p.place, u.nickname
             FROM tournament_players p JOIN users u ON u.id = p.user_id
             WHERE p.tournament_id = :t ORDER BY p.place NULLS LAST, p.out_round DESC NULLS FIRST, p.rating DESC, p.user_id'
        );
        $stmt->execute(['t' => $id]);
        return $stmt->fetchAll() ?: [];
    }

    public function isRegistered(int $id, int $userId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM tournament_players WHERE tournament_id = :t AND user_id = :u');
        $stmt->execute(['t' => $id, 'u' => $userId]);
        return (bool) $stmt->fetchColumn();
    }

    public function countPlayers(int $id): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM tournament_players WHERE tournament_id = :t');
        $stmt->execute(['t' => $id]);
        return (int) $stmt->fetchColumn();
    }

    public function eliminate(int $id, array $userIds, int $round): void
    {
        if ($userIds === []) {
            return;
        }
        $in = implode(',', array_map('intval', $userIds));
        $stmt = $this->pdo->prepare("UPDATE tournament_players SET out_round = :r WHERE tournament_id = :t AND user_id IN ({$in})");
        $stmt->execute(['r' => $round, 't' => $id]);
    }

    public function setPlace(int $id, int $userId, int $place): void
    {
        $stmt = $this->pdo->prepare('UPDATE tournament_players SET place = :p WHERE tournament_id = :t AND user_id = :u');
        $stmt->execute(['p' => $place, 't' => $id, 'u' => $userId]);
    }

    public function addGame(int $id, int $round, string $gameId): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO tournament_games (game_id, tournament_id, round) VALUES (:g, :t, :r)');
        $stmt->execute(['g' => $gameId, 't' => $id, 'r' => $round]);
    }

    /** Столы круга: партия, статус, состояние. */
    public function roundGames(int $id, int $round): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT g.id, g.status, g.state, tg.round FROM tournament_games tg JOIN games g ON g.id = tg.game_id
             WHERE tg.tournament_id = :t AND tg.round = :r ORDER BY g.created_at, g.id'
        );
        $stmt->execute(['t' => $id, 'r' => $round]);
        return $stmt->fetchAll() ?: [];
    }

    /** Все столы турнира для страницы (без состояния). */
    public function allGames(int $id): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT g.id, g.status, tg.round FROM tournament_games tg JOIN games g ON g.id = tg.game_id
             WHERE tg.tournament_id = :t ORDER BY tg.round, g.created_at, g.id'
        );
        $stmt->execute(['t' => $id]);
        return $stmt->fetchAll() ?: [];
    }

    /** user_id по game_players.id для партии. */
    public function seatUsers(string $gameId): array
    {
        $stmt = $this->pdo->prepare('SELECT id, user_id FROM game_players WHERE game_id = :g');
        $stmt->execute(['g' => $gameId]);
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $out[(int) $r['id']] = $r['user_id'] !== null ? (int) $r['user_id'] : null;
        }
        return $out;
    }
}
