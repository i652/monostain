<?php
declare(strict_types=1);

namespace Stain\Util;

/**
 * Адрес статики с версией по времени изменения файла: /assets/site.css?v=1734090000.
 * После выкладки браузер и service worker сразу берут новый CSS/JS, а не старый из кэша.
 */
final class Asset
{
    /** @var array<string, string> */
    private static array $cache = [];

    public static function url(string $path): string
    {
        if (!str_starts_with($path, '/assets/') || str_contains($path, '?')) {
            return $path;
        }
        if (!isset(self::$cache[$path])) {
            $file = dirname(__DIR__, 2) . '/public' . $path;
            self::$cache[$path] = is_file($file) ? $path . '?v=' . filemtime($file) : $path;
        }
        return self::$cache[$path];
    }
}
