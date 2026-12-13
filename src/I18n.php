<?php
declare(strict_types=1);

namespace Stain;

/**
 * Перевод интерфейса. Исходный язык — русский: ключ словаря — сама русская строка
 * (шаблон с {меткой}), перевод лежит в lang/<язык>.php. Нет перевода — остаётся русский текст.
 * Язык: cookie ms_lang, иначе Accept-Language (русскоязычные браузеры — ru, остальные — en).
 */
final class I18n
{
    public const LANGS = ['ru', 'en'];
    public const COOKIE = 'ms_lang';
    private const RU_FAMILY = ['ru', 'uk', 'be', 'kk', 'ky', 'uz', 'tg', 'hy', 'az', 'ka', 'tt', 'ba'];

    private static ?string $lang = null;
    /** @var array<string, array<string, string>> */
    private static array $dicts = [];

    public static function lang(): string
    {
        if (self::$lang === null) {
            self::$lang = self::detect($_COOKIE[self::COOKIE] ?? null, $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null);
        }
        return self::$lang;
    }

    public static function set(string $lang): void
    {
        self::$lang = in_array($lang, self::LANGS, true) ? $lang : 'ru';
    }

    public static function detect(?string $cookie, ?string $acceptLanguage): string
    {
        if ($cookie !== null && in_array($cookie, self::LANGS, true)) {
            return $cookie;
        }
        if ($acceptLanguage === null || trim($acceptLanguage) === '') {
            return 'ru';
        }
        // Первый язык в списке браузера решает: ru-RU,ru;q=0.9 → ru; en-US,en → en.
        $first = strtolower(substr(trim(explode(',', $acceptLanguage)[0]), 0, 2));
        return in_array($first, self::RU_FAMILY, true) ? 'ru' : 'en';
    }

    /** @return array<string, string> */
    public static function dict(?string $lang = null): array
    {
        $lang = $lang ?? self::lang();
        if ($lang === 'ru') {
            return [];
        }
        if (!isset(self::$dicts[$lang])) {
            $file = dirname(__DIR__) . '/lang/' . $lang . '.php';
            $data = is_file($file) ? require $file : [];
            self::$dicts[$lang] = is_array($data) ? $data : [];
        }
        return self::$dicts[$lang];
    }

    /** @param array<string, scalar|null> $params */
    public static function t(string $text, array $params = [], ?string $lang = null): string
    {
        $dict = self::dict($lang);
        $out = $dict[$text] ?? $text;
        if ($params !== []) {
            $repl = [];
            foreach ($params as $k => $v) {
                $repl['{' . $k . '}'] = is_string($v) ? ($dict[$v] ?? $v) : (string) $v;
            }
            $out = strtr($out, $repl);
        }
        return $out;
    }

    /** Множественное число: русские три формы, в английском — форма для 1 и для остальных. */
    public static function plural(int $n, string $one, string $few, string $many, ?string $lang = null): string
    {
        $lang = $lang ?? self::lang();
        if ($lang !== 'ru') {
            return self::t(abs($n) === 1 ? $one : $many, [], $lang);
        }
        $m10 = abs($n) % 10;
        $m100 = abs($n) % 100;
        if ($m10 === 1 && $m100 !== 11) {
            return $one;
        }
        if ($m10 >= 2 && $m10 <= 4 && ($m100 < 12 || $m100 > 14)) {
            return $few;
        }
        return $many;
    }

    /** Ключи, значения которых не переводим: журнал партии (переводит клиент), чат, ники, тексты игроков. */
    private const TREE_SKIP = ['f' => true, 'a' => true, 'm' => true, 'text' => true, 'nickname' => true, 'about' => true, 'message' => true, 'seed' => true, 'hash' => true];

    /**
     * Перевод данных для клиента (ответы API и JSON в шаблонах): строка, целиком совпадающая
     * с ключом словаря, заменяется переводом. Названия клеток, предметов, режимов, ошибки сервера.
     */
    public static function tree(mixed $data, ?string $lang = null): mixed
    {
        $dict = self::dict($lang);
        if ($dict === []) {
            return $data;
        }
        return self::walk($data, $dict);
    }

    /** @param array<string, string> $dict */
    private static function walk(mixed $v, array $dict): mixed
    {
        if (is_string($v)) {
            // Короткие строки (теги клубов, буквы команд) не трогаем — легко совпасть с данными игроков.
            return mb_strlen($v) >= 3 ? ($dict[$v] ?? $v) : $v;
        }
        if (!is_array($v)) {
            return $v;
        }
        foreach ($v as $k => $item) {
            if (is_string($k) && isset(self::TREE_SKIP[$k])) {
                continue;
            }
            if (is_string($item) || is_array($item)) {
                $v[$k] = self::walk($item, $dict);
            }
        }
        return $v;
    }

    /** Словарь для клиента: встраивается в страницу, если язык не русский. */
    public static function clientJson(): string
    {
        $dict = self::dict();
        return $dict === [] ? '{}' : (string) json_encode($dict, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }
}
