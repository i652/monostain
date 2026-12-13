<?php
declare(strict_types=1);

namespace Stain\Repositories;

use PDO;

/** Клубы, участники и заявки. */
final class ClubRepository
{
    /** Рейтинг клуба — средний рейтинг пяти сильнейших участников. */
    private const RATING_SQL = '(SELECT COALESCE(ROUND(AVG(r))::int, 0) FROM (SELECT u.rating AS r FROM club_members m JOIN users u ON u.id = m.user_id
        WHERE m.club_id = c.id ORDER BY u.rating DESC LIMIT 5) top)';

    public function __construct(private readonly PDO $pdo) {}

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function create(string $name, string $tag, string $about, bool $open, int $ownerId): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO clubs (name, tag, about, is_open, owner_id) VALUES (:n, :t, :a, :o, :u) RETURNING id'
        );
        $stmt->execute(['n' => $name, 't' => $tag, 'a' => $about, 'o' => $open ? 't' : 'f', 'u' => $ownerId]);
        return (int) $stmt->fetchColumn();
    }

    public function nameTaken(string $name, string $tag): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM clubs WHERE LOWER(name) = LOWER(:n) OR UPPER(tag) = UPPER(:t)');
        $stmt->execute(['n' => $name, 't' => $tag]);
        return (bool) $stmt->fetchColumn();
    }

    public function update(int $id, string $about, bool $open): void
    {
        $stmt = $this->pdo->prepare('UPDATE clubs SET about = :a, is_open = :o WHERE id = :id');
        $stmt->execute(['a' => $about, 'o' => $open ? 't' : 'f', 'id' => $id]);
    }

    public function delete(int $id): void
    {
        $this->pdo->prepare('DELETE FROM clubs WHERE id = :id')->execute(['id' => $id]);
    }

    public function find(int $id, bool $lock = false): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.*, ' . self::RATING_SQL . ' AS rating, (SELECT COUNT(*) FROM club_members m WHERE m.club_id = c.id) AS members
             FROM clubs c WHERE c.id = :id' . ($lock ? ' FOR UPDATE' : '')
        );
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    /** Таблица клубов по рейтингу; $q — поиск по названию или тегу. */
    public function top(string $q = '', int $limit = 50): array
    {
        $where = '';
        $params = [];
        if ($q !== '') {
            $where = 'WHERE c.name ILIKE :q OR c.tag ILIKE :q';
            $params['q'] = '%' . addcslashes($q, '%_\\') . '%';
        }
        $stmt = $this->pdo->prepare(
            'SELECT * FROM (SELECT c.id, c.name, c.tag, c.about, c.is_open, ' . self::RATING_SQL . ' AS rating,
                    (SELECT COUNT(*) FROM club_members m WHERE m.club_id = c.id) AS members
             FROM clubs c ' . $where . ') x ORDER BY rating DESC, members DESC, id LIMIT ' . max(1, min(100, $limit))
        );
        $stmt->execute($params);
        return $stmt->fetchAll() ?: [];
    }

    public function membership(int $userId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT club_id, role FROM club_members WHERE user_id = :u');
        $stmt->execute(['u' => $userId]);
        return $stmt->fetch() ?: null;
    }

    public function members(int $clubId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT m.user_id, m.role, u.nickname, u.rating, u.last_seen_at > NOW() - INTERVAL '2 minutes' AS online
             FROM club_members m JOIN users u ON u.id = m.user_id WHERE m.club_id = :c
             ORDER BY CASE m.role WHEN 'owner' THEN 0 WHEN 'officer' THEN 1 ELSE 2 END, u.rating DESC, m.joined_at"
        );
        $stmt->execute(['c' => $clubId]);
        return $stmt->fetchAll() ?: [];
    }

    public function addMember(int $clubId, int $userId, string $role): void
    {
        $stmt = $this->pdo->prepare('INSERT INTO club_members (user_id, club_id, role) VALUES (:u, :c, :r)');
        $stmt->execute(['u' => $userId, 'c' => $clubId, 'r' => $role]);
        $this->pdo->prepare('DELETE FROM club_requests WHERE user_id = :u')->execute(['u' => $userId]);
    }

    public function removeMember(int $clubId, int $userId): void
    {
        $this->pdo->prepare('DELETE FROM club_members WHERE club_id = :c AND user_id = :u')->execute(['c' => $clubId, 'u' => $userId]);
    }

    public function setRole(int $clubId, int $userId, string $role): void
    {
        $this->pdo->prepare('UPDATE club_members SET role = :r WHERE club_id = :c AND user_id = :u')
            ->execute(['r' => $role, 'c' => $clubId, 'u' => $userId]);
    }

    public function setOwner(int $clubId, int $userId): void
    {
        $this->pdo->prepare('UPDATE clubs SET owner_id = :u WHERE id = :c')->execute(['u' => $userId, 'c' => $clubId]);
        $this->setRole($clubId, $userId, 'owner');
    }

    /** Преемник владельца: старший по роли, затем по стажу. */
    public function successor(int $clubId, int $exceptUserId): ?int
    {
        $stmt = $this->pdo->prepare(
            "SELECT user_id FROM club_members WHERE club_id = :c AND user_id <> :u
             ORDER BY CASE role WHEN 'officer' THEN 0 ELSE 1 END, joined_at LIMIT 1"
        );
        $stmt->execute(['c' => $clubId, 'u' => $exceptUserId]);
        $id = $stmt->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function addRequest(int $clubId, int $userId): void
    {
        $this->pdo->prepare('INSERT INTO club_requests (club_id, user_id) VALUES (:c, :u) ON CONFLICT DO NOTHING')
            ->execute(['c' => $clubId, 'u' => $userId]);
    }

    public function removeRequest(int $clubId, int $userId): bool
    {
        $stmt = $this->pdo->prepare('DELETE FROM club_requests WHERE club_id = :c AND user_id = :u');
        $stmt->execute(['c' => $clubId, 'u' => $userId]);
        return $stmt->rowCount() > 0;
    }

    public function requests(int $clubId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.user_id, u.nickname, u.rating FROM club_requests r JOIN users u ON u.id = r.user_id
             WHERE r.club_id = :c ORDER BY r.created_at'
        );
        $stmt->execute(['c' => $clubId]);
        return $stmt->fetchAll() ?: [];
    }

    public function hasRequest(int $clubId, int $userId): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM club_requests WHERE club_id = :c AND user_id = :u');
        $stmt->execute(['c' => $clubId, 'u' => $userId]);
        return (bool) $stmt->fetchColumn();
    }

    public function countRequestsBy(int $userId): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM club_requests WHERE user_id = :u');
        $stmt->execute(['u' => $userId]);
        return (int) $stmt->fetchColumn();
    }

    /** Теги клубов для фишек за столом: user_id => TAG. */
    public function tagsFor(array $userIds): array
    {
        $userIds = array_values(array_filter(array_map('intval', $userIds)));
        if ($userIds === []) {
            return [];
        }
        $rows = $this->pdo->query(
            'SELECT m.user_id, c.tag FROM club_members m JOIN clubs c ON c.id = m.club_id WHERE m.user_id IN (' . implode(',', $userIds) . ')'
        )->fetchAll() ?: [];
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['user_id']] = (string) $r['tag'];
        }
        return $out;
    }

    /** Столы клуба: открытые партии, которые создали участники, и идущие партии участников. */
    public function clubGames(int $clubId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT DISTINCT ON (g.id) g.id, g.status, g.max_players, u.nickname AS host,
                    (SELECT COUNT(*) FROM game_players p WHERE p.game_id = g.id AND p.left_at IS NULL) AS seated
             FROM games g
             JOIN game_players gp ON gp.game_id = g.id
             JOIN club_members m ON m.user_id = gp.user_id AND m.club_id = :c
             JOIN users u ON u.id = g.created_by
             WHERE ((g.status = 'waiting' AND g.is_public) OR g.status = 'active')
               AND g.updated_at > NOW() - INTERVAL '2 hours'
             ORDER BY g.id
             LIMIT 12"
        );
        $stmt->execute(['c' => $clubId]);
        return $stmt->fetchAll() ?: [];
    }
}
