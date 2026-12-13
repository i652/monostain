<?php
declare(strict_types=1);

namespace Stain\Repositories;

use PDO;

/** Жалобы, наказания и апелляции. */
final class ModerationRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /** @return bool false — такая жалоба уже есть */
    public function createReport(int $reporter, int $target, string $gameId, string $reason, string $comment): bool
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO reports (reporter_id, target_id, game_id, reason, comment) VALUES (:r, :t, :g, :reason, :c)
             ON CONFLICT (reporter_id, target_id, game_id) DO NOTHING'
        );
        $stmt->execute(['r' => $reporter, 't' => $target, 'g' => $gameId, 'reason' => $reason, 'c' => $comment]);
        return $stmt->rowCount() > 0;
    }

    public function findReport(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM reports WHERE id = :id');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function lockReport(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM reports WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    /** Закрыть все открытые жалобы на игрока по этой партии одним решением. */
    public function resolveReports(int $target, string $gameId, string $status, string $note, int $by): int
    {
        $stmt = $this->pdo->prepare(
            "UPDATE reports SET status = :s, decision_note = :n, resolved_by = :b, resolved_at = NOW()
             WHERE target_id = :t AND game_id = :g AND status = 'open'"
        );
        $stmt->execute(['s' => $status, 'n' => $note, 'b' => $by, 't' => $target, 'g' => $gameId]);
        return $stmt->rowCount();
    }

    /** Открытые жалобы, сгруппированные по (игрок, партия). */
    public function openReportGroups(int $limit = 50): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT MIN(r.id) AS id, r.target_id, r.game_id, t.nickname AS target_nickname,
                    COUNT(*)::int AS reports, MIN(r.created_at) AS created_at,
                    json_agg(json_build_object('reporter', u.nickname, 'reason', r.reason, 'comment', r.comment) ORDER BY r.id) AS items,
                    (SELECT COUNT(*)::int FROM reports x WHERE x.target_id = r.target_id AND x.created_at > NOW() - INTERVAL '30 days') AS reports_30d,
                    (SELECT COUNT(*)::int FROM sanctions s WHERE s.user_id = r.target_id AND s.revoked_at IS NULL) AS sanctions_total
             FROM reports r
             JOIN users t ON t.id = r.target_id
             JOIN users u ON u.id = r.reporter_id
             WHERE r.status = 'open'
             GROUP BY r.target_id, r.game_id, t.nickname
             ORDER BY COUNT(*) DESC, MIN(r.created_at)
             LIMIT :limit"
        );
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    public function countOpenReports(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(DISTINCT (target_id, game_id)) FROM reports WHERE status = 'open'")->fetchColumn();
    }

    public function reportsBy(int $reporter, int $limit = 20): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT r.id, r.reason, r.status, r.decision_note, r.created_at, r.resolved_at, t.nickname AS target_nickname
             FROM reports r JOIN users t ON t.id = r.target_id
             WHERE r.reporter_id = :u ORDER BY r.id DESC LIMIT :limit'
        );
        $stmt->bindValue(':u', $reporter, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    public function createSanction(int $userId, string $kind, string $reason, ?int $reportId, ?string $gameId, int $by, ?int $seconds): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO sanctions (user_id, kind, reason, report_id, game_id, created_by, expires_at)
             VALUES (:u, :k, :r, :rep, :g, :b, CASE WHEN CAST(:s AS INT) IS NULL THEN NULL ELSE NOW() + make_interval(secs => CAST(:s2 AS INT)) END)
             RETURNING id'
        );
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':k', $kind);
        $stmt->bindValue(':r', $reason);
        $stmt->bindValue(':rep', $reportId, $reportId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':g', $gameId, $gameId === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':b', $by, PDO::PARAM_INT);
        $stmt->bindValue(':s', $seconds, $seconds === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':s2', $seconds, $seconds === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->execute();
        return (int) $stmt->fetchColumn();
    }

    /** Действующее наказание вида kind (самое долгое) или null. */
    public function activeSanction(int $userId, string $kind): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, kind, reason, expires_at FROM sanctions
             WHERE user_id = :u AND kind = :k AND revoked_at IS NULL AND (expires_at IS NULL OR expires_at > NOW())
             ORDER BY expires_at DESC NULLS FIRST LIMIT 1'
        );
        $stmt->execute(['u' => $userId, 'k' => $kind]);
        return $stmt->fetch() ?: null;
    }

    public function sanctionsFor(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, kind, reason, game_id, created_at, expires_at, revoked_at, appeal_text, appeal_status, appeal_answer,
                    (revoked_at IS NULL AND (expires_at IS NULL OR expires_at > NOW())) AS active
             FROM sanctions WHERE user_id = :u ORDER BY id DESC LIMIT 50'
        );
        $stmt->execute(['u' => $userId]);
        return $stmt->fetchAll() ?: [];
    }

    public function lockSanction(int $id): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT *, (revoked_at IS NULL AND (expires_at IS NULL OR expires_at > NOW())) AS active FROM sanctions WHERE id = :id FOR UPDATE'
        );
        $stmt->execute(['id' => $id]);
        return $stmt->fetch() ?: null;
    }

    public function fileAppeal(int $id, string $text): void
    {
        $this->pdo->prepare("UPDATE sanctions SET appeal_text = :t, appeal_at = NOW(), appeal_status = 'pending' WHERE id = :id")
            ->execute(['t' => $text, 'id' => $id]);
    }

    public function decideAppeal(int $id, bool $accept, string $answer): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE sanctions SET appeal_status = :s, appeal_answer = :a, revoked_at = CASE WHEN :acc THEN NOW() ELSE revoked_at END WHERE id = :id'
        );
        $stmt->bindValue(':s', $accept ? 'accepted' : 'rejected');
        $stmt->bindValue(':a', $answer);
        $stmt->bindValue(':acc', $accept, PDO::PARAM_BOOL);
        $stmt->bindValue(':id', $id, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function pendingAppeals(int $limit = 50): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT s.id, s.kind, s.reason, s.created_at, s.expires_at, s.appeal_text, s.appeal_at, s.game_id, u.nickname
             FROM sanctions s JOIN users u ON u.id = s.user_id
             WHERE s.appeal_status = 'pending' ORDER BY s.appeal_at LIMIT :limit"
        );
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /** Публичный журнал: кто, за что, на сколько и чем кончилась апелляция. */
    public function publicLog(int $limit = 50): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT s.id, s.kind, s.reason, s.created_at, s.expires_at, s.revoked_at, s.appeal_status, u.nickname
             FROM sanctions s JOIN users u ON u.id = s.user_id
             ORDER BY s.id DESC LIMIT :limit'
        );
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /** Сообщения игрока в партии — доказательства для модератора (включая личные). */
    public function chatOf(int $userId, string $gameId, int $limit = 30): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.message, c.is_private, c.created_at FROM game_chat_messages c
             JOIN game_players p ON p.id = c.from_player_id
             WHERE c.game_id = :g AND p.user_id = :u ORDER BY c.id DESC LIMIT :limit'
        );
        $stmt->bindValue(':g', $gameId);
        $stmt->bindValue(':u', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_reverse($stmt->fetchAll() ?: []);
    }
}
