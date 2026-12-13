<?php
declare(strict_types=1);

/**
 * Доигрывает партии, у которых никто не держит вкладку открытой: ходы ботов, истёкшие таймеры, конец по времени.
 *
 * Cron на хостинге (раз в минуту):
 *   * * * * * php /path/to/bin/tick.php >/dev/null 2>&1
 * Скрипт работает ~55 секунд и сам повторяет шаги раз в секунду, поэтому боты ходят без задержек.
 * Параллельный запуск безопасен: партия блокируется через SELECT … FOR UPDATE, второй экземпляр выходит сразу.
 */
require_once dirname(__DIR__) . '/src/bootstrap.php';

$lockFile = sys_get_temp_dir() . '/monostain-tick.lock';
$lock = fopen($lockFile, 'c');
if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
    exit(0); // предыдущий запуск ещё работает
}

$pdo = \Stain\Database::pdo();
$service = new \Stain\Services\GameService(
    new \Stain\Repositories\GameRepository($pdo),
    new \Stain\Repositories\UserRepository($pdo),
    new \Stain\Services\ShopService(new \Stain\Repositories\ShopRepository($pdo))
);

// Web Push: «ваш ход» тем, кто ушёл с сайта, и приглашения друзей (если заданы ключи VAPID).
$push = new \Stain\Services\PushService(new \Stain\Repositories\PushRepository($pdo));
$service->setPush($push);
$clubRepo = new \Stain\Repositories\ClubRepository($pdo);
$service->setReferrals(new \Stain\Services\ReferralService(new \Stain\Repositories\ReferralRepository($pdo), new \Stain\Services\ShopService(new \Stain\Repositories\ShopRepository($pdo))));
$service->setAchievements(new \Stain\Repositories\AchievementRepository($pdo));
$service->setClubTags(static fn(array $ids): array => $clubRepo->tagsFor($ids));
// Турниры: расписание на две недели вперёд, старт и переход к следующему кругу.
$shop = new \Stain\Services\ShopService(new \Stain\Repositories\ShopRepository($pdo));
$tournaments = new \Stain\Services\TournamentService(new \Stain\Repositories\TournamentRepository($pdo), $service, $shop);
$tournaments->setPush($push);
try {
    $tournaments->ensureWeekly();
} catch (\Throwable $e) {
    \Stain\Log::exception($e, 'турниры: расписание');
}
$stillMyTurn = static fn(int $userId, string $gameId): bool => $service->isUsersTurn($userId, $gameId);

$seconds = max(1, min(300, (int) ($argv[1] ?? 55)));
$deadline = microtime(true) + $seconds;
$total = 0;
while (microtime(true) < $deadline) {
    $started = microtime(true);
    $total += $service->tickDueGames(100);
    try {
        $tournaments->process();
    } catch (\Throwable $e) {
        \Stain\Log::exception($e, 'турниры');
    }
    try {
        $push->deliverDue($stillMyTurn);
    } catch (\Throwable $e) {
        \Stain\Log::exception($e, 'push: рассылка');
    }
    $sleep = 1.0 - (microtime(true) - $started);
    if ($sleep > 0) {
        usleep((int) ($sleep * 1_000_000));
    }
}
flock($lock, LOCK_UN);
echo "tick: шагов {$total}\n";
