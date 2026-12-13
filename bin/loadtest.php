<?php
declare(strict_types=1);

/**
 * Нагрузочный прогон: N партий из четырёх ботов играют одновременно, шаги делает тот же код, что и bin/tick.php.
 *   php bin/loadtest.php 200 60      — 200 партий, 60 секунд
 * Печатает шаги в секунду и задержку шага (p50/p95/max). Партии помечены settings.loadtest и удаляются в конце.
 * На рабочем сервере запускать только в тихое время и с --force: прогон нагружает ту же базу.
 */
require_once dirname(__DIR__) . '/src/bootstrap.php';

use Stain\Game\Engine;
use Stain\Game\FairDice;

$args = array_values(array_filter(array_slice($argv, 1), static fn($a) => $a !== '--force'));
$force = in_array('--force', $argv, true);
$n = max(1, min(2000, (int) ($args[0] ?? 200)));
$seconds = max(5, min(600, (int) ($args[1] ?? 60)));
if (\Stain\Config::get('APP_ENV', 'production') === 'production' && !$force) {
    fwrite(STDERR, "APP_ENV=production: добавьте --force, если точно хотите грузить рабочую базу.\n");
    exit(1);
}

$pdo = \Stain\Database::pdo();
$games = new \Stain\Repositories\GameRepository($pdo);
$service = new \Stain\Services\GameService($games, new \Stain\Repositories\UserRepository($pdo));
$owner = (int) $pdo->query("SELECT id FROM users ORDER BY (role = 'admin') DESC, id LIMIT 1")->fetchColumn();
if ($owner === 0) {
    fwrite(STDERR, "Нет ни одного пользователя — создайте администратора.\n");
    exit(1);
}
$tpl = $games->findBoardTemplateByName(\Stain\Services\GameService::CROSSROADS_TEMPLATE_NAME) ?? $games->findBoardTemplateByName(\Stain\Services\GameService::CLASSIC_TEMPLATE_NAME);
$board = $tpl !== null ? $service->loadBoard((int) $tpl['id']) : \Stain\Game\Board::classic();

$cleanup = static function () use ($pdo): int {
    return (int) $pdo->exec("DELETE FROM games WHERE settings->>'loadtest' = 'true'");
};
$cleanup();

echo "Создаю {$n} партий…\n";
$t0 = microtime(true);
for ($i = 0; $i < $n; $i++) {
    $id = sprintf('%08x-%04x-4%03x-a%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));
    $settings = ['bots' => 4, 'loadtest' => true, 'rules' => Engine::normalizeRules(['turn_seconds' => 30])];
    $games->createGameWithSettings($id, $owner, 4, $tpl !== null ? (int) $tpl['id'] : null, $settings, false);
    $list = [];
    for ($s = 1; $s <= 4; $s++) {
        $p = $games->createPlayer($id, null, $s, 'Нагрузка ' . $s, true);
        $list[] = ['id' => (int) $p['id'], 'name' => 'Нагрузка ' . $s, 'bot' => true];
    }
    $state = Engine::create($board, $list, $settings['rules'], FairDice::newSeed(), time());
    $games->saveGameState($id, $state, time(), 'active');
}
printf("Создано за %.1f с. Играем %d с…\n", microtime(true) - $t0, $seconds);

$lat = [];
$steps = 0;
$loops = 0;
$deadline = microtime(true) + $seconds;
$cpu0 = getrusage();
while (microtime(true) < $deadline) {
    $started = microtime(true);
    $done = 0;
    do {
        $k = $service->tickDueGames(100);
        $done += $k;
    } while ($k === 100 && microtime(true) - $started < 0.9);
    $took = microtime(true) - $started;
    if ($done > 0) {
        $lat[] = $took * 1000 / $done;
    }
    $steps += $done;
    $loops++;
    $sleep = 1.0 - $took;
    if ($sleep > 0) {
        usleep((int) ($sleep * 1_000_000));
    }
}
$cpu1 = getrusage();
sort($lat);
$pick = static fn(float $q): float => $lat === [] ? 0.0 : $lat[(int) min(count($lat) - 1, floor(count($lat) * $q))];
$cpu = ($cpu1['ru_utime.tv_sec'] - $cpu0['ru_utime.tv_sec']) + ($cpu1['ru_utime.tv_usec'] - $cpu0['ru_utime.tv_usec']) / 1e6;
$finished = (int) $pdo->query("SELECT COUNT(*) FROM games WHERE settings->>'loadtest' = 'true' AND status = 'finished'")->fetchColumn();
printf("Шагов: %d (%.1f в секунду), кругов цикла: %d\n", $steps, $steps / $seconds, $loops);
printf("Шаг партии, мс: p50 %.1f · p95 %.1f · max %.1f\n", $pick(0.5), $pick(0.95), $lat === [] ? 0 : end($lat));
printf("CPU процесса: %.1f с из %d (%.0f%%) · закончено партий: %d из %d\n", $cpu, $seconds, $cpu * 100 / $seconds, $finished, $n);
$lagging = (int) $pdo->query("SELECT COUNT(*) FROM games WHERE settings->>'loadtest' = 'true' AND status = 'active' AND tick_at < NOW() - INTERVAL '5 seconds'")->fetchColumn();
printf("Отстают больше чем на 5 с: %d\n", $lagging);
printf("Удалено тестовых партий: %d\n", $cleanup());
