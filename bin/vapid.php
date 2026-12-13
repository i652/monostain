<?php
declare(strict_types=1);

/**
 * Ключи VAPID для Web Push. Один раз на сервер; вывод — строки для .env (в репозиторий не класть).
 *   php bin/vapid.php >> .env
 * Смена ключей отписывает все браузеры: им придётся включить уведомления заново.
 */
require_once dirname(__DIR__) . '/src/bootstrap.php';

[$public, $pem] = \Stain\Push\WebPush::generateKeys();
echo 'VAPID_PUBLIC_KEY=' . $public . "\n";
echo 'VAPID_PRIVATE_PEM=' . base64_encode($pem) . "\n";
