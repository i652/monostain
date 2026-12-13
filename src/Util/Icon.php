<?php
declare(strict_types=1);

namespace Stain\Util;

/**
 * Иконки и иллюстрации из спрайта public/assets/icons/sprite.svg (собирается bin/build-icons.php).
 * Цвет контура — currentColor, заливки — токены --ms-*, поэтому иконка сама подстраивается под тему.
 */
final class Icon
{
    private static ?string $url = null;

    public static function spriteUrl(): string
    {
        if (self::$url === null) {
            $file = dirname(__DIR__, 2) . '/public/assets/icons/sprite.svg';
            $v = is_file($file) ? (string) filemtime($file) : '0';
            self::$url = '/assets/icons/sprite.svg?v=' . $v;
        }
        return self::$url;
    }

    /** Декоративная иконка: <svg class="ms-icon"><use …></svg>. Имя — id символа: mode-blitz, cell-go, ach-champion, ui-dice, ill-mode-classic. */
    public static function svg(string $name, string $class = 'ms-icon'): string
    {
        $id = preg_replace('~[^a-z0-9_-]~', '', strtolower($name));
        $box = str_starts_with((string) $id, 'ill-') ? '0 0 160 96' : '0 0 24 24';
        return '<svg class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" viewBox="' . $box . '" aria-hidden="true" focusable="false">'
            . '<use href="' . self::spriteUrl() . '#' . $id . '"></use></svg>';
    }
}
