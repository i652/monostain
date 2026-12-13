<?php
declare(strict_types=1);

namespace Stain\Game;

use Stain\I18n;

/**
 * Простой эвристический бот. Им же выполняются действия за игроков, у которых истёк таймер.
 * Держит денежный резерв, покупает то, что собирает группы, строит равномерно.
 */
final class Bot
{
    private const RESERVE = 150;

    /** Уровни сложности: лёгкий держит большой запас и не торгует, сильный рискует и перебивает чужие группы. */
    public const LEVELS = ['easy' => 'Лёгкие', 'normal' => 'Обычные', 'hard' => 'Сильные'];

    public static function level(array $s, int $pi): string
    {
        if (!($s['players'][$pi]['bot'] ?? false)) {
            return 'normal'; // автоход за человека — всегда обычный
        }
        $l = (string) ($s['players'][$pi]['bot_level'] ?? $s['rules']['bot_level'] ?? 'normal');
        return isset(self::LEVELS[$l]) ? $l : 'normal';
    }

    private static function reserve(array $s, int $pi): int
    {
        return ['easy' => 400, 'normal' => self::RESERVE, 'hard' => 110][self::level($s, $pi)];
    }

    /** Покупка клетки закрыла бы группу сопернику — сильный бот её перехватывает. */
    public static function blocksOpponent(array $s, int $pi, int $pos): bool
    {
        foreach ($s['players'] as $oi => $o) {
            if ($oi === $pi || $o['out'] || (($o['team'] ?? null) !== null && ($o['team'] ?? null) === ($s['players'][$pi]['team'] ?? null))) {
                continue;
            }
            if (self::completesGroup($s, $oi, $pos)) {
                return true;
            }
        }
        return false;
    }

    public static function decide(array $s, int $pi): array
    {
        $p = $s['players'][$pi];
        $e = new Engine($s, time());
        switch ($s['phase']) {
            case 'roll':
                if ($p['jail'] > 0) {
                    // Сильный бот в поздней игре сидит в тюрьме: там не платят чужую аренду.
                    if (self::level($s, $pi) === 'hard' && $s['round'] > 15) {
                        $danger = 0;
                        foreach ($s['props'] as $prop) {
                            $danger += $prop['owner'] !== $pi ? (int) $prop['houses'] : 0;
                        }
                        if ($danger >= 6) {
                            return ['action' => 'roll'];
                        }
                    }
                    if ($p['jail_cards'] > 0) {
                        return ['action' => 'use_jail_card'];
                    }
                    if ($p['cash'] >= Engine::BAIL + 400) {
                        return ['action' => 'pay_bail'];
                    }
                }
                return ['action' => 'roll'];
            case 'branch':
                if (self::level($s, $pi) === 'easy') {
                    return ['action' => 'choose_path', 'to' => (int) $s['pending']['options'][0]['to']];
                }
                return ['action' => 'choose_path', 'to' => self::bestPath($s, $pi)];
            case 'buy':
                $pos = (int) $s['pending']['pos'];
                $price = $s['board']['cells'][$pos]['price'];
                $wantsGroup = self::completesGroup($s, $pi, $pos)
                    || (self::level($s, $pi) === 'hard' && self::blocksOpponent($s, $pi, $pos));
                if ($p['cash'] >= $price && ($p['cash'] - $price >= self::reserve($s, $pi) || $wantsGroup)) {
                    return ['action' => 'buy'];
                }
                return ['action' => 'decline'];
            case 'debt':
                if (!empty($s['rules']['loans']) && (int) ($p['loan'] ?? 0) + Engine::LOAN_STEP <= Engine::LOAN_MAX && $p['cash'] < (int) $s['pending']['amount']) {
                    return ['action' => 'loan'];
                }
                return self::raiseCash($s, $pi);
            case 'act':
                if ((int) ($p['loan'] ?? 0) > 0 && $p['cash'] - (int) $p['loan'] > self::RESERVE * 3) {
                    return ['action' => 'repay', 'amount' => (int) $p['loan']];
                }
                // Командная игра: поддержать союзника, у которого кончаются деньги.
                if (!empty($s['rules']['teams']) && $p['cash'] > 800) {
                    foreach ($s['players'] as $ai => $ally) {
                        if ($ai !== $pi && !$ally['out'] && ($ally['team'] ?? null) === ($p['team'] ?? -1) && $ally['cash'] < 150) {
                            return ['action' => 'gift', 'to' => (int) $ally['id'], 'amount' => 300];
                        }
                    }
                }
                $trade = self::tradeMove($s, $pi);
                if ($trade !== null) {
                    return $trade;
                }
                $build = self::buildTarget($s, $pi, $e);
                if ($build !== null) {
                    return ['action' => 'build', 'pos' => $build];
                }
                if (self::level($s, $pi) === 'hard' && ($s['rules']['build'] ?? true) !== false) {
                    $m = self::mortgageForHouses($s, $pi, $e);
                    if ($m !== null) {
                        return ['action' => 'mortgage', 'pos' => $m];
                    }
                }
                foreach ($s['props'] as $pos => $prop) {
                    if ($prop['owner'] === $pi && $prop['mortgaged']
                        && $p['cash'] - Engine::unmortgageCost($s['board']['cells'][$pos]['price']) > self::RESERVE * 3) {
                        return ['action' => 'unmortgage', 'pos' => $pos];
                    }
                }
                return ['action' => 'end_turn'];
        }
        return self::fallback($s, $pi);
    }

