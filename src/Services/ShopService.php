<?php
declare(strict_types=1);

namespace Stain\Services;

use Stain\Config;
use Stain\Repositories\ShopRepository;
use Stain\Shop\Catalog;

/**
 * Магазин косметики, подписка «Моностейн+», сезонный пропуск и приём платежей.
 *
 * Платёжная цепочка одинакова для эмулятора и будущего настоящего провайдера:
 *   1) createOrder — заказ с ценой из каталога (клиент цену не передаёт), ключ идемпотентности;
 *   2) провайдер присылает вебхук с подписью HMAC-SHA256 — handleWebhook проверяет подпись,
 *      сумму и валюту, отбрасывает повторы по event_id;
 *   3) в одной транзакции: статус заказа, запись в журнал, начисление предмета.
 */
final class ShopService
{
    public const PROVIDER = 'emulator';

    public function __construct(private readonly ShopRepository $shop) {}

    // ------------------------------------------------------------------ витрина

    public function storefront(array $actor): array
    {
        $userId = (int) $actor['sub'];
        $owned = $this->ownedSet($userId);
        $row = $this->shop->userShopRow($userId);
        $equipped = $this->equippedOf($row);
        $items = [];
        $currentPass = Catalog::season()['pass_item'];
        $offers = Catalog::weeklyOffers(null, $owned); // купленное в подборку не попадает
        foreach (Catalog::items() as $code => $it) {
            if ($it['kind'] === 'pass' && $code !== $currentPass) {
                continue; // пропуски прошлых и будущих сезонов не продаются
            }
            $price = is_int($it['price']) && $it['price'] > 0 ? Catalog::priceNow($code, null, $owned) : $it['price'];
            $offer = in_array($code, $offers['codes'], true);
            $items[] = [
                'code' => $code,
                'kind' => $it['kind'],
                'title' => $it['title'],
                'desc' => $it['desc'],
                // Откуда предмет: shop — покупается, default — есть у всех, plus — подписка, reward — сезон, праздник, турнир.
                'source' => $it['price'] === 0 ? 'default' : (is_int($it['price']) ? 'shop' : (!empty($it['plus']) ? 'plus' : 'reward')),
                'offer' => $offer,
                'price' => $price,
                'price_text' => $price ? Catalog::rub($price) : null,
                'price_full_text' => $offer ? Catalog::rub((int) $it['price']) : null,
                'discount' => $offer ? (int) round(100 - $price * 100 / $it['price']) : 0,
                'glyph' => $it['glyph'] ?? null,
                'style' => $it['style'] ?? null,
                'plus' => (bool) ($it['plus'] ?? false),
                'owned' => isset($owned[$code]),
                'equipped' => in_array($code, $equipped, true),
            ];
        }
        return [
            'items' => $items,
            'offers' => ['resets_at' => $offers['resets_at'], 'codes' => $offers['codes']],
            'equipped' => $equipped,
            'plus_until' => $row['plus_until'] ?? null,
            'has_plus' => $this->truthy($row['has_plus'] ?? false),
            'season' => $this->seasonView($userId),
            'streak' => $this->streakView($userId),
            'orders' => $this->ordersView($userId, 10),
            'legal' => \Stain\Legal::enabled(),
            'test_mode' => $this->mode() === 'emulator',
        ];
    }

    /** Награды сезона с отметкой «получено» для прогресса $p (xp, has_pass). */
    private function seasonRewards(array $s, array $p): array
    {
        $level = Catalog::levelFor((int) $p['xp'], $s);
        $rewards = [];
        foreach ($s['rewards'] as $lvl => [$track, $code]) {
            $it = Catalog::item($code);
            $rewards[] = ['level' => $lvl, 'track' => $track, 'code' => $code, 'title' => $it['title'] ?? $code, 'kind' => $it['kind'] ?? '',
                'glyph' => $it['glyph'] ?? null, 'style' => $it['style'] ?? null,
                'unlocked' => $level >= $lvl && ($track === 'free' || $this->truthy($p['has_pass']))];
        }
        return $rewards;
    }

