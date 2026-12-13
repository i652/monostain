<?php
declare(strict_types=1);

namespace Stain\Game;

/**
 * Доска как направленный граф.
 *
 * Формат (он же хранится в снимке партии):
 *  cells: [pos => [type, name, price, rent[6], group, house, tax, x, y]]
 *  links: [pos => [pos, ...]]  — выходы из клетки в порядке «по умолчанию первый».
 * Развилка — клетка с двумя и более выходами.
 */
final class Board
{
    public const OWNABLE = ['property', 'railroad', 'utility'];
    public const TYPES = ['go', 'property', 'railroad', 'utility', 'chance', 'chest', 'tax', 'jail', 'go_to_jail', 'free'];

    /** Цвета групп (по макету), индекс = номер группы. */
    public const GROUP_COLORS = ['#8B5E3C', '#7CC4E8', '#C2409A', '#F08A24', '#D93A3A', '#E8C61A', '#2E9E5B', '#2B57C7', '#159A9C', '#5B6270', '#8A5A00', '#272AA8'];

    /** Типовая таблица ренты [без домов, 1, 2, 3, 4 дома, отель] по цене улицы. */
    public static function rentTable(int $price): array
    {
        $b = max(2, (int) round($price / 12));
        return [$b, $b * 5, $b * 15, $b * 40, $b * 50, $b * 60];
    }

    public static function houseCost(int $price): int
    {
        return $price <= 120 ? 50 : ($price <= 200 ? 100 : ($price <= 280 ? 150 : 200));
    }

    /** Нормализует клетку: заполняет недостающие поля по типу и цене. */
    public static function normalizeCell(array $c): array
    {
        $type = in_array($c['type'] ?? '', self::TYPES, true) ? (string) $c['type'] : 'free';
        $price = max(0, (int) ($c['price'] ?? 0));
        $rent = $c['rent'] ?? null;
        if ($type === 'property') {
            if (!is_array($rent) || count($rent) !== 6) {
                $rent = self::rentTable($price > 0 ? $price : 100);
            }
            $rent = array_map('intval', array_values($rent));
        } elseif ($type === 'railroad') {
            $rent = [25, 50, 100, 200];
        } elseif ($type === 'utility') {
            $rent = [4, 10];
        } else {
            $rent = [];
        }
        if (in_array($type, self::OWNABLE, true) && $price <= 0) {
            $price = $type === 'property' ? 100 : ($type === 'railroad' ? 200 : 150);
        }
        return [
            'type' => $type,
            'name' => mb_substr(trim((string) ($c['name'] ?? '')) ?: self::defaultName($type), 0, 60),
            'price' => in_array($type, self::OWNABLE, true) ? $price : 0,
            'rent' => $rent,
            'group' => $type === 'property' ? max(0, (int) ($c['group'] ?? 0)) : null,
            'house' => $type === 'property' ? max(10, (int) ($c['house'] ?? self::houseCost($price))) : 0,
            'tax' => $type === 'tax' ? max(1, (int) ($c['tax'] ?? ($price > 0 ? $price : 100))) : 0,
            'x' => (int) ($c['x'] ?? 0),
            'y' => (int) ($c['y'] ?? 0),
        ];
    }

    public static function defaultName(string $type): string
    {
        return [
            'go' => 'Старт', 'chance' => 'Шанс', 'chest' => 'Казна', 'tax' => 'Налог', 'jail' => 'Тюрьма',
            'go_to_jail' => 'В тюрьму', 'free' => 'Парковка', 'railroad' => 'Вокзал', 'utility' => 'Компания', 'property' => 'Улица',
        ][$type] ?? 'Клетка';
    }