    /**
     * Совет человеку в учебной партии: что сделал бы обычный бот и почему.
     * @return array{text:string, action?:string, to?:int, pos?:int}|null
     */
    public static function advice(array $s, int $pi): ?array
    {
        $p = $s['players'][$pi] ?? null;
        if ($p === null || $p['out'] || $s['phase'] === 'finished') {
            return null;
        }
        $cells = $s['board']['cells'];
        $isTurn = (int) $s['turn'] === $pi;
        switch ($s['phase']) {
            case 'buy':
                if (!$isTurn) {
                    return null;
                }
                $pos = (int) $s['pending']['pos'];
                $price = (int) $cells[$pos]['price'];
                $left = (int) $p['cash'] - $price;
                if ($left < 0) {
                    return ['text' => I18n::t('Денег не хватает — откажитесь: улица уйдёт на аукцион.'), 'action' => 'decline'];
                }
                if (self::completesGroup($s, $pi, $pos)) {
                    return ['text' => I18n::t('Берите: эта улица собирает группу — аренда вырастет, можно строить дома.'), 'action' => 'buy'];
                }
                if (self::blocksOpponent($s, $pi, $pos)) {
                    return ['text' => I18n::t('Стоит взять: иначе соперник соберёт эту группу.'), 'action' => 'buy'];
                }
                if ($left >= self::RESERVE) {
                    return ['text' => I18n::t('Можно покупать: после покупки останется {n} — хватит на аренду.', ['n' => $left]), 'action' => 'buy'];
                }
                return ['text' => I18n::t('Осторожно: останется всего {n}. Лучше отказаться — на аукционе можно взять дешевле.', ['n' => $left]), 'action' => 'decline'];
            case 'branch':
                if (!$isTurn) {
                    return null;
                }
                $to = self::bestPath($s, $pi);
                foreach ($s['pending']['options'] as $opt) {
                    if ((int) $opt['to'] === $to) {
                        $land = $cells[(int) $opt['land']] ?? null;
                        return ['text' => I18n::t('Развилка: выгоднее путь, где вы встанете на «{cell}».', ['cell' => (string) ($land['name'] ?? '?')]), 'action' => 'choose_path', 'to' => $to];
                    }
                }
                return null;
            case 'auction':
                if (!in_array($pi, $s['pending']['active'] ?? [], true)) {
                    return null;
                }
                $cell = $cells[(int) $s['pending']['pos']];
                $key = self::completesGroup($s, $pi, (int) $s['pending']['pos']);
                $limit = min((int) ($cell['price'] * ($key ? 1.5 : 0.9)), (int) $p['cash'] - self::RESERVE);
                return $limit >= max(10, (int) $s['pending']['bid'] + 10)
                    ? ['text' => I18n::t($key ? 'Разумно поднимать ставку до {n} — улица собирает вашу группу.' : 'Разумно поднимать ставку до {n}.', ['n' => $limit])]
                    : ['text' => I18n::t('Дальше дорого — пасуйте.'), 'action' => 'pass'];
            case 'debt':
                if ((int) ($s['pending']['debtor'] ?? -1) !== $pi) {
                    return null;
                }
                return ['text' => I18n::t('Не хватает денег: продайте дома или заложите самую дешёвую улицу без построек, потом оплатите долг.')];
            case 'act':
                if (!$isTurn) {
                    return null;
                }
                $build = self::buildTarget($s, $pi, new Engine($s, time()));
                if ($build !== null) {
                    return ['text' => I18n::t('Группа собрана: постройте дом на «{cell}» — аренда вырастет в разы.', ['cell' => (string) $cells[$build]['name']]), 'pos' => $build];
                }
                return ['text' => I18n::t('Ход сделан — завершите его, если не хотите строить или торговаться.'), 'action' => 'end_turn'];
            case 'roll':
                if (!$isTurn) {
                    return null;
                }
                if ($p['jail'] > 0) {
                    return $p['cash'] >= Engine::BAIL + 400
                        ? ['text' => I18n::t('В тюрьме: денег достаточно — заплатите залог и продолжайте скупать улицы.'), 'action' => 'pay_bail']
                        : ['text' => I18n::t('В тюрьме: попробуйте выбросить дубль — залог сейчас дорог.'), 'action' => 'roll'];
                }
                return null;
        }
        return null;
    }