    public function seasonView(int $userId, ?array $all = null): array
    {
        $s = Catalog::season();
        $all ??= $this->shop->seasonsOf($userId);
        $p = $all[$s['code']] ?? ['xp' => 0, 'has_pass' => false];
        $xp = (int) $p['xp'];
        $level = Catalog::levelFor($xp, $s);
        $rewards = $this->seasonRewards($s, $p);
        // Архив: прошлые сезоны, в которых игрок что-то набрал.
        $archive = [];
        foreach (Catalog::SEASONS as $code => $old) {
            if ($code === $s['code'] || $old['starts'] > $s['starts'] || !isset($all[$code])) {
                continue;
            }
            $got = array_values(array_filter($this->seasonRewards($old, $all[$code]), static fn($r) => $r['unlocked']));
            $archive[] = ['code' => $code, 'title' => $old['title'], 'level' => Catalog::levelFor((int) $all[$code]['xp'], $old), 'levels' => $old['levels'],
                'has_pass' => $this->truthy($all[$code]['has_pass']), 'rewards' => $got];
        }
        return [
            'archive' => $archive,
            'code' => $s['code'], 'title' => $s['title'], 'ends' => $s['ends'],
            'xp' => $xp, 'level' => $level, 'levels' => $s['levels'], 'xp_per_level' => $s['xp_per_level'],
            'xp_in_level' => $level >= $s['levels'] ? $s['xp_per_level'] : $xp % $s['xp_per_level'],
            'has_pass' => $this->truthy($p['has_pass']),
            'rewards' => $rewards,
            'next_reward' => $this->nextReward($rewards, $xp, $s, $this->truthy($p['has_pass'])),
            'quests' => $this->questsView($userId),
        ];
    }

    /**
     * Ближайшая награда, до которой игрок ещё не дошёл: сначала на своей дорожке
     * (бесплатная или с пропуском), сколько опыта до неё и есть ли рядом награда пропуска.
     */
    private function nextReward(array $rewards, int $xp, array $s, bool $hasPass): ?array
    {
        $level = Catalog::levelFor($xp, $s);
        foreach ($rewards as $r) {
            if ($r['level'] <= $level || ($r['track'] === 'pass' && !$hasPass)) {
                continue;
            }
            return $r + ['xp_left' => max(0, $r['level'] * $s['xp_per_level'] - $xp)];
        }
        return null;
    }

    /** Все предметы, доступные пользователю: купленные, по умолчанию, по подписке и наградам сезона. */
    private function ownedSet(int $userId, ?array $row = null): array
    {
        $owned = array_fill_keys(array_values(Catalog::DEFAULTS), true);
        foreach ($this->shop->ownedItems($userId) as $code) {
            $owned[$code] = true;
        }
        $row ??= $this->shop->userShopRow($userId);
        if ($this->truthy($row['has_plus'] ?? false)) {
            foreach (Catalog::items() as $code => $it) {
                if (!empty($it['plus'])) {
                    $owned[$code] = true;
                }
            }
        }
        // Награды всех сезонов, включая прошлые, остаются у игрока.
        foreach ($this->shop->seasonsOf($userId) as $code => $p) {
            if (!isset(Catalog::SEASONS[$code])) {
                continue;
            }
            foreach ($this->seasonRewards(Catalog::SEASONS[$code], $p) as $r) {
                if ($r['unlocked']) {
                    $owned[$r['code']] = true;
                }
            }
        }
        return $owned;
    }

    private function equippedOf(?array $row): array
    {
        $eq = $row['equipped'] ?? [];
        if (is_string($eq)) {
            $eq = json_decode($eq, true) ?: [];
        }
        $out = Catalog::DEFAULTS;
        foreach (Catalog::SLOTS as $slot) {
            $code = (string) ($eq[$slot] ?? '');
            $it = Catalog::item($code);
            if ($it !== null && $it['kind'] === $slot) {
                $out[$slot] = $code;
            }
        }
        return $out;
    }

    public function equip(array $actor, string $code): array
    {
        $userId = (int) $actor['sub'];
        $it = Catalog::item($code);
        if ($it === null || !in_array($it['kind'], Catalog::SLOTS, true)) {
            throw new \InvalidArgumentException('Этот предмет нельзя надеть');
        }
        $row = $this->shop->userShopRow($userId);
        if (!isset($this->ownedSet($userId, $row)[$code])) {
            throw new \InvalidArgumentException('Сначала получите этот предмет');
        }
        $eq = $this->equippedOf($row);
        $eq[$it['kind']] = $code;
        $this->shop->setEquipped($userId, $eq);
        return ['equipped' => $eq];
    }

    /**
     * Оформление игроков для партии: только то, что им действительно доступно.
     * @param int[] $userIds
     * @return array<int, array{token:string, glyph:string, dice:string, theme:string}>
     */
    public function skinsFor(array $userIds): array
    {
        $out = [];
        foreach ($this->shop->shopRowsFor($userIds) as $userId => $row) {
            $eq = $this->equippedOf($row);
            $owned = $this->ownedSet($userId, $row);
            foreach ($eq as $slot => $code) {
                if (!isset($owned[$code])) {
                    $eq[$slot] = Catalog::DEFAULTS[$slot];
                }
            }
            $out[$userId] = [
                'token' => $eq['token'],
                'glyph' => (string) (Catalog::item($eq['token'])['glyph'] ?? ''),
                'dice' => (string) (Catalog::item($eq['dice'])['style'] ?? 'classic'),
                'theme' => (string) (Catalog::item($eq['theme'])['style'] ?? 'classic'),
            ];
        }
        return $out;
    }

