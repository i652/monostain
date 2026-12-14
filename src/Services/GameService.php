<?php
declare(strict_types=1);

namespace Stain\Services;

use Stain\Game\Board;
use Stain\Game\BoardThemes;
use Stain\Game\Bot;
use Stain\Game\Engine;
use Stain\Game\FairDice;
use Stain\Game\GameError;
use Stain\Repositories\GameRepository;
use Stain\Repositories\UserRepository;
use Stain\Util\ChatFilter;

/**
 * Партии: лобби, запуск, команды, опрос, чат, шаблоны полей.
 * Все правила — в Stain\Game\Engine; здесь только хранение и доступ.
 */
final class GameService
{
    public const CLASSIC_TEMPLATE_NAME = 'Классическое кольцо';
    public const CROSSROADS_TEMPLATE_NAME = 'Город с развилками';

    public function __construct(
        private readonly GameRepository $games,
        private readonly UserRepository $users,
        private readonly ?ShopService $shop = null,
        private readonly ?ModerationService $moderation = null
    ) {}

    private ?PushService $push = null;
    /** @var (callable(list<int>): array<int,string>)|null */
    private $clubTags = null;
    private ?\Stain\Repositories\AchievementRepository $achievements = null;
    private ?ReferralService $referrals = null;

    public function setReferrals(?ReferralService $r): void
    {
        $this->referrals = $r;
    }

    public function setPush(?PushService $push): void
    {
        $this->push = $push;
    }

    public function setAchievements(?\Stain\Repositories\AchievementRepository $repo): void
    {
        $this->achievements = $repo;
    }

    /** Выдать достижения (с опытом сезона за новые). @return list<string> новые */
    public function grantAchievements(int $userId, array $codes, ?string $gameId): array
    {
        $new = [];
        foreach (array_unique($codes) as $code) {
            if (isset(\Stain\Game\Achievements::LIST[$code]) && $this->achievements?->grant($userId, $code, $gameId)) {
                $new[] = $code;
                $this->shop?->awardXp($userId, (int) \Stain\Game\Achievements::LIST[$code]['xp']);
            }
        }
        return $new;
    }

    /** Витрина достижений для профиля. */
    public function achievementsView(int $userId): array
    {
        $got = $this->achievements?->forUser($userId) ?? [];
        $out = [];
        foreach (\Stain\Game\Achievements::LIST as $code => $a) {
            $out[] = ['code' => $code, 'title' => $a['title'], 'desc' => $a['desc'], 'icon' => $a['icon'], 'xp' => $a['xp'], 'at' => $got[$code] ?? null];
        }
        usort($out, static fn($x, $y) => [($y['at'] !== null), $y['at'] ?? 0] <=> [($x['at'] !== null), $x['at'] ?? 0]);
        return $out;
    }

    /** Источник тегов клубов: fn(list<int> $userIds): array<userId, TAG>. */
    public function setClubTags(?callable $fn): void
    {
        $this->clubTags = $fn;
    }

    /** Для рассылки: ход в партии всё ещё за этим игроком. */
    public function isUsersTurn(int $userId, string $gameId): bool
    {
        foreach ($this->activeGamesFor(['sub' => $userId]) as $g) {
            if ($g['id'] === $gameId) {
                return $g['my_turn'];
            }
        }
        return false;
    }

    /** Запрет игр (бан) не пускает за новые столы и в очередь; идущие партии доигрываются. */
    public function assertCanPlay(array $actor): void
    {
        $this->moderation?->assertCanPlay((int) $actor['sub']);
    }

    // ------------------------------------------------------------------ лобби

