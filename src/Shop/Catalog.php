<?php
declare(strict_types=1);

namespace Stain\Shop;

/**
 * Каталог магазина. Цены и состав — только здесь, на сервере; клиент цену не присылает.
 * Всё косметическое: ни один предмет не влияет на ход партии.
 */
final class Catalog
{
    public const SLOTS = ['token', 'dice', 'theme', 'frame'];

    /** Предметы по умолчанию есть у всех. */
    public const DEFAULTS = ['token' => 'token_classic', 'dice' => 'dice_classic', 'theme' => 'theme_classic', 'frame' => 'frame_none'];

    /** Опыт сезона за дни серии входов; после 7-го дня цикл повторяется, серия не сбрасывается. */
    public const STREAK_XP = [20, 30, 40, 50, 60, 80, 150];

    /**
     * Сезоны по порядку. Текущий выбирается по дате (Москва); до первого — первый, после последнего — последний.
     * Награды прошлых сезонов остаются у игрока навсегда (считаются по его прогрессу в том сезоне).
     * rewards: уровень => [дорожка free|pass, предмет].
     */
    public const SEASONS = [
        's1' => [
            'code' => 's1', 'title' => 'Сезон 1: Перекрёстки', 'starts' => '2026-10-01', 'ends' => '2027-03-31',
            'xp_per_level' => 200, 'levels' => 30, 'pass_item' => 'pass_s1',
            'rewards' => [3 => ['pass', 'dice_season'], 5 => ['free', 'token_compass'], 10 => ['pass', 'token_fork'],
                15 => ['free', 'dice_route'], 20 => ['pass', 'theme_crossroads'], 30 => ['pass', 'frame_season']],
        ],
        's2' => [
            'code' => 's2', 'title' => 'Сезон 2: Морской порт', 'starts' => '2027-04-01', 'ends' => '2027-06-30',
            'xp_per_level' => 200, 'levels' => 30, 'pass_item' => 'pass_s2',
            'rewards' => [3 => ['pass', 'dice_harbor'], 5 => ['free', 'token_anchor'], 10 => ['pass', 'token_trident'],
                15 => ['free', 'dice_coral'], 20 => ['pass', 'theme_harbor'], 30 => ['pass', 'frame_harbor']],
        ],
        's3' => [
            'code' => 's3', 'title' => 'Сезон 3: Огни мегаполиса', 'starts' => '2027-07-01', 'ends' => '2027-09-30',
            'xp_per_level' => 200, 'levels' => 30, 'pass_item' => 'pass_s3',
            'rewards' => [3 => ['pass', 'dice_neon'], 5 => ['free', 'token_beacon'], 10 => ['pass', 'token_tower'],
                15 => ['free', 'dice_asphalt'], 20 => ['pass', 'theme_metropolis'], 30 => ['pass', 'frame_neon']],
        ],
    ];

    public static function season(?\DateTimeImmutable $now = null): array
    {
        // Для проверки смены сезона вне боевого режима: SEASON_DATE=2027-04-02.
        if ($now === null && \Stain\Config::get('APP_ENV', 'production') !== 'production' && \Stain\Config::get('SEASON_DATE', '') !== '') {
            $now = new \DateTimeImmutable(\Stain\Config::get('SEASON_DATE', ''), new \DateTimeZone(self::QUEST_TZ));
        }
        $day = ($now ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone(self::QUEST_TZ))->format('Y-m-d');
        $current = self::SEASONS[array_key_first(self::SEASONS)];
        foreach (self::SEASONS as $s) {
            if ($day >= $s['starts']) {
                $current = $s;
            }
        }
        return $current;
    }

    /** Сезон, к которому относится пропуск. */
    public static function seasonByPass(string $passItem): ?array
    {
        foreach (self::SEASONS as $s) {
            if ($s['pass_item'] === $passItem) {
                return $s;
            }
        }
        return null;
    }

