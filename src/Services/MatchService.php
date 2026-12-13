<?php
declare(strict_types=1);

namespace Stain\Services;

use Stain\Log;
use Stain\Repositories\GameRepository;
use Stain\Repositories\MatchRepository;
use Stain\Repositories\UserRepository;

/**
 * Рейтинговый поиск: очередь по рейтингу, автоподбор 2–4 соперников, лиги, таблица недели.
 * Подбор идёт при каждом опросе очереди (клиент спрашивает раз в 2 секунды) под блокировкой режима.
 */
final class MatchService
{
    /** Режимы рейтинговой очереди: мало очередей — быстрее подбор. */
    public const MODES = ['classic' => 'Классика', 'blitz' => 'Блиц'];

    public const GROUP_MAX = 4;
    /** Окно рейтинга: стартовое, рост за секунду ожидания, предел. */
    public const WINDOW_START = 100;
    public const WINDOW_GROW = 10;
    public const WINDOW_MAX = 800;
    /** Сколько ждать (сек.), прежде чем начать втроём или вдвоём вместо четверых. */
    public const WAIT_FOR_3 = 20;
    public const WAIT_FOR_2 = 40;
    /** Через сколько секунд без опроса игрок выпадает из очереди. */
    public const STALE_SECONDS = 20;

    /** Лиги по Эло: нижняя граница, код, название. */
    public const LEAGUES = [
        [0, 'bronze', 'Бронза'],
        [1100, 'silver', 'Серебро'],
        [1250, 'gold', 'Золото'],
        [1400, 'platinum', 'Платина'],
        [1600, 'diamond', 'Алмаз'],
        [1800, 'master', 'Мастер'],
    ];

    public function __construct(
        private readonly MatchRepository $queue,
        private readonly GameRepository $games,
        private readonly UserRepository $users,
        private readonly GameService $gameService
    ) {}

    /** @return array{code:string,title:string,min:int,next:?int,next_title:?string,progress:int} */
    public static function league(int $rating): array
    {
        $idx = 0;
        foreach (self::LEAGUES as $i => $l) {
            if ($rating >= $l[0]) {
                $idx = $i;
            }
        }
        [$min, $code, $title] = self::LEAGUES[$idx];
        $next = self::LEAGUES[$idx + 1] ?? null;
        $progress = $next === null ? 100 : (int) floor(max(0, $rating - $min) * 100 / max(1, $next[0] - $min));
        return [
            'code' => $code,
            'title' => $title,
            'min' => $min,
            'next' => $next[0] ?? null,
            'next_title' => $next[2] ?? null,
            'progress' => min(100, $progress),
        ];
    }

    public static function window(int $waited): int
    {
        return min(self::WINDOW_MAX, self::WINDOW_START + self::WINDOW_GROW * max(0, $waited));
    }

    /**
     * Чистый подбор групп. Опорный игрок — дольше всех ждущий; к нему берутся ближайшие
     * по рейтингу в пределах его окна. Четверо — сразу, трое и двое — после ожидания.
     *
     * @param list<array{user_id:int,rating:int,waited:int}> $queue старшие первыми
     * @return list<list<int>> user_id участников каждой новой партии
     */
    public static function pickGroups(array $queue): array
    {
        $used = [];
        $groups = [];
        foreach ($queue as $anchor) {
            if (isset($used[$anchor['user_id']])) {
                continue;
            }
            $win = self::window($anchor['waited']);
            $near = [];
            foreach ($queue as $q) {
                if (!isset($used[$q['user_id']]) && $q['user_id'] !== $anchor['user_id'] && abs($q['rating'] - $anchor['rating']) <= $win) {
                    $near[] = $q;
                }
            }
            usort($near, static fn(array $a, array $b): int => [abs($a['rating'] - $anchor['rating']), -$a['waited']] <=> [abs($b['rating'] - $anchor['rating']), -$b['waited']]);
            $group = array_merge([$anchor['user_id']], array_column(array_slice($near, 0, self::GROUP_MAX - 1), 'user_id'));
            $n = count($group);
            $ready = $n >= self::GROUP_MAX
                || ($n === 3 && $anchor['waited'] >= self::WAIT_FOR_3)
                || ($n === 2 && $anchor['waited'] >= self::WAIT_FOR_2);
            if (!$ready) {
                continue;
            }
            foreach ($group as $u) {
                $used[$u] = true;
            }
            $groups[] = $group;
        }
        return $groups;
    }

