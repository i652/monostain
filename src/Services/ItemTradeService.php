<?php
declare(strict_types=1);

namespace Stain\Services;

use Stain\Log;
use Stain\Repositories\FriendRepository;
use Stain\Repositories\ItemTradeRepository;
use Stain\Shop\Catalog;

/**
 * Обмен косметикой между друзьями — против «серого рынка» M1:
 * только вещь на вещь (без денег и подарков), только купленное или выменянное,
 * выдержка после получения, порог для новых аккаунтов, лимит предложений в сутки.
 */
final class ItemTradeService
{
    public const HOLD_DAYS = 7;
    public const MIN_ACCOUNT_DAYS = 14;
    public const MIN_GAMES = 5;
    public const MAX_PER_DAY = 3;
    public const MAX_ITEMS_SIDE = 3;

    public function __construct(
        private readonly ItemTradeRepository $repo,
        private readonly FriendRepository $friends
    ) {}

    /** Почему игрок пока не может меняться (null — может). */
    public function blocker(int $userId): ?string
    {
        $e = $this->repo->eligibility($userId);
        if ((int) $e['age_days'] < self::MIN_ACCOUNT_DAYS) {
            return 'Обмен открывается через ' . self::MIN_ACCOUNT_DAYS . ' дней после регистрации (сейчас ' . (int) $e['age_days'] . ')';
        }
        if ((int) $e['games'] < self::MIN_GAMES) {
            return 'Сыграйте хотя бы ' . self::MIN_GAMES . ' партий (сейчас ' . (int) $e['games'] . ')';
        }
        return null;
    }

    /** Можно ли вообще менять этот предмет: оформление, не подписка и не награда. */
    public static function tradable(string $code): bool
    {
        $it = Catalog::item($code);
        return $it !== null && in_array($it['kind'], Catalog::SLOTS, true) && empty($it['plus']) && (int) ($it['price'] ?? 0) > 0;
    }

    private function itemsView(int $userId): array
    {
        $out = [];
        foreach ($this->repo->items($userId) as $r) {
            $code = (string) $r['item_code'];
            if (!self::tradable($code)) {
                continue;
            }
            $it = Catalog::item($code);
            $held = in_array($r['held'], [true, 't', '1', 1], true);
            $ready = (new \DateTimeImmutable((string) $r['acquired_at']))->modify('+' . self::HOLD_DAYS . ' days')->setTimezone(new \DateTimeZone('Europe/Moscow'));
            $out[] = [
                'code' => $code,
                'title' => $it['title'],
                'kind' => $it['kind'],
                'glyph' => $it['glyph'] ?? null,
                'style' => $it['style'] ?? null,
                'ready' => $held,
                'ready_at' => $held ? null : $ready->format('d.m H:i'),
            ];
        }
        return $out;
    }

    private function isFriend(int $a, int $b): bool
    {
        $f = $this->friends->find($a, $b);
        return $f !== null && $f['status'] === 'accepted';
    }

    public function page(array $actor): array
    {
        $uid = (int) $actor['sub'];
        $title = static fn(array $codes): array => array_map(static fn(string $c): string => (string) (Catalog::item($c)['title'] ?? $c), $codes);
        return [
            'me' => $uid,
            'blocker' => $this->blocker($uid),
            'rules' => [
                'hold_days' => self::HOLD_DAYS, 'min_days' => self::MIN_ACCOUNT_DAYS, 'min_games' => self::MIN_GAMES,
                'per_day' => self::MAX_PER_DAY, 'max_items' => self::MAX_ITEMS_SIDE,
            ],
            'items' => $this->itemsView($uid),
            'friends' => array_values(array_map(static fn(array $f): array => ['id' => (int) $f['id'], 'nickname' => (string) $f['nickname']],
                array_filter($this->friends->listFor($uid), static fn(array $f): bool => ($f['dir'] ?? '') === 'friend'))),
            'trades' => array_map(static fn(array $t): array => [
                'id' => (int) $t['id'],
                'incoming' => (int) $t['to_id'] === $uid,
                'partner' => (int) $t['to_id'] === $uid ? (string) $t['from_nickname'] : (string) $t['to_nickname'],
                // С точки зрения смотрящего: что он отдаёт и что получает.
                'i_give' => $title((int) $t['to_id'] === $uid ? $t['get'] : $t['give']),
                'i_get' => $title((int) $t['to_id'] === $uid ? $t['give'] : $t['get']),
                'status' => (string) $t['status'],
                'note' => $t['note'],
                'created_at' => (new \DateTimeImmutable((string) $t['created_at']))->setTimezone(new \DateTimeZone('Europe/Moscow'))->format('d.m H:i'),
            ], $this->repo->listFor($uid)),
        ];
    }

    /** Вещи друга, доступные для обмена (без дат: чужие подробности не раскрываем). */
    public function friendItems(array $actor, int $friendId): array
    {
        if (!$this->isFriend((int) $actor['sub'], $friendId)) {
            throw new \InvalidArgumentException('Меняться можно только с друзьями');
        }
        return array_values(array_map(static fn(array $i): array => ['code' => $i['code'], 'title' => $i['title'], 'kind' => $i['kind'], 'glyph' => $i['glyph'], 'style' => $i['style']],
            array_filter($this->itemsView($friendId), static fn(array $i): bool => $i['ready'])));
    }

