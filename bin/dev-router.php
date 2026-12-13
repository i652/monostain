<?php
// Роутер для встроенного сервера PHP: php -S 127.0.0.1:8090 -t public bin/dev-router.php
// Статические файлы отдаёт сам сервер, остальное идёт в приложение.
$file = dirname(__DIR__) . '/public' . parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if (is_file($file)) {
    return false;
}
require dirname(__DIR__) . '/public/index.php';
