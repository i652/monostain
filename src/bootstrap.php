<?php
declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    $prefix = 'Stain\\';
    if (str_starts_with($class, $prefix) === false) {
        return;
    }

    $relative = substr($class, strlen($prefix));
    $path = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($path)) {
        require_once $path;
    }
});

// Загрузка .env из корня проекта (на shared-хостинге нет docker env_file).
// Уже заданные переменные окружения не перезаписываются.
(static function (string $file): void {
    if (!is_file($file) || !is_readable($file)) {
        return;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        if ($key === '' || getenv($key) !== false || isset($_ENV[$key])) {
            continue;
        }
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[-1] === $value[0]) {
            $value = substr($value, 1, -1);
        }
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }
})(dirname(__DIR__) . '/.env');

if (!function_exists('__')) {
    /** Перевод строки интерфейса: __('Ход {n}', ['n' => 3]). */
    function __(string $text, array $params = []): string
    {
        return \Stain\I18n::t($text, $params);
    }
}

if (!function_exists('__h')) {
    /** Перевод с экранированием для HTML-шаблонов. */
    function __h(string $text, array $params = []): string
    {
        return htmlspecialchars(\Stain\I18n::t($text, $params), ENT_QUOTES, 'UTF-8');
    }
}