    /** @param list<string> $give мои вещи, @param list<string> $get вещи друга */
    public function offer(array $actor, int $to, array $give, array $get): array
    {
        $uid = (int) $actor['sub'];
        $give = array_values(array_unique(array_map('strval', $give)));
        $get = array_values(array_unique(array_map('strval', $get)));
        if ($to === $uid || !$this->isFriend($uid, $to)) {
            throw new \InvalidArgumentException('Меняться можно только с друзьями');
        }
        if (($b = $this->blocker($uid)) !== null) {
            throw new \InvalidArgumentException($b);
        }
        if (($b = $this->blocker($to)) !== null) {
            throw new \InvalidArgumentException('Друг пока не может меняться');
        }
        if ($give === [] || $get === []) {
            throw new \InvalidArgumentException('Обмен — только вещь на вещь: выберите что отдаёте и что получаете');
        }
        if (count($give) > self::MAX_ITEMS_SIDE || count($get) > self::MAX_ITEMS_SIDE) {
            throw new \InvalidArgumentException('Не больше ' . self::MAX_ITEMS_SIDE . ' вещей с каждой стороны');
        }
        if ($this->repo->countCreatedToday($uid) >= self::MAX_PER_DAY) {
            throw new \InvalidArgumentException('Не больше ' . self::MAX_PER_DAY . ' предложений в сутки');
        }
        if ($this->repo->countOpenBetween($uid, $to) > 0) {
            throw new \InvalidArgumentException('Предложение этому другу уже ждёт ответа');
        }
        $this->checkSide($uid, $to, $give, 'у вас');
        $this->checkSide($to, $uid, $get, 'у друга');
        $id = $this->repo->create($uid, $to, $give, $get);
        Log::info('обмен: предложение', ['id' => $id, 'from' => $uid, 'to' => $to]);
        return ['id' => $id];
    }

    /** Все вещи есть у владельца, выдержаны, и у получателя таких нет. */
    private function checkSide(int $owner, int $receiver, array $codes, string $whose): void
    {
        $rows = $this->repo->lockItems($owner, $codes);
        foreach ($codes as $c) {
            if (!self::tradable($c) || !isset($rows[$c]) || !in_array($rows[$c]['source'], ['purchase', 'trade'], true)) {
                throw new \InvalidArgumentException('Вещи «' . (Catalog::item($c)['title'] ?? $c) . '» нет ' . $whose . ' или её нельзя менять');
            }
            if (!in_array($rows[$c]['held'], [true, 't', '1', 1], true)) {
                throw new \InvalidArgumentException('«' . Catalog::item($c)['title'] . '» ' . $whose . ' ещё на выдержке ' . self::HOLD_DAYS . ' дней');
            }
            if ($this->repo->owns($receiver, $c)) {
                throw new \InvalidArgumentException('«' . Catalog::item($c)['title'] . '» уже есть ' . ($whose === 'у вас' ? 'у друга' : 'у вас'));
            }
        }
    }

    /** Ответ получателя: accept — атомарный обмен, decline — отказ. Отправитель может отменить. */
    public function decide(array $actor, int $id, string $action): array
    {
        $uid = (int) $actor['sub'];
        $pdo = $this->repo->pdo();
        $pdo->beginTransaction();
        try {
            $t = $this->repo->lock($id);
            if ($t === null || ((int) $t['to_id'] !== $uid && (int) $t['from_id'] !== $uid)) {
                throw new \RuntimeException('Not found');
            }
            if ($t['status'] !== 'open') {
                throw new \InvalidArgumentException('Предложение уже закрыто');
            }
            $from = (int) $t['from_id'];
            $to = (int) $t['to_id'];
            if ($action === 'cancel' && $uid === $from) {
                $this->repo->setStatus($id, 'cancelled');
            } elseif ($action === 'decline' && $uid === $to) {
                $this->repo->setStatus($id, 'declined');
            } elseif ($action === 'accept' && $uid === $to) {
                try {
                    if (($b = $this->blocker($to)) !== null) {
                        throw new \InvalidArgumentException($b);
                    }
                    $this->checkSide($from, $to, $t['give'], 'у друга');
                    $this->checkSide($to, $from, $t['get'], 'у вас');
                } catch (\InvalidArgumentException $e) {
                    // Вещи успели уйти или ещё на выдержке — предложение больше не исполнимо.
                    $this->repo->setStatus($id, 'failed', mb_substr($e->getMessage(), 0, 200));
                    $pdo->commit();
                    throw $e;
                }
                foreach ($t['give'] as $c) {
                    $this->repo->transfer($from, $to, $c, Catalog::item($c)['kind']);
                }
                foreach ($t['get'] as $c) {
                    $this->repo->transfer($to, $from, $c, Catalog::item($c)['kind']);
                }
                $this->repo->setStatus($id, 'accepted');
                Log::info('обмен: состоялся', ['id' => $id, 'from' => $from, 'to' => $to, 'give' => $t['give'], 'get' => $t['get']]);
            } else {
                throw new \RuntimeException('Forbidden');
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['ok' => true];
    }
}
