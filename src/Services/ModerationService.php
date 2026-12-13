<?php
declare(strict_types=1);

namespace Stain\Services;

use Stain\Log;
use Stain\Repositories\GameRepository;
use Stain\Repositories\ModerationRepository;

/**
 * Прозрачная модерация: жалоба из партии → решение модератора с причиной и сроком →
 * наказание видно игроку и в публичном журнале → апелляция с ответом.
 */
final class ModerationService
{
    public const REASONS = [
        'abuse' => 'Оскорбления в чате',
        'spam' => 'Спам или реклама',
        'cheat' => 'Сговор или нечестная игра',
        'afk' => 'Бросил партию',
        'nick' => 'Недопустимый ник',
        'other' => 'Другое',
    ];

    /** Решение модератора: [вид наказания|null, срок в секундах|null — навсегда, подпись]. */
    public const DECISIONS = [
        'reject' => [null, null, 'Нарушения нет'],
        'mute_1d' => ['mute', 86400, 'Чат закрыт на сутки'],
        'mute_7d' => ['mute', 604800, 'Чат закрыт на неделю'],
        'ban_1d' => ['ban', 86400, 'Игры закрыты на сутки'],
        'ban_7d' => ['ban', 604800, 'Игры закрыты на неделю'],
        'ban_forever' => ['ban', null, 'Игры закрыты навсегда'],
    ];

    public const KINDS = ['mute' => 'Запрет чата', 'ban' => 'Запрет игр'];

    public function __construct(
        private readonly ModerationRepository $repo,
        private readonly GameRepository $games
    ) {}

    // ------------------------------------------------------------------ проверки для игры

    public function assertCanPlay(int $userId): void
    {
        $s = $this->repo->activeSanction($userId, 'ban');
        if ($s !== null) {
            throw new \InvalidArgumentException('Доступ к играм закрыт ' . self::term($s['expires_at']) . ': ' . $s['reason'] . '. Подробности и апелляция — на странице «Модерация».');
        }
    }

    public function assertCanChat(int $userId): void
    {
        $s = $this->repo->activeSanction($userId, 'mute') ?? $this->repo->activeSanction($userId, 'ban');
        if ($s !== null) {
            throw new \InvalidArgumentException('Чат закрыт ' . self::term($s['expires_at']) . ': ' . $s['reason'] . '. Апелляция — на странице «Модерация».');
        }
    }

    /** «до 14.12 18:30» по Москве или «навсегда». */
    public static function term(?string $expiresAt): string
    {
        if ($expiresAt === null || $expiresAt === '') {
            return 'навсегда';
        }
        $d = (new \DateTimeImmutable($expiresAt))->setTimezone(new \DateTimeZone('Europe/Moscow'));
        return 'до ' . $d->format('d.m.Y H:i');
    }

    // ------------------------------------------------------------------ игрок

    public function report(array $actor, string $gameId, int $playerId, string $reason, string $comment): array
    {
        $uid = (int) $actor['sub'];
        if (!isset(self::REASONS[$reason])) {
            throw new \InvalidArgumentException('Выберите причину жалобы');
        }
        $comment = trim(preg_replace('/\s+/u', ' ', $comment) ?? '');
        if (mb_strlen($comment) > 500) {
            throw new \InvalidArgumentException('Комментарий — до 500 символов');
        }
        if ($reason === 'other' && mb_strlen($comment) < 5) {
            throw new \InvalidArgumentException('Опишите, что случилось');
        }
        if ($this->games->findPlayerByGameAndUser($gameId, $uid) === null) {
            throw new \InvalidArgumentException('Пожаловаться можно только на соперника по своей партии');
        }
        $target = null;
        foreach ($this->games->listPlayers($gameId) as $p) {
            if ((int) $p['id'] === $playerId) {
                $target = $p;
            }
        }
        if ($target === null || $target['user_id'] === null || (int) $target['user_id'] === $uid) {
            throw new \InvalidArgumentException('На этого игрока пожаловаться нельзя');
        }
        $created = $this->repo->createReport($uid, (int) $target['user_id'], $gameId, $reason, $comment);
        Log::info('жалоба', ['from' => $uid, 'target' => (int) $target['user_id'], 'game' => $gameId, 'reason' => $reason, 'new' => $created]);
        return ['ok' => true, 'duplicate' => !$created, 'message' => $created
            ? 'Жалоба отправлена. Решение появится на странице «Модерация».'
            : 'Вы уже жаловались на этого игрока в этой партии.'];
    }

