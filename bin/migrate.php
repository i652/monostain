<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

$pdo = \Stain\Database::pdo();
$schema = file_get_contents(dirname(__DIR__) . '/schema.sql');
if ($schema === false) {
    throw new RuntimeException('Cannot read schema.sql');
}

$pdo->exec($schema);
echo "Schema is up to date.\n";

// Встроенные поля: создать или обновить до текущей версии (нужен хотя бы один администратор).
$adminId = (int) $pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetchColumn();
if ($adminId > 0) {
    $service = new \Stain\Services\GameService(
        new \Stain\Repositories\GameRepository($pdo),
        new \Stain\Repositories\UserRepository($pdo)
    );
    $r = $service->ensureClassicBoardTemplate($adminId);
    echo $r['created'] ? "Built-in boards updated.\n" : "Built-in boards are up to date.\n";
}