    /** Самое безопасное действие фазы. */
    public static function fallback(array $s, int $pi): array
    {
        return match ($s['phase']) {
            'roll' => ['action' => 'roll'],
            'branch' => ['action' => 'choose_path', 'to' => (int) $s['pending']['options'][0]['to']],
            'buy' => ['action' => 'decline'],
            'debt' => ['action' => 'bankrupt'],
            'auction' => ['action' => 'pass'],
            default => ['action' => 'end_turn'],
        };
    }

    /** Оценка развилки: свободная доступная улица > своя > нейтральная > чужая с рентой. */
    public static function bestPath(array $s, int $pi): int
    {
        $best = null;
        $bestScore = PHP_INT_MIN;
        $e = new Engine($s, time());
        foreach ($s['pending']['options'] as $opt) {
            $pos = (int) $opt['land'];
            $cell = $s['board']['cells'][$pos];
            $prop = $s['props'][$pos] ?? null;
            $score = 0;
            if (in_array($cell['type'], Board::OWNABLE, true)) {
                if ($prop === null) {
                    $score = $s['players'][$pi]['cash'] >= $cell['price'] ? 50 + (self::completesGroup($s, $pi, $pos) ? 100 : 0) : 5;
                } elseif ($prop['owner'] === $pi) {
                    $score = 20;
                } elseif (!$prop['mortgaged']) {
                    $score = -$e->rent($pos);
                }
            } elseif ($cell['type'] === 'tax') {
                $score = -$cell['tax'];
            } elseif ($cell['type'] === 'go_to_jail') {
                $score = -150;
            } elseif (in_array($cell['type'], ['chance', 'chest'], true)) {
                $score = 10;
            }
            if ($score > $bestScore) {
                $bestScore = $score;
                $best = (int) $opt['to'];
            }
        }
        return $best ?? (int) $s['pending']['options'][0]['to'];
    }

    /** Цена клетки для оценки сделки (заложенная — вдвое дешевле). */
    private static function cellValue(array $s, int $pos): int
    {
        $c = $s['board']['cells'][$pos];
        return ($s['props'][$pos]['mortgaged'] ?? false) ? intdiv($c['price'], 2) : $c['price'];
    }

