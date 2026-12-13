<?php
declare(strict_types=1);

namespace Stain\Repositories;

use PDO;

final class ShopRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    public function findOrderByKey(int $userId, string $key): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM shop_orders WHERE user_id = :u AND idempotency_key = :k');
        $stmt->execute(['u' => $userId, 'k' => $key]);
        return $stmt->fetch() ?: null;
    }

    public function createOrder(string $id, int $userId, string $itemCode, int $amountKop, string $key): array
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO shop_orders (id, user_id, item_code, amount_kop, idempotency_key) VALUES (:id, :u, :i, :a, :k)
             ON CONFLICT (user_id, idempotency_key) DO NOTHING RETURNING *'
        );
        $stmt->execute(['id' => $id, 'u' => $userId, 'i' => $itemCode, 'a' => $amountKop, 'k' => $key]);
        $row = $stmt->fetch();
        return $row ?: ($this->findOrderByKey($userId, $key) ?? []);
    }

    public function findOrder(string $id, bool $lock = false): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM shop_orders WHERE id = :id' . ($lock ? ' FOR UPDATE' : ''));
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function setOrderStatus(string $id, string $status, ?string $providerPaymentId): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE shop_orders SET status = :s, provider_payment_id = COALESCE(:p, provider_payment_id),
                    paid_at = CASE WHEN :s2 = 'paid' THEN NOW() ELSE paid_at END WHERE id = :id"
        );
        $stmt->execute(['s' => $status, 's2' => $status, 'p' => $providerPaymentId, 'id' => $id]);
    }

    public function listOrders(int $userId, int $limit = 20): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM shop_orders WHERE user_id = :u ORDER BY created_at DESC LIMIT :l');
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':l', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /** @return bool false — такое событие уже было */
    public function insertEvent(string $provider, string $eventId, ?string $orderId, string $type, array $payload): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO payment_events (provider, event_id, order_id, event_type, payload) VALUES (:p, :e, :o, :t, :d::jsonb)
             ON CONFLICT (provider, event_id) DO NOTHING RETURNING id'
        );
        $stmt->execute(['p' => $provider, 'e' => $eventId, 'o' => $orderId, 't' => $type, 'd' => json_encode($payload, JSON_UNESCAPED_UNICODE)]);
        return $stmt->fetchColumn() !== false;
    }

    public function setEventResult(string $provider, string $eventId, string $result): void
    {
        $stmt = $this->pdo->prepare('UPDATE payment_events SET result = :r WHERE provider = :p AND event_id = :e');
        $stmt->execute(['r' => $result, 'p' => $provider, 'e' => $eventId]);
    }

    public function addLedger(int $userId, ?string $orderId, string $kind, string $itemCode, int $amountKop, string $note = ''): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO ledger_entries (user_id, order_id, kind, item_code, amount_kop, note) VALUES (:u, :o, :k, :i, :a, :n)'
        );
        $stmt->execute(['u' => $userId, 'o' => $orderId, 'k' => $kind, 'i' => $itemCode, 'a' => $amountKop, 'n' => $note]);
    }

    public function grantItem(int $userId, string $itemCode, string $source): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO user_items (user_id, item_code, source) VALUES (:u, :i, :s) ON CONFLICT (user_id, item_code) DO NOTHING'
        );
        $stmt->execute(['u' => $userId, 'i' => $itemCode, 's' => $source]);
    }

    /** @return string[] */
    public function ownedItems(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT item_code FROM user_items WHERE user_id = :u');
        $stmt->execute(['u' => $userId]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    public function extendPlus(int $userId, int $days): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE users SET plus_until = GREATEST(COALESCE(plus_until, NOW()), NOW()) + make_interval(days => :d) WHERE id = :u"
        );
        $stmt->execute(['d' => $days, 'u' => $userId]);
    }

    public function userShopRow(int $userId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT id, nickname, equipped, plus_until, (plus_until > NOW()) AS has_plus FROM users WHERE id = :u');
        $stmt->execute(['u' => $userId]);
        return $stmt->fetch() ?: null;
    }

    /** @param int[] $userIds */
    public function shopRowsFor(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $userIds));
        $rows = $this->pdo->query("SELECT id, equipped, (plus_until > NOW()) AS has_plus FROM users WHERE id IN ({$in})")->fetchAll() ?: [];
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = $r;
        }
        return $out;
    }

    public function setEquipped(int $userId, array $equipped): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET equipped = :e::jsonb WHERE id = :u');
        $stmt->execute(['e' => json_encode($equipped), 'u' => $userId]);
    }

    public function season(int $userId, string $season): array
    {
        $stmt = $this->pdo->prepare('SELECT xp, has_pass FROM season_progress WHERE user_id = :u AND season = :s');
        $stmt->execute(['u' => $userId, 's' => $season]);
        return $stmt->fetch() ?: ['xp' => 0, 'has_pass' => false];
    }

    /** Прогресс во всех сезонах: code => [xp, has_pass]. */
    public function seasonsOf(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT season, xp, has_pass FROM season_progress WHERE user_id = :u');
        $stmt->execute(['u' => $userId]);
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $out[(string) $r['season']] = ['xp' => (int) $r['xp'], 'has_pass' => $r['has_pass']];
        }
        return $out;
    }

    public function addSeasonXp(int $userId, string $season, int $xp): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO season_progress (user_id, season, xp) VALUES (:u, :s, :x)
             ON CONFLICT (user_id, season) DO UPDATE SET xp = season_progress.xp + EXCLUDED.xp'
        );
        $stmt->execute(['u' => $userId, 's' => $season, 'x' => $xp]);
    }

    /** +1 доигранная партия праздника; возвращает новое число. */
    public function addHolidayGame(int $userId, string $holiday): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO holiday_progress (user_id, holiday, games) VALUES (:u, :h, 1)
             ON CONFLICT (user_id, holiday) DO UPDATE SET games = holiday_progress.games + 1 RETURNING games'
        );
        $stmt->execute(['u' => $userId, 'h' => $holiday]);
        return (int) $stmt->fetchColumn();
    }

    public function holidayGames(int $userId, string $holiday): int
    {
        $stmt = $this->pdo->prepare('SELECT games FROM holiday_progress WHERE user_id = :u AND holiday = :h');
        $stmt->execute(['u' => $userId, 'h' => $holiday]);
        return (int) ($stmt->fetchColumn() ?: 0);
    }

    public function streakRow(int $userId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT streak, best, last_day::text AS last_day FROM login_streaks WHERE user_id = :u');
        $stmt->execute(['u' => $userId]);
        return $stmt->fetch() ?: null;
    }

    /**
     * Отметить день серии: вчера отмечался — серия +1, иначе с начала.
     * @return int|null новая длина серии; null — сегодня уже отмечено
     */
    public function claimStreakDay(int $userId, string $today, string $yesterday): ?int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO login_streaks (user_id, streak, best, last_day) VALUES (:u, 1, 1, CAST(:t AS DATE))
             ON CONFLICT (user_id) DO UPDATE SET
                 streak = CASE WHEN login_streaks.last_day = CAST(:y AS DATE) THEN login_streaks.streak + 1 ELSE 1 END,
                 best = GREATEST(login_streaks.best, CASE WHEN login_streaks.last_day = CAST(:y2 AS DATE) THEN login_streaks.streak + 1 ELSE 1 END),
                 last_day = EXCLUDED.last_day
             WHERE login_streaks.last_day < EXCLUDED.last_day
             RETURNING streak'
        );
        $stmt->execute(['u' => $userId, 't' => $today, 'y' => $yesterday, 'y2' => $yesterday]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (int) $v;
    }

    public function grantPass(int $userId, string $season): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO season_progress (user_id, season, has_pass) VALUES (:u, :s, TRUE)
             ON CONFLICT (user_id, season) DO UPDATE SET has_pass = TRUE'
        );
        $stmt->execute(['u' => $userId, 's' => $season]);
    }

    /** @return array<string, array{progress:int, done:bool}> ключ — "period|quest" */
    public function questRows(int $userId, array $periodKeys): array
    {
        if ($periodKeys === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($periodKeys), '?'));
        $stmt = $this->pdo->prepare("SELECT period_key, quest, progress, done_at FROM quest_progress WHERE user_id = ? AND period_key IN ($in)");
        $stmt->execute([$userId, ...array_values($periodKeys)]);
        $out = [];
        foreach ($stmt->fetchAll() as $r) {
            $out[$r['period_key'] . '|' . $r['quest']] = ['progress' => (int) $r['progress'], 'done' => $r['done_at'] !== null];
        }
        return $out;
    }

    /**
     * Добавляет прогресс и, если цель достигнута впервые, отмечает выполнение.
     * @return bool задание выполнено именно этим вызовом
     */
    public function addQuestProgress(int $userId, string $period, string $quest, int $delta, int $goal): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO quest_progress (user_id, period_key, quest, progress) VALUES (:u, :p, :q, LEAST(CAST(:d AS INT), CAST(:g AS INT)))
             ON CONFLICT (user_id, period_key, quest) DO UPDATE SET progress = LEAST(quest_progress.progress + EXCLUDED.progress, CAST(:g2 AS INT))
             RETURNING progress, done_at'
        );
        $stmt->execute(['u' => $userId, 'p' => $period, 'q' => $quest, 'd' => $delta, 'g' => $goal, 'g2' => $goal]);
        $row = $stmt->fetch();
        if ($row === false || $row['done_at'] !== null || (int) $row['progress'] < $goal) {
            return false;
        }
        $upd = $this->pdo->prepare('UPDATE quest_progress SET done_at = NOW() WHERE user_id = :u AND period_key = :p AND quest = :q AND done_at IS NULL');
        $upd->execute(['u' => $userId, 'p' => $period, 'q' => $quest]);
        return $upd->rowCount() === 1;
    }
    // ------------------------------------------------------------------ оплата целиком: отказ, возврат, чеки

    public function setOrderOutcome(string $id, string $status, ?string $paymentId, ?string $method, ?string $reason): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE shop_orders SET status = :s, provider_payment_id = COALESCE(:p, provider_payment_id), method = COALESCE(:m, method),
                    fail_reason = :r, paid_at = CASE WHEN :s2 = 'paid' THEN NOW() ELSE paid_at END WHERE id = :id"
        );
        $stmt->execute(['s' => $status, 's2' => $status, 'p' => $paymentId, 'm' => $method, 'r' => $reason, 'id' => $id]);
    }

    public function requestRefund(string $id, int $amountKop, string $reason): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE shop_orders SET refund_status = 'requested', refund_amount_kop = :a, refund_reason = :r, refund_note = NULL, refund_requested_at = NOW() WHERE id = :id"
        );
        $stmt->execute(['a' => $amountKop, 'r' => $reason, 'id' => $id]);
    }

    public function setRefundStatus(string $id, string $status, ?string $note, ?int $amountKop = null): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE shop_orders SET refund_status = :s, refund_note = COALESCE(:n, refund_note), refund_amount_kop = COALESCE(:a, refund_amount_kop),
                    refund_requested_at = COALESCE(refund_requested_at, NOW()) WHERE id = :id'
        );
        $stmt->bindValue(':s', $status);
        $stmt->bindValue(':n', $note);
        $stmt->bindValue(':a', $amountKop, $amountKop === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':id', $id);
        $stmt->execute();
    }

    public function markRefunded(string $id, int $amountKop): void
    {
        $stmt = $this->pdo->prepare(
            "UPDATE shop_orders SET status = 'refunded', refund_status = 'done', refund_amount_kop = :a, refunded_at = NOW() WHERE id = :id"
        );
        $stmt->execute(['a' => $amountKop, 'id' => $id]);
    }

    public function addReceipt(string $orderId, string $kind, int $amountKop, ?string $email, array $payload): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO shop_receipts (order_id, kind, amount_kop, email, payload) VALUES (:o, :k, :a, :e, :p::jsonb)
             ON CONFLICT (order_id, kind) DO NOTHING'
        );
        $stmt->execute(['o' => $orderId, 'k' => $kind, 'a' => $amountKop, 'e' => $email, 'p' => json_encode($payload, JSON_UNESCAPED_UNICODE)]);
    }

    public function findReceipt(string $orderId, string $kind): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM shop_receipts WHERE order_id = :o AND kind = :k');
        $stmt->execute(['o' => $orderId, 'k' => $kind]);
        return $stmt->fetch() ?: null;
    }

    /** @return string[] виды чеков по заказам: [order_id => [kind, ...]] */
    public function receiptKinds(array $orderIds): array
    {
        if ($orderIds === []) {
            return [];
        }
        $in = implode(',', array_fill(0, count($orderIds), '?'));
        $stmt = $this->pdo->prepare("SELECT order_id, kind FROM shop_receipts WHERE order_id IN ({$in}) ORDER BY id");
        $stmt->execute(array_values($orderIds));
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $out[(string) $r['order_id']][] = (string) $r['kind'];
        }
        return $out;
    }

    public function revokeItem(int $userId, string $itemCode): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM user_items WHERE user_id = :u AND item_code = :i');
        $stmt->execute(['u' => $userId, 'i' => $itemCode]);
    }

    public function shortenPlus(int $userId, int $days): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET plus_until = plus_until - make_interval(days => :d) WHERE id = :u AND plus_until IS NOT NULL');
        $stmt->execute(['d' => $days, 'u' => $userId]);
    }

    public function revokePass(int $userId, string $season): void
    {
        $stmt = $this->pdo->prepare('UPDATE season_progress SET has_pass = FALSE WHERE user_id = :u AND season = :s');
        $stmt->execute(['u' => $userId, 's' => $season]);
    }

    public function userEmail(int $userId): ?string
    {
        $stmt = $this->pdo->prepare('SELECT email FROM users WHERE id = :u');
        $stmt->execute(['u' => $userId]);
        $v = $stmt->fetchColumn();
        return $v === false ? null : (string) $v;
    }

    /** Заказы для админки: сначала заявки на возврат, потом свежие. */
    public function listOrdersAdmin(int $limit = 100): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT o.*, u.nickname, u.email FROM shop_orders o JOIN users u ON u.id = o.user_id
             ORDER BY (o.refund_status = 'requested') DESC NULLS LAST, o.created_at DESC LIMIT :l"
        );
        $stmt->bindValue(':l', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }
}