    /**
     * Задания сезона. metric — счётчик партии: games, wins, buys, auctions, builds, forks, trades, earned.
     * Ежедневных в день выдаётся DAILY_PICK штук из пула (детерминированно по дню и игроку),
     * еженедельные — все. Граница суток и недели — по Москве.
     */
    public const QUEST_TZ = 'Europe/Moscow';
    public const DAILY_PICK = 3;
    public const QUESTS_DAILY = [
        'd_play' => ['title' => 'Сыграть 2 партии', 'metric' => 'games', 'goal' => 2, 'xp' => 120],
        'd_win' => ['title' => 'Победить в партии', 'metric' => 'wins', 'goal' => 1, 'xp' => 200],
        'd_buys' => ['title' => 'Купить 6 участков', 'metric' => 'buys', 'goal' => 6, 'xp' => 120],
        'd_forks' => ['title' => 'Выбрать путь на развилке 5 раз', 'metric' => 'forks', 'goal' => 5, 'xp' => 150],
        'd_build' => ['title' => 'Построить 3 дома', 'metric' => 'builds', 'goal' => 3, 'xp' => 150],
        'd_auction' => ['title' => 'Выиграть аукцион', 'metric' => 'auctions', 'goal' => 1, 'xp' => 120],
        'd_trade' => ['title' => 'Заключить сделку', 'metric' => 'trades', 'goal' => 1, 'xp' => 120],
        'd_earn' => ['title' => 'Получить 1500 от других игроков', 'metric' => 'earned', 'goal' => 1500, 'xp' => 150],
    ];
    public const QUESTS_WEEKLY = [
        'w_play' => ['title' => 'Сыграть 10 партий', 'metric' => 'games', 'goal' => 10, 'xp' => 600],
        'w_win' => ['title' => 'Победить 3 раза', 'metric' => 'wins', 'goal' => 3, 'xp' => 800],
        'w_build' => ['title' => 'Построить 15 домов', 'metric' => 'builds', 'goal' => 15, 'xp' => 600],
        'w_forks' => ['title' => 'Выбрать путь на развилке 30 раз', 'metric' => 'forks', 'goal' => 30, 'xp' => 600],
    ];

