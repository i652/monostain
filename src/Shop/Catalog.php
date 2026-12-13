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
            // Темы поля (видите только вы)
            'theme_classic' => ['kind' => 'theme', 'title' => 'Классика', 'desc' => 'Светлое поле', 'price' => 0, 'style' => 'classic'],
            'theme_paper' => ['kind' => 'theme', 'title' => 'Бумага', 'desc' => 'Тёплые тона старой карты', 'price' => 14900, 'style' => 'paper'],
            'theme_mint' => ['kind' => 'theme', 'title' => 'Мята', 'desc' => 'Спокойные зелёные клетки', 'price' => 14900, 'style' => 'mint'],
            'theme_sunset' => ['kind' => 'theme', 'title' => 'Закат', 'desc' => 'Персиковые и розовые клетки', 'price' => 19900, 'style' => 'sunset'],
            'theme_crossroads' => ['kind' => 'theme', 'title' => 'Перекрёстки', 'desc' => 'Награда пропуска, 20 уровень', 'price' => null, 'style' => 'crossroads'],
            'theme_harbor' => ['kind' => 'theme', 'title' => 'Морской порт', 'desc' => 'Сезон 2, пропуск, 20 уровень', 'price' => null, 'style' => 'harbor'],
            'theme_metropolis' => ['kind' => 'theme', 'title' => 'Мегаполис', 'desc' => 'Сезон 3, пропуск, 20 уровень', 'price' => null, 'style' => 'metropolis'],
            'theme_winter' => ['kind' => 'theme', 'title' => 'Зима', 'desc' => 'Новогодняя ярмарка: 10 партий', 'price' => null, 'style' => 'winter'],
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
            // Подписка и пропуск
            'plus_30' => ['kind' => 'subscription', 'title' => 'Моностейн+ на 30 дней', 'desc' => 'Фишка, кубики и рамка «Плюс», двойной опыт сезона, редактор своих полей с публикацией в лобби. Ничего, что влияет на исход партии.', 'price' => 12900, 'days' => 30],
            'pass_s1' => ['kind' => 'pass', 'title' => 'Пропуск «Сезон 1: Перекрёстки»', 'desc' => 'Платная дорожка наград: кубики, фишка «Развилка», тема поля и рамка.', 'price' => 24900],
            'pass_s2' => ['kind' => 'pass', 'title' => 'Пропуск «Сезон 2: Морской порт»', 'desc' => 'Платная дорожка наград: морские кубики, фишка «Трезубец», тема поля «Морской порт» и рамка «Маяк».', 'price' => 24900],
            'pass_s3' => ['kind' => 'pass', 'title' => 'Пропуск «Сезон 3: Огни мегаполиса»', 'desc' => 'Платная дорожка наград: неоновые кубики, фишка «Башня», тема поля «Мегаполис» и рамка «Неон».', 'price' => 24900],
        ];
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