    /**
     * Проверяет доску. Возвращает список ошибок (пустой — доска годится).
     * @return string[]
     */
    public static function validate(array $board): array
    {
        $errors = [];
        $cells = $board['cells'] ?? [];
        $links = $board['links'] ?? [];
        if (count($cells) < 8) {
            $errors[] = 'На поле должно быть не меньше 8 клеток';
        }
        $types = array_column($cells, 'type');
        if (count(array_keys($types, 'go', true)) !== 1) {
            $errors[] = 'На поле должна быть ровно одна клетка «Старт»';
        }
        if (in_array('go_to_jail', $types, true) && !in_array('jail', $types, true)) {
            $errors[] = 'Есть клетка «В тюрьму», но нет клетки «Тюрьма»';
        }
        $seen = [];
        foreach ($cells as $pos => $c) {
            $key = $c['x'] . ':' . $c['y'];
            if (isset($seen[$key])) {
                $errors[] = "Две клетки в одной точке сетки ({$c['x']}, {$c['y']})";
            }
            $seen[$key] = true;
            $outs = $links[$pos] ?? [];
            if ($outs === []) {
                $errors[] = "Из клетки «{$c['name']}» нет выхода (тупик)";
            }
            foreach ($outs as $to) {
                if (!isset($cells[$to])) {
                    $errors[] = "Клетка «{$c['name']}» ведёт в несуществующую клетку";
                }
            }
        }
        if ($errors !== []) {
            return $errors;
        }
        // Из старта должна достигаться каждая клетка, и с каждой клетки — старт (иначе фишка уйдёт в «карман»).
        $start = self::findType($board, 'go');
        $reach = self::reachable($links, $start);
        foreach ($cells as $pos => $c) {
            if (!isset($reach[$pos])) {
                $errors[] = "Клетка «{$c['name']}» недостижима от старта";
            }
        }
        $reverse = [];
        foreach ($links as $from => $outs) {
            foreach ($outs as $to) {
                $reverse[$to][] = $from;
            }
        }
        $back = self::reachable($reverse, $start);
        foreach ($cells as $pos => $c) {
            if (isset($reach[$pos]) && !isset($back[$pos])) {
                $errors[] = "С клетки «{$c['name']}» нельзя вернуться к старту";
            }
        }
        return array_values(array_unique($errors));
    }

    private static function reachable(array $links, int $from): array
    {
        $seen = [$from => true];
        $stack = [$from];
        while ($stack !== []) {
            $p = array_pop($stack);
            foreach ($links[$p] ?? [] as $n) {
                if (!isset($seen[$n])) {
                    $seen[$n] = true;
                    $stack[] = $n;
                }
            }
        }
        return $seen;
    }

    public static function findType(array $board, string $type): int
    {
        foreach ($board['cells'] as $pos => $c) {
            if ($c['type'] === $type) {
                return (int) $pos;
            }
        }
        return -1;
    }

    /** Строит доску из строк БД: клетки шаблона + связи. Без связей — кольцо по возрастанию позиции. */
    public static function fromRows(array $cellRows, array $linkRows): array
    {
        $cells = [];
        foreach ($cellRows as $row) {
            $extra = $row['extra_json'] ?? [];
            if (is_string($extra)) {
                $extra = json_decode($extra, true) ?: [];
            }
            $rules = $row['rent_rules'] ?? [];
            if (is_string($rules)) {
                $rules = json_decode($rules, true) ?: [];
            }
            $pos = (int) $row['position'];
            $price = (int) ($row['buy_price'] ?? 0);
            $cells[$pos] = self::normalizeCell([
                'type' => (string) $row['cell_type'],
                'name' => (string) $row['title'],
                'price' => $price,
                'rent' => $rules['table'] ?? null,
                'group' => $extra['group'] ?? null,
                'house' => $rules['building_cost'] ?? null,
                'tax' => $rules['tax'] ?? null,
                'x' => $extra['x'] ?? ($pos % 11),
                'y' => $extra['y'] ?? intdiv($pos, 11),
            ]);
            if ($cells[$pos]['type'] === 'property' && isset($rules['base']) && !isset($rules['table'])) {
                $cells[$pos]['rent'][0] = (int) $rules['base'];
            }
        }
        ksort($cells);
        $links = [];
        foreach ($linkRows as $l) {
            $links[(int) $l['from_position']][] = (int) $l['to_position'];
        }
        if ($links === [] && $cells !== []) {
            $keys = array_keys($cells);
            foreach ($keys as $i => $pos) {
                $links[$pos] = [$keys[($i + 1) % count($keys)]];
            }
        }
        return ['cells' => $cells, 'links' => $links];
    }