    /** Стиль надетой рамки профиля для аватара в шапке ('' — без рамки или рамка больше недоступна). */
    public function frameStyle(int $userId): string
    {
        $row = $this->shop->userShopRow($userId);
        $code = $this->equippedOf($row)['frame'];
        if ($code === Catalog::DEFAULTS['frame'] || !isset($this->ownedSet($userId, $row)[$code])) {
            return '';
        }
        return (string) (Catalog::item($code)['style'] ?? '');
    }

    public function hasPlus(int $userId): bool
    {
        return $this->truthy($this->shop->userShopRow($userId)['has_plus'] ?? false);
    }

    /** Опыт сезона за законченную партию; подписчикам — вдвое больше. */
    public function awardGameXp(int $userId, bool $won, bool $online): void
    {
        $xp = 40 + ($won ? 60 : 0) + ($online ? 20 : 0);
        $row = $this->shop->userShopRow($userId);
        if ($this->truthy($row['has_plus'] ?? false)) {
            $xp *= 2;
        }
        $this->shop->addSeasonXp($userId, Catalog::season()['code'], $xp);
    }

    /** Опыт сезона сверх обычного (событие недели, турнир); подписчикам вдвое. */
    public function awardXp(int $userId, int $xp): void
    {
        $row = $this->shop->userShopRow($userId);
        if ($this->truthy($row['has_plus'] ?? false)) {
            $xp *= 2;
        }
        $this->shop->addSeasonXp($userId, Catalog::season()['code'], $xp);
    }

    /** Приз турнира: опыт сезона (подписчикам вдвое) и, победителю, предмет. */
    public function awardTournament(int $userId, int $xp, ?string $itemCode): void
    {
        $this->awardXp($userId, $xp);
        if ($itemCode !== null) {
            $this->shop->grantItem($userId, $itemCode, 'tournament');
        }
    }

    /**
     * Засчитывает партию в задания сезона. $metrics — счётчики игрока (games, wins, buys…).
     * За выполненное задание сразу начисляется опыт (подписчикам — тоже вдвое).
     * @return list<string> названия заданий, выполненных этой партией
     */
    public function progressQuests(int $userId, array $metrics, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $plus = $this->truthy($this->shop->userShopRow($userId)['has_plus'] ?? false);
        $done = [];
        foreach (Catalog::activeQuests($userId, $now) as $period => $quests) {
            foreach ($quests as $code => $q) {
                $delta = (int) ($metrics[$q['metric']] ?? 0);
                if ($delta <= 0) {
                    continue;
                }
                if ($this->shop->addQuestProgress($userId, $period, $code, $delta, (int) $q['goal'])) {
                    $this->shop->addSeasonXp($userId, Catalog::season()['code'], $q['xp'] * ($plus ? 2 : 1));
                    $done[] = $q['title'];
                }
            }
        }
        return $done;
    }

    // ------------------------------------------------------------------ серия входов

    /** Награда за n-й день серии (n ≥ 1). */
    public static function streakXp(int $day): int
    {
        return Catalog::STREAK_XP[(max(1, $day) - 1) % count(Catalog::STREAK_XP)];
    }

    /**
     * Серия входов для витрины: сколько дней подряд, отмечен ли сегодня, неделя наград.
     * Серия «живая», если последний отмеченный день — сегодня или вчера.
     */
    /**
     * Доигранная партия праздника: счётчик +1 и выдача наград дорожки, до которых дотянулись.
     * @return list<string> новые предметы
     */
    public function progressHoliday(int $userId, string $holiday): array
    {
        if (!isset(\Stain\Game\Holiday::LIST[$holiday])) {
            return [];
        }
        $games = $this->shop->addHolidayGame($userId, $holiday);
        $owned = array_flip($this->shop->ownedItems($userId));
        $new = [];
        foreach (\Stain\Game\Holiday::rewardsFor($holiday, $games) as $item) {
            if (!isset($owned[$item])) {
                $this->shop->grantItem($userId, $item, 'holiday');
                $new[] = $item;
            }
        }
        return $new;
    }

    /** Дорожка праздника для лобби: сыграно, ступени с предметами и отметкой «получено». */
    public function holidayView(int $userId, array $holiday): array
    {
        $games = $this->shop->holidayGames($userId, (string) $holiday['code']);
        $track = [];
        foreach ($holiday['track'] as $need => $code) {
            $it = Catalog::item($code);
            $track[] = ['need' => (int) $need, 'code' => $code, 'title' => $it['title'] ?? $code, 'kind' => $it['kind'] ?? '',
                'glyph' => $it['glyph'] ?? '', 'style' => $it['style'] ?? '', 'done' => $games >= (int) $need];
        }
        return ['games' => $games, 'track' => $track];
    }