    /**
     * @param array $data board_template_id, max_players (2..8), bots (0..7), turn_seconds, duration_minutes, is_public,
     *                    start_cash, auction
     */
    public function createGame(array $actor, array $data): array
    {
        $this->assertCanPlay($actor);
        $maxPlayers = max(2, min(8, (int) ($data['max_players'] ?? 4)));
        if (($data['mode'] ?? '') === 'teams') {
            $maxPlayers = 4; // две команды по двое
        }
        $bots = max(0, min($maxPlayers - 1, (int) ($data['bots'] ?? 0)));
        $templateId = (int) ($data['board_template_id'] ?? 0);
        if ($templateId <= 0) {
            $classic = $this->games->findBoardTemplateByName(self::CROSSROADS_TEMPLATE_NAME)
                ?? $this->games->findBoardTemplateByName(self::CLASSIC_TEMPLATE_NAME);
            $templateId = (int) ($classic['id'] ?? 0);
        }
        $tpl = $templateId > 0 ? $this->games->findBoardTemplateById($templateId) : null;
        if ($tpl === null) {
            throw new \InvalidArgumentException('Выберите поле для игры');
        }
        $ownDraft = $this->truthy($tpl['is_player_board'] ?? false) && (int) $tpl['created_by'] === (int) $actor['sub'];
        if (!$this->truthy($tpl['is_published'] ?? false) && ($actor['role'] ?? '') !== 'admin' && !$ownDraft) {
            throw new \InvalidArgumentException('Это поле ещё не опубликовано');
        }
        $settings = [
            'bots' => $bots,
            // Чего нет в запросе — берётся из версии правил (mode), затем из умолчаний движка.
            'rules' => Engine::normalizeRules(array_intersect_key($data, array_flip(['mode', 'turn_seconds', 'duration_minutes', 'start_cash', 'auction', 'bot_level', 'incidents']))),
        ];
        // Партия события недели: классика с поправкой события.
        if ($this->truthy($data['event'] ?? false)) {
            $event = \Stain\Game\WeeklyEvent::current();
            $settings['rules'] = \Stain\Game\WeeklyEvent::rules($event['code'], $data);
            $settings['event'] = ['code' => $event['code'], 'week' => $event['week'], 'title' => $event['title']] + (!empty($event['holiday']) ? ['holiday' => true] : []);
        }
        $gameId = $this->newUuidV4();
        $isPublic = $this->truthy($data['is_public'] ?? true);
        $pdo = $this->games->pdo();
        $pdo->beginTransaction();
        try {
            $game = $this->games->createGameWithSettings($gameId, (int) $actor['sub'], $maxPlayers, $templateId, $settings, $isPublic);
            $player = $this->games->createPlayer($gameId, (int) $actor['sub'], 1, $this->nick($actor));
            $this->games->insertEvent($gameId, 'game_created', (int) $actor['sub'], (int) $player['id'], null, $settings);
            $pdo->commit();
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        // Если все места, кроме создателя, отданы ботам — сразу старт.
        if ($bots === $maxPlayers - 1) {
            $this->startGame($actor, $gameId);
        }
        return ['game' => $game, 'player' => $player, 'url' => '/game/' . $gameId];
    }

    /** Быстрая игра: свободный публичный стол или новый с ботами. */
    public function quickPlay(array $actor): array
    {
        foreach ($this->games->listOpenGames(20) as $g) {
            if ((int) $g['players_count'] < (int) $g['max_players']) {
                $this->joinOpen($actor, (string) $g['id']);
                return ['url' => '/game/' . $g['id']];
            }
        }
        // Быстрая партия ограничена часом: потом победа по капиталу.
        $r = $this->createGame($actor, ['max_players' => 4, 'bots' => 3, 'turn_seconds' => 45, 'duration_minutes' => 60]);
        return ['url' => $r['url']];
    }

    public function listOpenGames(int $viewerId = 0): array
    {
        return array_map(function (array $g): array {
            $settings = is_string($g['settings']) ? (json_decode($g['settings'], true) ?: []) : (array) $g['settings'];
            return [
                'id' => $g['id'],
                'board' => $g['board_name'] ?? '',
                'creator' => $g['creator_nickname'] ?? '',
                'players' => (int) $g['players_count'],
                'max' => (int) $g['max_players'],
                'bots' => (int) ($settings['bots'] ?? 0),
                'turn_seconds' => (int) ($settings['rules']['turn_seconds'] ?? 60),
                'duration_minutes' => (int) ($settings['rules']['duration_minutes'] ?? 0),
                'mode' => Engine::MODES[$settings['rules']['mode'] ?? 'classic']['title'] ?? 'Классика',
                'mine' => $this->truthy($g['mine'] ?? false),
            ];
        }, $this->games->listOpenGames(30, $viewerId));
    }

    public function joinOpen(array $actor, string $gameId): array
    {
        $this->assertCanPlay($actor);
        $pdo = $this->games->pdo();
        $pdo->beginTransaction();
        try {
            $game = $this->games->lockGame($gameId);
            if ($game === null) {
                throw new \RuntimeException('Game not found');
            }
            if ($this->games->findPlayerByGameAndUser($gameId, (int) $actor['sub']) !== null) {
                $pdo->commit();
                return ['game_id' => $gameId, 'already_joined' => true];
            }
            if ($game['status'] !== 'waiting') {
                throw new \InvalidArgumentException('Игра уже началась');
            }
            // Живой игрок может занять место, отведённое боту: при старте ботов станет меньше.
            if (count($this->games->listPlayers($gameId)) >= (int) $game['max_players']) {
                throw new \InvalidArgumentException('Свободных мест нет');
            }
            $player = $this->games->createPlayer($gameId, (int) $actor['sub'], $this->games->getNextSeatNo($gameId), $this->nick($actor));
            $this->games->insertEvent($gameId, 'player_joined', (int) $actor['sub'], (int) $player['id'], null, ['nickname' => $player['nickname_snapshot']]);
            $this->games->bumpVersion($gameId);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['game_id' => $gameId, 'already_joined' => false];
    }

    public function joinByInvite(array $actor, string $token): array
    {
        $invite = $this->games->findInviteByToken($token);
        if ($invite === null || ($invite['status'] ?? '') !== 'active') {
            throw new \RuntimeException('Invite not found');
        }
        $result = $this->joinOpen($actor, (string) $invite['game_id']);
        if (!$result['already_joined'] && $invite['invited_user_id'] !== null) {
            $this->games->markInviteAccepted((int) $invite['id']);
        }
        return $result;
    }

    public function leaveWaiting(array $actor, string $gameId): void
    {
        $game = $this->games->findGameById($gameId);
        $player = $this->games->findPlayerByGameAndUser($gameId, (int) $actor['sub']);
        if ($game === null || $player === null || $game['status'] !== 'waiting') {
            throw new \InvalidArgumentException('Выйти можно только из ещё не начатой игры');
        }
        if ((int) $game['created_by'] === (int) $actor['sub']) {
            $this->games->setGameStatus($gameId, 'cancelled');
            return;
        }
        $this->games->deletePlayer((int) $player['id']);
        $this->games->bumpVersion($gameId);
    }

    /** Создатель запускает игру: свободные места занимают боты. */
    public function startGame(array $actor, string $gameId): void
    {
        $pdo = $this->games->pdo();
        $pdo->beginTransaction();
        try {
            $game = $this->games->lockGame($gameId);
            if ($game === null) {
                throw new \RuntimeException('Game not found');
            }
            if ((int) $game['created_by'] !== (int) $actor['sub']) {
                throw new \RuntimeException('Forbidden');
            }
            if ($game['status'] !== 'waiting') {
                throw new \InvalidArgumentException('Игра уже запущена');
            }
            $this->startLocked($gameId, $game, (int) $actor['sub']);
            $pdo->commit();
        } catch (GameError $e) {
            $pdo->rollBack();
            throw new \InvalidArgumentException($e->getMessage());
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Старт уже заблокированной игры внутри открытой транзакции: боты на свободные места, состояние движка. */
    private function startLocked(string $gameId, array $game, int $actorUserId): void
    {
        $settings = $this->settings($game);
        $players = $this->games->listPlayers($gameId);
        $want = min((int) $game['max_players'], count($players) + (int) $settings['bots']);
        $want = max($want, 2);
        for ($i = count($players); $i < $want; $i++) {
            $seat = $this->games->getNextSeatNo($gameId);
            $this->games->createPlayer($gameId, null, $seat, $this->botName($seat), true);
        }
        $players = $this->games->listPlayers($gameId);
        $board = $this->loadBoard((int) $game['board_template_id']);
        $userIds = array_values(array_filter(array_map(static fn(array $p): int => (int) ($p['user_id'] ?? 0), $players)));
        $skins = $this->shop?->skinsFor($userIds) ?? [];
        // Тег клуба рядом с именем за столом.
        foreach ($this->clubTags !== null ? ($this->clubTags)($userIds) : [] as $uid => $tag) {
            $skins[$uid] = ($skins[$uid] ?? []) + ['club' => $tag];
        }
        $list = array_map(fn(array $p): array => [
            'id' => (int) $p['id'],
            'name' => (string) $p['nickname_snapshot'],
            'bot' => $this->truthy($p['is_bot']),
            'skin' => $skins[(int) ($p['user_id'] ?? 0)] ?? null,
        ], $players);
        $now = time();
        $state = Engine::create($board, $list, $settings['rules'], FairDice::newSeed(), $now);
        $this->games->saveGameState($gameId, $state, $this->nextTickAt($state), 'active');
        $this->games->insertEvent($gameId, 'game_started', $actorUserId, null, null, ['seed_hash' => $state['seed_hash']]);
    }

    /**
     * Рейтинговая партия из очереди: только живые игроки, без ботов, сразу старт.
     * Вызывается внутри транзакции подбора.
     *
     * @param list<int> $userIds
     */
    public function createRankedGame(array $userIds, string $mode): string
    {
        $tpl = $this->games->findBoardTemplateByName(self::CROSSROADS_TEMPLATE_NAME)
            ?? $this->games->findBoardTemplateByName(self::CLASSIC_TEMPLATE_NAME);
        if ($tpl === null) {
            throw new \RuntimeException('Нет поля для рейтинговой игры');
        }
        $settings = [
            'bots' => 0,
            'ranked' => true,
            // Рейтинговая партия ограничена по времени, чтобы очередь не ждала часами.
            'rules' => Engine::normalizeRules(['mode' => $mode, 'turn_seconds' => 45, 'duration_minutes' => $mode === 'blitz' ? 30 : 60]),
        ];
        $gameId = $this->newUuidV4();
        $this->games->createGameWithSettings($gameId, $userIds[0], count($userIds), (int) $tpl['id'], $settings, true);
        foreach (array_values($userIds) as $i => $uid) {
            $this->games->createPlayer($gameId, $uid, $i + 1, $this->nick(['sub' => $uid]));
        }
        $this->games->insertEvent($gameId, 'game_created', $userIds[0], null, null, $settings);
        $game = $this->games->lockGame($gameId);
        $this->startLocked($gameId, (array) $game, $userIds[0]);
        return $gameId;
    }

    /** Стол турнира: только записавшиеся игроки, без рейтинга, с ограничением по времени. */
    public function createTournamentGame(array $userIds, string $mode, int $tournamentId, int $round, string $label): string
    {
        $tpl = $this->games->findBoardTemplateByName(self::CROSSROADS_TEMPLATE_NAME)
            ?? $this->games->findBoardTemplateByName(self::CLASSIC_TEMPLATE_NAME);
        if ($tpl === null) {
            throw new \RuntimeException('Нет поля для турнира');
        }
        $settings = [
            'bots' => 0,
            'tournament' => ['id' => $tournamentId, 'round' => $round, 'title' => $label],
            'rules' => Engine::normalizeRules(['mode' => $mode, 'turn_seconds' => 45, 'duration_minutes' => $mode === 'blitz' ? 25 : 40]),
        ];
        $userIds = array_values($userIds);
        $gameId = $this->newUuidV4();
        $this->games->createGameWithSettings($gameId, $userIds[0], count($userIds), (int) $tpl['id'], $settings, true);
        foreach ($userIds as $i => $uid) {
            $this->games->createPlayer($gameId, $uid, $i + 1, $this->nick(['sub' => $uid]));
        }
        $this->games->insertEvent($gameId, 'game_created', $userIds[0], null, null, $settings);
        $game = $this->games->lockGame($gameId);
        $this->startLocked($gameId, (array) $game, $userIds[0]);
        return $gameId;
    }

    // ------------------------------------------------------------------ партия

    /** Данные для страницы комнаты. Участник или зритель публичной игры. */
    /**
     * Превью приглашения для гостя и для ботов-превью мессенджеров: только при верном токене.
     */
    public function invitePreview(string $gameId, string $token): ?array
    {
        $invite = $token !== '' ? $this->games->findInviteByToken($token) : null;
        if ($invite === null || (string) $invite['game_id'] !== $gameId) {
            return null;
        }
        $game = $this->games->findGameById($gameId);
        if ($game === null) {
            return null;
        }
        $tpl = $game['board_template_id'] ? $this->games->findBoardTemplateById((int) $game['board_template_id']) : null;
        $players = $this->games->listPlayers($gameId);
        $host = '';
        foreach ($players as $p) {
            if ((int) ($p['user_id'] ?? 0) === (int) $invite['created_by_user_id']) {
                $host = (string) $p['nickname_snapshot'];
            }
        }
        return [
            'board_name' => (string) ($tpl['name'] ?? ''),
            'host' => $host,
            'players' => count($players),
            'max_players' => (int) $game['max_players'],
            'status' => (string) $game['status'],
        ];
    }

    public function getRoom(array $actor, string $gameId): array
    {
        $game = $this->games->findGameById($gameId);
        if ($game === null) {
            throw new \RuntimeException('Game not found');
        }
        $self = $this->games->findPlayerByGameAndUser($gameId, (int) $actor['sub']);
        if ($self === null && !$this->truthy($game['is_public'])) {
            throw new \RuntimeException('Forbidden');
        }
        $tpl = $game['board_template_id'] ? $this->games->findBoardTemplateById((int) $game['board_template_id']) : null;
        return [
            'game' => $game,
            'board_name' => (string) ($tpl['name'] ?? ''),
            'self' => $self,
            'snapshot' => $this->snapshot($game, $self, (int) $actor['sub']),
            // Первые партии — с пояснениями к каждой фазе хода.
            'newbie' => $self !== null && (int) $this->games->userGameStats((int) $actor['sub'])['played'] < 3,
        ];
    }

    /**
     * Опрос: при изменении версии возвращает новое состояние. Заодно выполняет ход ботов и таймеры.
     */
    public function poll(array $actor, string $gameId, int $sinceVersion, int $sinceChat): array
    {
        $game = $this->games->findGameById($gameId);
        if ($game === null) {
            throw new \RuntimeException('Game not found');
        }
        $self = $this->games->findPlayerByGameAndUser($gameId, (int) $actor['sub']);
        if ($self === null && !$this->truthy($game['is_public'])) {
            throw new \RuntimeException('Forbidden');
        }
        if ($game['status'] === 'active' && $game['tick_at'] !== null && strtotime((string) $game['tick_at']) <= time()) {
            $this->tick($gameId);
            $game = $this->games->findGameById($gameId) ?? $game;
        }
        $chat = $self !== null ? $this->visibleChat($gameId, $sinceChat, (int) $self['id']) : [];
        if ((int) $game['version'] === $sinceVersion) {
            return ['changed' => false, 'version' => $sinceVersion, 'chat' => $chat];
        }
        return ['changed' => true, 'chat' => $chat] + $this->snapshot($game, $self, (int) $actor['sub']);
    }

    public function command(array $actor, string $gameId, array $cmd): array
    {
        $pdo = $this->games->pdo();
        $pdo->beginTransaction();
        try {
            $game = $this->games->lockGame($gameId);
            if ($game === null) {
                throw new \RuntimeException('Game not found');
            }
            $self = $this->games->findPlayerByGameAndUser($gameId, (int) $actor['sub']);
            if ($self === null) {
                throw new \RuntimeException('Forbidden');
            }
            if ($game['status'] !== 'active') {
                throw new \InvalidArgumentException('Игра не идёт');
            }
            $clientMsgId = substr((string) ($cmd['client_msg_id'] ?? ''), 0, 64);
            $state = $this->decodeState($game);
            $engine = new Engine($state, time());
            $engine->apply((int) $self['id'], $cmd);
            $this->persist($gameId, $engine, (int) $actor['sub'], (int) $self['id'], $clientMsgId !== '' ? $clientMsgId : null);
            $pdo->commit();
        } catch (GameError $e) {
            $pdo->rollBack();
            throw new \InvalidArgumentException($e->getMessage());
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $game = $this->games->findGameById($gameId);
        return $this->snapshot((array) $game, $self, (int) $actor['sub']);
    }

    /**
     * Для cron: двигает партии без открытых вкладок. Один шаг каждой «созревшей» партии.
     * @return int сколько партий обработано
     */
    public function tickDueGames(int $limit = 50, int $shard = 0, int $shards = 1): int
    {
        $ids = $this->games->listDueGameIds($limit, $shard, $shards);
        foreach ($ids as $id) {
            try {
                $this->tick($id);
            } catch (\Throwable $e) {
                // Одна сломанная партия не должна останавливать остальные: откладываем её на минуту.
                \Stain\Log::exception($e, 'сбой шага партии', ['game' => $id]);
                try {
                    $this->games->updateTickAt($id, time() + 60);
                } catch (\Throwable) {
                }
            }
        }
        return count($ids);
    }

    /** Один шаг сервера: боты и истёкшие таймеры. */
    private function tick(string $gameId): void
    {
        $pdo = $this->games->pdo();
        $pdo->beginTransaction();
        try {
            $game = $this->games->lockGame($gameId);
            if ($game === null || $game['status'] !== 'active' || $game['tick_at'] === null || strtotime((string) $game['tick_at']) > time()) {
                $pdo->commit();
                return;
            }
            $engine = new Engine($this->decodeState($game), time());
            if ($engine->tick()) {
                $this->persist($gameId, $engine, null, null, null);
            } else {
                $this->games->updateTickAt($gameId, $this->nextTickAt($engine->state()));
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('Game tick failed ' . $gameId . ': ' . $e->getMessage());
        }
    }

    private function persist(string $gameId, Engine $engine, ?int $actorUserId, ?int $actorPlayerId, ?string $clientMsgId): void
    {
        $state = $engine->state();
        $finished = $state['phase'] === 'finished';
        $winnerPlayerId = null;
        if ($finished && $state['winner'] !== null) {
            $winnerPlayerId = (int) $state['players'][$state['winner']]['id'];
        }
        $this->games->saveGameState($gameId, $state, $finished ? null : $this->nextTickAt($state), $finished ? 'finished' : null, $winnerPlayerId);
        if (!$finished && $this->push?->enabled()) {
            // Кого из людей теперь ждёт партия — тем через 20 с «ваш ход», если они ушли с сайта.
            $waiting = [];
            foreach ($state['players'] as $i => $p) {
                if (!$p['bot'] && !$p['out'] && array_diff($engine->actionsFor($i), ['trade_offer', 'resign']) !== []) {
                    $waiting[(int) $p['id']] = true;
                }
            }
            if ($waiting !== []) {
                $uids = [];
                foreach ($this->games->listPlayers($gameId) as $row) {
                    if (isset($waiting[(int) $row['id']]) && $row['user_id'] !== null) {
                        $uids[] = (int) $row['user_id'];
                    }
                }
                $this->push->queueTurn($uids, $gameId);
            }
        }
        $events = $engine->events();
        if ($events !== []) {
            $payload = ['events' => $events, 'round' => $state['round']];
            // Бросок — для проверки честности кубиков после окончания партии.
            $rec = Engine::diceRecord($state, $engine->rollNoAtStart());
            if ($rec !== null) {
                $payload['dice_rec'] = $rec;
            }
            $this->games->insertEvent($gameId, 'engine', $actorUserId, $actorPlayerId, $clientMsgId, $payload);
        }
        if ($finished) {
            \Stain\Log::info('партия завершена', ['game' => $gameId, 'round' => $state['round'], 'players' => count($state['players']), 'winner' => $winnerPlayerId]);
            foreach ($state['players'] as $p) {
                $this->games->updatePlayerFinalCash((int) $p['id'], (int) $p['cash'], (bool) $p['out']);
            }
            $this->applyRating($gameId, $state);
            $this->awardSeasonXp($gameId, $state);
        }
    }

    /**
     * Эло: победитель «выигрывает» у каждого другого живого игрока партии.
     * Рейтинг меняют только рейтинговые партии из очереди: за частным столом
     * с друзьями очки не «накрутить».
     */
    private function applyRating(string $gameId, array $state): void
    {
        if ($state['winner'] === null) {
            return;
        }
        $game = $this->games->findGameById($gameId);
        if ($game === null || empty($this->settings($game)['ranked'])) {
            return;
        }
        $userByPlayer = [];
        foreach ($this->games->listPlayers($gameId) as $row) {
            if (!$this->truthy($row['is_bot']) && $row['user_id'] !== null) {
                $userByPlayer[(int) $row['id']] = (int) $row['user_id'];
            }
        }
        if (count($userByPlayer) < 2) {
            return;
        }
        // Победители — игрок-победитель или вся его команда; каждый «выигрывает» у каждого проигравшего человека.
        $winners = [];
        $losers = [];
        foreach ($state['players'] as $i => $p) {
            $uid = $userByPlayer[(int) $p['id']] ?? null;
            if ($uid !== null) {
                self::isWinner($state, $i) ? $winners[] = $uid : $losers[] = $uid;
            }
        }
        if ($winners === [] || $losers === []) {
            return;
        }
        $ratings = $this->games->ratingsFor(array_values($userByPlayer));
        $deltas = [];
        foreach ($winners as $w) {
            foreach ($losers as $l) {
                [$dw, $dl] = self::eloPair($ratings[$w] ?? 1000, $ratings[$l] ?? 1000);
                $deltas[$w] = ($deltas[$w] ?? 0) + $dw;
                $deltas[$l] = ($deltas[$l] ?? 0) + $dl;
            }
        }
        foreach ($deltas as $userId => $d) {
            $this->games->addRating($userId, $d, $gameId);
        }
    }

    /** Победитель партии или союзник победителя в командной игре. */
    public static function isWinner(array $state, int $pi): bool
    {
        if ($state['winner'] === null) {
            return false;
        }
        if ($pi === (int) $state['winner']) {
            return true;
        }
        $team = $state['players'][$state['winner']]['team'] ?? null;
        return $team !== null && ($state['players'][$pi]['team'] ?? null) === $team;
    }

    /** Опыт сезонного пропуска всем живым участникам законченной партии. */
    private function awardSeasonXp(string $gameId, array $state): void
    {
        if ($this->shop === null) {
            return;
        }
        $humans = array_values(array_filter($this->games->listPlayers($gameId), fn(array $r): bool => !$this->truthy($r['is_bot']) && $r['user_id'] !== null));
        $statsById = [];
        $wonById = [];
        foreach ($state['players'] as $i => $p) {
            $statsById[(int) $p['id']] = $p['stats'] ?? [];
            $wonById[(int) $p['id']] = self::isWinner($state, $i);
        }
        $game = $this->games->findGameById($gameId);
        $gSettings = $game !== null ? $this->settings($game) : [];
        $eventBonus = is_array($gSettings['event'] ?? null) && (int) $state['round'] >= \Stain\Game\WeeklyEvent::MIN_ROUNDS;
        $indexById = [];
        foreach ($state['players'] as $i => $p) {
            $indexById[(int) $p['id']] = $i;
        }
        foreach ($humans as $row) {
            $won = $wonById[(int) $row['id']] ?? false;
            if ($this->achievements !== null && isset($indexById[(int) $row['id']])) {
                $gs = $this->games->userGameStats((int) $row['user_id']);
                $codes = \Stain\Game\Achievements::forGame($state, $indexById[(int) $row['id']], [
                    'ranked' => !empty($gSettings['ranked']), 'humans' => count($humans),
                    'event' => $gSettings['event']['code'] ?? null, 'played' => (int) $gs['played'], 'wins' => (int) $gs['wins'],
                ]);
                try {
                    $this->grantAchievements((int) $row['user_id'], $codes, $gameId);
                } catch (\Throwable $e) {
                    \Stain\Log::exception($e, 'достижения');
                }
            }
            $this->shop->awardGameXp((int) $row['user_id'], $won, count($humans) >= 2);
            try {
                $this->referrals?->checkReward((int) $row['user_id']);
            } catch (\Throwable $e) {
                \Stain\Log::exception($e, 'приглашения');
            }
            if ($eventBonus) {
                $this->shop->awardXp((int) $row['user_id'], \Stain\Game\WeeklyEvent::BONUS_XP);
                if (!empty($gSettings['event']['holiday'])) {
                    try {
                        $this->shop->progressHoliday((int) $row['user_id'], (string) $gSettings['event']['code']);
                    } catch (\Throwable $e) {
                        \Stain\Log::exception($e, 'праздник: награды');
                    }
                }
            }
            $metrics = ['games' => 1, 'wins' => $won ? 1 : 0] + array_map('intval', $statsById[(int) $row['id']] ?? []);
            $this->shop->progressQuests((int) $row['user_id'], $metrics);
        }
    }

    /** @return array{int,int} изменения рейтинга победителя и проигравшего */
    public static function eloPair(int $winner, int $loser, int $k = 32): array
    {
        $expected = 1 / (1 + 10 ** (($loser - $winner) / 400));
        $d = max(1, (int) round($k * (1 - $expected)));
        return [$d, -$d];
    }

    /** Партии игрока, в которые можно вернуться; my_turn — ждут его действия. */
    public function activeGamesFor(array $actor): array
    {
        $out = [];
        foreach ($this->games->listActiveGamesForUser((int) $actor['sub']) as $g) {
            $item = ['id' => (string) $g['id'], 'status' => (string) $g['status'], 'board' => (string) ($g['board_name'] ?? ''), 'my_turn' => false];
            if ($g['status'] === 'active' && $g['state'] !== null) {
                $state = $this->decodeState($g);
                $e = new Engine($state, time());
                $pi = $e->playerIndex((int) $g['player_id']);
                if ($pi < 0 || $state['players'][$pi]['out'] || $state['phase'] === 'finished') {
                    continue;
                }
                $item['my_turn'] = array_diff($e->actionsFor($pi), ['trade_offer', 'resign']) !== [];
            }
            $out[] = $item;
        }
        return $out;
    }

    /** Данные страницы профиля: статистика, рейтинг, таблица лидеров. */
    public function profileStats(array $actor): array
    {
        $user = $this->users->findById((int) $actor['sub']);
        $stats = $this->games->userGameStats((int) $actor['sub']);
        return [
            'rating' => (int) ($user['rating'] ?? 1000),
            'league' => MatchService::league((int) ($user['rating'] ?? 1000)),
            'played' => (int) $stats['played'],
            'wins' => (int) $stats['wins'],
            'win_rate' => $stats['played'] > 0 ? (int) round($stats['wins'] * 100 / $stats['played']) : 0,
            'best_cash' => (int) $stats['best_cash'],
            'played_online' => (int) $stats['played_online'],
            'top' => $this->games->topRatings(10),
            'recent' => array_slice($this->games->listGamesForUser((int) $actor['sub'], 8), 0, 8),
        ];
    }

    /** Когда серверу снова «походить»: скоро, если ждём бота, иначе — по таймеру. */
    private function nextTickAt(array $state): ?int
    {
        if ($state['phase'] === 'finished') {
            return null;
        }
        $soon = (int) $state['last_action'] + 1;
        foreach ($state['trades'] as $t) {
            if ($t['status'] === 'open' && $state['players'][$t['to']]['bot']) {
                return $soon;
            }
        }
        if ($state['phase'] === 'auction') {
            foreach ($state['pending']['active'] as $pi) {
                if ($state['players'][$pi]['bot'] && $state['pending']['bidder'] !== $pi) {
                    return $soon;
                }
            }
            return (int) $state['deadline'];
        }
        $actor = $state['phase'] === 'debt' ? (int) $state['pending']['debtor'] : (int) $state['turn'];
        if ($state['players'][$actor]['bot']) {
            return $soon;
        }
        return (int) $state['deadline'];
    }

    private function snapshot(array $game, ?array $self, int $userId): array
    {
        $out = [
            'version' => (int) $game['version'],
            'status' => (string) $game['status'],
            'is_creator' => (int) $game['created_by'] === $userId,
            'self_player_id' => $self !== null ? (int) $self['id'] : null,
        ];
        if ($game['status'] === 'waiting' || $game['state'] === null) {
            $settings = $this->settings($game);
            $out['lobby'] = [
                'players' => array_map(static fn(array $p): array => ['id' => (int) $p['id'], 'name' => $p['nickname_snapshot']], $this->games->listPlayers((string) $game['id'])),
                'max_players' => (int) $game['max_players'],
                'bots' => (int) $settings['bots'],
                'rules' => $settings['rules'],
                'board' => $game['board_template_id'] ? $this->loadBoard((int) $game['board_template_id']) : null,
            ];
            return $out;
        }
        $state = $this->decodeState($game);
        $out['state'] = Engine::view($state, $self !== null ? (int) $self['id'] : null);
        // Учебная партия (все соперники — боты): подсказка, как сыграл бы обычный бот.
        $me = (int) $out['state']['me'];
        if ($me >= 0 && $state['phase'] !== 'finished') {
            $humans = count(array_filter($state['players'], static fn(array $p): bool => !$p['bot']));
            if ($humans === 1) {
                $out['advice'] = Bot::advice($state, $me);
            }
        }
        if ($game['status'] === 'finished' && $self !== null && $this->achievements !== null) {
            $out['achievements'] = array_map(static fn(string $c): array => ['code' => $c] + \Stain\Game\Achievements::LIST[$c],
                array_values(array_filter($this->achievements->forGame($userId, (string) $game['id']), static fn($c) => isset(\Stain\Game\Achievements::LIST[$c]))));
        }
        $ev = $this->settings($game)['event'] ?? null;
        if (is_array($ev)) {
            $out['event'] = ['code' => (string) $ev['code'], 'title' => (string) $ev['title']];
        }
        $tour = $this->settings($game)['tournament'] ?? null;
        if (is_array($tour)) {
            $out['tournament'] = ['id' => (int) $tour['id'], 'round' => (int) $tour['round'], 'title' => (string) $tour['title']];
        }
        if (!empty($this->settings($game)['ranked'])) {
            $out['ranked'] = true;
            if ($game['status'] === 'finished') {
                $out['rating'] = $this->games->ratingDeltasForGame((string) $game['id']);
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ чат и приглашения

    public function postChat(array $actor, string $gameId, string $message, ?int $toPlayerId = null): array
    {
        $message = trim(preg_replace('/\s+/u', ' ', $message) ?? '');
        if ($message === '' || mb_strlen($message) > 300) {
            throw new \InvalidArgumentException('Сообщение должно быть от 1 до 300 символов');
        }
        $player = $this->games->findPlayerByGameAndUser($gameId, (int) $actor['sub']);
        if ($player === null) {
            throw new \RuntimeException('Forbidden');
        }
        $this->moderation?->assertCanChat((int) $actor['sub']);
        $game = $this->games->findGameById($gameId);
        $settings = $this->settings((array) $game);
        if (($settings['chat_filter'] ?? true) !== false) {
            $message = ChatFilter::clean($message);
        }
        return $this->games->createChatMessage($gameId, (int) $player['id'], $toPlayerId, $toPlayerId !== null, $message);
    }

    /** Быстрые реакции: доступны и при запрете чата, одна в REACTION_PAUSE секунд. */
    public const REACTIONS = ['like' => '👍', 'clap' => '👏', 'laugh' => '😂', 'wow' => '😮', 'oops' => '😅', 'deal' => '🤝', 'fire' => '🔥', 'money' => '💸'];
    public const REACTION_PAUSE = 3;

    public function postReaction(array $actor, string $gameId, string $code): array
    {
        if (!isset(self::REACTIONS[$code])) {
            throw new \InvalidArgumentException('Неизвестная реакция');
        }
        $player = $this->games->findPlayerByGameAndUser($gameId, (int) $actor['sub']);
        $game = $this->games->findGameById($gameId);
        if ($player === null || $game === null) {
            throw new \RuntimeException('Forbidden');
        }
        if ($game['status'] !== 'active') {
            throw new \InvalidArgumentException('Реакции доступны во время партии');
        }
        $since = $this->games->secondsSinceReaction((int) $player['id']);
        if ($since !== null && $since < self::REACTION_PAUSE) {
            throw new \InvalidArgumentException('Не так часто');
        }
        $row = $this->games->createChatMessage($gameId, (int) $player['id'], null, false, $code, 'react');
        return ['id' => (int) $row['id']];
    }

    private function visibleChat(string $gameId, int $sinceId, int $selfPlayerId): array
    {
        $rows = $this->games->listChatSince($gameId, $sinceId);
        return array_values(array_filter(array_map(static fn(array $r): array => [
            'id' => (int) $r['id'],
            'from' => $r['from_player_id'] !== null ? (int) $r['from_player_id'] : null,
            'to' => $r['to_player_id'] !== null ? (int) $r['to_player_id'] : null,
            'author' => (string) ($r['author'] ?? ''),
            'text' => (string) $r['message'],
            'kind' => (string) ($r['kind'] ?? 'text'),
            'at' => (string) $r['created_at'],
        ], $rows), static fn(array $m): bool => $m['to'] === null || $m['to'] === $selfPlayerId || $m['from'] === $selfPlayerId));
    }

    /** Последний ожидающий стол, который создал пользователь (за 6 часов). */
    public function myWaitingTable(array $actor): ?string
    {
        foreach ($this->games->listActiveGamesForUser((int) $actor['sub'], 10) as $g) {
            if ($g['status'] === 'waiting' && (int) $g['created_by'] === (int) $actor['sub']) {
                $full = $this->games->findGameById((string) $g['id']);
                if ($full !== null && count($this->games->listPlayers((string) $g['id'])) < (int) $full['max_players']) {
                    return (string) $g['id'];
                }
            }
        }
        return null;
    }

    /** Активные именные приглашения пользователю: кто зовёт и куда (для плашки на сайте). */
    public function pendingInvitesFor(array $actor): array
    {
        return array_map(static fn(array $r): array => [
            'token' => (string) $r['token'], 'game_id' => (string) $r['game_id'], 'from' => (string) ($r['from_nickname'] ?? ''),
        ], $this->games->listActiveInvitesForUser((int) $actor['sub']));
    }

    public function createInvite(array $actor, string $gameId, ?string $nickname): array
    {
        $player = $this->games->findPlayerByGameAndUser($gameId, (int) $actor['sub']);
        if ($player === null) {
            throw new \RuntimeException('Forbidden');
        }
        $invitedUserId = null;
        if ($nickname !== null && trim($nickname) !== '') {
            $user = $this->users->findByNicknameIgnoreCase(trim($nickname));
            if ($user === null) {
                throw new \InvalidArgumentException('Пользователь с таким никнеймом не найден');
            }
            $invitedUserId = (int) $user['id'];
        }
        $token = bin2hex(random_bytes(18));
        $invite = $this->games->createInvite($gameId, $token, (int) $actor['sub'], $invitedUserId);
        if ($invitedUserId !== null) {
            $this->push?->queueInvite($invitedUserId, $gameId, $this->nick($actor), '/game/' . $gameId . '?invite=' . $token);
        }
        return $invite;
    }

    public function listMyInvites(array $actor): array
    {
        return $this->games->listActiveInvitesForUser((int) $actor['sub']);
    }

    /** Страница «Смотреть»: идущие публичные партии. */
    public function watchList(): array
    {
        $map = function (array $g): array {
            $names = json_decode((string) $g['names'], true) ?: [];
            $bots = json_decode((string) $g['bots'], true) ?: [];
            return [
                'id' => (string) $g['id'],
                'board' => (string) ($g['board_name'] ?? ''),
                'mode' => Engine::MODES[$g['mode'] ?? 'classic']['title'] ?? 'Классика',
                'round' => (int) $g['round'],
                'players' => array_map(static fn($n, $b) => ['name' => (string) $n, 'bot' => (bool) $b], $names, $bots),
                'at' => (string) ($g['started_at'] ?? ''),
            ];
        };
        return ['live' => array_map($map, $this->games->listWatchable('active', 30))];
    }

    /**
     * Данные для проверки кубиков законченной партии: раскрытый seed, отпечаток и все броски по номерам.
     * Доступно участникам и всем для публичных партий.
     */
    public function diceCheck(array $actor, string $gameId): array
    {
        $game = $this->games->findGameById($gameId);
        if ($game === null) {
            throw new \RuntimeException('Game not found');
        }
        $self = $this->games->findPlayerByGameAndUser($gameId, (int) $actor['sub']);
        if ($self === null && !$this->truthy($game['is_public'])) {
            throw new \RuntimeException('Forbidden');
        }
        if ($game['status'] !== 'finished' || $game['state'] === null) {
            throw new \InvalidArgumentException('Проверить кубики можно после окончания партии');
        }
        $state = $this->decodeState($game);
        return [
            'seed' => $state['seed'],
            'seed_hash' => $state['seed_hash'],
            'roll_no' => (int) $state['roll_no'],
            'rolls' => $this->games->listDiceRecords($gameId),
            // Редкие происшествия проверяются по тому же зерну: какие круги и что выпало.
            'incidents' => [
                'on' => !empty($state['rules']['incidents']),
                'rounds' => (int) $state['round'],
                'from' => Engine::INCIDENT_FROM_ROUND,
                'chance' => Engine::INCIDENT_CHANCE,
                'max' => Engine::INCIDENT_MAX,
                'base' => Engine::INCIDENT_BASE,
                'codes' => array_keys(Engine::INCIDENTS),
                'list' => array_values($state['incidents'] ?? []),
            ],
        ];
    }

    public function listGamesForUser(array $actor): array
    {
        return $this->games->listGamesForUser((int) $actor['sub']);
    }

    /**
     * Страница «Мои игры»: карточки партий с тем, что важно игроку — чей ход, соперники,
     * место и капитал по кругам (для графика), плюс общая статистика.
     * @return array{live: list<array>, done: list<array>, stats: array}
     */
    public function myGamesPage(array $actor): array
    {
        $uid = (int) $actor['sub'];
        $live = [];
        $done = [];
        foreach ($this->games->listGamesForUser($uid, 60) as $g) {
            $card = $this->gameCard($g);
            if ($card === null) {
                continue;
            }
            if (in_array($card['status'], ['waiting', 'active'], true)) {
                $live[] = $card;
            } else {
                $done[] = $card;
            }
        }
        // Сначала партии, где ждут вашего хода
        usort($live, static fn(array $a, array $b): int => [$b['my_turn'], $b['status'] === 'active'] <=> [$a['my_turn'], $a['status'] === 'active']);
        $stats = $this->games->userGameStats($uid);
        return ['live' => $live, 'done' => array_slice($done, 0, 30), 'stats' => [
            'played' => (int) $stats['played'],
            'wins' => (int) $stats['wins'],
            'win_rate' => $stats['played'] > 0 ? (int) round($stats['wins'] * 100 / $stats['played']) : 0,
            'best_cash' => (int) $stats['best_cash'],
        ]];
    }

    private function gameCard(array $g): ?array
    {
        $status = (string) ($g['status'] ?? '');
        if ($status === 'cancelled') {
            return null;
        }
        $card = [
            'id' => (string) $g['id'],
            'status' => $status,
            'board' => (string) (($g['board_template_name'] ?? '') ?: 'Поле'),
            'art' => null,
            'mode' => 'classic',
            'mode_title' => Engine::MODES['classic']['title'],
            'round' => 0,
            'players' => [],
            'max' => (int) ($g['max_players'] ?? 0),
            'count' => (int) ($g['players_count'] ?? 0),
            'my_turn' => false,
            'turn_name' => null,
            'place' => null,
            'won' => false,
            'worth' => null,
            'peak' => 0,
            'buys' => 0,
            'out_round' => null,
            'out_how' => null,
            'winner' => null,
            'standings' => [],
            'date' => (string) (($g['finished_at'] ?? null) ?: (($g['started_at'] ?? null) ?: ($g['created_at'] ?? ''))),
        ];
        $theme = (string) ($g['board_theme'] ?? '');
        $card['art'] = $theme !== '' ? self::boardArt($theme) : null;
        $settings = is_string($g['settings'] ?? null) ? (json_decode($g['settings'], true) ?: []) : (array) ($g['settings'] ?? []);
        $mode = (string) ($settings['mode'] ?? ($settings['rules']['mode'] ?? 'classic'));
        if (isset(Engine::MODES[$mode])) {
            $card['mode'] = $mode;
            $card['mode_title'] = Engine::MODES[$mode]['title'];
        }
        if (($g['state'] ?? null) === null) {
            return $card;
        }
        try {
            $state = $this->decodeState($g);
        } catch (\Throwable) {
            return $card;
        }
        $e = new Engine($state, time());
        $me = $e->playerIndex((int) ($g['my_player_id'] ?? 0));
        $mode = (string) ($state['rules']['mode'] ?? 'classic');
        if (isset(Engine::MODES[$mode])) {
            $card['mode'] = $mode;
            $card['mode_title'] = Engine::MODES[$mode]['title'];
        }
        $theme = (string) ($state['board']['theme'] ?? '');
        if ($theme !== '') {
            $card['art'] = self::boardArt($theme);
        }
        $card['round'] = (int) ($state['round'] ?? 0);
        foreach ($state['players'] as $i => $p) {
            $card['players'][] = ['name' => (string) $p['name'], 'color' => (int) ($p['color'] ?? $i), 'bot' => (bool) ($p['bot'] ?? false),
                'out' => (bool) ($p['out'] ?? false), 'me' => $i === $me, 'turn' => $status === 'active' && $i === (int) ($state['turn'] ?? -1)];
        }
        $card['count'] = count($state['players']);
        if ($me >= 0) {
            $card['worth'] = $e->netWorth($me);
            $card['buys'] = (int) ($state['players'][$me]['stats']['buys'] ?? 0);
            foreach ($state['history'] ?? [] as $pt) {
                $w = (int) ($pt['w'][$me] ?? 0);
                $card['peak'] = max($card['peak'], $w);
                if ($w > 0) {
                    $card['out_round'] = max(1, (int) $pt['r']);
                }
            }
            if (!empty($state['players'][$me]['out'])) {
                // Новые партии хранят круг и причину выбывания; для старых — по графику капитала и журналу.
                $card['out_round'] = (int) ($state['players'][$me]['out_round'] ?? 0) ?: ($card['out_round'] ?? 1);
                $card['out_how'] = $state['players'][$me]['out_how'] ?? self::outReason($state, $me);
            } else {
                $card['out_round'] = null;
            }
        }
        if ($status === 'active' && ($state['phase'] ?? '') !== 'finished') {
            $turn = (int) ($state['turn'] ?? -1);
            $card['turn_name'] = isset($state['players'][$turn]) ? (string) $state['players'][$turn]['name'] : null;
            if ($me >= 0 && !$state['players'][$me]['out']) {
                $card['my_turn'] = array_diff($e->actionsFor($me), ['trade_offer', 'resign']) !== [];
            }
        }
        if (($status === 'finished' || ($state['phase'] ?? '') === 'finished') && $me >= 0) {
            $card['status'] = 'finished';
            $order = Engine::placings($state);
            $place = array_search($me, $order, true);
            $card['place'] = $place === false ? null : $place + 1;
            $card['won'] = $card['place'] === 1;
            foreach ($order as $k => $i) {
                $p = $state['players'][$i];
                $card['standings'][] = ['place' => $k + 1, 'name' => (string) $p['name'], 'color' => (int) ($p['color'] ?? $i),
                    'bot' => (bool) ($p['bot'] ?? false), 'me' => $i === $me];
            }
            $winner = $state['winner'] ?? null;
            if ($winner !== null && $winner !== $me && isset($state['players'][$winner])) {
                $card['winner'] = (string) $state['players'][$winner]['name'];
            }
        }
        return $card;
    }

    /**
     * Как игрок выбыл, по журналу партии: сдался, пропустил три хода или обанкротился.
     * Журнал хранит последние записи, поэтому для давних выбываний ответ может быть неизвестен (null).
     */
    private static function outReason(array $state, int $pi): ?string
    {
        $log = array_values($state['log'] ?? []);
        foreach ($log as $k => $entry) {
            if (($entry['k'] ?? '') !== 'out' || (int) ($entry['x']['pi'] ?? -1) !== $pi) {
                continue;
            }
            $prev = $log[$k - 1] ?? null;
            if ($prev !== null && ($prev['k'] ?? '') === 'out' && !isset($prev['x'])) {
                $before = $log[$k - 2] ?? null;
                return $before !== null && ($before['k'] ?? '') === 'afk' && str_contains((string) ($before['m'] ?? ''), 'три хода') ? 'afk' : 'resign';
            }
            return 'bankrupt';
        }
        return null;
    }

    public function adminGamesDashboard(array $actor): array
    {
        $this->requireAdmin($actor);
        return [
            'today_count' => $this->games->countGamesToday(),
            'all_count' => $this->games->countGamesAll(),
            'today_games' => $this->games->listGamesToday(),
            'all_games' => $this->games->listGamesAll(),
        ];
    }

    // ------------------------------------------------------------------ поля

    public function loadBoard(int $templateId): array
    {
        $cells = $this->games->listBoardCells($templateId);
        if ($cells === []) {
            return Board::classic();
        }
        $board = Board::fromRows($cells, $this->games->listBoardLinks($templateId));
        $theme = (string) ($this->games->findBoardTemplateById($templateId)['theme'] ?? '');
        if (BoardThemes::exists($theme)) {
            $board['theme'] = $theme;
            $board['labels'] = BoardThemes::labels($theme);
            $art = self::boardArt($theme);
            if ($art !== null) {
                $board['art'] = $art;
            }
        }
        return $board;
    }

    /** Иллюстрация тематического поля, если художник её положил: public/assets/boards/{тема}.svg|webp|png. */
    public static function boardArt(string $theme): ?string
    {
        foreach (['svg', 'webp', 'png'] as $ext) {
            $file = '/assets/boards/' . $theme . '.' . $ext;
            if (is_file(dirname(__DIR__, 2) . '/public' . $file)) {
                return $file;
            }
        }
        return null;
    }

    public function listBoardTemplates(array $actor): array
    {
        $this->requireAdmin($actor);
        return $this->games->listBoardTemplates();
    }

    /** Поля для выбора при создании игры (с превью). */
    public function listBoardTemplatesForNewGame(array $actor): array
    {
        if (!isset($actor['sub'])) {
            throw new \RuntimeException('Unauthorized');
        }
        $rows = ($actor['role'] ?? '') === 'admin' ? $this->games->listBoardTemplates() : $this->games->listBoardTemplatesForUser((int) $actor['sub']);
        $out = [];
        foreach ($rows as $row) {
            $board = $this->loadBoard((int) $row['id']);
            $branches = count(array_filter($board['links'], static fn(array $o): bool => count($o) > 1));
            $out[] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'description' => (string) ($row['description'] ?? ''),
                'published' => $this->truthy($row['is_published']),
                'author' => $this->truthy($row['is_player_board'] ?? false) ? (string) ($row['author'] ?? '') : '',
                'cells' => count($board['cells']),
                'branches' => $branches,
                'valid' => Board::publishErrors($board) === [],
                'preview' => array_map(static fn(array $c): array => [$c['x'], $c['y'], $c['type'], $c['group']], array_values($board['cells'])),
                'theme' => (string) ($board['theme'] ?? ''),
                'icon' => isset($board['theme']) ? self::boardArt($board['theme'] . '-icon') : null,
            ];
        }
        usort($out, static fn($a, $b) => ($b['branches'] <=> $a['branches']) ?: strcmp($a['name'], $b['name']));
        return $out;
    }

    public function createBoardTemplate(array $actor, array $data): array
    {
        $this->requireAdmin($actor);
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new \InvalidArgumentException('Укажите название доски');
        }
        return $this->games->createBoardTemplate((int) $actor['sub'], $name, (bool) ($data['is_published'] ?? false));
    }

    /** Данные редактора: поле в формате движка. */
    public function getBoardEditorData(array $actor, ?int $templateId): array
    {
        $this->requireBoardAuthor($actor);
        if ($templateId === null) {
            return ['template' => null, 'board' => ['cells' => [], 'links' => []]];
        }
        $tpl = $this->editableTemplate($actor, $templateId);
        return ['template' => $tpl, 'board' => $this->loadBoard($templateId)];
    }

    // ------------------------------------------------------------------ поля игроков

    public const PLAYER_BOARDS_MAX = 5;

    /** Рисовать поля могут админ и подписчики «Моностейн+». */
    public function canAuthorBoards(array $actor): bool
    {
        return ($actor['role'] ?? '') === 'admin' || ($this->shop?->hasPlus((int) $actor['sub']) ?? false);
    }

    private function requireBoardAuthor(array $actor): void
    {
        if (!$this->canAuthorBoards($actor)) {
            throw new \InvalidArgumentException('Свои поля доступны с подпиской «Моностейн+»');
        }
    }

    /** Шаблон, который этот пользователь может править: админ — любой, игрок — только свой. */
    private function editableTemplate(array $actor, int $templateId): array
    {
        $tpl = $this->games->findBoardTemplateById($templateId);
        if ($tpl === null) {
            throw new \RuntimeException('Not found');
        }
        if (($actor['role'] ?? '') !== 'admin' && ((int) $tpl['created_by'] !== (int) $actor['sub'] || !$this->truthy($tpl['is_player_board'] ?? false))) {
            throw new \RuntimeException('Not found');
        }
        return $tpl;
    }

    /** Мои поля (страница /boards): статус проверки и замечание модератора. */
    public function myBoards(array $actor): array
    {
        return array_map(fn(array $t): array => [
            'id' => (int) $t['id'],
            'name' => (string) $t['name'],
            'published' => $this->truthy($t['is_published']),
            'review_status' => (string) ($t['review_status'] ?? 'none'),
            'review_note' => $t['review_note'] ?? null,
        ], $this->games->listBoardTemplatesByOwner((int) $actor['sub']));
    }

    public function boardsForReview(array $actor): array
    {
        $this->requireAdmin($actor);
        return $this->games->listBoardsForReview();
    }

    /** Решение модератора по полю игрока: опубликовать или вернуть с замечанием. */
    public function reviewBoard(array $actor, int $templateId, bool $approve, string $note): void
    {
        $this->requireAdmin($actor);
        $tpl = $this->games->findBoardTemplateById($templateId);
        if ($tpl === null || ($tpl['review_status'] ?? '') !== 'pending') {
            throw new \InvalidArgumentException('Поле не ждёт проверки');
        }
        $note = mb_substr(trim($note), 0, 500);
        if (!$approve && $note === '') {
            throw new \InvalidArgumentException('Напишите автору, что исправить');
        }
        if ($approve && Board::publishErrors($this->loadBoard($templateId)) !== []) {
            throw new \InvalidArgumentException('В поле есть ошибки проверки — его нельзя опубликовать');
        }
        $this->games->setBoardReview($templateId, $approve ? 'approved' : 'rejected', $note !== '' ? $note : null, $approve);
        \Stain\Log::info('поле игрока: проверка', ['board' => $templateId, 'approve' => $approve, 'by' => (int) $actor['sub']]);
    }

    /**
     * Сохраняет поле из редактора.
     * @param array $data name, description, is_published, board{cells:{pos:{...}}, links:{pos:[...]}}
     * @return array{id:int,name:string,errors:string[]}
     */
    public function saveBoard(array $actor, array $data, ?int $templateId): array
    {
        $this->requireBoardAuthor($actor);
        $isAdmin = ($actor['role'] ?? '') === 'admin';
        if ($templateId !== null) {
            $this->editableTemplate($actor, $templateId);
        } elseif (!$isAdmin && count($this->games->listBoardTemplatesByOwner((int) $actor['sub'])) >= self::PLAYER_BOARDS_MAX) {
            throw new \InvalidArgumentException('Можно держать до ' . self::PLAYER_BOARDS_MAX . ' своих полей');
        }
        $name = mb_substr(trim((string) ($data['name'] ?? '')), 0, 120);
        if ($name === '') {
            throw new \InvalidArgumentException('Укажите название поля');
        }
        // У админа флаг — «опубликовать», у игрока — «отправить на проверку»: сам игрок не публикует.
        $published = $this->truthy($data['is_published'] ?? false);
        $submit = !$isAdmin && $published;
        if (!$isAdmin) {
            $published = false;
            if (preg_match('~https?://|www\.|\.(ru|com|net|org)\b~iu', $name . json_encode($data['board'] ?? [], JSON_UNESCAPED_UNICODE)) === 1) {
                throw new \InvalidArgumentException('Ссылки и адреса сайтов в поле запрещены');
            }
        }
        $board = $this->boardFromInput($data['board'] ?? []);
        $errors = Board::publishErrors($board);
        if (($published || $submit) && $errors !== []) {
            throw new \InvalidArgumentException(($submit ? 'Отправить на проверку' : 'Опубликовать') . ' нельзя: ' . implode('; ', array_slice($errors, 0, 3)));
        }
        $same = $this->games->findBoardTemplateByName($name);
        if ($same !== null && (int) $same['id'] !== (int) ($templateId ?? 0)) {
            throw new \InvalidArgumentException('Поле с таким названием уже существует');
        }
        $pdo = $this->games->pdo();
        $pdo->beginTransaction();
        try {
            if ($templateId === null) {
                $templateId = (int) ($this->games->createBoardTemplate((int) $actor['sub'], $name, $published)['id'] ?? 0);
            } else {
                if ($this->games->findBoardTemplateById($templateId) === null) {
                    throw new \RuntimeException('Not found');
                }
                $this->games->updateBoardTemplateMeta($templateId, $name, $published);
            }
            $this->writeBoard($templateId, $board);
            if (!$isAdmin) {
                // Любая правка поля игрока снимает его с публикации до новой проверки.
                $this->games->markPlayerBoard($templateId);
                $this->games->setBoardReview($templateId, $submit ? 'pending' : 'none', null, false);
            } elseif ($published) {
                $this->games->setBoardReview($templateId, 'approved', null, true);
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['id' => $templateId, 'name' => $name, 'errors' => $errors, 'review_status' => $isAdmin ? null : ($submit ? 'pending' : 'none')];
    }

    /** Разбирает поле из JSON редактора: нормализует клетки, отбрасывает битые связи. */
    private function boardFromInput(mixed $raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true) ?: [];
        }
        $cells = [];
        foreach ((array) ($raw['cells'] ?? []) as $pos => $c) {
            $pos = (int) $pos;
            if ($pos < 0 || $pos > 999 || !is_array($c)) {
                continue;
            }
            $c['x'] = max(0, min(30, (int) ($c['x'] ?? 0)));
            $c['y'] = max(0, min(30, (int) ($c['y'] ?? 0)));
            $cells[$pos] = Board::normalizeCell($c);
        }
        $links = [];
        foreach ((array) ($raw['links'] ?? []) as $from => $outs) {
            $from = (int) $from;
            if (!isset($cells[$from])) {
                continue;
            }
            foreach ((array) $outs as $to) {
                $to = (int) $to;
                if (isset($cells[$to]) && $to !== $from && !in_array($to, $links[$from] ?? [], true)) {
                    $links[$from][] = $to;
                }
            }
        }
        if (count($cells) > 300) {
            throw new \InvalidArgumentException('Слишком много клеток (максимум 300)');
        }
        return ['cells' => $cells, 'links' => $links];
    }

    /**
     * Тест-прогон поля ботами: несколько партий без БД, статистика длины и посещаемость клеток.
     * @return array{errors:string[],games:array,landings:array<int,int>}
     */
    public function simulateBoard(array $actor, array $data): array
    {
        $this->requireBoardAuthor($actor);
        $board = $this->boardFromInput($data['board'] ?? []);
        $errors = Board::validate($board);
        if ($errors !== []) {
            return ['errors' => $errors, 'games' => [], 'landings' => []];
        }
        $gamesCount = max(1, min(5, (int) ($data['games'] ?? 3)));
        $playersCount = max(2, min(8, (int) ($data['players'] ?? 4)));
        $landings = [];
        $games = [];
        $started = microtime(true);
        for ($g = 0; $g < $gamesCount; $g++) {
            $players = [];
            for ($i = 1; $i <= $playersCount; $i++) {
                $players[] = ['id' => $i, 'name' => 'Бот ' . $i, 'bot' => true];
            }
            $now = 1_000_000;
            $state = Engine::create($board, $players, ['turn_seconds' => 30], FairDice::newSeed(), $now);
            $prev = array_column($state['players'], 'pos');
            $ticks = 0;
            while ($state['phase'] !== 'finished' && $state['round'] <= 250 && $ticks < 20000 && microtime(true) - $started < 6) {
                $now += 2;
                $e = new Engine($state, $now);
                $e->tick();
                $state = $e->state();
                $ticks++;
                foreach ($state['players'] as $i => $p) {
                    // Остановка на развилке посреди хода — не посещение.
                    if ($p['pos'] !== $prev[$i] && !($state['phase'] === 'branch' && $state['turn'] === $i)) {
                        $landings[$p['pos']] = ($landings[$p['pos']] ?? 0) + 1;
                        $prev[$i] = $p['pos'];
                    }
                }
            }
            $winner = $state['winner'] !== null ? $state['players'][$state['winner']]['name'] : null;
            $games[] = ['rounds' => (int) $state['round'], 'finished' => $state['phase'] === 'finished', 'winner' => $winner];
        }
        return ['errors' => [], 'games' => $games, 'landings' => $landings];
    }

    private function writeBoard(int $templateId, array $board): void
    {
        $rows = [];
        foreach ($board['cells'] as $pos => $c) {
            $rows[] = [
                'position' => (int) $pos,
                'cell_type' => $c['type'],
                'title' => $c['name'],
                'buy_price' => $c['price'],
                'rent_rules' => array_filter([
                    'table' => $c['type'] === 'property' ? $c['rent'] : null,
                    'building_cost' => $c['type'] === 'property' ? $c['house'] : null,
                    'tax' => $c['type'] === 'tax' ? $c['tax'] : null,
                ], static fn($v) => $v !== null),
                'extra_json' => ['x' => $c['x'], 'y' => $c['y'], 'group' => $c['group']],
            ];
        }
        $this->games->replaceBoardCells($templateId, $rows);
        $this->games->replaceBoardLinks($templateId, $board['links']);
    }

    /**
     * Создаёт встроенные поля «Классическое кольцо» и «Город с развилками», если их нет,
     * и перезаписывает их, если в базе старая версия (Board::BUILTIN_VERSION) или нет связей.
     * @return array{id:int,created:bool}
     */
    public function ensureClassicBoardTemplate(int $ownerUserId): array
    {
        $result = ['id' => 0, 'created' => false];
        foreach ([self::CLASSIC_TEMPLATE_NAME => Board::classic(), self::CROSSROADS_TEMPLATE_NAME => Board::crossroads()] as $name => $board) {
            $tpl = $this->games->findBoardTemplateByName($name);
            if ($tpl !== null && $this->games->listBoardLinks((int) $tpl['id']) !== [] && (int) ($tpl['builtin_version'] ?? 0) >= Board::BUILTIN_VERSION) {
                $result['id'] = $result['id'] ?: (int) $tpl['id'];
                continue;
            }
            if ($tpl === null) {
                $tpl = $this->games->createBoardTemplate($ownerUserId, $name, true);
            }
            $this->writeBoard((int) $tpl['id'], $board);
            $this->games->setBuiltinVersion((int) $tpl['id'], Board::BUILTIN_VERSION);
            $result['id'] = $result['id'] ?: (int) $tpl['id'];
            $result['created'] = true;
        }
        // Тематические поля ищем по коду темы, а не по имени: игрок мог назвать своё поле так же.
        foreach (array_keys(BoardThemes::THEMES) as $code) {
            $tpl = $this->games->findBoardTemplateByTheme($code);
            if ($tpl !== null && (int) ($tpl['builtin_version'] ?? 0) >= Board::BUILTIN_VERSION) {
                continue;
            }
            if ($tpl === null) {
                $name = BoardThemes::THEMES[$code]['title'];
                if ($this->games->findBoardTemplateByName($name) !== null) {
                    $name .= ' (встроенное)';
                }
                $tpl = $this->games->createBoardTemplate($ownerUserId, $name, true);
                $this->games->setBoardTheme((int) $tpl['id'], $code);
            }
            $this->writeBoard((int) $tpl['id'], Board::themed($code));
            $this->games->setBuiltinVersion((int) $tpl['id'], Board::BUILTIN_VERSION);
            $result['created'] = true;
        }
        return $result;
    }

    // ------------------------------------------------------------------ служебное

    private function decodeState(array $game): array
    {
        $state = $game['state'];
        if (is_string($state)) {
            $state = json_decode($state, true, 512, JSON_THROW_ON_ERROR);
        }
        return self::restoreIntKeys($state);
    }

    /** JSON превращает ключи-числа в строки; возвращаем целые ключи там, где они важны. */
    private static function restoreIntKeys(array $s): array
    {
        foreach (['props', 'trades'] as $k) {
            $fixed = [];
            foreach ($s[$k] ?? [] as $key => $v) {
                $fixed[(int) $key] = $v;
            }
            $s[$k] = $fixed;
        }
        foreach (['cells', 'links'] as $k) {
            $fixed = [];
            foreach ($s['board'][$k] ?? [] as $key => $v) {
                $fixed[(int) $key] = $v;
            }
            $s['board'][$k] = $fixed;
        }
        return $s;
    }

    private function settings(array $game): array
    {
        $s = $game['settings'] ?? [];
        if (is_string($s)) {
            $s = json_decode($s, true) ?: [];
        }
        $s['bots'] = (int) ($s['bots'] ?? 0);
        $s['rules'] = Engine::normalizeRules((array) ($s['rules'] ?? []));
        return $s;
    }

    private function requireAdmin(array $actor): void
    {
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
    }

    private function nick(array $actor): string
    {
        $n = (string) ($actor['nickname'] ?? '');
        if ($n === '') {
            $user = $this->users->findById((int) $actor['sub']);
            $n = (string) ($user['nickname'] ?? ('user_' . (int) $actor['sub']));
        }
        return $n;
    }

    private function botName(int $seat): string
    {
        $names = ['Бот Аркадий', 'Бот Варвара', 'Бот Гоша', 'Бот Дуся', 'Бот Ефим', 'Бот Жанна', 'Бот Зиновий', 'Бот Ирма'];
        return $names[($seat - 1) % count($names)];
    }

    private function truthy(mixed $v): bool
    {
        if (is_bool($v)) {
            return $v;
        }
        return in_array(strtolower(trim((string) $v)), ['1', 't', 'true', 'yes', 'on'], true);
    }

    private function newUuidV4(): string
    {
        $d = random_bytes(16);
        $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
        $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }
}