    /** Классическое кольцо из 40 клеток со своими названиями. */
    public static function classic(): array
    {
        $P = static fn(string $n, int $g, int $price, array $rent, int $house): array => ['type' => 'property', 'name' => $n, 'group' => $g, 'price' => $price, 'rent' => $rent, 'house' => $house];
        $ring = [
            ['type' => 'go', 'name' => 'Старт'],
            $P('Липовая ул.', 0, 60, [2, 10, 30, 90, 160, 250], 50),
            ['type' => 'chest', 'name' => 'Казна'],
            $P('Кленовая ул.', 0, 60, [4, 20, 60, 180, 320, 450], 50),
            ['type' => 'tax', 'name' => 'Подоходный налог', 'tax' => 200],
            ['type' => 'railroad', 'name' => 'Вокзал «Южный»', 'price' => 200],
            $P('Береговая ул.', 1, 100, [6, 30, 90, 270, 400, 550], 50),
            ['type' => 'chance', 'name' => 'Шанс'],
            $P('Речная ул.', 1, 100, [6, 30, 90, 270, 400, 550], 50),
            $P('Озёрная ул.', 1, 120, [8, 40, 100, 300, 450, 600], 50),
            ['type' => 'jail', 'name' => 'Тюрьма'],
            $P('Цветочный пер.', 2, 140, [10, 50, 150, 450, 625, 750], 100),
            ['type' => 'utility', 'name' => 'Электросеть', 'price' => 150],
            $P('Садовая ул.', 2, 140, [10, 50, 150, 450, 625, 750], 100),
            $P('Вишнёвая ул.', 2, 160, [12, 60, 180, 500, 700, 900], 100),
            ['type' => 'railroad', 'name' => 'Вокзал «Западный»', 'price' => 200],
            $P('Школьная ул.', 3, 180, [14, 70, 200, 550, 750, 950], 100),
            ['type' => 'chest', 'name' => 'Казна'],
            $P('Студенческая ул.', 3, 180, [14, 70, 200, 550, 750, 950], 100),
            $P('Университетский пр.', 3, 200, [16, 80, 220, 600, 800, 1000], 100),
            ['type' => 'free', 'name' => 'Парковка'],
            $P('Театральная пл.', 4, 220, [18, 90, 250, 700, 875, 1050], 150),
            ['type' => 'chance', 'name' => 'Шанс'],
            $P('Оперный пр.', 4, 220, [18, 90, 250, 700, 875, 1050], 150),
            $P('Филармоническая ул.', 4, 240, [20, 100, 300, 750, 925, 1100], 150),
            ['type' => 'railroad', 'name' => 'Вокзал «Северный»', 'price' => 200],
            $P('Солнечная ул.', 5, 260, [22, 110, 330, 800, 975, 1150], 150),
            $P('Золотая ул.', 5, 260, [22, 110, 330, 800, 975, 1150], 150),
            ['type' => 'utility', 'name' => 'Водоканал', 'price' => 150],
            $P('Янтарная ул.', 5, 280, [24, 120, 360, 850, 1025, 1200], 150),
            ['type' => 'go_to_jail', 'name' => 'В тюрьму'],
            $P('Парковая ал.', 6, 300, [26, 130, 390, 900, 1100, 1275], 200),
            $P('Лесная ал.', 6, 300, [26, 130, 390, 900, 1100, 1275], 200),
            ['type' => 'chest', 'name' => 'Казна'],
            $P('Изумрудная ал.', 6, 320, [28, 150, 450, 1000, 1200, 1400], 200),
            ['type' => 'railroad', 'name' => 'Вокзал «Восточный»', 'price' => 200],
            ['type' => 'chance', 'name' => 'Шанс'],
            $P('Набережная', 7, 350, [35, 175, 500, 1100, 1300, 1500], 200),
            ['type' => 'tax', 'name' => 'Налог на роскошь', 'tax' => 100],
            $P('Дворцовая пл.', 7, 400, [50, 200, 600, 1400, 1700, 2000], 200),
        ];
        $cells = [];
        $links = [];
        foreach ($ring as $pos => $c) {
            [$c['x'], $c['y']] = self::ringXY($pos);
            $cells[$pos] = self::normalizeCell($c);
            $links[$pos] = [($pos + 1) % 40];
        }
        return ['cells' => $cells, 'links' => $links];
    }

