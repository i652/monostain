<?php
declare(strict_types=1);

namespace Stain\Services;

use Stain\Repositories\ClubRepository;
use Stain\Repositories\GameRepository;

/**
 * Клубы: один клуб на игрока, до 30 участников. Владелец и офицеры принимают заявки в закрытый клуб
 * и исключают участников. Рейтинг клуба — средний рейтинг пяти сильнейших. Тег клуба виден за столом.
 */
final class ClubService
{
    public const MAX_MEMBERS = 30;
    /** Порог по умолчанию: сколько доигранных партий нужно, чтобы создать клуб (без «Моностейн+»). */
    public const MIN_GAMES = 10;
    public const MAX_REQUESTS = 3;
    public const ROLES = ['owner' => 'владелец', 'officer' => 'офицер', 'member' => 'участник'];

    public function __construct(
        private readonly ClubRepository $repo,
        private readonly GameRepository $games,
        private readonly ?ShopService $shop = null,
    ) {}

    // ------------------------------------------------------------------ проверки (чистые)

    /** @return array{0:string,1:string} нормализованные название и тег */
    public static function validateName(string $name, string $tag): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        $tag = mb_strtoupper(trim($tag));
        if (mb_strlen($name) < 3 || mb_strlen($name) > 32) {
            throw new \InvalidArgumentException('Название клуба — от 3 до 32 символов');
        }
        if (preg_match('/^[\p{L}\p{N}][\p{L}\p{N} \-]*$/u', $name) !== 1) {
            throw new \InvalidArgumentException('В названии — только буквы, цифры, пробел и дефис');
        }
        if (preg_match('/^[\p{Lu}\p{N}]{2,5}$/u', $tag) !== 1) {
            throw new \InvalidArgumentException('Тег — от 2 до 5 букв или цифр');
        }
        return [$name, $tag];
    }

    public static function validateAbout(string $about): string
    {
        $about = trim(preg_replace('/\s+/u', ' ', $about) ?? '');
        if (mb_strlen($about) > 300) {
            throw new \InvalidArgumentException('Описание — до 300 символов');
        }
        if (preg_match('~https?://|www\.|t\.me/|\.(ru|com|net|org|me)\b~iu', $about) === 1) {
            throw new \InvalidArgumentException('Ссылки в описании клуба запрещены');
        }
        return $about;
    }

    /** Кто кого может исключить: владелец — всех, офицер — только участников. */
    public static function canKick(string $actorRole, string $targetRole): bool
    {
        return ($actorRole === 'owner' && $targetRole !== 'owner') || ($actorRole === 'officer' && $targetRole === 'member');
    }

    // ------------------------------------------------------------------ страницы

    /** Порог партий для создания клуба: настройка CLUB_MIN_GAMES в .env, по умолчанию MIN_GAMES. */
    public static function minGames(): int
    {
        return max(0, (int) \Stain\Config::get('CLUB_MIN_GAMES', (string) self::MIN_GAMES));
    }

    /**
     * Сколько осталось до своего клуба: для профиля и экрана после партии.
     * @return array{need:int,played:int,left:int,plus:bool,in_club:bool}
     */
    public function progressFor(int $uid): array
    {
        $played = (int) $this->games->userGameStats($uid)['played'];
        $need = self::minGames();
        return [
            'need' => $need,
            'played' => $played,
            'left' => max(0, $need - $played),
            'plus' => (bool) $this->shop?->hasPlus($uid),
            'in_club' => $this->repo->membership($uid) !== null,
        ];
    }

    public function listPage(array $actor, string $q = ''): array
    {
        $uid = (int) $actor['sub'];
        $my = $this->repo->membership($uid);
        $myClub = $my !== null ? $this->repo->find((int) $my['club_id']) : null;
        return [
            'played' => (int) $this->games->userGameStats($uid)['played'],
            'plus' => (bool) $this->shop?->hasPlus($uid),
            'myClub' => $myClub !== null ? $this->brief($myClub) : null,
            'clubs' => array_map([$this, 'brief'], $this->repo->top(mb_substr(trim($q), 0, 32))),
            'my' => $my !== null ? (int) $my['club_id'] : null,
            'canCreate' => $my === null ? $this->createBlocker($uid) === null : false,
            'createBlocker' => $my === null ? $this->createBlocker($uid) : 'Вы уже в клубе',
            'rules' => ['max_members' => self::MAX_MEMBERS, 'min_games' => self::minGames()],
        ];
    }

    public function clubPage(array $actor, int $id): array
    {
        $uid = (int) $actor['sub'];
        $c = $this->repo->find($id);
        if ($c === null) {
            throw new \RuntimeException('Not found');
        }
        $my = $this->repo->membership($uid);
        $myRole = $my !== null && (int) $my['club_id'] === $id ? (string) $my['role'] : null;
        $members = $this->repo->members($id);
        return [
            'club' => $this->brief($c),
            'rules' => ['max_members' => self::MAX_MEMBERS, 'min_games' => self::minGames()],
            'myRole' => $myRole,
            'inOtherClub' => $my !== null && $myRole === null,
            'requested' => $myRole === null && $this->repo->hasRequest($id, $uid),
            'members' => array_map(static fn($m) => [
                'id' => (int) $m['user_id'], 'name' => (string) $m['nickname'], 'rating' => (int) $m['rating'],
                'role' => (string) $m['role'], 'role_title' => self::ROLES[$m['role']] ?? '', 'online' => (bool) $m['online'],
            ], $members),
            'requests' => in_array($myRole, ['owner', 'officer'], true) ? array_map(static fn($r) => [
                'id' => (int) $r['user_id'], 'name' => (string) $r['nickname'], 'rating' => (int) $r['rating'],
            ], $this->repo->requests($id)) : [],
            'games' => $myRole !== null ? array_map(static fn($g) => [
                'id' => (string) $g['id'], 'status' => (string) $g['status'], 'host' => (string) $g['host'],
                'seated' => (int) $g['seated'], 'max' => (int) $g['max_players'],
            ], $this->repo->clubGames($id)) : [],
        ];
    }

    private function brief(array $c): array
    {
        return [
            'id' => (int) $c['id'], 'name' => (string) $c['name'], 'tag' => (string) $c['tag'], 'about' => (string) $c['about'],
            'open' => (bool) $c['is_open'] && $c['is_open'] !== 'f', 'rating' => (int) $c['rating'], 'members' => (int) $c['members'],
        ];
    }

    private function createBlocker(int $uid): ?string
    {
        if ($this->shop?->hasPlus($uid)) {
            return null;
        }
        $played = (int) $this->games->userGameStats($uid)['played'];
        $need = self::minGames();
        return $played >= $need ? null : 'Клуб можно создать после ' . $need . ' партий (сыграно ' . $played . ') или с «Моностейн+»';
    }

    // ------------------------------------------------------------------ действия

    public function create(array $actor, string $name, string $tag, string $about, bool $open): array
    {
        $uid = (int) $actor['sub'];
        [$name, $tag] = self::validateName($name, $tag);
        $about = self::validateAbout($about);
        if ($this->repo->membership($uid) !== null) {
            throw new \InvalidArgumentException('Сначала выйдите из своего клуба');
        }
        $block = $this->createBlocker($uid);
        if ($block !== null) {
            throw new \InvalidArgumentException($block);
        }
        if ($this->repo->nameTaken($name, $tag)) {
            throw new \InvalidArgumentException('Такое название или тег уже заняты');
        }
        try {
            return $this->tx(function () use ($uid, $name, $tag, $about, $open): array {
                $id = $this->repo->create($name, $tag, $about, $open, $uid);
                $this->repo->addMember($id, $uid, 'owner');
                return ['id' => $id, 'url' => '/clubs/' . $id];
            });
        } catch (\PDOException $e) {
            if ($e->getCode() === '23505') {
                throw new \InvalidArgumentException('Такое название или тег уже заняты, или вы уже в клубе');
            }
            throw $e;
        }
    }

    public function update(array $actor, int $id, string $about, bool $open): array
    {
        $this->requireRole($actor, $id, ['owner']);
        $this->repo->update($id, self::validateAbout($about), $open);
        return ['ok' => true];
    }

    /** Вступить в открытый клуб или подать заявку в закрытый. */
    public function join(array $actor, int $id): array
    {
        $uid = (int) $actor['sub'];
        return $this->tx(function () use ($uid, $id): array {
            $c = $this->repo->find($id, true);
            if ($c === null) {
                throw new \InvalidArgumentException('Клуб не найден');
            }
            if ($this->repo->membership($uid) !== null) {
                throw new \InvalidArgumentException('Вы уже в клубе — сначала выйдите из него');
            }
            if ((int) $c['members'] >= self::MAX_MEMBERS) {
                throw new \InvalidArgumentException('В клубе нет мест');
            }
            if ((bool) $c['is_open'] && $c['is_open'] !== 'f') {
                $this->repo->addMember($id, $uid, 'member');
                return ['state' => 'member'];
            }
            if (!$this->repo->hasRequest($id, $uid) && $this->repo->countRequestsBy($uid) >= self::MAX_REQUESTS) {
                throw new \InvalidArgumentException('Не больше ' . self::MAX_REQUESTS . ' заявок одновременно');
            }
            $this->repo->addRequest($id, $uid);
            return ['state' => 'requested'];
        });
    }

    public function cancelRequest(array $actor, int $id): array
    {
        $this->repo->removeRequest($id, (int) $actor['sub']);
        return ['state' => 'none'];
    }

    public function decideRequest(array $actor, int $id, int $userId, bool $accept): array
    {
        $this->requireRole($actor, $id, ['owner', 'officer']);
        return $this->tx(function () use ($id, $userId, $accept): array {
            $c = $this->repo->find($id, true);
            if (!$this->repo->removeRequest($id, $userId)) {
                throw new \InvalidArgumentException('Заявка уже рассмотрена');
            }
            if (!$accept) {
                return ['ok' => true];
            }
            if ($this->repo->membership($userId) !== null) {
                throw new \InvalidArgumentException('Игрок уже вступил в другой клуб');
            }
            if ((int) ($c['members'] ?? 0) >= self::MAX_MEMBERS) {
                throw new \InvalidArgumentException('В клубе нет мест');
            }
            $this->repo->addMember($id, $userId, 'member');
            return ['ok' => true];
        });
    }

    /** Выйти. Владелец передаёт клуб офицеру или самому давнему участнику; последний — распускает клуб. */
    public function leave(array $actor): array
    {
        $uid = (int) $actor['sub'];
        $m = $this->repo->membership($uid);
        if ($m === null) {
            throw new \InvalidArgumentException('Вы не в клубе');
        }
        $id = (int) $m['club_id'];
        return $this->tx(function () use ($uid, $id, $m): array {
            $this->repo->find($id, true);
            if ($m['role'] === 'owner') {
                $next = $this->repo->successor($id, $uid);
                if ($next === null) {
                    $this->repo->delete($id);
                    return ['state' => 'disbanded'];
                }
                $this->repo->setOwner($id, $next);
            }
            $this->repo->removeMember($id, $uid);
            return ['state' => 'left'];
        });
    }

    public function kick(array $actor, int $id, int $userId): array
    {
        $role = $this->requireRole($actor, $id, ['owner', 'officer']);
        $target = $this->repo->membership($userId);
        if ($target === null || (int) $target['club_id'] !== $id) {
            throw new \InvalidArgumentException('Игрок не в этом клубе');
        }
        if (!self::canKick($role, (string) $target['role'])) {
            throw new \RuntimeException('Forbidden');
        }
        $this->repo->removeMember($id, $userId);
        return ['ok' => true];
    }

    /** Владелец назначает офицеров и передаёт клуб. */
    public function setRole(array $actor, int $id, int $userId, string $role): array
    {
        $this->requireRole($actor, $id, ['owner']);
        $target = $this->repo->membership($userId);
        if ($target === null || (int) $target['club_id'] !== $id || $userId === (int) $actor['sub']) {
            throw new \InvalidArgumentException('Игрок не в этом клубе');
        }
        if ($role === 'owner') {
            $this->tx(function () use ($id, $userId, $actor): void {
                $this->repo->setOwner($id, $userId);
                $this->repo->setRole($id, (int) $actor['sub'], 'officer');
            });
            return ['ok' => true];
        }
        if (!in_array($role, ['officer', 'member'], true)) {
            throw new \InvalidArgumentException('Неизвестная роль');
        }
        $this->repo->setRole($id, $userId, $role);
        return ['ok' => true];
    }

    /** Администратор: распустить клуб с недопустимым названием. */
    public function adminDelete(array $actor, int $id): array
    {
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $this->repo->delete($id);
        return ['ok' => true];
    }

    /** @return string роль участника */
    private function requireRole(array $actor, int $id, array $roles): string
    {
        $m = $this->repo->membership((int) $actor['sub']);
        if ($m === null || (int) $m['club_id'] !== $id || !in_array($m['role'], $roles, true)) {
            throw new \RuntimeException('Forbidden');
        }
        return (string) $m['role'];
    }

    private function tx(callable $fn): mixed
    {
        $pdo = $this->repo->pdo();
        $pdo->beginTransaction();
        try {
            $r = $fn();
            $pdo->commit();
            return $r;
        } catch (\Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }
}