    /**
     * Ход бота-торговца в фазе действий: отозвать устаревшее предложение
     * или предложить обмен, который соберёт ему цветовую группу.
     * Не чаще одного нового предложения в два раунда, не больше одного открытого.
     */
    public static function tradeMove(array $s, int $pi): ?array
    {
        $p = $s['players'][$pi];
        if (!$p['bot'] || self::level($s, $pi) === 'easy') {
            return null; // за людей по таймеру не торгуем; лёгкие боты не торгуют
        }
        foreach ($s['trades'] as $id => $t) {
            if ($t['status'] === 'open' && $t['from'] === $pi) {
                if ($s['round'] - (int) ($t['round'] ?? 0) >= 2) {
                    return ['action' => 'trade_cancel', 'id' => (int) $id];
                }
                return null;
            }
        }
        $last = 0;
        foreach ($s['trades'] as $t) {
            if ($t['from'] === $pi) {
                $last = max($last, (int) ($t['round'] ?? 0));
            }
        }
        if ($last > 0 && $s['round'] - $last < 2) {
            return null;
        }
        $offer = self::proposeTrade($s, $pi);
        if ($offer === null) {
            return null;
        }
        return ['action' => 'trade_offer', 'to' => $s['players'][$offer['to']]['id']] + $offer;
    }

    /**
     * Ищет группу, где боту не хватает ровно одной улицы, и предлагает владельцу
     * обмен: встречную улицу (лучше ту, что соберёт группу ему) и доплату.
     * @return array{to:int,give:int[],get:int[],give_cash:int,get_cash:int}|null
     */
    public static function proposeTrade(array $s, int $pi): ?array
    {
        $cells = $s['board']['cells'];
        $groups = [];
        foreach ($cells as $pos => $c) {
            if ($c['type'] === 'property') {
                $groups[(int) $c['group']][] = (int) $pos;
            }
        }
        $hasHouses = static function (int $g) use ($groups, $s): bool {
            foreach ($groups[$g] as $q) {
                if (($s['props'][$q]['houses'] ?? 0) > 0) {
                    return true;
                }
            }
            return false;
        };
        $cash = $s['players'][$pi]['cash'];
        $best = null;
        foreach ($groups as $g => $list) {
            if (count($list) < 2) {
                continue;
            }
            $missing = [];
            $myTeam = $s['players'][$pi]['team'] ?? null;
            foreach ($list as $q) {
                $o = $s['props'][$q]['owner'] ?? null;
                $ally = $o !== null && $myTeam !== null && ($s['players'][$o]['team'] ?? null) === $myTeam;
                if ($o !== $pi && !$ally) {
                    $missing[] = $q;
                }
            }
            if (count($missing) !== 1) {
                continue;
            }
            $want = $missing[0];
            $owner = $s['props'][$want]['owner'] ?? null;
            if ($owner === null || $owner === $pi || $s['players'][$owner]['out'] || $hasHouses($g)) {
                continue;
            }
            // Чем дороже группа, тем она ценнее.
            $score = array_sum(array_map(static fn(int $q): int => $cells[$q]['price'], $list));
            if ($best === null || $score > $best['score']) {
                $best = ['want' => $want, 'owner' => $owner, 'group' => $g, 'score' => $score];
            }
        }
        if ($best === null) {
            return null;
        }
        $owner = $best['owner'];
        // Встречная улица: та, что соберёт группу партнёру, иначе одиночка из чужой для бота группы.
        $give = [];
        $giveValue = 0;
        $bonus = 0;
        $fallback = null;
        foreach ($s['props'] as $pos => $prop) {
            $pos = (int) $pos;
            if ($prop['owner'] !== $pi || $cells[$pos]['type'] !== 'property' || (int) $cells[$pos]['group'] === $best['group']) {
                continue;
            }
            $g = (int) $cells[$pos]['group'];
            if ($hasHouses($g)) {
                continue;
            }
            if (self::completesGroup($s, $owner, $pos)) {
                $give = [$pos];
                $giveValue = self::cellValue($s, $pos);
                $bonus = 200;
                break;
            }
            $mine = 0;
            foreach ($groups[$g] as $q) {
                $mine += ($s['props'][$q]['owner'] ?? null) === $pi ? 1 : 0;
            }
            if ($mine === 1 && ($fallback === null || $cells[$pos]['price'] < $cells[$fallback]['price'])) {
                $fallback = $pos;
            }
        }
        if ($give === [] && $fallback !== null) {
            $give = [$fallback];
            $giveValue = self::cellValue($s, $fallback);
        }
        // Партнёр соглашается, если получает не меньше 1,2 × (цена улицы + 300 за отданную группу).
        $need = (int) ceil((self::cellValue($s, $best['want']) + 300) * 1.2) - $giveValue - $bonus;
        $giveCash = max(0, (int) (ceil($need / 10) * 10));
        if ($cash - $giveCash < self::RESERVE) {
            return null;
        }
        return ['to' => $owner, 'give' => $give, 'get' => [$best['want']], 'give_cash' => $giveCash, 'get_cash' => 0];
    }

