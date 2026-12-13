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
        $b = max(2, (int) round($price * 0.09));
        $r5 = static fn(int $v): int => $v < 20 ? $v : (int) (round($v / 5) * 5);
        return [$b, $r5($b * 4), $r5($b * 11), $r5($b * 28), $r5($b * 38), $r5($b * 48)];
    }

    public static function houseCost(int $price): int
    {
        return max(30, (int) (round($price * 0.55 / 10) * 10));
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
            $rent = [30, 60, 110, 180];
        } elseif ($type === 'utility') {
            $rent = [5, 12];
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
            'go' => 'Старт', 'chance' => 'Сюрприз', 'chest' => 'Фонд', 'tax' => 'Налог', 'jail' => 'Тюрьма',
            'go_to_jail' => 'В тюрьму', 'free' => 'Отдых', 'railroad' => 'Вокзал', 'utility' => 'Компания', 'property' => 'Улица',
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

    /**
     * Правила маршрута (запрет хитрых кругов), проверяются при публикации и в списке полей:
     * - основной путь (первые выходы) идёт по часовой стрелке;
     * - нет петель в обход «Старта»: любой круг проходит через «Старт», ходить кругами за улицами нельзя;
     * - самый короткий круг через «Старт» не короче половины основного, иначе зарплату можно «фармить».
     * Движок их не требует: начатые и старые поля доигрываются. Вызывать после validate() без ошибок.
     */
    public static function routeErrors(array $board): array
    {
        $cells = $board['cells'];
        $links = $board['links'];
        $start = self::findType($board, 'go');
        $errors = [];
        // Петли в обход старта: поиск цикла в графе без «Старта».
        $state = [];
        $loop = null;
        $dfs = function (int $v) use (&$dfs, &$state, &$loop, $links, $start): void {
            $state[$v] = 1;
            foreach ($links[$v] ?? [] as $to) {
                if ($loop !== null || $to === $start) {
                    continue;
                }
                if (($state[$to] ?? 0) === 1) {
                    $loop = $to;
                    return;
                }
                if (!isset($state[$to])) {
                    $dfs($to);
                }
            }
            $state[$v] = 2;
        };
        foreach (array_keys($cells) as $pos) {
            if ($pos !== $start && !isset($state[$pos]) && $loop === null) {
                $dfs($pos);
            }
        }
        if ($loop !== null) {
            return ["Петля в обход «Старта» через «{$cells[$loop]['name']}»: по ней можно ходить кругами. Каждый круг должен проходить через «Старт»"];
        }
        // Основной путь от старта по первым выходам.
        $path = [];
        $p = $start;
        do {
            $path[] = $p;
            $p = (int) $links[$p][0];
        } while ($p !== $start && count($path) <= count($cells));
        $area = 0;
        $n = count($path);
        for ($i = 0; $i < $n; $i++) {
            $a = $cells[$path[$i]];
            $b = $cells[$path[($i + 1) % $n]];
            $area += $a['x'] * $b['y'] - $b['x'] * $a['y'];
        }
        if ($area < 0) {
            $errors[] = 'Основной путь идёт против часовой стрелки — разверните связи, ход только по часовой';
        }
        $lap = self::shortestLap($links, $start);
        if ($lap * 2 < $n) {
            $errors[] = "Самый короткий круг через «Старт» — {$lap} клеток, а основной — {$n}: короткий путь должен быть не меньше половины основного";
        }
        return $errors;
    }

    /** Длина самого короткого круга от «Старта» до «Старта». */
    public static function shortestLap(array $links, int $start): int
    {
        $dist = [$start => 0];
        $queue = [$start];
        while ($queue !== []) {
            $v = array_shift($queue);
            foreach ($links[$v] ?? [] as $to) {
                if ($to === $start) {
                    return $dist[$v] + 1;
                }
                if (!isset($dist[$to])) {
                    $dist[$to] = $dist[$v] + 1;
                    $queue[] = $to;
                }
            }
        }
        return PHP_INT_MAX;
    }

    /** validate() и, если поле собрано, правила маршрута — для публикации и списка полей. */
    public static function publishErrors(array $board): array
    {
        $errors = self::validate($board);
        return $errors !== [] ? $errors : self::routeErrors($board);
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

    /** Версия встроенных полей: при смене миграция перезаписывает их в базе. */
    public const BUILTIN_VERSION = 3;

    /**
     * Классическое кольцо из 40 клеток: своя раскладка, группы и цены
     * (8 групп по 2–3 улицы, по 3 «Сюрприза» и «Фонда», 2 сбора, 4 вокзала по центрам сторон для развилок).
     */
    public static function classic(): array
    {
        $P = static fn(string $n, int $g, int $price): array => ['type' => 'property', 'name' => $n, 'group' => $g, 'price' => $price];
        $ring = [
            ['type' => 'go', 'name' => 'Старт'],
            $P('Липовая ул.', 0, 50),
            $P('Кленовая ул.', 0, 60),
            ['type' => 'chest', 'name' => 'Фонд'],
            $P('Рябиновая ул.', 0, 70),
            ['type' => 'railroad', 'name' => 'Вокзал «Южный»', 'price' => 200],
            ['type' => 'tax', 'name' => 'Городской сбор', 'tax' => 120],
            $P('Береговая ул.', 1, 100),
            $P('Речная ул.', 1, 110),
            ['type' => 'chance', 'name' => 'Сюрприз'],
            ['type' => 'jail', 'name' => 'Тюрьма'],
            $P('Цветочный пер.', 2, 130),
            $P('Садовая ул.', 2, 140),
            ['type' => 'chest', 'name' => 'Фонд'],
            $P('Вишнёвая ул.', 2, 150),
            ['type' => 'railroad', 'name' => 'Вокзал «Западный»', 'price' => 200],
            $P('Школьная ул.', 3, 170),
            ['type' => 'utility', 'name' => 'Электросеть', 'price' => 150],
            $P('Студенческая ул.', 3, 180),
            $P('Университетский пр.', 3, 200),
            ['type' => 'free', 'name' => 'Отдых'],
            $P('Театральная пл.', 4, 210),
            $P('Оперный пр.', 4, 220),
            ['type' => 'chance', 'name' => 'Сюрприз'],
            $P('Филармоническая ул.', 4, 240),
            ['type' => 'railroad', 'name' => 'Вокзал «Северный»', 'price' => 200],
            $P('Солнечная ул.', 5, 250),
            $P('Золотая ул.', 5, 260),
            ['type' => 'chest', 'name' => 'Фонд'],
            $P('Янтарная ул.', 5, 280),
            ['type' => 'go_to_jail', 'name' => 'В тюрьму'],
            $P('Парковая ал.', 6, 300),
            ['type' => 'utility', 'name' => 'Водоканал', 'price' => 150],
            $P('Лесная ал.', 6, 310),
            $P('Изумрудная ал.', 6, 330),
            ['type' => 'railroad', 'name' => 'Вокзал «Восточный»', 'price' => 200],
            $P('Набережная', 7, 360),
            ['type' => 'tax', 'name' => 'Налог на яхты', 'tax' => 150],
            ['type' => 'chance', 'name' => 'Сюрприз'],
            $P('Дворцовая пл.', 7, 390),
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
            41 => ['type' => 'chance', 'name' => 'Сюрприз', 'x' => 5, 'y' => 8],
            42 => ['type' => 'property', 'name' => 'Мостовая ул.', 'group' => 8, 'price' => 160, 'x' => 5, 'y' => 7],
            43 => ['type' => 'tax', 'name' => 'Дорожный сбор', 'tax' => 75, 'x' => 5, 'y' => 6],
            44 => ['type' => 'free', 'name' => 'Центральная площадь', 'x' => 5, 'y' => 5],
            45 => ['type' => 'property', 'name' => 'Бульвар Огней', 'group' => 9, 'price' => 260, 'x' => 5, 'y' => 4],
            46 => ['type' => 'chest', 'name' => 'Фонд', 'x' => 5, 'y' => 3],
            47 => ['type' => 'property', 'name' => 'Звёздный бульвар', 'group' => 9, 'price' => 280, 'x' => 5, 'y' => 2],
            48 => ['type' => 'railroad', 'name' => 'Вокзал «Центральный»', 'price' => 200, 'x' => 5, 'y' => 1],
            // горизонталь слева направо, y = 5
            49 => ['type' => 'property', 'name' => 'Луговая ул.', 'group' => 10, 'price' => 120, 'x' => 1, 'y' => 5],
            50 => ['type' => 'chance', 'name' => 'Сюрприз', 'x' => 2, 'y' => 5],
            51 => ['type' => 'property', 'name' => 'Полевая ул.', 'group' => 10, 'price' => 130, 'x' => 3, 'y' => 5],
            52 => ['type' => 'utility', 'name' => 'Телеком', 'price' => 150, 'x' => 4, 'y' => 5],
            53 => ['type' => 'property', 'name' => 'Портовая ул.', 'group' => 11, 'price' => 300, 'x' => 6, 'y' => 5],
            54 => ['type' => 'chest', 'name' => 'Фонд', 'x' => 7, 'y' => 5],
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

    /**
     * Раскладки тематических полей: те же 57 клеток, что у «Города с развилками» (кольцо 0–39 и клетки 40–56),
     * но своя форма кольца и свои дорожки внутри — с поворотами «Г» и развилками «Т» вместо перекрёстка «+».
     *
     * ring — старт и ходы по кольцу (L/R/U/D и число клеток, ровно 40 ходов, последний возвращает на старт);
     * chains — дорожки [откуда, ходы, клетки, куда|null]: первая клетка встаёт рядом с «откуда», выходы
     * добавляются по порядку (первый выход развилки — путь по умолчанию); transform — поворот готового поля
     * по часовой стрелке: r90 / r180 / r270. Зеркал нет: они развернули бы ход против часовой стрелки.
     */
    public const LAYOUTS = [
        // «Г»: кольцо уголком, внутри дорожка уголком; развилка «Т» на нижней дорожке и слияние «Т» слева.
        'corner' => [
            'start' => [9, 10],
            'ring' => 'L9 U10 R5 D5 R5 D5 L1',
            'chains' => [
                [6, 'U3', [40, 42, 44], null],
                [44, 'R6', [41, 53, 54, 55, 43, 48], 36],
                [44, 'L1 U3', [45, 46, 47, 56], null],
                [56, 'U3', [49, 52, 51], 21],
                [15, 'R1', [50], 56],
            ],
        ],
        // «Т»: перекладина сверху и ножка; дорожка-«Т» внутри, ещё одна развилка «Т» у левого края.
        'tee' => [
            'start' => [10, 4],
            'ring' => 'L3 D6 L4 U6 L3 U4 R10 D4',
            'chains' => [
                [11, 'U8', [40, 41, 42, 43, 53, 54, 55, 44], null],
                [44, 'R4', [45, 46, 47, 48], 38],
                [44, 'L3', [49, 50, 51], null],
                [51, 'L1', [52], 24],
                [51, 'U1', [56], 28],
            ],
        ],
        // Зигзаг: два прямоугольника со сдвигом, дорожка-змейка с двумя развилками «Т».
        'zigzag' => [
            'start' => [3, 4],
            'ring' => 'L3 U4 R7 D4 R3 D6 L7 U6',
            'chains' => [
                [5, 'R5', [40, 41, 42, 43, 44], null],
                [44, 'D6', [49, 50, 51, 53, 55, 56], null],
                [44, 'U1', [52], 12],
                [56, 'R4', [45, 46, 47, 48], 25],
                [56, 'D1', [54], 32],
            ],
        ],
        // «Н»: широкое поле, две аллеи снизу вверх и перемычка между ними — все развилки «Т».
        'bridge' => [
            'start' => [12, 8],
            'ring' => 'L12 U8 R12 D8',
            'chains' => [
                [4, 'U4', [40, 41, 42, 44], null],
                [44, 'U3', [45, 46, 47], 28],
                [44, 'L3', [43, 48, 52], 56],
                [8, 'U4', [49, 50, 51, 56], null],
                [56, 'U3', [53, 54, 55], 24],
            ],
        ],
    ];

    /** Раскладка поля: база (клетки «Города с развилками») с координатами и связями из LAYOUTS. */
    public static function layout(string $name, string $transform = ''): array
    {
        $b = self::crossroads();
        $l = self::LAYOUTS[$name] ?? null;
        if ($l === null) {
            if ($name !== 'cross') {
                throw new \InvalidArgumentException('Нет такой раскладки поля');
            }
        } else {
            $xy = [0 => $l['start']];
            $ring = self::walk($l['start'], $l['ring']);
            if (count($ring) !== 40 || end($ring) !== $l['start']) {
                throw new \LogicException("Раскладка {$name}: кольцо должно быть из 40 клеток и замыкаться");
            }
            $links = [];
            for ($i = 0; $i < 40; $i++) {
                if ($i > 0) {
                    $xy[$i] = $ring[$i - 1];
                }
                $links[$i] = [($i + 1) % 40];
            }
            foreach ($l['chains'] as [$from, $moves, $cells, $to]) {
                $pts = self::walk($xy[$from], $moves);
                if (count($pts) !== count($cells)) {
                    throw new \LogicException("Раскладка {$name}: ходов дорожки от {$from} не столько, сколько клеток");
                }
                $prev = $from;
                foreach ($cells as $k => $pos) {
                    $xy[$pos] = $pts[$k];
                    $links[$prev][] = $pos;
                    $prev = $pos;
                }
                if ($to !== null) {
                    $links[$prev][] = $to;
                }
            }
            if (count($xy) !== count($b['cells'])) {
                throw new \LogicException("Раскладка {$name}: расставлены не все клетки");
            }
            foreach ($xy as $pos => [$x, $y]) {
                $b['cells'][$pos]['x'] = $x;
                $b['cells'][$pos]['y'] = $y;
            }
            ksort($links);
            $b['links'] = $links;
        }
        if ($transform !== '') {
            $maxX = max(array_column($b['cells'], 'x'));
            $maxY = max(array_column($b['cells'], 'y'));
            foreach ($b['cells'] as $pos => $c) {
                [$x, $y] = [$c['x'], $c['y']];
                // Только повороты: зеркало развернуло бы ход против часовой стрелки.
                [$b['cells'][$pos]['x'], $b['cells'][$pos]['y']] = match ($transform) {
                    'r90' => [$maxY - $y, $x],
                    'r180' => [$maxX - $x, $maxY - $y],
                    'r270' => [$y, $maxX - $x],
                    default => throw new \InvalidArgumentException('Поворот поля: r90, r180 или r270'),
                };
            }
        }
        return $b;
    }

    /** Клетки по ходам «L3 U2 …» от точки (сама точка не входит). */
    private static function walk(array $xy, string $moves): array
    {
        $dirs = ['L' => [-1, 0], 'R' => [1, 0], 'U' => [0, -1], 'D' => [0, 1]];
        $out = [];
        foreach (preg_split('/\s+/', trim($moves)) as $m) {
            [$dx, $dy] = $dirs[$m[0]];
            for ($i = 0, $n = (int) substr($m, 1); $i < $n; $i++) {
                $xy = [$xy[0] + $dx, $xy[1] + $dy];
                $out[] = $xy;
            }
        }
        return $out;
    }

    /**
     * Тематическое поле (BoardThemes): клетки, цены и группы «Города с развилками» в форме из темы
     * (layout + transform, см. LAYOUTS), свои названия, колоды «Сюрприз»/«Фонд» с темой. Код темы — в board.theme.
     */
    public static function themed(string $code): array
    {
        $theme = BoardThemes::THEMES[$code] ?? null;
        if ($theme === null) {
            throw new \InvalidArgumentException('Нет такой темы поля');
        }
        $b = self::layout($theme['layout'] ?? 'cross', $theme['transform'] ?? '');
        foreach ($b['cells'] as $pos => $c) {
            if (isset($theme['names'][$pos])) {
                $b['cells'][$pos]['name'] = $theme['names'][$pos];
            } elseif ($c['type'] === 'chance' || $c['type'] === 'chest') {
                $b['cells'][$pos]['name'] = $theme[$c['type']];
            }
        }
        $b['theme'] = $code;
        $b['labels'] = BoardThemes::labels($code);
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