    public function appeal(array $actor, int $sanctionId, string $text): void
    {
        $text = trim($text);
        if (mb_strlen($text) < 10 || mb_strlen($text) > 1000) {
            throw new \InvalidArgumentException('Апелляция — от 10 до 1000 символов');
        }
        $pdo = $this->repo->pdo();
        $pdo->beginTransaction();
        try {
            $s = $this->repo->lockSanction($sanctionId);
            if ($s === null || (int) $s['user_id'] !== (int) $actor['sub']) {
                throw new \RuntimeException('Not found');
            }
            if (!self::truthy($s['active'])) {
                throw new \InvalidArgumentException('Наказание уже не действует');
            }
            if ($s['appeal_status'] !== 'none') {
                throw new \InvalidArgumentException('Апелляцию можно подать один раз');
            }
            $this->repo->fileAppeal($sanctionId, $text);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    // ------------------------------------------------------------------ модератор

    public function decide(array $actor, int $reportId, string $decision, string $note): array
    {
        $this->requireAdmin($actor);
        if (!isset(self::DECISIONS[$decision])) {
            throw new \InvalidArgumentException('Неизвестное решение');
        }
        [$kind, $seconds, $label] = self::DECISIONS[$decision];
        $note = trim($note);
        if (mb_strlen($note) > 500) {
            throw new \InvalidArgumentException('Пояснение — до 500 символов');
        }
        $pdo = $this->repo->pdo();
        $pdo->beginTransaction();
        try {
            $r = $this->repo->lockReport($reportId);
            if ($r === null) {
                throw new \RuntimeException('Not found');
            }
            if ($r['status'] !== 'open') {
                throw new \InvalidArgumentException('Жалоба уже рассмотрена');
            }
            $sanctionId = null;
            if ($kind === null) {
                $this->repo->resolveReports((int) $r['target_id'], (string) $r['game_id'], 'rejected', $note !== '' ? $note : $label, (int) $actor['sub']);
            } else {
                // Причина видна наказанному и в журнале: пояснение модератора или причина жалобы.
                $reason = $note !== '' ? $note : self::REASONS[$r['reason']] ?? 'Нарушение правил';
                $sanctionId = $this->repo->createSanction((int) $r['target_id'], $kind, $reason, $reportId, (string) $r['game_id'], (int) $actor['sub'], $seconds);
                $this->repo->resolveReports((int) $r['target_id'], (string) $r['game_id'], 'resolved', $label . ': ' . $reason, (int) $actor['sub']);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        Log::info('модерация: решение', ['report' => $reportId, 'decision' => $decision, 'by' => (int) $actor['sub']]);
        return ['ok' => true, 'sanction_id' => $sanctionId];
    }

    public function decideAppeal(array $actor, int $sanctionId, bool $accept, string $answer): void
    {
        $this->requireAdmin($actor);
        $answer = trim($answer);
        if (mb_strlen($answer) < 3 || mb_strlen($answer) > 500) {
            throw new \InvalidArgumentException('Ответ на апелляцию — от 3 до 500 символов');
        }
        $pdo = $this->repo->pdo();
        $pdo->beginTransaction();
        try {
            $s = $this->repo->lockSanction($sanctionId);
            if ($s === null) {
                throw new \RuntimeException('Not found');
            }
            if ($s['appeal_status'] !== 'pending') {
                throw new \InvalidArgumentException('Апелляция уже рассмотрена');
            }
            $this->repo->decideAppeal($sanctionId, $accept, $answer);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        Log::info('модерация: апелляция', ['sanction' => $sanctionId, 'accept' => $accept, 'by' => (int) $actor['sub']]);
    }

    public function openCount(): int
    {
        return $this->repo->countOpenReports() + count($this->repo->pendingAppeals());
    }

    // ------------------------------------------------------------------ страница

    public function pageData(array $actor): array
    {
        $uid = (int) $actor['sub'];
        $fmt = static fn(?string $t): ?string => $t === null ? null : (new \DateTimeImmutable($t))->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('d.m.Y H:i');
        $sanction = static fn(array $s): array => [
            'id' => (int) $s['id'],
            'kind' => (string) $s['kind'],
            'kind_title' => self::KINDS[$s['kind']] ?? $s['kind'],
            'reason' => (string) $s['reason'],
            'created_at' => $fmt($s['created_at']),
            'term' => self::term($s['expires_at'] ?? null),
            'revoked' => ($s['revoked_at'] ?? null) !== null,
            'active' => isset($s['active']) ? self::truthy($s['active']) : null,
            'appeal_status' => (string) ($s['appeal_status'] ?? 'none'),
            'appeal_text' => $s['appeal_text'] ?? null,
            'appeal_answer' => $s['appeal_answer'] ?? null,
            'nickname' => $s['nickname'] ?? null,
            'game_id' => $s['game_id'] ?? null,
        ];
        $out = [
            'reasons' => self::REASONS,
            'mine' => array_map($sanction, $this->repo->sanctionsFor($uid)),
            'my_reports' => array_map(static fn(array $r): array => [
                'target' => (string) $r['target_nickname'],
                'reason' => self::REASONS[$r['reason']] ?? $r['reason'],
                'status' => (string) $r['status'],
                'note' => $r['decision_note'],
                'created_at' => $fmt($r['created_at']),
            ], $this->repo->reportsBy($uid)),
            'log' => array_map($sanction, $this->repo->publicLog(50)),
            'is_admin' => ($actor['role'] ?? '') === 'admin',
        ];
        if ($out['is_admin']) {
            $out['decisions'] = array_map(static fn(array $d): string => $d[2], self::DECISIONS);
            $out['reports'] = array_map(function (array $g) use ($fmt): array {
                $items = is_string($g['items']) ? (json_decode($g['items'], true) ?: []) : (array) $g['items'];
                return [
                    'id' => (int) $g['id'],
                    'target' => (string) $g['target_nickname'],
                    'game_id' => (string) $g['game_id'],
                    'count' => (int) $g['reports'],
                    'reports_30d' => (int) $g['reports_30d'],
                    'sanctions_total' => (int) $g['sanctions_total'],
                    'created_at' => $fmt($g['created_at']),
                    'items' => array_map(static fn(array $i): array => [
                        'reporter' => (string) $i['reporter'],
                        'reason' => self::REASONS[$i['reason']] ?? $i['reason'],
                        'comment' => (string) $i['comment'],
                    ], $items),
                    'chat' => array_map(static fn(array $c): array => [
                        'message' => (string) $c['message'],
                        'private' => self::truthy($c['is_private']),
                        'at' => $fmt($c['created_at']),
                    ], $this->repo->chatOf((int) $g['target_id'], (string) $g['game_id'])),
                ];
            }, $this->repo->openReportGroups());
            $out['appeals'] = array_map($sanction, array_map(static fn(array $a): array => $a + ['revoked_at' => null], $this->repo->pendingAppeals()));
        }
        return $out;
    }

    private function requireAdmin(array $actor): void
    {
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
    }

    private static function truthy(mixed $v): bool
    {
        return $v === true || in_array(strtolower((string) $v), ['1', 't', 'true'], true);
    }
}
