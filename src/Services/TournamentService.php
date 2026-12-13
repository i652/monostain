<?php
declare(strict_types=1);

namespace Stain\Services;

use Stain\Game\Engine;
use Stain\Repositories\TournamentRepository;
use Stain\Shop\Catalog;

/**
 * Турниры выходного дня. Олимпийская система по столам: игроки рассаживаются по 3–4 человека,
 * двое лучших со стола проходят дальше, последний круг — один финальный стол.
 * Расписание создаётся само (суббота — классика, воскресенье — блиц), продвигает турнир bin/tick.php.
 */
final class TournamentService
{
    public const MODES = ['classic' => 'Классика', 'blitz' => 'Блиц'];
    public const MIN_PLAYERS = 3;
    public const MAX_PLAYERS = 32;
    public const TABLE = 4;
    /** Опыт сезона за место; за участие — PARTICIPATION. Победителю ещё и рамка «Кубок». */
    public const PRIZE_XP = [1 => 600, 2 => 350, 3 => 200];
    public const PARTICIPATION_XP = 50;
    public const CUP_ITEM = 'frame_cup';
    /** Еженедельное расписание: день недели (ISO), час по Москве, режим, название. */
    public const WEEKLY = [
        ['dow' => 6, 'hour' => 18, 'mode' => 'classic', 'title' => 'Кубок субботы'],
        ['dow' => 7, 'hour' => 18, 'mode' => 'blitz', 'title' => 'Блиц-кубок воскресенья'],
    ];

    private ?ModerationService $moderation = null;
    private ?PushService $push = null;

    public function __construct(
        private readonly TournamentRepository $repo,
        private readonly GameService $games,
        private readonly ShopService $shop,
    ) {}

    public function setModeration(ModerationService $m): void
    {
        $this->moderation = $m;
    }

    public function setPush(PushService $p): void
    {
        $this->push = $p;
    }

    // ------------------------------------------------------------------ чистые правила

    /**
     * Рассадка: столы по 3–4 (при двух игроках — один стол на двоих), сильные разведены «змейкой».
     * @param list<int> $userIds отсортированы по рейтингу, сильный первым
     * @return list<list<int>>
     */
    public static function seat(array $userIds): array
    {
        $n = count($userIds);
        if ($n < 2) {
            return [];
        }
        $tables = max(1, (int) ceil($n / self::TABLE));
        $out = array_fill(0, $tables, []);
        foreach (array_values($userIds) as $k => $uid) {
            $row = intdiv($k, $tables);
            $col = $k % $tables;
            $out[$row % 2 === 0 ? $col : $tables - 1 - $col][] = $uid;
        }
        return $out;
    }

    /** Сколько проходят со стола: двое, а со стола на двоих — один. */
    public static function advancing(int $tableSize): int
    {
        return $tableSize >= 3 ? 2 : 1;
    }

    /** Окна еженедельного расписания на неделю, в которую попадает $now: [weekly_key, title, mode, starts_at]. */
    public static function weeklySlots(\DateTimeImmutable $now): array
    {
        $tz = new \DateTimeZone(Catalog::QUEST_TZ);
        $local = $now->setTimezone($tz);
        $monday = $local->modify('monday this week')->setTime(0, 0);
        $out = [];
        foreach (self::WEEKLY as $w) {
            $at = $monday->modify('+' . ($w['dow'] - 1) . ' days')->setTime($w['hour'], 0);
            $out[] = ['key' => $at->format('Y-m-d') . '-' . $w['mode'], 'title' => $w['title'], 'mode' => $w['mode'], 'starts_at' => $at];
        }
        return $out;
    }

    // ------------------------------------------------------------------ страница и запись

    public function page(array $actor): array
    {
        $uid = (int) $actor['sub'];
        $list = [];
        foreach ($this->repo->listForPage() as $t) {
            $list[] = $this->view($t, $uid);
        }
        return ['tournaments' => $list, 'isAdmin' => ($actor['role'] ?? '') === 'admin', 'modes' => self::MODES,
            'prizes' => self::PRIZE_XP, 'participation' => self::PARTICIPATION_XP];
    }

