<?php
declare(strict_types=1);

/**
 * Создаёт опубликованный шаблон «Классическая Монополия», если его ещё нет.
 * Владелец шаблона — первый администратор (создайте его через bin/seed_admin.php).
 */
require_once dirname(__DIR__) . '/src/bootstrap.php';

$pdo = \Stain\Database::pdo();
$adminId = (int) $pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetchColumn();
if ($adminId <= 0) {
    fwrite(STDERR, "Нет администратора: сначала выполните php bin/seed_admin.php email password\n");
    exit(1);
}

$service = new \Stain\Services\GameService(
    new \Stain\Repositories\GameRepository($pdo),
    new \Stain\Repositories\UserRepository($pdo)
);
$result = $service->ensureClassicBoardTemplate($adminId);
echo ($result['created'] ? 'Создан' : 'Уже существует') . " шаблон «" . \Stain\Services\GameService::CLASSIC_TEMPLATE_NAME . "» (id {$result['id']})\n";
