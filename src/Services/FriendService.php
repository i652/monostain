<?php
declare(strict_types=1);

namespace Stain\Services;

use Stain\Repositories\FriendRepository;
use Stain\Repositories\UserRepository;

/** Друзья: заявки, список с онлайн-статусом и приглашение за стол в один клик. */
final class FriendService
{
    public const MAX_LINKS = 300;

    public function __construct(
        private readonly FriendRepository $friends,
        private readonly UserRepository $users,
        private readonly GameService $games,
    ) {}

    public function touch(int $userId): void
    {
        $this->friends->touch($userId);
    }

    public function list(array $actor): array
    {
        $out = ['friends' => [], 'incoming' => [], 'outgoing' => [], 'invites' => $this->games->pendingInvitesFor($actor)];
        foreach ($this->friends->listFor((int) $actor['sub']) as $r) {
            $item = [
                'id' => (int) $r['id'],
                'nickname' => (string) $r['nickname'],
                'rating' => (int) $r['rating'],
                'online' => in_array($r['online'], [true, 't', 1, '1'], true),
                'game' => $r['game_id'] !== null ? ['id' => (string) $r['game_id'], 'status' => (string) $r['game_status']] : null,
            ];
            $key = ['friend' => 'friends', 'in' => 'incoming', 'out' => 'outgoing'][$r['dir']];
            $out[$key][] = $item;
        }
        return $out;
    }

    /** Заявка по нику или id. Встречная заявка сразу превращается в дружбу. */
    public function request(array $actor, ?string $nickname, ?int $userId = null): array
    {
        $me = (int) $actor['sub'];
        if ($userId === null) {
            $u = $this->users->findByNicknameIgnoreCase(trim((string) $nickname));
            if ($u === null) {
                throw new \InvalidArgumentException('Игрок с таким ником не найден');
            }
            $userId = (int) $u['id'];
        }
        if ($userId === $me) {
            throw new \InvalidArgumentException('Себя добавить нельзя');
        }
        $link = $this->friends->find($me, $userId);
        if ($link !== null) {
            if ($link['status'] === 'pending' && (int) $link['requester_id'] === $userId) {
                $this->friends->accept($userId, $me);
                return ['status' => 'accepted'];
            }
            return ['status' => (string) $link['status']];
        }
        if ($this->friends->countFor($me) >= self::MAX_LINKS) {
            throw new \InvalidArgumentException('Слишком много друзей и заявок');
        }
        $this->friends->request($me, $userId);
        return ['status' => 'pending'];
    }

    public function accept(array $actor, int $userId): void
    {
        if (!$this->friends->accept($userId, (int) $actor['sub'])) {
            throw new \InvalidArgumentException('Заявки нет');
        }
    }

    public function remove(array $actor, int $userId): void
    {
        $this->friends->remove((int) $actor['sub'], $userId);
    }

    /** Заявки всем людям из партии, где был пользователь. */
    public function requestFromGame(array $actor, string $gameId): int
    {
        $me = (int) $actor['sub'];
        $others = $this->friends->humansOfGame($gameId, $me);
        if ($others === [] && !in_array($me, $this->friends->humansOfGame($gameId, 0), true)) {
            throw new \RuntimeException('Forbidden');
        }
        foreach ($others as $uid) {
            $this->request($actor, null, $uid);
        }
        return count($others);
    }

    /**
     * Пригласить друга за стол: в свой ожидающий стол, а если его нет — в новый (классика, 4 места, 2 бота).
     * @return array{url:string}
     */
    public function invite(array $actor, int $friendId): array
    {
        $link = $this->friends->find((int) $actor['sub'], $friendId);
        if ($link === null || $link['status'] !== 'accepted') {
            throw new \InvalidArgumentException('Пригласить можно только друга');
        }
        $friend = $this->users->findById($friendId);
        if ($friend === null) {
            throw new \InvalidArgumentException('Игрок не найден');
        }
        $gameId = $this->games->myWaitingTable($actor)
            ?? (string) $this->games->createGame($actor, ['max_players' => 4, 'bots' => 2, 'turn_seconds' => 60, 'is_public' => false])['game']['id'];
        $this->games->createInvite($actor, $gameId, (string) $friend['nickname']);
        return ['url' => '/game/' . $gameId];
    }
}