    /**
     * kind: token | dice | theme | frame | subscription | pass
     * price: копейки; 0 — бесплатно; null — не продаётся (награда или подписка).
     * glyph — знак на фишке, style — класс оформления.
     */
    public static function items(): array
    {
        return [
            // Фишки
            'token_classic' => ['kind' => 'token', 'title' => 'Классическая', 'desc' => 'Первая буква имени', 'price' => 0, 'glyph' => ''],
            'token_star' => ['kind' => 'token', 'title' => 'Звезда', 'desc' => 'Фишка со звездой', 'price' => 4900, 'glyph' => '★'],
            'token_crown' => ['kind' => 'token', 'title' => 'Корона', 'desc' => 'Для тех, кто собирает все улицы', 'price' => 7900, 'glyph' => '♛'],
            'token_diamond' => ['kind' => 'token', 'title' => 'Бриллиант', 'desc' => 'Гранёная фишка', 'price' => 7900, 'glyph' => '◆'],
            'token_heart' => ['kind' => 'token', 'title' => 'Сердце', 'desc' => 'Играем с любовью', 'price' => 4900, 'glyph' => '♥'],
            'token_plus' => ['kind' => 'token', 'title' => 'Плюс', 'desc' => 'Для подписчиков «Моностейн+»', 'price' => null, 'glyph' => '✚', 'plus' => true],
            'token_compass' => ['kind' => 'token', 'title' => 'Компас', 'desc' => 'Награда сезона, 5 уровень', 'price' => null, 'glyph' => '✦'],
            'token_fork' => ['kind' => 'token', 'title' => 'Развилка', 'desc' => 'Награда пропуска, 10 уровень', 'price' => null, 'glyph' => '⑂'],
            'token_anchor' => ['kind' => 'token', 'title' => 'Якорь', 'desc' => 'Сезон 2, бесплатно, 5 уровень', 'price' => null, 'glyph' => '⚓'],
            'token_snowflake' => ['kind' => 'token', 'title' => 'Снежинка', 'desc' => 'Новогодняя ярмарка: 1 партия', 'price' => null, 'glyph' => '❄'],
            'token_blossom' => ['kind' => 'token', 'title' => 'Цветок', 'desc' => 'Весенняя оттепель: 1 партия', 'price' => null, 'glyph' => '❀'],
            'token_trident' => ['kind' => 'token', 'title' => 'Трезубец', 'desc' => 'Сезон 2, пропуск, 10 уровень', 'price' => null, 'glyph' => '♆'],
            'token_beacon' => ['kind' => 'token', 'title' => 'Прожектор', 'desc' => 'Сезон 3, бесплатно, 5 уровень', 'price' => null, 'glyph' => '✹'],
            'token_tower' => ['kind' => 'token', 'title' => 'Башня', 'desc' => 'Сезон 3, пропуск, 10 уровень', 'price' => null, 'glyph' => '♜'],
            'token_rouble' => ['kind' => 'token', 'title' => 'Рубль', 'desc' => 'Капитал начинается с копейки', 'price' => 5900, 'glyph' => '₽'],
            'token_percent' => ['kind' => 'token', 'title' => 'Ставка', 'desc' => 'Для любителей сложных процентов', 'price' => 5900, 'glyph' => '%'],
            'token_contract' => ['kind' => 'token', 'title' => 'Договор', 'desc' => 'Подпись под каждой сделкой', 'price' => 4900, 'glyph' => '§'],
            'token_house' => ['kind' => 'token', 'title' => 'Домик', 'desc' => 'Первый дом на первой улице', 'price' => 4900, 'glyph' => '⌂'],
            'token_hammer' => ['kind' => 'token', 'title' => 'Стройка', 'desc' => 'Ни дня без нового этажа', 'price' => 6900, 'glyph' => '⚒'],
            'token_scales' => ['kind' => 'token', 'title' => 'Весы', 'desc' => 'Честный обмен, без обид', 'price' => 6900, 'glyph' => '⚖'],
            'token_knight' => ['kind' => 'token', 'title' => 'Конь', 'desc' => 'Ходит буквой «Г» по развилкам', 'price' => 7900, 'glyph' => '♞'],
            'token_club' => ['kind' => 'token', 'title' => 'Трефа', 'desc' => 'Удача любит смелых', 'price' => 4900, 'glyph' => '♣'],
            'token_spade' => ['kind' => 'token', 'title' => 'Пика', 'desc' => 'Острый расчёт', 'price' => 4900, 'glyph' => '♠'],
            'token_note' => ['kind' => 'token', 'title' => 'Нота', 'desc' => 'Партия под музыку', 'price' => 4900, 'glyph' => '♪'],
            'token_moon' => ['kind' => 'token', 'title' => 'Луна', 'desc' => 'Для ночных партий', 'price' => 5900, 'glyph' => '☾'],
            'token_sun' => ['kind' => 'token', 'title' => 'Солнце', 'desc' => 'Тёплый ход', 'price' => 5900, 'glyph' => '☼'],
            'token_daisy' => ['kind' => 'token', 'title' => 'Ромашка', 'desc' => 'Купит, не купит', 'price' => 4900, 'glyph' => '✿'],
            'token_flag' => ['kind' => 'token', 'title' => 'Флажок', 'desc' => 'Застолбить улицу первым', 'price' => 5900, 'glyph' => '⚐'],
            'token_infinity' => ['kind' => 'token', 'title' => 'Бесконечность', 'desc' => 'Ещё одну партию — и спать', 'price' => 7900, 'glyph' => '∞'],
            'token_pen' => ['kind' => 'token', 'title' => 'Перо', 'desc' => 'Пишет историю каждой сделки', 'price' => 5900, 'glyph' => '✎'],
            'token_mosaic' => ['kind' => 'token', 'title' => 'Мозаика', 'desc' => 'Улицы складываются в квартал', 'price' => 6900, 'glyph' => '❖'],
            'token_spark' => ['kind' => 'token', 'title' => 'Искра', 'desc' => 'С неё всё и начинается', 'price' => 4900, 'glyph' => '✧'],
            // Кубики
            'dice_classic' => ['kind' => 'dice', 'title' => 'Белые', 'desc' => 'Классический пластик', 'price' => 0, 'style' => 'classic'],
            'dice_gold' => ['kind' => 'dice', 'title' => 'Золотые', 'desc' => 'Блестят на каждом броске', 'price' => 9900, 'style' => 'gold'],
            'dice_night' => ['kind' => 'dice', 'title' => 'Ночные', 'desc' => 'Тёмный камень, светлые точки', 'price' => 9900, 'style' => 'night'],
            'dice_mint' => ['kind' => 'dice', 'title' => 'Мятные', 'desc' => 'Свежий цвет', 'price' => 6900, 'style' => 'mint'],
            'dice_plus' => ['kind' => 'dice', 'title' => 'Индиго+', 'desc' => 'Для подписчиков «Моностейн+»', 'price' => null, 'style' => 'plus', 'plus' => true],
            'dice_season' => ['kind' => 'dice', 'title' => 'Сезонные', 'desc' => 'Награда пропуска, 3 уровень', 'price' => null, 'style' => 'season'],
            'dice_route' => ['kind' => 'dice', 'title' => 'Маршрут', 'desc' => 'Награда сезона, 15 уровень', 'price' => null, 'style' => 'route'],
            'dice_harbor' => ['kind' => 'dice', 'title' => 'Морские', 'desc' => 'Сезон 2, пропуск, 3 уровень', 'price' => null, 'style' => 'harbor'],
            'dice_coral' => ['kind' => 'dice', 'title' => 'Коралловые', 'desc' => 'Сезон 2, бесплатно, 15 уровень', 'price' => null, 'style' => 'coral'],
            'dice_neon' => ['kind' => 'dice', 'title' => 'Неоновые', 'desc' => 'Сезон 3, пропуск, 3 уровень', 'price' => null, 'style' => 'neon'],
            'dice_asphalt' => ['kind' => 'dice', 'title' => 'Асфальт', 'desc' => 'Сезон 3, бесплатно, 15 уровень', 'price' => null, 'style' => 'asphalt'],
            'dice_snow' => ['kind' => 'dice', 'title' => 'Снежные', 'desc' => 'Новогодняя ярмарка: 3 партии', 'price' => null, 'style' => 'snow'],
            'dice_thaw' => ['kind' => 'dice', 'title' => 'Оттепель', 'desc' => 'Весенняя оттепель: 3 партии', 'price' => null, 'style' => 'thaw'],
            'dice_ruby' => ['kind' => 'dice', 'title' => 'Рубиновые', 'desc' => 'Тёмно-красный камень', 'price' => 9900, 'style' => 'ruby'],
            'dice_sapphire' => ['kind' => 'dice', 'title' => 'Сапфировые', 'desc' => 'Глубокий синий', 'price' => 9900, 'style' => 'sapphire'],
            'dice_emerald' => ['kind' => 'dice', 'title' => 'Изумрудные', 'desc' => 'Зелень старых банкнот', 'price' => 9900, 'style' => 'emerald'],
            'dice_honey' => ['kind' => 'dice', 'title' => 'Медовые', 'desc' => 'Тягучий тёплый янтарь', 'price' => 7900, 'style' => 'honey'],
            'dice_graphite' => ['kind' => 'dice', 'title' => 'Графитовые', 'desc' => 'Строгие, как отчёт', 'price' => 6900, 'style' => 'graphite'],
            'dice_ivory' => ['kind' => 'dice', 'title' => 'Костяные', 'desc' => 'Под старинную слоновую кость', 'price' => 7900, 'style' => 'ivory'],
            'dice_cherry' => ['kind' => 'dice', 'title' => 'Вишнёвые', 'desc' => 'Тёмная ягода', 'price' => 6900, 'style' => 'cherry'],
            'dice_lemon' => ['kind' => 'dice', 'title' => 'Лимонные', 'desc' => 'Кислинка в каждом броске', 'price' => 5900, 'style' => 'lemon'],
            'dice_lavender' => ['kind' => 'dice', 'title' => 'Лавандовые', 'desc' => 'Спокойствие перед аукционом', 'price' => 5900, 'style' => 'lavender'],
            'dice_sky' => ['kind' => 'dice', 'title' => 'Небесные', 'desc' => 'Голубые, как ясный день', 'price' => 5900, 'style' => 'sky'],
            'dice_chocolate' => ['kind' => 'dice', 'title' => 'Шоколадные', 'desc' => 'Сладкая победа', 'price' => 6900, 'style' => 'chocolate'],
            'dice_terracotta' => ['kind' => 'dice', 'title' => 'Терракота', 'desc' => 'Обожжённая глина', 'price' => 6900, 'style' => 'terracotta'],
            'dice_ink' => ['kind' => 'dice', 'title' => 'Чернильные', 'desc' => 'Тёмно-синие с яркими точками', 'price' => 7900, 'style' => 'ink'],
            'dice_copper' => ['kind' => 'dice', 'title' => 'Медные', 'desc' => 'Звенят, как мелочь', 'price' => 8900, 'style' => 'copper'],
            'dice_marble' => ['kind' => 'dice', 'title' => 'Мраморные', 'desc' => 'Каменные разводы', 'price' => 11900, 'style' => 'marble'],
            'dice_caramel' => ['kind' => 'dice', 'title' => 'Карамельные', 'desc' => 'С тёплым переливом', 'price' => 11900, 'style' => 'caramel'],
            // Темы поля (видите только вы)
            'theme_classic' => ['kind' => 'theme', 'title' => 'Классика', 'desc' => 'Светлое поле', 'price' => 0, 'style' => 'classic'],
            'theme_paper' => ['kind' => 'theme', 'title' => 'Бумага', 'desc' => 'Тёплые тона старой карты', 'price' => 14900, 'style' => 'paper'],
            'theme_mint' => ['kind' => 'theme', 'title' => 'Мята', 'desc' => 'Спокойные зелёные клетки', 'price' => 14900, 'style' => 'mint'],
            'theme_sunset' => ['kind' => 'theme', 'title' => 'Закат', 'desc' => 'Персиковые и розовые клетки', 'price' => 19900, 'style' => 'sunset'],
            'theme_crossroads' => ['kind' => 'theme', 'title' => 'Перекрёстки', 'desc' => 'Награда пропуска, 20 уровень', 'price' => null, 'style' => 'crossroads'],
            'theme_harbor' => ['kind' => 'theme', 'title' => 'Морской порт', 'desc' => 'Сезон 2, пропуск, 20 уровень', 'price' => null, 'style' => 'harbor'],
            'theme_metropolis' => ['kind' => 'theme', 'title' => 'Мегаполис', 'desc' => 'Сезон 3, пропуск, 20 уровень', 'price' => null, 'style' => 'metropolis'],
            'theme_winter' => ['kind' => 'theme', 'title' => 'Зима', 'desc' => 'Новогодняя ярмарка: 10 партий', 'price' => null, 'style' => 'winter'],
            'theme_sand' => ['kind' => 'theme', 'title' => 'Песок', 'desc' => 'Солнечный пляж и тёплые дюны', 'price' => 14900, 'style' => 'sand'],
            'theme_lavender' => ['kind' => 'theme', 'title' => 'Лаванда', 'desc' => 'Сиреневые поля', 'price' => 14900, 'style' => 'lavender'],
            'theme_forest' => ['kind' => 'theme', 'title' => 'Лес', 'desc' => 'Зелёная опушка', 'price' => 14900, 'style' => 'forest'],
            'theme_ice' => ['kind' => 'theme', 'title' => 'Лёд', 'desc' => 'Прохладные голубые клетки', 'price' => 14900, 'style' => 'ice'],
            'theme_lemonade' => ['kind' => 'theme', 'title' => 'Лимонад', 'desc' => 'Яркий летний жёлтый', 'price' => 17900, 'style' => 'lemonade'],
            'theme_slate' => ['kind' => 'theme', 'title' => 'Сланец', 'desc' => 'Сдержанные серые тона', 'price' => 12900, 'style' => 'slate'],
            'theme_berry' => ['kind' => 'theme', 'title' => 'Ягоды', 'desc' => 'Малина и брусника', 'price' => 17900, 'style' => 'berry'],
            'theme_turquoise' => ['kind' => 'theme', 'title' => 'Бирюза', 'desc' => 'Морская вода у берега', 'price' => 17900, 'style' => 'turquoise'],
            'theme_autumn' => ['kind' => 'theme', 'title' => 'Осень', 'desc' => 'Рыжие листья', 'price' => 19900, 'style' => 'autumn'],
            'theme_cocoa' => ['kind' => 'theme', 'title' => 'Какао', 'desc' => 'Молочный шоколад', 'price' => 19900, 'style' => 'cocoa'],
            // Рамки профиля
            'frame_none' => ['kind' => 'frame', 'title' => 'Без рамки', 'desc' => '', 'price' => 0, 'style' => 'none'],
            'frame_plus' => ['kind' => 'frame', 'title' => 'Рамка «Плюс»', 'desc' => 'Для подписчиков «Моностейн+»', 'price' => null, 'style' => 'plus', 'plus' => true],
            'frame_season' => ['kind' => 'frame', 'title' => 'Рамка сезона', 'desc' => 'Награда пропуска, 30 уровень', 'price' => null, 'style' => 'season'],
            'frame_harbor' => ['kind' => 'frame', 'title' => 'Рамка «Маяк»', 'desc' => 'Сезон 2, пропуск, 30 уровень', 'price' => null, 'style' => 'harbor'],
            'frame_neon' => ['kind' => 'frame', 'title' => 'Рамка «Неон»', 'desc' => 'Сезон 3, пропуск, 30 уровень', 'price' => null, 'style' => 'neon'],
            'frame_garland' => ['kind' => 'frame', 'title' => 'Рамка «Гирлянда»', 'desc' => 'Новогодняя ярмарка: 6 партий', 'price' => null, 'style' => 'garland'],
            'frame_bloom' => ['kind' => 'frame', 'title' => 'Рамка «Цветение»', 'desc' => 'Весенняя оттепель: 6 партий', 'price' => null, 'style' => 'bloom'],
            'frame_friend' => ['kind' => 'frame', 'title' => 'Рамка «Друг»', 'desc' => 'За приглашённого друга, который доиграл три партии', 'price' => null, 'style' => 'friend'],
            'frame_cup' => ['kind' => 'frame', 'title' => 'Рамка «Кубок»', 'desc' => 'Победителю турнира выходного дня', 'price' => null, 'style' => 'cup'],
            'frame_gold' => ['kind' => 'frame', 'title' => 'Рамка «Золото»', 'desc' => 'Для победителей по жизни', 'price' => 12900, 'style' => 'gold'],
            'frame_silver' => ['kind' => 'frame', 'title' => 'Рамка «Серебро»', 'desc' => 'Сдержанный блеск', 'price' => 9900, 'style' => 'silver'],
            'frame_bronze' => ['kind' => 'frame', 'title' => 'Рамка «Бронза»', 'desc' => 'Тёплый металл', 'price' => 7900, 'style' => 'bronze'],
            'frame_ruby' => ['kind' => 'frame', 'title' => 'Рамка «Рубин»', 'desc' => 'Красный камень', 'price' => 9900, 'style' => 'ruby'],
            'frame_sapphire' => ['kind' => 'frame', 'title' => 'Рамка «Сапфир»', 'desc' => 'Синий камень', 'price' => 9900, 'style' => 'sapphire'],
            'frame_emerald' => ['kind' => 'frame', 'title' => 'Рамка «Изумруд»', 'desc' => 'Зелёный камень', 'price' => 9900, 'style' => 'emerald'],
            'frame_mint' => ['kind' => 'frame', 'title' => 'Рамка «Мята»', 'desc' => 'Свежая и лёгкая', 'price' => 5900, 'style' => 'mint'],
            'frame_lilac' => ['kind' => 'frame', 'title' => 'Рамка «Сирень»', 'desc' => 'Нежный фиолетовый', 'price' => 5900, 'style' => 'lilac'],
            'frame_sunrise' => ['kind' => 'frame', 'title' => 'Рамка «Рассвет»', 'desc' => 'Янтарь и розовый', 'price' => 11900, 'style' => 'sunrise'],
            'frame_sea' => ['kind' => 'frame', 'title' => 'Рамка «Прибой»', 'desc' => 'Два морских кольца', 'price' => 11900, 'style' => 'sea'],
            'frame_dashed' => ['kind' => 'frame', 'title' => 'Рамка «Пунктир»', 'desc' => 'Маршрут вокруг аватара', 'price' => 6900, 'style' => 'dashed'],
            'frame_double' => ['kind' => 'frame', 'title' => 'Рамка «Двойная»', 'desc' => 'Два тонких кольца', 'price' => 7900, 'style' => 'double'],
            // Подписка и пропуск
            'plus_30' => ['kind' => 'subscription', 'title' => 'Моностейн+ на 30 дней', 'desc' => 'Фишка, кубики и рамка «Плюс», двойной опыт сезона, редактор своих полей с публикацией в лобби. Ничего, что влияет на исход партии.', 'price' => 12900, 'days' => 30],
            'pass_s1' => ['kind' => 'pass', 'title' => 'Пропуск «Сезон 1: Перекрёстки»', 'desc' => 'Платная дорожка наград: кубики, фишка «Развилка», тема поля и рамка.', 'price' => 24900],
            'pass_s2' => ['kind' => 'pass', 'title' => 'Пропуск «Сезон 2: Морской порт»', 'desc' => 'Платная дорожка наград: морские кубики, фишка «Трезубец», тема поля «Морской порт» и рамка «Маяк».', 'price' => 24900],
            'pass_s3' => ['kind' => 'pass', 'title' => 'Пропуск «Сезон 3: Огни мегаполиса»', 'desc' => 'Платная дорожка наград: неоновые кубики, фишка «Башня», тема поля «Мегаполис» и рамка «Неон».', 'price' => 24900],
        ];
    }

