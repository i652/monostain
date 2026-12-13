<?php
declare(strict_types=1);

/*
 * Собирает спрайт public/assets/icons/sprite.svg из исходников:
 *   public/assets/icons/src/*.svg      → <symbol id="имя-файла">          (иконки 24×24)
 *   public/assets/illustrations/*.svg  → <symbol id="ill-имя-файла">      (иллюстрации 160×96)
 * Запуск: php bin/build-icons.php. Повторный запуск даёт тот же файл.
 * Цвета внутри — через токены var(--ms-*), поэтому спрайт подключается только через <use>
 * (в <img> переменные CSS не доходят).
 */

$root = dirname(__DIR__) . '/public/assets';
$sets = [
    ['dir' => $root . '/icons/src', 'prefix' => ''],
    ['dir' => $root . '/illustrations', 'prefix' => 'ill-'],
];
$symbols = [];
foreach ($sets as $set) {
    $files = glob($set['dir'] . '/*.svg') ?: [];
    sort($files);
    foreach ($files as $file) {
        $svg = trim((string) file_get_contents($file));
        if (!preg_match('~^<svg\b([^>]*)>(.*)</svg>$~s', $svg, $m)) {
            fwrite(STDERR, "Пропущен (не SVG): $file\n");
            continue;
        }
        $attrs = preg_replace('~\s(xmlns|width|height)="[^"]*"~', '', $m[1]);
        $id = $set['prefix'] . basename($file, '.svg');
        $body = preg_replace('~\n\s*~', '', trim($m[2]));
        $symbols[] = '<symbol id="' . $id . '"' . $attrs . '>' . $body . '</symbol>';
    }
}
$out = '<svg xmlns="http://www.w3.org/2000/svg">' . "\n"
    . '<!-- Сгенерировано bin/build-icons.php — правьте исходники в icons/src и illustrations -->' . "\n"
    . implode("\n", $symbols) . "\n</svg>\n";
file_put_contents($root . '/icons/sprite.svg', $out);
echo 'Спрайт: ' . count($symbols) . " символов\n";