    private function view(array $t, int $uid): array
    {
        $id = (int) $t['id'];
        $players = $this->repo->players($id);
        $games = $t['status'] === 'registration' ? [] : $this->repo->allGames($id);
        return [
            'id' => $id,
            'title' => (string) $t['title'],
            'mode' => (string) $t['mode'],
            'mode_title' => self::MODES[$t['mode']] ?? $t['mode'],
            'status' => (string) $t['status'],
            'round' => (int) $t['round'],
            'starts_at' => (int) $t['starts_ts'],
            'max_players' => (int) $t['max_players'],
            'registered' => in_array($uid, array_map(static fn($p) => (int) $p['user_id'], $players), true),
            'players' => array_map(static fn($p) => [
                'id' => (int) $p['user_id'], 'name' => (string) $p['nickname'],
                'out_round' => $p['out_round'] !== null ? (int) $p['out_round'] : null,
                'place' => $p['place'] !== null ? (int) $p['place'] : null,
            ], $players),
            'games' => array_map(static fn($g) => ['id' => (string) $g['id'], 'round' => (int) $g['round'], 'status' => (string) $g['status']], $games),
        ];
    }

    public function register(array $actor, int $id): array
    {
        $uid = (int) $actor['sub'];
        $this->moderation?->assertCanPlay($uid);
        $pdo = $this->repo->pdo();
        $pdo->beginTransaction();
        try {
            $t = $this->repo->find($id, true);
            if ($t === null) {
                throw new \InvalidArgumentException('Турнир не найден');
            }
            if ($t['status'] !== 'registration' || (int) $t['starts_ts'] <= time()) {
                throw new \InvalidArgumentException('Запись на этот турнир закрыта');
            }
            if ($this->repo->countPlayers($id) >= (int) $t['max_players']) {
                throw new \InvalidArgumentException('Все места заняты');
            }
            $this->repo->register($id, $uid);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $this->view($this->repo->find($id) ?? [], $uid);
    }

    public function unregister(array $actor, int $id): array
    {
        $uid = (int) $actor['sub'];
        $t = $this->repo->find($id);
        if ($t === null || $t['status'] !== 'registration') {
            throw new \InvalidArgumentException('Турнир уже начался — выйти можно, только сдавшись в партии');
        }
        $this->repo->unregister($id, $uid);
        return $this->view($t, $uid);
    }

    /** Турнир вне расписания (администратор). */
    public function create(array $actor, string $title, string $mode, int $startsAt, int $maxPlayers): array
    {
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $title = trim($title);
        if (mb_strlen($title) < 3 || mb_strlen($title) > 80) {
            throw new \InvalidArgumentException('Название — от 3 до 80 символов');
        }
        if (!isset(self::MODES[$mode])) {
            throw new \InvalidArgumentException('Неизвестный режим');
        }
        if ($startsAt < time() + 60 || $startsAt > time() + 60 * 86400) {
            throw new \InvalidArgumentException('Начало — не раньше чем через минуту и не позже чем через 60 дней');
        }
        $maxPlayers = max(self::MIN_PLAYERS, min(self::MAX_PLAYERS, $maxPlayers));
        $id = $this->repo->create($title, $mode, gmdate('c', $startsAt), $maxPlayers, null);
        return $this->view($this->repo->find((int) $id) ?? [], (int) $actor['sub']);
    }

    // ------------------------------------------------------------------ ход турнира (bin/tick.php)

    /** Создать недостающие турниры расписания на эту и следующую неделю. */
    public function ensureWeekly(?\DateTimeImmutable $now = null): void
    {
        $now ??= new \DateTimeImmutable();
        foreach ([$now, $now->modify('+7 days')] as $week) {
            foreach (self::weeklySlots($week) as $slot) {
                if ($slot['starts_at'] > $now) {
                    $this->repo->create($slot['title'], $slot['mode'], $slot['starts_at']->format('c'), self::MAX_PLAYERS, $slot['key']);
                }
            }
        }
    }

    /** Начать созревшие турниры и продвинуть идущие. Возвращает число изменённых. */
    public function process(): int
    {
        $changed = 0;
        foreach ($this->repo->dueIds() as $id) {
            try {
                $changed += $this->processOne($id) ? 1 : 0;
            } catch (\Throwable $e) {
                \Stain\Log::exception($e, 'турнир ' . $id);
            }
        }
        return $changed;
    }

    private function processOne(int $id): bool
    {
        $pdo = $this->repo->pdo();
        $pdo->beginTransaction();
        try {
            $t = $this->repo->find($id, true);
            $done = false;
            if ($t !== null && $t['status'] === 'registration' && (int) $t['starts_ts'] <= time()) {
                $done = $this->start($t);
            } elseif ($t !== null && $t['status'] === 'running') {
                $done = $this->advance($t);
            }
            $pdo->commit();
            return $done;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function start(array $t): bool
    {
        $id = (int) $t['id'];
        $players = $this->repo->players($id);
        if (count($players) < self::MIN_PLAYERS) {
            $this->repo->setStatus($id, 'cancelled', 0);
            return true;
        }
        usort($players, static fn($a, $b) => (int) $b['rating'] <=> (int) $a['rating']);
        $this->openRound($t, 1, array_map(static fn($p) => (int) $p['user_id'], $players));
        return true;
    }

    /** @param list<int> $userIds */
    private function openRound(array $t, int $round, array $userIds): void
    {
        $id = (int) $t['id'];
        $tables = self::seat($userIds);
        $final = count($tables) === 1;
        foreach ($tables as $k => $table) {
            $label = $t['title'] . ($final ? ' · финал' : ' · круг ' . $round . ', стол ' . ($k + 1));
            $gameId = $this->games->createTournamentGame($table, (string) $t['mode'], $id, $round, $label);
            $this->repo->addGame($id, $round, $gameId);
            foreach ($table as $uid) {
                $this->push?->queueInvite($uid, $gameId, $t['title'], '/game/' . $gameId);
            }
        }
        $this->repo->setStatus($id, 'running', $round);
    }

    private function advance(array $t): bool
    {
        $id = (int) $t['id'];
        $round = (int) $t['round'];
        $games = $this->repo->roundGames($id, $round);
        if ($games === []) {
            return false;
        }
        foreach ($games as $g) {
            if ($g['status'] !== 'finished') {
                return false;
            }
        }
        $final = count($games) === 1;
        $next = [];
        $nextRating = [];
        $out = [];
        foreach ($games as $g) {
            $ranked = $this->rankTable((string) $g['id'], (array) json_decode((string) $g['state'], true));
            if ($final) {
                foreach ($ranked as $place => $uid) {
                    $this->repo->setPlace($id, $uid, $place + 1);
                }
                continue;
            }
            $pass = self::advancing(count($ranked));
            foreach ($ranked as $k => $uid) {
                if ($k < $pass) {
                    $next[] = $uid;
                    $nextRating[$uid] = $k; // место за столом — для рассадки следующего круга
                } else {
                    $out[] = $uid;
                }
            }
        }
        if ($final) {
            $this->repo->setStatus($id, 'finished', $round);
            $this->awardPrizes($id);
            return true;
        }
        $this->repo->eliminate($id, $out, $round);
        // Победители столов рассаживаются первыми — так они не встретятся сразу же.
        usort($next, static fn($a, $b) => $nextRating[$a] <=> $nextRating[$b]);
        $this->openRound($t, $round + 1, $next);
        return true;
    }

    /** Люди стола по местам (боты-заменители не в счёт). @return list<int> */
    private function rankTable(string $gameId, array $state): array
    {
        $seatUsers = $this->repo->seatUsers($gameId);
        $out = [];
        if (!isset($state['players'])) {
            return array_values(array_filter($seatUsers));
        }
        foreach (Engine::placings($state) as $pi) {
            $uid = $seatUsers[(int) $state['players'][$pi]['id']] ?? null;
            if ($uid !== null) {
                $out[] = $uid;
            }
        }
        return $out;
    }

    private function awardPrizes(int $id): void
    {
        foreach ($this->repo->players($id) as $p) {
            $place = $p['place'] !== null ? (int) $p['place'] : null;
            $this->shop->awardTournament((int) $p['user_id'], $place !== null ? (self::PRIZE_XP[$place] ?? self::PARTICIPATION_XP) : self::PARTICIPATION_XP, $place === 1 ? self::CUP_ITEM : null);
            if ($place === 1) {
                $this->games->grantAchievements((int) $p['user_id'], ['champion'], null);
            }
        }
    }
}
