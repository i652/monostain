<?php
declare(strict_types=1);

/**
 * Нагрузочный тест опроса (только APP_ENV=dev: создаёт тестовых пользователей и партии).
 *
 *   php bin/loadtest.php --url=http://127.0.0.1:8090 --games=50 --seconds=60
 *   php bin/loadtest.php --cleanup        # удалить пользователей loadtest-* и их партии
 *
 * Каждая партия: один «человек» и три бота, ход 15 секунд. «Человек» опрашивает
 * GET /api/v1/game/{id}/state раз в секунду, как настоящий клиент (с ?v=версия), и сам ходит,
 * когда его очередь. Параллельно работает bin/tick.php (запустите его отдельно или через --tick).
 * В конце — задержки p50/p95/p99 по типам запросов, ошибки и число запросов в секунду.
 *
 * Сервер для теста запускайте с воркерами, иначе встроенный сервер PHP обслуживает запросы по одному:
 *   PHP_CLI_SERVER_WORKERS=8 php -S 127.0.0.1:8090 -t public bin/dev-router.php
 */
require_once dirname(__DIR__) . '/src/bootstrap.php';

use Stain\Auth\Jwt;
use Stain\Config;
use Stain\Database;

if (Config::get('APP_ENV', 'prod') !== 'dev') {
    fwrite(STDERR, "Только для APP_ENV=dev\n");
    exit(1);
}
$opt = getopt('', ['url::', 'games::', 'seconds::', 'cleanup', 'tick']);
$url = rtrim((string) ($opt['url'] ?? 'http://127.0.0.1:8090'), '/');
$nGames = max(1, (int) ($opt['games'] ?? 20));
$seconds = max(5, (int) ($opt['seconds'] ?? 60));
$pdo = Database::pdo();

if (isset($opt['cleanup'])) {
    $ids = $pdo->query("SELECT id FROM users WHERE email LIKE 'loadtest-%@example.invalid'")->fetchAll(PDO::FETCH_COLUMN);
    if ($ids !== []) {
        $in = implode(',', array_map('intval', $ids));
        $pdo->exec("DELETE FROM games WHERE created_by IN ($in)");
        $pdo->exec("DELETE FROM ledger_entries WHERE user_id IN ($in)");
        $pdo->exec("DELETE FROM users WHERE id IN ($in)");
    }
    echo 'Удалено пользователей: ' . count($ids) . "\n";
    exit(0);
}

$jwt = new Jwt(Config::get('JWT_SECRET'));
$service = new \Stain\Services\GameService(
    new \Stain\Repositories\GameRepository($pdo),
    new \Stain\Repositories\UserRepository($pdo),
    new \Stain\Services\ShopService(new \Stain\Repositories\ShopRepository($pdo))
);

// 1. Пользователи и партии.
$clients = [];
$run = bin2hex(random_bytes(3));
for ($i = 0; $i < $nGames; $i++) {
    $nick = "lt{$run}{$i}";
    $stmt = $pdo->prepare("INSERT INTO users (email, password_hash, role, nickname) VALUES (:e, '!', 'player', :n) RETURNING id");
    $stmt->execute(['e' => "loadtest-{$run}-{$i}@example.invalid", 'n' => $nick]);
    $uid = (int) $stmt->fetchColumn();
    $actor = ['sub' => $uid, 'role' => 'player', 'nickname' => $nick];
    $g = $service->createGame($actor, ['max_players' => 4, 'bots' => 3, 'turn_seconds' => 15, 'is_public' => false]);
    $clients[] = [
        'game' => (string) $g['game']['id'],
        'token' => $jwt->issue($actor, 3600),
        'v' => -1, 'state' => null, 'next' => 0.0, 'busy' => false,
    ];
}
echo "Создано партий: {$nGames}. Опрос {$seconds} с…\n";

$tickProc = null;
if (isset($opt['tick'])) {
    $tickProc = proc_open([PHP_BINARY, __DIR__ . '/tick.php', (string) ($seconds + 5)], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $p);
}

// 2. Опрос и ходы через curl_multi.
$mh = curl_multi_init();
$lat = ['state' => [], 'command' => []];
$errors = [];
$handles = [];
$deadline = microtime(true) + $seconds;
$moves = 0;