    public function streakView(int $userId, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $local = $now->setTimezone(new \DateTimeZone(Catalog::QUEST_TZ));
        $today = $local->format('Y-m-d');
        $yesterday = $local->modify('-1 day')->format('Y-m-d');
        $row = $this->shop->streakRow($userId);
        $last = $row['last_day'] ?? null;
        $claimed = $last === $today;
        $streak = ($last === $today || $last === $yesterday) ? (int) $row['streak'] : 0;
        $next = $streak + 1; // день, который будет отмечен следующим (сегодня или завтра)
        $plus = $this->truthy($this->shop->userShopRow($userId)['has_plus'] ?? false);
        // Неделя наград вокруг текущего дня: начало цикла из 7 дней, куда попадает следующий день.
        $anchor = $claimed ? $streak : $next;
        $cycleStart = intdiv($anchor - 1, 7) * 7 + 1;
        $week = [];
        for ($d = $cycleStart; $d < $cycleStart + 7; $d++) {
            $week[] = [
                'day' => $d,
                'xp' => self::streakXp($d) * ($plus ? 2 : 1),
                'state' => $d <= $streak ? 'done' : ($d === $next && !$claimed ? 'today' : 'next'),
            ];
        }
        return [
            'streak' => $streak,
            'best' => (int) ($row['best'] ?? 0),
            'claimed_today' => $claimed,
            'today_xp' => $claimed ? 0 : self::streakXp($next) * ($plus ? 2 : 1),
            'week' => $week,
            'resets_at' => $local->modify('tomorrow')->format(DATE_ATOM),
        ];
    }

    /** Забрать награду дня. Повторно в тот же день — ошибка. */
    public function claimStreak(array $actor, ?\DateTimeImmutable $now = null): array
    {
        $userId = (int) $actor['sub'];
        $now ??= new \DateTimeImmutable();
        $local = $now->setTimezone(new \DateTimeZone(Catalog::QUEST_TZ));
        $day = $this->shop->claimStreakDay($userId, $local->format('Y-m-d'), $local->modify('-1 day')->format('Y-m-d'));
        if ($day === null) {
            throw new \InvalidArgumentException('Награда за сегодня уже получена — возвращайтесь завтра');
        }
        $plus = $this->truthy($this->shop->userShopRow($userId)['has_plus'] ?? false);
        $xp = self::streakXp($day) * ($plus ? 2 : 1);
        $this->shop->addSeasonXp($userId, Catalog::season()['code'], $xp);
        return ['xp' => $xp, 'day' => $day, 'streak' => $this->streakView($userId, $now)];
    }

    /** Задания для витрины: ежедневные и еженедельные с прогрессом и временем сброса. */
    public function questsView(int $userId, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $active = Catalog::activeQuests($userId, $now);
        $rows = $this->shop->questRows($userId, array_keys($active));
        $tz = new \DateTimeZone(Catalog::QUEST_TZ);
        $local = $now->setTimezone($tz);
        $resets = [
            'd' => $local->modify('tomorrow')->format(DATE_ATOM),
            'w' => $local->modify('next monday')->setTime(0, 0)->format(DATE_ATOM),
        ];
        $out = [];
        foreach ($active as $period => $quests) {
            $kind = $period[0] === 'd' ? 'daily' : 'weekly';
            $list = [];
            foreach ($quests as $code => $q) {
                $r = $rows[$period . '|' . $code] ?? ['progress' => 0, 'done' => false];
                $list[] = ['code' => $code, 'metric' => $q['metric'], 'title' => $q['title'], 'goal' => $q['goal'], 'xp' => $q['xp'], 'progress' => $r['progress'], 'done' => $r['done']];
            }
            $out[$kind] = ['resets_at' => $resets[$period[0]], 'items' => $list];
        }
        return $out;
    }

    // ------------------------------------------------------------------ заказы