    public function join(array $actor, string $mode): array
    {
        if (!isset(self::MODES[$mode])) {
            throw new \InvalidArgumentException('Неизвестный режим рейтинговой игры');
        }
        $this->gameService->assertCanPlay($actor);
        $uid = (int) $actor['sub'];
        $user = $this->users->findById($uid);
        $this->queue->enqueue($uid, $mode, (int) ($user['rating'] ?? 1000));
        Log::info('очередь: вход', ['user' => $uid, 'mode' => $mode]);
        return $this->status($actor);
    }

    public function leave(array $actor): void
    {
        $this->queue->leave((int) $actor['sub']);
    }

    /** Опрос очереди: заодно пробуем собрать партии в режиме игрока. */
    public function status(array $actor): array
    {
        $uid = (int) $actor['sub'];
        $row = $this->queue->find($uid);
        if ($row === null) {
            return ['state' => 'idle'];
        }
        if ($row['game_id'] === null) {
            $this->queue->touch($uid);
            $this->match((string) $row['mode']);
            $row = $this->queue->find($uid) ?? $row;
        }
        if ($row['game_id'] !== null) {
            $this->queue->remove($uid);
            return ['state' => 'matched', 'url' => '/game/' . $row['game_id']];
        }
        $counts = $this->queue->countsByMode();
        return [
            'state' => 'searching',
            'mode' => (string) $row['mode'],
            'mode_title' => self::MODES[$row['mode']] ?? '',
            'waited' => (int) $row['waited'],
            'window' => self::window((int) $row['waited']),
            'in_queue' => $counts[$row['mode']] ?? 1,
        ];
    }

    /** Собрать готовые группы режима в партии. Ошибка одной группы не валит опрос. */
    public function match(string $mode): int
    {
        $pdo = $this->queue->pdo();
        $made = 0;
        $pdo->beginTransaction();
        try {
            $this->queue->lockMode($mode);
            $this->queue->dropStale(self::STALE_SECONDS);
            foreach (self::pickGroups($this->queue->lockWaiting($mode)) as $group) {
                $gameId = $this->gameService->createRankedGame($group, $mode);
                $this->queue->assign($group, $gameId);
                Log::info('очередь: партия собрана', ['game' => $gameId, 'mode' => $mode, 'players' => count($group)]);
                $made++;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Log::exception($e, 'очередь: подбор не удался', ['mode' => $mode]);
            return 0;
        }
        return $made;
    }

    /** Страница «Рейтинг»: моя лига, лиги, лидеры недели и общий топ. */
    public function ratingPage(array $actor): array
    {
        $user = $this->users->findById((int) $actor['sub']);
        $rating = (int) ($user['rating'] ?? 1000);
        $week = new \DateTimeImmutable('monday this week 00:00', new \DateTimeZone('Europe/Moscow'));
        $withLeague = static fn(array $r): array => [
            'id' => (int) $r['id'],
            'nickname' => (string) $r['nickname'],
            'rating' => (int) $r['rating'],
            'league' => self::league((int) $r['rating'])['title'],
            'league_code' => self::league((int) $r['rating'])['code'],
        ] + (isset($r['gain']) ? ['gain' => (int) $r['gain'], 'games' => (int) $r['games']] : []);
        return [
            'me' => ['id' => (int) $actor['sub'], 'rating' => $rating, 'place' => $this->games->ratingPlace($rating), 'league' => self::league($rating)],
            'leagues' => array_map(static fn(array $l): array => ['min' => $l[0], 'code' => $l[1], 'title' => $l[2]], self::LEAGUES),
            'week_since' => $week->format('d.m'),
            'week' => array_map($withLeague, $this->games->weeklyLeaders($week->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:sP'), 20)),
            'top' => array_map($withLeague, $this->games->topRatings(20)),
            'modes' => self::MODES,
            'searching' => $this->queue->countsByMode(),
        ];
    }
}