    public static function completesGroup(array $s, int $pi, int $pos): bool
    {
        $cell = $s['board']['cells'][$pos];
        if ($cell['type'] !== 'property') {
            return false;
        }
        $team = $s['players'][$pi]['team'] ?? null;
        foreach ($s['board']['cells'] as $q => $c) {
            if ($q === $pos || $c['type'] !== 'property' || $c['group'] !== $cell['group']) {
                continue;
            }
            $o = $s['props'][$q]['owner'] ?? null;
            if ($o !== $pi && ($o === null || $team === null || ($s['players'][$o]['team'] ?? null) !== $team)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Сильный бот: есть собранная группа, где меньше трёх домов, а денег на дом не хватает —
     * закладывает одиночную улицу (не из своей группы, без домов), если после этого хватит на дом.
     */
    private static function mortgageForHouses(array $s, int $pi, Engine $e): ?int
    {
        $cash = $s['players'][$pi]['cash'];
        $need = null;
        foreach ($s['props'] as $pos => $prop) {
            $cell = $s['board']['cells'][$pos];
            if ($prop['owner'] === $pi && $cell['type'] === 'property' && !$prop['mortgaged'] && $prop['houses'] < 3
                && $e->ownsGroup($pi, (int) $cell['group'])) {
                $need = $need === null ? (int) $cell['house'] : min($need, (int) $cell['house']);
            }
        }
        if ($need === null || $cash - $need >= self::reserve($s, $pi) * 2) {
            return null;
        }
        foreach ($s['props'] as $pos => $prop) {
            $cell = $s['board']['cells'][$pos];
            if ($prop['owner'] !== $pi || $prop['mortgaged'] || $prop['houses'] > 0) {
                continue;
            }
            if ($cell['type'] === 'property' && $e->ownsGroup($pi, (int) $cell['group'])) {
                continue;
            }
            if ($cash + intdiv((int) $cell['price'], 2) - $need >= self::reserve($s, $pi) * 2) {
                return (int) $pos;
            }
        }
        return null;
    }

    private static function buildTarget(array $s, int $pi, Engine $e): ?int
    {
        if (($s['rules']['build'] ?? true) === false) {
            return null;
        }
        $cash = $s['players'][$pi]['cash'];
        $best = null;
        $bestHouses = PHP_INT_MAX;
        foreach ($s['props'] as $pos => $prop) {
            $cell = $s['board']['cells'][$pos];
            if ($prop['owner'] !== $pi || $cell['type'] !== 'property' || $prop['houses'] >= Engine::MAX_HOUSES) {
                continue;
            }
            if ($cash - $cell['house'] < self::reserve($s, $pi) * 2 || !$e->ownsGroup($pi, (int) $cell['group'])) {
                continue;
            }
            $ok = true;
            foreach ($e->groupCells((int) $cell['group']) as $g) {
                if ($s['props'][$g]['mortgaged'] || $s['props'][$g]['houses'] < $prop['houses']) {
                    $ok = false;
                }
            }
            // Фестиваль (двойная аренда до конца круга): при равенстве строим там.
            $festival = Engine::festivalGroup($s) === (int) $cell['group'];
            if ($ok && ($prop['houses'] < $bestHouses || ($festival && $prop['houses'] === $bestHouses))) {
                $bestHouses = $prop['houses'];
                $best = (int) $pos;
            }
        }
        return $best;
    }

    /** В долге: продать дома, заложить самое дешёвое, иначе банкротство. */
    private static function raiseCash(array $s, int $pi): array
    {
        $need = (int) $s['pending']['amount'];
        if ($s['players'][$pi]['cash'] >= $need) {
            return ['action' => 'pay_debt'];
        }
        $e = new Engine($s, time());
        $byMax = [];
        foreach ($s['props'] as $pos => $prop) {
            if ($prop['owner'] === $pi && $prop['houses'] > 0) {
                $g = (int) $s['board']['cells'][$pos]['group'];
                $max = 0;
                foreach ($e->groupCells($g) as $q) {
                    $max = max($max, $s['props'][$q]['houses'] ?? 0);
                }
                if ($prop['houses'] === $max) {
                    return ['action' => 'sell_house', 'pos' => (int) $pos];
                }
                $byMax[] = $pos;
            }
        }
        $cheapest = null;
        foreach ($s['props'] as $pos => $prop) {
            if ($prop['owner'] !== $pi || $prop['mortgaged']) {
                continue;
            }
            $cell = $s['board']['cells'][$pos];
            if ($cell['type'] === 'property') {
                $hasHouses = false;
                foreach ($e->groupCells((int) $cell['group']) as $q) {
                    $hasHouses = $hasHouses || ($s['props'][$q]['houses'] ?? 0) > 0;
                }
                if ($hasHouses) {
                    continue;
                }
            }
            if ($cheapest === null || $cell['price'] < $s['board']['cells'][$cheapest]['price']) {
                $cheapest = (int) $pos;
            }
        }
        if ($cheapest !== null) {
            return ['action' => 'mortgage', 'pos' => $cheapest];
        }
        return ['action' => 'bankrupt'];
    }

    public static function auctionBid(array $s, int $pi): int
    {
        $a = $s['pending'];
        $cell = $s['board']['cells'][$a['pos']];
        $cash = $s['players'][$pi]['cash'];
        $level = self::level($s, $pi);
        $key = self::completesGroup($s, $pi, (int) $a['pos']) || ($level === 'hard' && self::blocksOpponent($s, $pi, (int) $a['pos']));
        $factor = ['easy' => [0.6, 1.0], 'normal' => [0.9, 1.5], 'hard' => [1.1, 1.8]][$level][$key ? 1 : 0];
        $limit = (int) ($cell['price'] * $factor);
        $limit = min($limit, $cash - self::reserve($s, $pi));
        $next = max(10, $a['bid'] + 10);
        return $next <= $limit ? $next : 0;
    }

    /** Принимает сделку, если получает заметно больше, чем отдаёт, и не отдаёт улицы своей почти собранной группы. */
    public static function acceptTrade(array $s, array $t): bool
    {
        $value = static function (array $list) use ($s): int {
            $sum = 0;
            foreach ($list as $pos) {
                $c = $s['board']['cells'][$pos];
                $sum += ($s['props'][$pos]['mortgaged'] ?? false) ? intdiv($c['price'], 2) : $c['price'];
            }
            return $sum;
        };
        $gain = $value($t['give']) + $t['give_cash'];
        $loss = $value($t['get']) + $t['get_cash'];
        foreach ($t['give'] as $pos) {
            if (self::completesGroup($s, $t['to'], $pos)) {
                $gain += 200;
            }
        }
        foreach ($t['get'] as $pos) {
            if (self::completesGroup($s, $t['from'], $pos)) {
                $loss += 300;
            }
        }
        return $gain >= $loss * 1.2 && $s['players'][$t['to']]['cash'] >= $t['get_cash'];
    }
}