    public function createOrder(array $actor, string $itemCode, string $idempotencyKey): array
    {
        $userId = (int) $actor['sub'];
        $it = Catalog::item($itemCode);
        if ($it === null || !is_int($it['price']) || $it['price'] <= 0) {
            throw new \InvalidArgumentException('Этот предмет не продаётся');
        }
        // Цену считает сервер: для «Предложений недели» — со скидкой на момент заказа.
        $price = Catalog::priceNow($itemCode, null, $this->ownedSet($userId)) ?? $it['price'];
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $idempotencyKey)) {
            throw new \InvalidArgumentException('Некорректный ключ запроса');
        }
        if (in_array($it['kind'], Catalog::SLOTS, true) && in_array($itemCode, $this->shop->ownedItems($userId), true)) {
            throw new \InvalidArgumentException('Этот предмет у вас уже есть');
        }
        if ($it['kind'] === 'pass' && $itemCode !== Catalog::season()['pass_item']) {
            throw new \InvalidArgumentException('Этот пропуск больше не продаётся');
        }
        if ($it['kind'] === 'pass' && $this->truthy($this->shop->season($userId, Catalog::season()['code'])['has_pass'])) {
            throw new \InvalidArgumentException('Пропуск сезона уже куплен');
        }
        $order = $this->shop->createOrder(self::uuid(), $userId, $itemCode, $price, $idempotencyKey);
        if ($order === [] || (string) $order['item_code'] !== $itemCode) {
            throw new \InvalidArgumentException('Повторите покупку');
        }
        return $this->orderView($order) + ['pay_url' => '/pay/emulator/' . $order['id']];
    }

    public function getOrder(array $actor, string $orderId): array
    {
        self::requireUuid($orderId);
        $o = $this->shop->findOrder($orderId);
        if ($o === null || (int) $o['user_id'] !== (int) $actor['sub']) {
            throw new \RuntimeException('Not found');
        }
        return $this->orderView($o);
    }

    private function orderView(array $o, ?array $receipts = null, ?array $quote = null): array
    {
        $it = Catalog::item((string) $o['item_code']);
        $id = (string) $o['id'];
        $receipts ??= $this->shop->receiptKinds([$id])[$id] ?? [];
        $view = [
            'id' => $id,
            'item_code' => (string) $o['item_code'],
            'title' => $it['title'] ?? (string) $o['item_code'],
            'amount' => (int) $o['amount_kop'],
            'amount_text' => Catalog::rub((int) $o['amount_kop']),
            'status' => (string) $o['status'],
            'method' => $o['method'] ?? null,
            'fail_reason' => $o['fail_reason'] ?? null,
            'created_at' => (string) $o['created_at'],
            'paid_at' => $o['paid_at'] ?? null,
            'refund_status' => $o['refund_status'] ?? null,
            'refund_note' => $o['refund_note'] ?? null,
            'refund_amount_text' => isset($o['refund_amount_kop']) ? Catalog::rub((int) $o['refund_amount_kop']) : null,
            'receipts' => $receipts,
        ];
        if ($quote !== null) {
            $view['refund'] = $quote['ok'] ? ['amount' => $quote['amount'], 'amount_text' => Catalog::rub($quote['amount'])] : null;
            $view['refund_why'] = $quote['why'];
        }
        return $view;
    }

    /** Заказы игрока с чеками и тем, можно ли вернуть деньги. */
    public function ordersView(int $userId, int $limit = 20): array
    {
        $orders = $this->shop->listOrders($userId, $limit);
        $kinds = $this->shop->receiptKinds(array_map(static fn(array $o): string => (string) $o['id'], $orders));
        return array_map(fn(array $o): array => $this->orderView($o, $kinds[(string) $o['id']] ?? [], $this->refundQuote($o)), $orders);
    }

    /** Условия возврата для заказа по текущему состоянию игрока. */
    public function refundQuote(array $o, ?int $now = null): array
    {
        $userId = (int) $o['user_id'];
        $code = (string) $o['item_code'];
        $it = Catalog::item($code);
        $ctx = [];
        if ($it !== null && in_array($it['kind'], Catalog::SLOTS, true)) {
            $ctx['owned'] = in_array($code, $this->shop->ownedItems($userId), true);
        } elseif (($it['kind'] ?? '') === 'subscription') {
            $ctx['plus_until'] = $this->shop->userShopRow($userId)['plus_until'] ?? null;
        } elseif (($it['kind'] ?? '') === 'pass') {
            $season = Catalog::seasonByPass($code);
            if ($season !== null) {
                $p = $this->shop->season($userId, $season['code']);
                foreach ($this->seasonRewards($season, $p) as $r) {
                    if ($r['track'] === 'pass' && $r['unlocked']) {
                        $ctx['pass_rewards'] = true;
                    }
                }
            }
        }
        return \Stain\Shop\Refunds::quote($o, $ctx, $now ?? time());
    }

    /** Игрок просит вернуть деньги. Решение принимает администратор в /panel/payments. */
    public function requestRefund(array $actor, string $orderId, string $reason): array
    {
        self::requireUuid($orderId);
        $o = $this->shop->findOrder($orderId);
        if ($o === null || (int) $o['user_id'] !== (int) $actor['sub']) {
            throw new \RuntimeException('Not found');
        }
        $q = $this->refundQuote($o);
        if (!$q['ok']) {
            throw new \InvalidArgumentException((string) $q['why']);
        }
        $reason = mb_substr(trim($reason), 0, 300);
        $this->shop->requestRefund($orderId, $q['amount'], $reason !== '' ? $reason : 'Без причины');
        \Stain\Log::info('заявка на возврат', ['order' => $orderId, 'amount' => $q['amount']]);
        return $this->orderView($this->shop->findOrder($orderId) ?? $o, null, $this->refundQuote($this->shop->findOrder($orderId) ?? $o));
    }

    /**
     * Решение администратора: вернуть (в эмуляторе — подписанный вебхук refund.succeeded тем же путём,
     * что у настоящего провайдера) или отказать с пояснением. Вернуть можно и без заявки игрока.
     */
    public function decideRefund(array $actor, string $orderId, bool $approve, string $note): array
    {
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        self::requireUuid($orderId);
        $o = $this->shop->findOrder($orderId);
        if ($o === null) {
            throw new \RuntimeException('Not found');
        }
        if ($o['status'] !== 'paid') {
            throw new \InvalidArgumentException('Вернуть можно только оплаченный заказ');
        }
        $note = mb_substr(trim($note), 0, 300);
        if (!$approve) {
            $this->shop->setRefundStatus($orderId, 'declined', $note !== '' ? $note : 'Условия возврата не выполнены');
            return ['ok' => true, 'result' => 'declined'];
        }
        $amount = (string) ($o['refund_status'] ?? '') === 'requested' && (int) ($o['refund_amount_kop'] ?? 0) > 0
            ? (int) $o['refund_amount_kop'] : (int) $o['amount_kop'];
        if ($note !== '') {
            $this->shop->setRefundStatus($orderId, (string) ($o['refund_status'] ?? 'requested') ?: 'requested', $note);
        }
        if ($this->mode() !== 'emulator') {
            throw new \RuntimeException('Возврат через настоящего провайдера ещё не подключён');
        }
        $body = (string) json_encode([
            'event_id' => 'emu_' . bin2hex(random_bytes(10)),
            'type' => 'refund.succeeded',
            'order_id' => $orderId,
            'refund_id' => 'emu_ref_' . bin2hex(random_bytes(6)),
            'amount_kop' => $amount,
            'currency' => (string) $o['currency'],
            'created_at' => gmdate('c'),
        ], JSON_UNESCAPED_UNICODE);
        return $this->handleWebhook(self::PROVIDER, $body, $this->sign($body));
    }

    /** Заказы для админки. */
    public function adminOrders(array $actor): array
    {
        if (($actor['role'] ?? '') !== 'admin') {
            throw new \RuntimeException('Forbidden');
        }
        $rows = $this->shop->listOrdersAdmin(100);
        $kinds = $this->shop->receiptKinds(array_map(static fn(array $o): string => (string) $o['id'], $rows));
        return array_map(fn(array $o): array => $this->orderView($o, $kinds[(string) $o['id']] ?? []) + [
            'nickname' => (string) ($o['nickname'] ?? ''),
            'refund_reason' => $o['refund_reason'] ?? null,
            'refund_amount' => isset($o['refund_amount_kop']) ? (int) $o['refund_amount_kop'] : null,
        ], $rows);
    }

    /** Чек заказа (приход или возврат прихода): владелец заказа или администратор. */
    public function receipt(array $actor, string $orderId, string $kind): array
    {
        self::requireUuid($orderId);
        $o = $this->shop->findOrder($orderId);
        if ($o === null || ((int) $o['user_id'] !== (int) $actor['sub'] && ($actor['role'] ?? '') !== 'admin')) {
            throw new \RuntimeException('Not found');
        }
        $r = in_array($kind, ['income', 'income_return'], true) ? $this->shop->findReceipt($orderId, $kind) : null;
        if ($r === null) {
            throw new \RuntimeException('Not found');
        }
        $payload = is_string($r['payload']) ? (json_decode($r['payload'], true) ?: []) : (array) $r['payload'];
        return $payload + ['created_at' => (string) $r['created_at'], 'email' => $r['email']];
    }

    /** Состав чека по 54-ФЗ. В эмуляторе — не фискальный документ, номер с префиксом ЭМУ. */
    private function buildReceipt(array $order, string $kind, int $amountKop, ?string $method): array
    {
        $it = Catalog::item((string) $order['item_code']);
        $email = $this->shop->userEmail((int) $order['user_id']);
        if ($email !== null && str_ends_with($email, '@oauth.monostain.invalid')) {
            $email = null;
        }
        $legal = \Stain\Legal::enabled();
        return [
            'kind' => $kind,
            'kind_title' => $kind === 'income' ? 'Приход' : 'Возврат прихода',
            'seller' => $legal ? \Stain\Legal::sellerName() : 'ИП (данные продавца не заданы)',
            'inn' => $legal ? \Stain\Config::get('SELLER_INN', '') : '—',
            'tax_system' => \Stain\Legal::taxSystem() === 'НПД' ? 'НПД' : 'УСН доход',
            'site' => rtrim(\Stain\Config::get('APP_URL', 'https://monostain.ru'), '/'),
            'items' => [[
                'name' => $it['title'] ?? (string) $order['item_code'],
                'qty' => 1,
                'price_kop' => $amountKop,
                'vat' => 'Без НДС',
                'payment_subject' => 'Услуга',
                'payment_mode' => 'Полный расчёт',
            ]],
            'total_kop' => $amountKop,
            'paid_by' => $method === 'sbp' ? 'Безналичными (СБП)' : 'Безналичными (карта)',
            'email' => $email,
            'number' => 'ЭМУ-' . strtoupper(substr(hash('sha256', $order['id'] . $kind), 0, 10)),
            'emulated' => $this->mode() === 'emulator',
        ];
    }

    // ------------------------------------------------------------------ вебхук и эмулятор

    public function mode(): string
    {
        return (string) Config::get('PAYMENTS_MODE', 'emulator');
    }

    private function secret(): string
    {
        $s = (string) Config::get('PAYMENT_WEBHOOK_SECRET', '');
        if (strlen($s) < 32) {
            if (Config::get('APP_ENV', 'prod') !== 'dev' && $this->mode() !== 'emulator') {
                throw new \RuntimeException('PAYMENT_WEBHOOK_SECRET не задан');
            }
            // Эмулятор и dev: секрет выводится из JWT_SECRET, наружу не показывается.
            $s = hash('sha256', 'payments|' . Config::get('JWT_SECRET', 'dev-secret-change-me-dev-secret-change-me'));
        }
        return $s;
    }

    public function sign(string $body): string
    {
        return hash_hmac('sha256', $body, $this->secret());
    }

    /**
     * Приём уведомления провайдера. Идемпотентно: повтор того же event_id ничего не меняет.
     * @return array{ok:bool, result:string}
     */
    public function handleWebhook(string $provider, string $rawBody, string $signature): array
    {
        if ($provider !== self::PROVIDER) {
            throw new \InvalidArgumentException('Неизвестный провайдер');
        }
        if ($signature === '' || !hash_equals($this->sign($rawBody), $signature)) {
            \Stain\Log::warning('вебхук с неверной подписью', ['provider' => $provider, 'ip' => $_SERVER['REMOTE_ADDR'] ?? null]);
            throw new \RuntimeException('Forbidden');
        }
        $e = json_decode($rawBody, true);
        if (!is_array($e) || !isset($e['event_id'], $e['type'], $e['order_id'])) {
            throw new \InvalidArgumentException('Некорректное уведомление');
        }
        $eventId = substr((string) $e['event_id'], 0, 80);
        $orderId = (string) $e['order_id'];
        if (!preg_match('/^[0-9a-f-]{36}$/', $orderId)) {
            throw new \InvalidArgumentException('Некорректный заказ');
        }
        $pdo = $this->shop->pdo();
        $pdo->beginTransaction();
        try {
            if (!$this->shop->insertEvent($provider, $eventId, $orderId, (string) $e['type'], $e)) {
                $pdo->commit();
                return ['ok' => true, 'result' => 'duplicate'];
            }
            $order = $this->shop->findOrder($orderId, true);
            $result = $this->applyEvent($order, $e);
            $this->shop->setEventResult($provider, $eventId, $result);
            $pdo->commit();
            \Stain\Log::info('вебхук оплаты', ['provider' => $provider, 'event' => $eventId, 'order' => $orderId, 'type' => (string) $e['type'], 'result' => $result]);
            return ['ok' => true, 'result' => $result];
        } catch (\Throwable $ex) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $ex;
        }
    }

    private function applyEvent(?array $order, array $e): string
    {
        if ($order === null) {
            return 'order_not_found';
        }
        $type = (string) $e['type'];
        if ($type === 'refund.succeeded') {
            return $this->applyRefund($order, $e);
        }
        if ($order['status'] !== 'pending') {
            return 'already_' . $order['status'];
        }
        $method = in_array($e['method'] ?? null, ['card', 'sbp'], true) ? (string) $e['method'] : null;
        if ($type === 'payment.failed' || $type === 'payment.cancelled') {
            $reason = isset($e['reason']) ? mb_substr((string) $e['reason'], 0, 120) : null;
            $this->shop->setOrderOutcome((string) $order['id'], $type === 'payment.failed' ? 'failed' : 'cancelled', (string) ($e['payment_id'] ?? '') ?: null, $method, $reason);
            return 'marked_' . $type;
        }
        if ($type !== 'payment.succeeded') {
            return 'ignored';
        }
        if ((int) ($e['amount_kop'] ?? -1) !== (int) $order['amount_kop'] || strtoupper((string) ($e['currency'] ?? '')) !== $order['currency']) {
            $this->shop->setOrderOutcome((string) $order['id'], 'failed', null, $method, 'Сумма не совпала с заказом');
            return 'amount_mismatch';
        }
        $userId = (int) $order['user_id'];
        $code = (string) $order['item_code'];
        $it = Catalog::item($code);
        $this->shop->setOrderOutcome((string) $order['id'], 'paid', (string) ($e['payment_id'] ?? '') ?: null, $method, null);
        $this->shop->addLedger($userId, (string) $order['id'], 'payment', $code, (int) $order['amount_kop'], 'оплата заказа');
        $this->shop->addReceipt((string) $order['id'], 'income', (int) $order['amount_kop'], null, $this->buildReceipt($order, 'income', (int) $order['amount_kop'], $method));
        if ($it === null) {
            return 'paid_unknown_item';
        }
        if ($it['kind'] === 'subscription') {
            $this->shop->extendPlus($userId, (int) $it['days']);
        } elseif ($it['kind'] === 'pass') {
            // Пропуск — того сезона, для которого куплен (даже если оплата пришла уже после смены сезона).
            $this->shop->grantPass($userId, (Catalog::seasonByPass($code) ?? Catalog::season())['code']);
        } else {
            $this->shop->grantItem($userId, $code, 'purchase');
        }
        $this->shop->addLedger($userId, (string) $order['id'], 'grant', $code, 0, 'начислено: ' . $it['title']);
        return 'granted';
    }

    /** Возврат: статус, журнал, чек возврата и снятие купленного. */
    private function applyRefund(array $order, array $e): string
    {
        if ($order['status'] !== 'paid') {
            return 'refund_not_paid_' . $order['status'];
        }
        $amount = (int) ($e['amount_kop'] ?? 0);
        if ($amount <= 0 || $amount > (int) $order['amount_kop'] || strtoupper((string) ($e['currency'] ?? '')) !== $order['currency']) {
            return 'refund_amount_invalid';
        }
        $userId = (int) $order['user_id'];
        $code = (string) $order['item_code'];
        $it = Catalog::item($code);
        $this->shop->markRefunded((string) $order['id'], $amount);
        $this->shop->addLedger($userId, (string) $order['id'], 'refund', $code, $amount, 'возврат по заказу');
        $this->shop->addReceipt((string) $order['id'], 'income_return', $amount, null, $this->buildReceipt($order, 'income_return', $amount, $order['method'] ?? null));
        if ($it === null) {
            return 'refunded';
        }
        if ($it['kind'] === 'subscription') {
            $this->shop->shortenPlus($userId, \Stain\Shop\Refunds::plusDays($amount, (int) $order['amount_kop'], (int) $it['days']));
        } elseif ($it['kind'] === 'pass') {
            $this->shop->revokePass($userId, (Catalog::seasonByPass($code) ?? Catalog::season())['code']);
        } elseif (in_array($it['kind'], Catalog::SLOTS, true)) {
            $this->shop->revokeItem($userId, $code);
            $eq = $this->equippedOf($this->shop->userShopRow($userId));
            if (($eq[$it['kind']] ?? '') === $code) {
                $eq[$it['kind']] = Catalog::DEFAULTS[$it['kind']];
                $this->shop->setEquipped($userId, $eq);
            }
        }
        return 'refunded';
    }

    /**
     * Эмулятор провайдера: «платёжная страница» решает исход и шлёт подписанный вебхук
     * тем же путём, что и настоящий провайдер (handleWebhook).
     */
    public function emulatorComplete(array $actor, string $orderId, array|bool $input): array
    {
        if ($this->mode() !== 'emulator') {
            throw new \RuntimeException('Forbidden');
        }
        self::requireUuid($orderId);
        $order = $this->shop->findOrder($orderId);
        if ($order === null || (int) $order['user_id'] !== (int) $actor['sub']) {
            throw new \RuntimeException('Not found');
        }
        $out = \Stain\Shop\PaymentEmulator::outcome(is_bool($input) ? ['success' => $input] : $input);
        if ($out['type'] === 'invalid') {
            throw new \InvalidArgumentException((string) $out['reason']);
        }
        if ($out['type'] === 'needs_3ds') {
            return ['ok' => false, 'step' => '3ds'];
        }
        $body = json_encode([
            'event_id' => 'emu_' . bin2hex(random_bytes(10)),
            'type' => $out['type'],
            'order_id' => (string) $order['id'],
            'payment_id' => 'emu_pay_' . substr(hash('sha256', (string) $order['id']), 0, 16),
            'amount_kop' => (int) $order['amount_kop'],
            'currency' => (string) $order['currency'],
            'method' => $out['method'],
            'reason' => $out['reason'],
            'created_at' => gmdate('c'),
        ], JSON_UNESCAPED_UNICODE);
        return $this->handleWebhook(self::PROVIDER, (string) $body, $this->sign((string) $body));
    }

    public function findOrderForUser(array $actor, string $orderId): array
    {
        self::requireUuid($orderId);
        $o = $this->shop->findOrder($orderId);
        if ($o === null || (int) $o['user_id'] !== (int) $actor['sub']) {
            throw new \RuntimeException('Not found');
        }
        return $this->orderView($o);
    }

    private static function requireUuid(string $id): void
    {
        if (!preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $id)) {
            throw new \RuntimeException('Not found');
        }
    }

    private function truthy(mixed $v): bool
    {
        return $v === true || $v === 't' || $v === 1 || $v === '1' || $v === 'true';
    }

    private static function uuid(): string
    {
        $d = random_bytes(16);
        $d[6] = chr((ord($d[6]) & 0x0f) | 0x40);
        $d[8] = chr((ord($d[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($d), 4));
    }
}
