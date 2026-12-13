<?php
declare(strict_types=1);

namespace Stain\Repositories;

use PDO;

final class GameRepository
{
    public function __construct(private readonly PDO $pdo) {}

    public function createGame(string $gameId, int $createdBy, int $maxPlayers, bool $allowBots, ?int $boardTemplateId = null): array
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO games (id, created_by, board_template_id, max_players, allow_bots, status)
             VALUES (:id, :created_by, :board_template_id, :max_players, :allow_bots, :status)
             RETURNING *'
        );
        $stmt->bindValue(':id', $gameId);
        $stmt->bindValue(':created_by', $createdBy, PDO::PARAM_INT);
        $stmt->bindValue(':board_template_id', $boardTemplateId, $boardTemplateId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':max_players', $maxPlayers, PDO::PARAM_INT);
        $stmt->bindValue(':allow_bots', $allowBots, PDO::PARAM_BOOL);
        $stmt->bindValue(':status', 'waiting');
        $stmt->execute();

        return (array) $stmt->fetch();
    }

    public function findGameById(string $gameId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM games WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $gameId]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function listGamesForUser(int $userId, int $limit = 50): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT g.*,
                    gp.cash AS final_cash,
                    gp.id AS my_player_id,
                    gp.nickname_snapshot,
                    bt.name AS board_template_name,
                    bt.theme AS board_theme,
                    (
                      SELECT COUNT(*)::int
                      FROM game_players p2
                      WHERE p2.game_id = g.id
                    ) AS players_count
             FROM games g
             JOIN game_players gp ON gp.game_id = g.id
             LEFT JOIN game_board_templates bt ON bt.id = g.board_template_id
             WHERE gp.user_id = :user_id
             ORDER BY g.created_at DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':user_id', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll() ?: [];
    }

    public function createPlayer(string $gameId, ?int $userId, int $seatNo, string $nickname, bool $isBot = false): array
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO game_players (game_id, user_id, seat_no, nickname_snapshot, is_bot)
             VALUES (:game_id, :user_id, :seat_no, :nickname, :is_bot)
             RETURNING *'
        );
        $stmt->bindValue(':game_id', $gameId);
        $stmt->bindValue(':user_id', $userId, $userId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':seat_no', $seatNo, PDO::PARAM_INT);
        $stmt->bindValue(':nickname', $nickname);
        $stmt->bindValue(':is_bot', $isBot, PDO::PARAM_BOOL);
        $stmt->execute();

        return (array) $stmt->fetch();
    }

    public function listPlayers(string $gameId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM game_players WHERE game_id = :game_id ORDER BY seat_no ASC');
        $stmt->execute(['game_id' => $gameId]);

        return $stmt->fetchAll() ?: [];
    }

    public function findPlayerByGameAndUser(string $gameId, int $userId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM game_players WHERE game_id = :game_id AND user_id = :user_id LIMIT 1'
        );
        $stmt->execute(['game_id' => $gameId, 'user_id' => $userId]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function getNextSeatNo(string $gameId): int
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(seat_no), 0) + 1 FROM game_players WHERE game_id = :game_id');
        $stmt->execute(['game_id' => $gameId]);

        return (int) $stmt->fetchColumn();
    }

    public function findInviteByToken(string $token): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM game_invites WHERE token = :token LIMIT 1');
        $stmt->execute(['token' => $token]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function createInvite(string $gameId, string $token, int $createdBy, ?int $invitedUserId): array
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO game_invites (game_id, token, created_by_user_id, invited_user_id, status)
             VALUES (:game_id, :token, :created_by_user_id, :invited_user_id, :status)
             RETURNING *'
        );
        $stmt->bindValue(':game_id', $gameId);
        $stmt->bindValue(':token', $token);
        $stmt->bindValue(':created_by_user_id', $createdBy, PDO::PARAM_INT);
        $stmt->bindValue(':invited_user_id', $invitedUserId, $invitedUserId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':status', 'active');
        $stmt->execute();

        return (array) $stmt->fetch();
    }

    public function listActiveInvitesForUser(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT i.*, u.nickname AS from_nickname
             FROM game_invites i
             JOIN games g ON g.id = i.game_id AND g.status = 'waiting'
             LEFT JOIN users u ON u.id = i.created_by_user_id
             WHERE i.invited_user_id = :uid AND i.status = :status
             ORDER BY i.created_at DESC"
        );
        $stmt->execute([
            'uid' => $userId,
            'status' => 'active',
        ]);

        return $stmt->fetchAll() ?: [];
    }

    public function markInviteAccepted(int $inviteId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE game_invites SET status = :status, accepted_at = NOW() WHERE id = :id'
        );
        $stmt->execute([
            'id' => $inviteId,
            'status' => 'accepted',
        ]);
    }

    public function insertEvent(
        string $gameId,
        string $eventType,
        ?int $actorUserId,
        ?int $actorPlayerId,
        ?string $clientMsgId,
        array $payload
    ): array {
        $nextSeq = $this->nextEventSeq($gameId);
        $stmt = $this->pdo->prepare(
            'INSERT INTO game_events (game_id, event_seq, event_type, actor_user_id, actor_player_id, client_msg_id, payload_json)
             VALUES (:game_id, :event_seq, :event_type, :actor_user_id, :actor_player_id, :client_msg_id, :payload::jsonb)
             RETURNING *'
        );
        $stmt->bindValue(':game_id', $gameId);
        $stmt->bindValue(':event_seq', $nextSeq, PDO::PARAM_INT);
        $stmt->bindValue(':event_type', $eventType);
        $stmt->bindValue(':actor_user_id', $actorUserId, $actorUserId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':actor_player_id', $actorPlayerId, $actorPlayerId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':client_msg_id', $clientMsgId, $clientMsgId === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':payload', json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $stmt->execute();

        return (array) $stmt->fetch();
    }

    public function listEventsSince(string $gameId, int $sinceSeq, int $limit = 200): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM game_events
             WHERE game_id = :game_id AND event_seq > :since_seq
             ORDER BY event_seq ASC
             LIMIT :limit'
        );
        $stmt->bindValue(':game_id', $gameId);
        $stmt->bindValue(':since_seq', $sinceSeq, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll() ?: [];
    }

    public function saveSnapshot(string $gameId, int $versionNo, array $state): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO game_state_snapshots (game_id, version_no, state_json)
             VALUES (:game_id, :version_no, :state_json::jsonb)'
        );
        $stmt->execute([
            'game_id' => $gameId,
            'version_no' => $versionNo,
            'state_json' => json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
    }

    public function latestSnapshot(string $gameId): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM game_state_snapshots
             WHERE game_id = :game_id
             ORDER BY version_no DESC
             LIMIT 1'
        );
        $stmt->execute(['game_id' => $gameId]);
        $row = $stmt->fetch();

        return $row ?: null;
    }

    public function createChatMessage(string $gameId, ?int $fromPlayerId, ?int $toPlayerId, bool $isPrivate, string $message, string $kind = 'text'): array
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO game_chat_messages (game_id, from_player_id, to_player_id, is_private, message, kind)
             VALUES (:game_id, :from_player_id, :to_player_id, :is_private, :message, :kind)
             RETURNING *'
        );
        $stmt->bindValue(':kind', $kind);
        $stmt->bindValue(':game_id', $gameId);
        $stmt->bindValue(':from_player_id', $fromPlayerId, $fromPlayerId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':to_player_id', $toPlayerId, $toPlayerId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':is_private', $isPrivate, PDO::PARAM_BOOL);
        $stmt->bindValue(':message', $message);
        $stmt->execute();
        $row = (array) $stmt->fetch();
        $this->notifyGame($gameId);
        return $row;
    }

    public function listChatMessages(string $gameId, int $limit = 100): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT m.*, fp.nickname_snapshot AS from_name, tp.nickname_snapshot AS to_name
             FROM game_chat_messages m
             LEFT JOIN game_players fp ON fp.id = m.from_player_id
             LEFT JOIN game_players tp ON tp.id = m.to_player_id
             WHERE m.game_id = :game_id
             ORDER BY m.created_at DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':game_id', $gameId);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll() ?: [];
    }

    public function updatePlayerState(int $playerId, int $cash, int $position, bool $inJail, int $jailTurns): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE game_players
             SET cash = :cash, position = :position, in_jail = :in_jail, jail_turns = :jail_turns
             WHERE id = :id'
        );
        $stmt->bindValue(':id', $playerId, PDO::PARAM_INT);
        $stmt->bindValue(':cash', $cash, PDO::PARAM_INT);
        $stmt->bindValue(':position', $position, PDO::PARAM_INT);
        $stmt->bindValue(':in_jail', $inJail, PDO::PARAM_BOOL);
        $stmt->bindValue(':jail_turns', $jailTurns, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function findPropertyState(string $gameId, int $position): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT * FROM game_property_state WHERE game_id = :game_id AND cell_position = :pos LIMIT 1'
        );
        $stmt->execute(['game_id' => $gameId, 'pos' => $position]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function upsertPropertyOwner(string $gameId, int $position, ?int $ownerPlayerId): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO game_property_state (game_id, cell_position, owner_player_id, houses, has_hotel, mortgaged)
             VALUES (:game_id, :pos, :owner, 0, FALSE, FALSE)
             ON CONFLICT (game_id, cell_position)
             DO UPDATE SET owner_player_id = EXCLUDED.owner_player_id, updated_at = NOW()'
        );
        $stmt->bindValue(':game_id', $gameId);
        $stmt->bindValue(':pos', $position, PDO::PARAM_INT);
        $stmt->bindValue(':owner', $ownerPlayerId, $ownerPlayerId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->execute();
    }

    public function updatePropertyBuildings(string $gameId, int $position, int $houses, bool $hasHotel): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO game_property_state (game_id, cell_position, owner_player_id, houses, has_hotel, mortgaged)
             VALUES (:game_id, :pos, NULL, :houses, :has_hotel, FALSE)
             ON CONFLICT (game_id, cell_position)
             DO UPDATE SET houses = EXCLUDED.houses, has_hotel = EXCLUDED.has_hotel, updated_at = NOW()'
        );
        $stmt->bindValue(':game_id', $gameId);
        $stmt->bindValue(':pos', $position, PDO::PARAM_INT);
        $stmt->bindValue(':houses', $houses, PDO::PARAM_INT);
        $stmt->bindValue(':has_hotel', $hasHotel, PDO::PARAM_BOOL);
        $stmt->execute();
    }

    public function updatePropertyMortgage(string $gameId, int $position, bool $mortgaged): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO game_property_state (game_id, cell_position, owner_player_id, houses, has_hotel, mortgaged)
             VALUES (:game_id, :pos, NULL, 0, FALSE, :mortgaged)
             ON CONFLICT (game_id, cell_position)
             DO UPDATE SET mortgaged = EXCLUDED.mortgaged, updated_at = NOW()'
        );
        $stmt->bindValue(':game_id', $gameId);
        $stmt->bindValue(':pos', $position, PDO::PARAM_INT);
        $stmt->bindValue(':mortgaged', $mortgaged, PDO::PARAM_BOOL);
        $stmt->execute();
    }

    public function transferProperty(string $gameId, int $position, int $newOwnerPlayerId): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE game_property_state
             SET owner_player_id = :owner_player_id, mortgaged = FALSE, updated_at = NOW()
             WHERE game_id = :game_id AND cell_position = :pos'
        );
        $stmt->bindValue(':owner_player_id', $newOwnerPlayerId, PDO::PARAM_INT);
        $stmt->bindValue(':game_id', $gameId);
        $stmt->bindValue(':pos', $position, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function listPropertyStates(string $gameId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT ps.*, gp.nickname_snapshot AS owner_name
             FROM game_property_state ps
             LEFT JOIN game_players gp ON gp.id = ps.owner_player_id
             WHERE ps.game_id = :game_id
             ORDER BY ps.cell_position ASC'
        );
        $stmt->execute(['game_id' => $gameId]);
        return $stmt->fetchAll() ?: [];
    }

    public function touchGame(string $gameId): void
    {
        $stmt = $this->pdo->prepare('UPDATE games SET updated_at = NOW() WHERE id = :id');
        $stmt->execute(['id' => $gameId]);
    }

    public function listBoardTemplates(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM game_board_templates ORDER BY created_at DESC');
        return $stmt->fetchAll() ?: [];
    }

    public function listPublishedBoardTemplates(): array
    {
        $stmt = $this->pdo->query('SELECT * FROM game_board_templates WHERE is_published = TRUE ORDER BY created_at DESC');
        return $stmt->fetchAll() ?: [];
    }

    public function updateBoardTemplateMeta(int $templateId, string $name, bool $published): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE game_board_templates SET name = :name, is_published = :is_published, updated_at = NOW() WHERE id = :id'
        );
        $stmt->bindValue(':name', $name);
        $stmt->bindValue(':is_published', $published, PDO::PARAM_BOOL);
        $stmt->bindValue(':id', $templateId, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function setBuiltinVersion(int $templateId, int $version): void
    {
        $stmt = $this->pdo->prepare('UPDATE game_board_templates SET builtin_version = :v WHERE id = :id');
        $stmt->execute(['v' => $version, 'id' => $templateId]);
    }

    public function findBoardTemplateByTheme(string $theme): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM game_board_templates WHERE theme = :theme LIMIT 1');
        $stmt->execute(['theme' => $theme]);
        $row = $stmt->fetch();
        return $row ? (array) $row : null;
    }

    public function setBoardTheme(int $templateId, string $theme): void
    {
        $stmt = $this->pdo->prepare('UPDATE game_board_templates SET theme = :theme WHERE id = :id');
        $stmt->execute(['theme' => $theme, 'id' => $templateId]);
    }

    public function findBoardTemplateByName(string $name): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM game_board_templates WHERE LOWER(name) = LOWER(:name) LIMIT 1');
        $stmt->execute(['name' => $name]);
        $row = $stmt->fetch();
        return $row ? (array) $row : null;
    }

    public function listBoardTemplatesByOwner(int $userId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM game_board_templates WHERE created_by = :u AND is_player_board = TRUE ORDER BY created_at DESC');
        $stmt->execute(['u' => $userId]);
        return $stmt->fetchAll() ?: [];
    }

    /** Опубликованные и свои поля игрока (свои черновики можно опробовать с ботами и друзьями). */
    public function listBoardTemplatesForUser(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT t.*, u.nickname AS author FROM game_board_templates t JOIN users u ON u.id = t.created_by
             WHERE t.is_published = TRUE OR (t.created_by = :u AND t.is_player_board = TRUE)
             ORDER BY t.created_at DESC'
        );
        $stmt->execute(['u' => $userId]);
        return $stmt->fetchAll() ?: [];
    }

    public function listBoardsForReview(): array
    {
        return $this->pdo->query(
            "SELECT t.*, u.nickname AS author FROM game_board_templates t JOIN users u ON u.id = t.created_by
             WHERE t.review_status = 'pending' ORDER BY t.updated_at"
        )->fetchAll() ?: [];
    }

    public function setBoardReview(int $templateId, string $status, ?string $note, ?bool $published = null): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE game_board_templates SET review_status = :s, review_note = :n,
                 is_published = COALESCE(CAST(:p AS BOOLEAN), is_published), updated_at = NOW() WHERE id = :id'
        );
        $stmt->bindValue(':s', $status);
        $stmt->bindValue(':n', $note, $note === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $stmt->bindValue(':p', $published, $published === null ? PDO::PARAM_NULL : PDO::PARAM_BOOL);
        $stmt->bindValue(':id', $templateId, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function markPlayerBoard(int $templateId): void
    {
        $this->pdo->prepare('UPDATE game_board_templates SET is_player_board = TRUE WHERE id = :id')->execute(['id' => $templateId]);
    }

    public function findBoardTemplateById(int $templateId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM game_board_templates WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $templateId]);
        $row = $stmt->fetch();
        return $row ? (array) $row : null;
    }

    public function listBoardCells(int $templateId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT position, cell_type, title, buy_price, rent_rules, extra_json
             FROM game_board_cells
             WHERE board_template_id = :template_id
             ORDER BY position ASC'
        );
        $stmt->execute(['template_id' => $templateId]);
        return $stmt->fetchAll() ?: [];
    }

    /** @param array<int, array{position:int,cell_type:string,title:string,buy_price:int,rent_rules:array,extra_json:array}> $cells */
    public function replaceBoardCells(int $templateId, array $cells): void
    {
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            $del = $this->pdo->prepare('DELETE FROM game_board_cells WHERE board_template_id = :template_id');
            $del->execute(['template_id' => $templateId]);
            if ($cells !== []) {
                $ins = $this->pdo->prepare(
                    'INSERT INTO game_board_cells (board_template_id, position, cell_type, title, buy_price, rent_rules, extra_json)
                     VALUES (:board_template_id, :position, :cell_type, :title, :buy_price, :rent_rules::jsonb, :extra_json::jsonb)'
                );
                foreach ($cells as $cell) {
                    $ins->execute([
                        'board_template_id' => $templateId,
                        'position' => (int) $cell['position'],
                        'cell_type' => (string) $cell['cell_type'],
                        'title' => (string) $cell['title'],
                        'buy_price' => (int) $cell['buy_price'],
                        'rent_rules' => json_encode((array) $cell['rent_rules'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        'extra_json' => json_encode((array) $cell['extra_json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    ]);
                }
            }
            $touch = $this->pdo->prepare('UPDATE game_board_templates SET updated_at = NOW() WHERE id = :id');
            $touch->execute(['id' => $templateId]);
            if ($own) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function countGamesToday(): int
    {
        $stmt = $this->pdo->query("SELECT COUNT(*)::int FROM games WHERE created_at::date = CURRENT_DATE");
        return (int) $stmt->fetchColumn();
    }

    public function countGamesAll(): int
    {
        $stmt = $this->pdo->query("SELECT COUNT(*)::int FROM games");
        return (int) $stmt->fetchColumn();
    }

    public function listGamesToday(int $limit = 100): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT g.*, u.nickname AS creator_nickname
             FROM games g
             JOIN users u ON u.id = g.created_by
             WHERE g.created_at::date = CURRENT_DATE
             ORDER BY g.created_at DESC
             LIMIT :limit"
        );
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    public function listGamesAll(int $limit = 200): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT g.*, u.nickname AS creator_nickname
             FROM games g
             JOIN users u ON u.id = g.created_by
             ORDER BY g.created_at DESC
             LIMIT :limit"
        );
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    public function createBoardTemplate(int $createdBy, string $name, bool $published): array
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO game_board_templates (created_by, name, is_published)
             VALUES (:created_by, :name, :is_published)
             RETURNING *'
        );
        $stmt->bindValue(':created_by', $createdBy, PDO::PARAM_INT);
        $stmt->bindValue(':name', $name);
        $stmt->bindValue(':is_published', $published, PDO::PARAM_BOOL);
        $stmt->execute();
        return (array) $stmt->fetch();
    }

    // ---------------------------------------------------------------- движок

    /** Блокирует строку партии до конца транзакции. */
    public function lockGame(string $gameId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM games WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $gameId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public function saveGameState(string $gameId, array $state, ?int $tickAt, ?string $status = null, ?int $winnerPlayerId = null): int
    {
        $sql = 'UPDATE games SET state = :state::jsonb, version = version + 1, tick_at = to_timestamp(:tick_at), updated_at = NOW()';
        if ($status !== null) {
            $sql .= ', status = :status';
            if ($status === 'active') {
                $sql .= ', started_at = COALESCE(started_at, NOW())';
            }
            if ($status === 'finished') {
                $sql .= ', finished_at = NOW(), winner_player_id = :winner';
            }
        }
        $sql .= ' WHERE id = :id RETURNING version';
        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':state', json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $stmt->bindValue(':tick_at', $tickAt, $tickAt === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        if ($status !== null) {
            $stmt->bindValue(':status', $status);
            if ($status === 'finished') {
                $stmt->bindValue(':winner', $winnerPlayerId, $winnerPlayerId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
            }
        }
        $stmt->bindValue(':id', $gameId);
        $stmt->execute();
        $version = (int) $stmt->fetchColumn();
        $this->notifyGame($gameId);
        return $version;
    }

    public function updateTickAt(string $gameId, ?int $tickAt): void
    {
        $stmt = $this->pdo->prepare('UPDATE games SET tick_at = to_timestamp(:t) WHERE id = :id');
        $stmt->bindValue(':t', $tickAt, $tickAt === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':id', $gameId);
        $stmt->execute();
    }

    public function setGameStatus(string $gameId, string $status): void
    {
        $stmt = $this->pdo->prepare('UPDATE games SET status = :status, version = version + 1, updated_at = NOW() WHERE id = :id');
        $stmt->execute(['status' => $status, 'id' => $gameId]);
        $this->notifyGame($gameId);
    }

    /**
     * Сигнал WebSocket-серверу (bin/ws.php): партия изменилась. Доходит после COMMIT,
     * откат транзакции сигнал отменяет. Без ws.php сигнал просто никто не слушает.
     */
    public function notifyGame(string $gameId): void
    {
        $this->pdo->prepare("SELECT pg_notify('ms_game', :g)")->execute(['g' => $gameId]);
    }

    public function bumpVersion(string $gameId): void
    {
        $stmt = $this->pdo->prepare('UPDATE games SET version = version + 1, updated_at = NOW() WHERE id = :id');
        $stmt->execute(['id' => $gameId]);
        $this->notifyGame($gameId);
    }

    public function createGameWithSettings(string $gameId, int $createdBy, int $maxPlayers, ?int $boardTemplateId, array $settings, bool $isPublic): array
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO games (id, created_by, board_template_id, max_players, allow_bots, status, settings, is_public)
             VALUES (:id, :created_by, :tpl, :max_players, TRUE, :status, :settings::jsonb, :is_public)
             RETURNING *'
        );
        $stmt->bindValue(':id', $gameId);
        $stmt->bindValue(':created_by', $createdBy, PDO::PARAM_INT);
        $stmt->bindValue(':tpl', $boardTemplateId, $boardTemplateId === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
        $stmt->bindValue(':max_players', $maxPlayers, PDO::PARAM_INT);
        $stmt->bindValue(':status', 'waiting');
        $stmt->bindValue(':settings', json_encode($settings, JSON_UNESCAPED_UNICODE));
        $stmt->bindValue(':is_public', $isPublic, PDO::PARAM_BOOL);
        $stmt->execute();
        return (array) $stmt->fetch();
    }

    public function listOpenGames(int $limit = 30, int $viewerId = 0): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT g.id, g.max_players, g.settings, g.created_at, bt.name AS board_name, u.nickname AS creator_nickname,
                    (SELECT COUNT(*)::int FROM game_players p WHERE p.game_id = g.id) AS players_count,
                    EXISTS (SELECT 1 FROM game_players q WHERE q.game_id = g.id AND q.user_id = :viewer) AS mine
             FROM games g
             JOIN users u ON u.id = g.created_by
             LEFT JOIN game_board_templates bt ON bt.id = g.board_template_id
             WHERE g.status = 'waiting' AND g.is_public = TRUE AND g.created_at > NOW() - INTERVAL '6 hours'
             ORDER BY g.created_at DESC
             LIMIT :limit"
        );
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':viewer', $viewerId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /** Идущие публичные партии для страницы «Смотреть». */
    public function listWatchable(string $status, int $limit = 30): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT g.id, g.started_at, bt.name AS board_name,
                    g.state->'rules'->>'mode' AS mode, (g.state->>'round')::int AS round,
                    jsonb_path_query_array(g.state, '$.players[*].name') AS names,
                    jsonb_path_query_array(g.state, '$.players[*].bot') AS bots
             FROM games g
             LEFT JOIN game_board_templates bt ON bt.id = g.board_template_id
             WHERE g.status = :status AND g.is_public = TRUE AND g.state IS NOT NULL
             ORDER BY g.started_at DESC
             LIMIT :limit"
        );
        $stmt->bindValue(':status', $status);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /** Броски партии по порядку: [{rn, dice}]. Старые события с полем frame тоже подходят. */
    public function listDiceRecords(string $gameId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT COALESCE(payload_json->'dice_rec', payload_json->'frame') AS rec
             FROM game_events
             WHERE game_id = :id AND event_type = 'engine'
               AND (payload_json->'dice_rec' IS NOT NULL OR payload_json->'frame' IS NOT NULL)
             ORDER BY event_seq ASC"
        );
        $stmt->execute(['id' => $gameId]);
        $out = [];
        $prev = 0;
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $f = json_decode((string) $r['rec'], true);
            if (is_array($f) && !empty($f['dice']) && (int) ($f['rn'] ?? 0) > $prev) {
                $out[] = ['rn' => (int) $f['rn'], 'dice' => array_map('intval', $f['dice'])];
                $prev = (int) $f['rn'];
            }
        }
        return $out;
    }

    public function listBoardLinks(int $templateId): array
    {
        $stmt = $this->pdo->prepare('SELECT from_position, to_position, ord FROM game_board_links WHERE board_template_id = :id ORDER BY from_position, ord');
        $stmt->execute(['id' => $templateId]);
        return $stmt->fetchAll() ?: [];
    }

    /** @param array<int,int[]> $links */
    public function replaceBoardLinks(int $templateId, array $links): void
    {
        $own = !$this->pdo->inTransaction();
        if ($own) {
            $this->pdo->beginTransaction();
        }
        try {
            $this->pdo->prepare('DELETE FROM game_board_links WHERE board_template_id = :id')->execute(['id' => $templateId]);
            $ins = $this->pdo->prepare('INSERT INTO game_board_links (board_template_id, from_position, to_position, ord) VALUES (:id, :f, :t, :o)');
            foreach ($links as $from => $outs) {
                foreach (array_values($outs) as $o => $to) {
                    $ins->execute(['id' => $templateId, 'f' => (int) $from, 't' => (int) $to, 'o' => $o]);
                }
            }
            if ($own) {
                $this->pdo->commit();
            }
        } catch (\Throwable $e) {
            if ($own) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /** Идущие и ожидающие партии игрока (для кнопки «Вернуться в партию»). */
    public function listActiveGamesForUser(int $userId, int $limit = 5): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT g.id, g.status, g.state, g.created_by, bt.name AS board_name, p.id AS player_id
             FROM games g
             JOIN game_players p ON p.game_id = g.id AND p.user_id = :uid
             LEFT JOIN game_board_templates bt ON bt.id = g.board_template_id
             WHERE (g.status = 'active' AND g.updated_at > NOW() - INTERVAL '2 days')
                OR (g.status = 'waiting' AND g.created_at > NOW() - INTERVAL '6 hours')
             ORDER BY g.updated_at DESC
             LIMIT :limit"
        );
        $stmt->bindValue(':uid', $userId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /** Статистика игрока по завершённым партиям. */
    public function userGameStats(int $userId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*)::int AS played,
                    COUNT(*) FILTER (WHERE g.winner_player_id = p.id)::int AS wins,
                    COALESCE(MAX(p.cash) FILTER (WHERE g.winner_player_id = p.id), 0)::int AS best_cash,
                    COUNT(*) FILTER (WHERE (SELECT COUNT(*) FROM game_players h WHERE h.game_id = g.id AND h.is_bot = FALSE) >= 2)::int AS played_online
             FROM games g
             JOIN game_players p ON p.game_id = g.id AND p.user_id = :uid
             WHERE g.status = 'finished'"
        );
        $stmt->execute(['uid' => $userId]);
        return $stmt->fetch() ?: ['played' => 0, 'wins' => 0, 'best_cash' => 0, 'played_online' => 0];
    }

    public function topRatings(int $limit = 10): array
    {
        $stmt = $this->pdo->prepare('SELECT id, nickname, rating FROM users WHERE rating <> 1000 ORDER BY rating DESC, id LIMIT :limit');
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /** @param array<int,int> $userIds */
    public function ratingsFor(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $in = implode(',', array_map('intval', $userIds));
        $rows = $this->pdo->query("SELECT id, rating FROM users WHERE id IN ({$in}) FOR UPDATE")->fetchAll() ?: [];
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r['id']] = (int) $r['rating'];
        }
        return $out;
    }

    /** Меняет рейтинг и пишет событие (для таблицы недели); рейтинг не ниже 100. */
    public function addRating(int $userId, int $delta, ?string $gameId = null): void
    {
        $stmt = $this->pdo->prepare('UPDATE users SET rating = GREATEST(100, rating + :d) WHERE id = :id RETURNING rating');
        $stmt->bindValue(':d', $delta, PDO::PARAM_INT);
        $stmt->bindValue(':id', $userId, PDO::PARAM_INT);
        $stmt->execute();
        $after = $stmt->fetchColumn();
        if ($gameId !== null && $after !== false) {
            $this->pdo->prepare('INSERT INTO rating_events (user_id, game_id, delta, rating_after) VALUES (:u, :g, :d, :a)')
                ->execute(['u' => $userId, 'g' => $gameId, 'd' => $delta, 'a' => (int) $after]);
        }
    }

    /** Изменения рейтинга в партии: player_id → delta. */
    public function ratingDeltasForGame(string $gameId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.id AS player_id, e.delta, e.rating_after FROM rating_events e
             JOIN game_players p ON p.game_id = e.game_id AND p.user_id = e.user_id
             WHERE e.game_id = :g'
        );
        $stmt->execute(['g' => $gameId]);
        $out = [];
        foreach ($stmt->fetchAll() ?: [] as $r) {
            $out[(int) $r['player_id']] = ['delta' => (int) $r['delta'], 'rating' => (int) $r['rating_after']];
        }
        return $out;
    }

    /** Лидеры по сумме изменений рейтинга с начала недели. */
    public function weeklyLeaders(string $sinceUtc, int $limit = 20): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT u.id, u.nickname, u.rating, SUM(e.delta)::int AS gain, COUNT(*)::int AS games
             FROM rating_events e JOIN users u ON u.id = e.user_id
             WHERE e.created_at >= :since
             GROUP BY u.id, u.nickname, u.rating
             HAVING SUM(e.delta) > 0
             ORDER BY gain DESC, u.rating DESC, u.id
             LIMIT :limit'
        );
        $stmt->bindValue(':since', $sinceUtc);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll() ?: [];
    }

    /** Место игрока в общем рейтинге (1 — лучший). */
    public function ratingPlace(int $rating): int
    {
        $stmt = $this->pdo->prepare('SELECT COUNT(*)::int + 1 FROM users WHERE rating > :r');
        $stmt->execute(['r' => $rating]);
        return (int) $stmt->fetchColumn();
    }

    /** Идущие партии, которым пора «походить» (боты, истёкшие таймеры). */
    /** Партии, которым пора сделать шаг. При $shards > 1 — только своя доля (несколько bin/tick.php параллельно). */
    public function listDueGameIds(int $limit = 50, int $shard = 0, int $shards = 1): array
    {
        $part = $shards > 1 ? ' AND mod(abs(hashtext(id::text)), :n) = :k' : '';
        $stmt = $this->pdo->prepare(
            "SELECT id FROM games WHERE status = 'active' AND tick_at IS NOT NULL AND tick_at <= NOW(){$part} ORDER BY tick_at ASC LIMIT :limit"
        );
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        if ($shards > 1) {
            $stmt->bindValue(':n', $shards, PDO::PARAM_INT);
            $stmt->bindValue(':k', $shard, PDO::PARAM_INT);
        }
        $stmt->execute();
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
    }

    public function updatePlayerFinalCash(int $playerId, int $cash, bool $bankrupt): void
    {
        $stmt = $this->pdo->prepare('UPDATE game_players SET cash = :cash, bankrupt = :b WHERE id = :id');
        $stmt->bindValue(':cash', $cash, PDO::PARAM_INT);
        $stmt->bindValue(':b', $bankrupt, PDO::PARAM_BOOL);
        $stmt->bindValue(':id', $playerId, PDO::PARAM_INT);
        $stmt->execute();
    }

    public function deletePlayer(int $playerId): void
    {
        $this->pdo->prepare('DELETE FROM game_players WHERE id = :id')->execute(['id' => $playerId]);
    }

    /** Секунд с последней реакции игрока (null — не было). */
    public function secondsSinceReaction(int $playerId): ?int
    {
        $stmt = $this->pdo->prepare(
            "SELECT EXTRACT(EPOCH FROM NOW() - MAX(created_at))::int FROM game_chat_messages WHERE from_player_id = :p AND kind = 'react'"
        );
        $stmt->execute(['p' => $playerId]);
        $v = $stmt->fetchColumn();
        return $v === null || $v === false ? null : (int) $v;
    }

    public function listChatSince(string $gameId, int $sinceId, int $limit = 50): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.id, c.from_player_id, c.to_player_id, c.is_private, c.message, c.kind, c.created_at, p.nickname_snapshot AS author
             FROM game_chat_messages c LEFT JOIN game_players p ON p.id = c.from_player_id
             WHERE c.game_id = :g AND c.id > :since ORDER BY c.id DESC LIMIT :limit'
        );
        $stmt->bindValue(':g', $gameId);
        $stmt->bindValue(':since', $sinceId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return array_reverse($stmt->fetchAll() ?: []);
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    private function nextEventSeq(string $gameId): int
    {
        $stmt = $this->pdo->prepare('SELECT COALESCE(MAX(event_seq), 0) + 1 FROM game_events WHERE game_id = :game_id');
        $stmt->execute(['game_id' => $gameId]);

        return (int) $stmt->fetchColumn();
    }
}