    /** Сколько предметов каждого вида попадает в «Предложения недели» и какая на них скидка. */
    public const WEEKLY_PICK = ['token' => 2, 'dice' => 2, 'theme' => 1, 'frame' => 1];
    public const WEEKLY_DISCOUNT = 25;

    /** Предметы, которые можно купить поштучно (косметика с ценой). */
    public static function forSale(): array
    {
        return array_filter(self::items(), static fn(array $it): bool => in_array($it['kind'], self::SLOTS, true) && is_int($it['price']) && $it['price'] > 0);
    }

    /**
     * «Предложения недели»: одинаковые для всех, меняются в понедельник в 00:00 по Москве.
     * Внутри вида предметы идут по кругу в постоянном перемешанном порядке, поэтому
     * соседние недели не повторяются, а за несколько недель в витрину попадает весь каталог.
     * Уже купленные предметы ($owned — коды) пропускаются: вместо них идёт следующий по кругу.
     * @param array<string, mixed> $owned код => что угодно (как ownedSet)
     * @return array{week:string, resets_at:string, codes:list<string>}
     */
    public static function weeklyOffers(?\DateTimeImmutable $now = null, array $owned = []): array
    {
        $local = ($now ?? new \DateTimeImmutable())->setTimezone(new \DateTimeZone(self::QUEST_TZ));
        $monday = $local->modify('monday this week')->setTime(0, 0);
        $index = intdiv((int) $monday->format('U') + 3 * 3600, 7 * 86400); // номер недели от эпохи, по Москве
        $byKind = [];
        foreach (self::forSale() as $code => $it) {
            $byKind[$it['kind']][] = $code;
        }
        $codes = [];
        foreach (self::WEEKLY_PICK as $kind => $n) {
            $list = $byKind[$kind] ?? [];
            if ($list === []) {
                continue;
            }
            usort($list, static fn(string $a, string $b): int => strcmp(md5('ms-offer' . $a), md5('ms-offer' . $b)));
            $total = count($list);
            $start = $index * $n;
            for ($i = 0, $got = 0; $i < $total && $got < $n; $i++) {
                $code = $list[($start + $i) % $total];
                if (!isset($owned[$code])) {
                    $codes[] = $code;
                    $got++;
                }
            }
        }
        return ['week' => $monday->format('o-\\WW'), 'resets_at' => $monday->modify('+7 days')->format(DATE_ATOM), 'codes' => $codes];
    }

