<?php
declare(strict_types=1);

namespace Stain\Repositories;

use PDO;

/** Обмен косметикой: предложения и перенос вещей между игроками. */
final class ItemTradeRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** Купленные и выменянные вещи игрока с датой получения. */
    public function items(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT item_code, source, acquired_at, (acquired_at <= NOW() - make_interval(days => :d)) AS held
             FROM user_items WHERE user_id = :u AND source IN ('purchase', 'trade') ORDER BY acquired_at"
        );
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':d', \Stain\Services\ItemTradeService::HOLD_DAYS, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /** @param list<string> $codes — заблокировать строки вещей до конца транзакции */
    public function lockItems(int $userId, array $codes): array
    {
        if ($codes === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($codes), '?'));
        $stmt = $this->pdo->prepare(
            "SELECT item_code, source, (acquired_at <= NOW() - make_interval(days => ?)) AS held
             FROM user_items WHERE user_id = ? AND item_code IN ({$in}) FOR UPDATE"
        );
        $stmt->execute(array_merge([\Stain\Services\ItemTradeService::HOLD_DAYS, $userId], $codes));
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $out[(string) $r['item_code']] = $r;
        }
        return $out;
    }

    public function owns(int $userId, string $code): bool
    {
        $stmt = $this->pdo->prepare('SELECT 1 FROM user_items WHERE user_id = :u AND item_code = :c');
        $stmt->execute(['u' => $userId, 'c' => $code]);
        return $stmt->fetchColumn() !== false;
    }

    /** Передать вещь: новый владелец, новая «выдержка», снять с прежнего владельца, если надета. */
    public function transfer(int $from, int $to, string $code, string $slot): void
    {
        $this->pdo->prepare(
            "UPDATE user_items SET user_id = :t, source = 'trade', acquired_at = NOW() WHERE user_id = :f AND item_code = :c"
        )->execute(['t' => $to, 'f' => $from, 'c' => $code]);
        $stmt = $this->pdo->prepare('UPDATE users SET equipped = equipped - CAST(:slot AS TEXT) WHERE id = :u AND equipped ->> CAST(:slot2 AS TEXT) = :c');
        $stmt->execute(['slot' => $slot, 'slot2' => $slot, 'u' => $from, 'c' => $code]);
    }

    public function create(int $from, int $to, array $give, array $get): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO item_trades (from_id, to_id, give, get) VALUES (:f, :t, CAST(:g AS JSONB), CAST(:r AS JSONB)) RETURNING id'
        );
        $stmt->execute(['f' => $from, 't' => $to, 'g' => json_encode(array_values($give)), 'r' => json_encode(array_values($get))]);
        return (int) $stmt->fetchColumn();
    }

    public function lock(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM item_trades WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $id]);
        $r = $stmt->fetch();
        if (!$r) {
            return null;
        }
        $r['give'] = is_string($r['give']) ? json_decode($r['give'], true) : $r['give'];
        $r['get'] = is_string($r['get']) ? json_decode($r['get'], true) : $r['get'];
        return $r;
    }

    public function setStatus(int $id, string $status, ?string $note = null): void
    {
        $this->pdo->prepare('UPDATE item_trades SET status = :s, note = :n, decided_at = NOW() WHERE id = :id')
            ->execute(['s' => $status, 'n' => $note, 'id' => $id]);
    }

    public function countCreatedToday(int $userId): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM item_trades WHERE from_id = :u AND created_at > NOW() - INTERVAL '1 day'");
        $stmt->execute(['u' => $userId]);
        return (int) $stmt->fetchColumn();
    }

    public function countOpenBetween(int $a, int $b): int
    {
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM item_trades WHERE status = 'open' AND from_id = :a AND to_id = :b");
        $stmt->execute(['a' => $a, 'b' => $b]);
        return (int) $stmt->fetchColumn();
    }

    public function listFor(int $userId, int $limit = 30): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT t.id, t.from_id, t.to_id, t.give, t.get, t.status, t.note, t.created_at, t.decided_at,
                    f.nickname AS from_nickname, r.nickname AS to_nickname
             FROM item_trades t JOIN users f ON f.id = t.from_id JOIN users r ON r.id = t.to_id
             WHERE t.from_id = :u OR t.to_id = :u2
             ORDER BY (t.status = \'open\') DESC, t.id DESC LIMIT :limit'
        );
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':u2', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_map(static function (array $r): array {
            $r['give'] = is_string($r['give']) ? json_decode($r['give'], true) : $r['give'];
            $r['get'] = is_string($r['get']) ? json_decode($r['get'], true) : $r['get'];
            return $r;
        }, $stmt->fetchAll() ?: []);
    }

    /** Возраст аккаунта в днях и число законченных партий. */
    public function eligibility(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT EXTRACT(DAY FROM NOW() - u.created_at)::int AS age_days,
                    (SELECT COUNT(*)::int FROM game_players p JOIN games g ON g.id = p.game_id
                     WHERE p.user_id = u.id AND g.status = 'finished') AS games
             FROM users u WHERE u.id = :u"
        );
        $stmt->execute(['u' => $userId]);
        return $stmt->fetch() ?: ['age_days' => 0, 'games' => 0];
    }
}