$start = static function (int $ci, string $kind, string $method, string $path, ?array $body = null) use (&$handles, &$clients, $mh, $url): void {
    $ch = curl_init($url . $path);
    $headers = ['Authorization: Bearer ' . $clients[$ci]['token'], 'Accept: application/json'];
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15, CURLOPT_CUSTOMREQUEST => $method]);
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body));
    }
    curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);
    curl_multi_add_handle($mh, $ch);
    $handles[(int) $ch] = [$ch, $ci, $kind, microtime(true)];
    $clients[$ci]['busy'] = true;
};

while (microtime(true) < $deadline || $handles !== []) {
    $now = microtime(true);
    if ($now < $deadline) {
        foreach ($clients as $ci => &$c) {
            if ($c['busy'] || $now < $c['next']) {
                continue;
            }
            $st = $c['state'];
            $acts = $st['actions'] ?? [];
            if ($st !== null && $acts !== [] && $st['phase'] !== 'finished') {
                // Ходим, как простой игрок: бросок, покупка, путь по умолчанию, конец хода.
                $names = array_map(static fn($a) => is_array($a) ? ($a['action'] ?? '') : (string) $a, $acts);
                $cmd = null;
                foreach (['roll', 'choose_path', 'buy', 'pay_debt', 'end_turn', 'pass'] as $a) {
                    if (in_array($a, $names, true)) {
                        $cmd = $a === 'choose_path' ? ['action' => $a, 'to' => (int) $st['pending']['options'][0]['to']] : ['action' => $a];
                        break;
                    }
                }
                if ($cmd !== null) {
                    $c['state'] = null;
                    $start($ci, 'command', 'POST', "/api/v1/game/{$c['game']}/commands", $cmd);
                    $moves++;
                    continue;
                }
            }
            $c['next'] = $now + 1.0;
            $start($ci, 'state', 'GET', "/api/v1/game/{$c['game']}/state?v={$c['v']}");
        }
        unset($c);
    }
    curl_multi_exec($mh, $running);
    while ($info = curl_multi_info_read($mh)) {
        $ch = $info['handle'];
        [, $ci, $kind, $t0] = $handles[(int) $ch];
        unset($handles[(int) $ch]);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $lat[$kind][] = (microtime(true) - $t0) * 1000;
        $body = (string) curl_multi_getcontent($ch);
        if ($code >= 500 || $code === 0 || $code === 429) {
            $errors[$kind . ' ' . $code] = ($errors[$kind . ' ' . $code] ?? 0) + 1;
        } elseif ($kind === 'state' && $code === 200) {
            $d = json_decode($body, true);
            if (is_array($d)) {
                $clients[$ci]['v'] = (int) ($d['version'] ?? $clients[$ci]['v']);
                if (isset($d['state'])) {
                    $clients[$ci]['state'] = $d['state'];
                }
            }
        }
        $clients[$ci]['busy'] = false;
        curl_multi_remove_handle($mh, $ch);
        curl_close($ch);
    }
    curl_multi_select($mh, 0.05);
}
curl_multi_close($mh);
if (is_resource($tickProc)) {
    proc_terminate($tickProc);
}

// 3. Итог.
$pct = static function (array $xs, float $p): float {
    if ($xs === []) {
        return 0.0;
    }
    sort($xs);
    return $xs[(int) min(count($xs) - 1, floor($p * count($xs)))];
};
$total = count($lat['state']) + count($lat['command']);
$finished = (int) $pdo->query("SELECT COUNT(*) FROM games g JOIN users u ON u.id = g.created_by WHERE u.email LIKE 'loadtest-{$run}-%' AND g.status = 'finished'")->fetchColumn();
printf("Запросов: %d (%.1f в секунду), ходов игроков: %d, партий завершено: %d из %d\n", $total, $total / $seconds, $moves, $finished, $nGames);
foreach ($lat as $kind => $xs) {
    printf("  %-8s n=%-6d p50=%6.1f мс  p95=%6.1f мс  p99=%6.1f мс  max=%6.1f мс\n", $kind, count($xs), $pct($xs, .5), $pct($xs, .95), $pct($xs, .99), $xs ? max($xs) : 0);
}
echo $errors === [] ? "Ошибок нет\n" : 'Ошибки: ' . json_encode($errors) . "\n";
echo "Удалить тестовые данные: php bin/loadtest.php --cleanup\n";