    /** Цена со скидкой недели: −WEEKLY_DISCOUNT %, округлённая до рублей, оканчивающихся на 9. */
    public static function offerPrice(int $price): int
    {
        $rub = intdiv($price * (100 - self::WEEKLY_DISCOUNT), 10000);
        $rub = (int) round(($rub + 1) / 10) * 10 - 1;
        if ($rub * 100 >= $price) {
            $rub -= 10;
        }
        return max(1, $rub) * 100;
    }

    /** Цена предмета на момент $now: со скидкой, если он в «Предложениях недели». null — не продаётся. */
    public static function priceNow(string $code, ?\DateTimeImmutable $now = null, array $owned = []): ?int
    {
        $it = self::item($code);
        if ($it === null || !is_int($it['price']) || $it['price'] <= 0) {
            return null;
        }
        if (in_array($code, self::weeklyOffers($now, $owned)['codes'], true)) {
            return self::offerPrice($it['price']);
        }
        return $it['price'];
    }

    public static function item(string $code): ?array
    {
        $items = self::items();
        return isset($items[$code]) ? ['code' => $code] + $items[$code] : null;
    }

    public static function levelFor(int $xp, ?array $season = null): int
    {
        $season ??= self::season();
        return min($season['levels'], intdiv(max(0, $xp), $season['xp_per_level']));
    }

    /**
     * Активные задания на момент $now: [period_key => [code => quest]].
     * @return array<string, array<string, array>>
     */
    public static function activeQuests(int $userId, \DateTimeImmutable $now): array
    {
        $local = $now->setTimezone(new \DateTimeZone(self::QUEST_TZ));
        $day = 'd:' . $local->format('Y-m-d');
        $week = 'w:' . $local->format('o-\\WW');
        $codes = array_keys(self::QUESTS_DAILY);
        usort($codes, static fn(string $a, string $b): int => strcmp(md5($day . $userId . $a), md5($day . $userId . $b)));
        $daily = [];
        foreach (array_slice($codes, 0, self::DAILY_PICK) as $c) {
            $daily[$c] = self::QUESTS_DAILY[$c];
        }
        return [$day => $daily, $week => self::QUESTS_WEEKLY];
    }

    public static function rub(int $kop): string
    {
        return number_format($kop / 100, $kop % 100 === 0 ? 0 : 2, ',', ' ') . ' ₽';
    }
}