    /** Классика плюс две пересекающиеся аллеи через центр: развилки на 5, 15 и в центре. */
    public static function crossroads(): array
    {
        $b = self::classic();
        $inner = [
            // вертикаль снизу вверх, x = 5
            40 => ['type' => 'property', 'name' => 'Проспект Мира', 'group' => 8, 'price' => 150, 'x' => 5, 'y' => 9],
            41 => ['type' => 'chance', 'name' => 'Шанс', 'x' => 5, 'y' => 8],
            42 => ['type' => 'property', 'name' => 'Мостовая ул.', 'group' => 8, 'price' => 160, 'x' => 5, 'y' => 7],
            43 => ['type' => 'tax', 'name' => 'Дорожный сбор', 'tax' => 75, 'x' => 5, 'y' => 6],
            44 => ['type' => 'free', 'name' => 'Центральная площадь', 'x' => 5, 'y' => 5],
            45 => ['type' => 'property', 'name' => 'Бульвар Огней', 'group' => 9, 'price' => 260, 'x' => 5, 'y' => 4],
            46 => ['type' => 'chest', 'name' => 'Казна', 'x' => 5, 'y' => 3],
            47 => ['type' => 'property', 'name' => 'Звёздный бульвар', 'group' => 9, 'price' => 280, 'x' => 5, 'y' => 2],
            48 => ['type' => 'railroad', 'name' => 'Вокзал «Центральный»', 'price' => 200, 'x' => 5, 'y' => 1],
            // горизонталь слева направо, y = 5
            49 => ['type' => 'property', 'name' => 'Луговая ул.', 'group' => 10, 'price' => 120, 'x' => 1, 'y' => 5],
            50 => ['type' => 'chance', 'name' => 'Шанс', 'x' => 2, 'y' => 5],
            51 => ['type' => 'property', 'name' => 'Полевая ул.', 'group' => 10, 'price' => 130, 'x' => 3, 'y' => 5],
            52 => ['type' => 'utility', 'name' => 'Телеком', 'price' => 150, 'x' => 4, 'y' => 5],
            53 => ['type' => 'property', 'name' => 'Портовая ул.', 'group' => 11, 'price' => 300, 'x' => 6, 'y' => 5],
            54 => ['type' => 'chest', 'name' => 'Казна', 'x' => 7, 'y' => 5],
            55 => ['type' => 'property', 'name' => 'Морская ул.', 'group' => 11, 'price' => 320, 'x' => 8, 'y' => 5],
            56 => ['type' => 'free', 'name' => 'Маяк', 'x' => 9, 'y' => 5],
        ];
        foreach ($inner as $pos => $c) {
            $b['cells'][$pos] = self::normalizeCell($c);
        }
        $b['links'][5] = [6, 40];
        $b['links'][15] = [16, 49];
        foreach ([40 => 41, 41 => 42, 42 => 43, 43 => 44, 45 => 46, 46 => 47, 47 => 48, 48 => 25, 49 => 50, 50 => 51, 51 => 52, 52 => 44, 53 => 54, 54 => 55, 55 => 56, 56 => 35] as $from => $to) {
            $b['links'][$from] = [$to];
        }
        $b['links'][44] = [45, 53];
        ksort($b['cells']);
        ksort($b['links']);
        return $b;
    }

    /** Кольцо 11×11 против часовой стрелки от правого нижнего угла. */
    public static function ringXY(int $pos): array
    {
        if ($pos <= 10) {
            return [10 - $pos, 10];
        }
        if ($pos <= 20) {
            return [0, 10 - ($pos - 10)];
        }
        if ($pos <= 30) {
            return [$pos - 20, 0];
        }
        return [10, $pos - 30];
    }
}
