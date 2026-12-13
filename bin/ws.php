<?php
declare(strict_types=1);

/**
 * WebSocket-сервер «Моностейн»: мгновенные сигналы «партия изменилась».
 *
 * Сервер ничего не считает и не отдаёт состояние — только говорит клиенту «обнови партию X»,
 * а клиент забирает снимок обычным GET /api/v1/game/{id}/state (с проверкой доступа).
 * Источник сигналов — PostgreSQL NOTIFY 'ms_game' (GameRepository::notifyGame), после COMMIT.
 *
 * Запуск: php bin/ws.php (systemd monostain-ws.service). Слушает WS_HOST:WS_PORT (127.0.0.1:8091),
 * снаружи — через nginx location /ws (Upgrade/Connection). Ходы ботов делает cron bin/tick.php.
 *
 * Протокол: клиент шлёт {"sub":"<uuid партии>"} (до 5 подписок), сервер шлёт {"t":"game","id":"<uuid>"}.
 * Вход — cookie stain_auth (JWT), Origin должен совпадать с APP_URL.
 */
require_once dirname(__DIR__) . '/src/bootstrap.php';

use Stain\Auth\Jwt;
use Stain\Config;
use Stain\Log;

const WS_GUID = '258EAFA5-E914-47DA-95CA-C5AB0DC85B11';
const MAX_CLIENTS = 5000;
const MAX_SUBS = 5;
const MAX_FRAME = 1024;
const PING_EVERY = 25;
const HANDSHAKE_TIMEOUT = 5;

$host = Config::get('WS_HOST', '127.0.0.1');
$port = (int) Config::get('WS_PORT', '8091');
$jwt = new Jwt((string) Config::get('JWT_SECRET', ''));
$appUrl = rtrim((string) Config::get('APP_URL', ''), '/');
$allowedOrigin = $appUrl !== '' ? strtolower((string) preg_replace('~^(https?://[^/]+).*$~i', '$1', $appUrl)) : '';

$server = @stream_socket_server("tcp://{$host}:{$port}", $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "ws: не удалось слушать {$host}:{$port}: {$errstr}\n");
    exit(1);
}
stream_set_blocking($server, false);
Log::info('ws: запущен', ['addr' => "{$host}:{$port}"]);

/** @var array<int, array{sock: resource, buf: string, open: bool, user: int, subs: array<string,true>, since: int, seen: int}> $clients */
$clients = [];
/** @var array<string, array<int, true>> $bySub партия → клиенты */
$bySub = [];

$pdo = null;
$listen = static function () use (&$pdo): void {
    $pdo = \Stain\Database::pdo();
    $pdo->exec('LISTEN ms_game');
};

$running = true;
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, function () use (&$running): void { $running = false; });
    pcntl_signal(SIGINT, function () use (&$running): void { $running = false; });
}

function ws_frame(string $payload, int $opcode = 0x1): string
{
    $len = strlen($payload);
    $head = chr(0x80 | $opcode);
    if ($len < 126) {
        return $head . chr($len) . $payload;
    }
    if ($len < 65536) {
        return $head . chr(126) . pack('n', $len) . $payload;
    }
    return $head . chr(127) . pack('J', $len) . $payload;
}

function ws_send(array &$c, string $payload, int $opcode = 0x1): void
{
    @fwrite($c['sock'], ws_frame($payload, $opcode));
}

/** Разбор одного кадра из буфера: [opcode, payload] или null, если кадр ещё не пришёл целиком. Бросает при нарушении протокола. */
function ws_read_frame(string &$buf): ?array
{
    if (strlen($buf) < 2) {
        return null;
    }
    $b0 = ord($buf[0]);
    $b1 = ord($buf[1]);
    $opcode = $b0 & 0x0F;
    if (($b1 & 0x80) === 0) {
        throw new RuntimeException('кадр без маски');
    }
    $len = $b1 & 0x7F;
    $off = 2;
    if ($len === 126) {
        if (strlen($buf) < 4) {
            return null;
        }
        $len = unpack('n', substr($buf, 2, 2))[1];
        $off = 4;
    } elseif ($len === 127) {
        throw new RuntimeException('слишком большой кадр');
    }
    if ($len > MAX_FRAME) {
        throw new RuntimeException('слишком большой кадр');
    }
    if (strlen($buf) < $off + 4 + $len) {
        return null;
    }
    $mask = substr($buf, $off, 4);
    $data = substr($buf, $off + 4, $len);
    $buf = (string) substr($buf, $off + 4 + $len);
    $out = '';
    for ($i = 0; $i < $len; $i++) {
        $out .= $data[$i] ^ $mask[$i % 4];
    }
    return [$opcode, $out];
}

$drop = function (int $id) use (&$clients, &$bySub): void {
    if (!isset($clients[$id])) {
        return;
    }
    foreach (array_keys($clients[$id]['subs']) as $g) {
        unset($bySub[$g][$id]);
        if (($bySub[$g] ?? []) === []) {
            unset($bySub[$g]);
        }
    }
    @fclose($clients[$id]['sock']);
    unset($clients[$id]);
};

/** HTTP → WebSocket. Возвращает id пользователя или null (ответ с ошибкой уже отправлен). */
$handshake = function ($sock, string $req) use ($jwt, $allowedOrigin): ?int {
    $lines = explode("\r\n", $req);
    $headers = [];
    foreach (array_slice($lines, 1) as $l) {
        $p = strpos($l, ':');
        if ($p !== false) {
            $headers[strtolower(trim(substr($l, 0, $p)))] = trim(substr($l, $p + 1));
        }
    }
    $fail = static function (string $status) use ($sock): ?int {
        @fwrite($sock, "HTTP/1.1 {$status}\r\nConnection: close\r\nContent-Length: 0\r\n\r\n");
        return null;
    };
    if (!preg_match('~^GET \S+ HTTP/1\.1$~', $lines[0] ?? '') || strtolower($headers['upgrade'] ?? '') !== 'websocket' || !isset($headers['sec-websocket-key'])) {
        return $fail('400 Bad Request');
    }
    $origin = strtolower($headers['origin'] ?? '');
    if ($allowedOrigin !== '' && $origin !== $allowedOrigin) {
        return $fail('403 Forbidden');
    }
    $token = '';
    foreach (explode(';', $headers['cookie'] ?? '') as $part) {
        [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
        if ($k === 'stain_auth') {
            $token = urldecode($v);
        }
    }
    $claims = $token !== '' ? $jwt->verify($token) : null;
    if (!is_array($claims) || !isset($claims['sub'])) {
        return $fail('401 Unauthorized');
    }
    $accept = base64_encode(sha1($headers['sec-websocket-key'] . WS_GUID, true));
    @fwrite($sock, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n");
    return (int) $claims['sub'];
};

$lastPing = time();
while ($running) {
    if ($pdo === null) {
        try {
            $listen();
        } catch (Throwable $e) {
            Log::exception($e, 'ws: нет связи с БД');
            sleep(2);
            continue;
        }
    }

    $read = [$server];
    foreach ($clients as $c) {
        $read[] = $c['sock'];
    }
    $write = null;
    $except = null;
    // Короткое ожидание: между ним проверяем NOTIFY из PostgreSQL.
    $n = @stream_select($read, $write, $except, 0, 200_000);
    if ($n === false) {
        continue;
    }
    foreach ($read as $sock) {
        if ($sock === $server) {
            $conn = @stream_socket_accept($server, 0);
            if ($conn === false) {
                continue;
            }
            if (count($clients) >= MAX_CLIENTS) {
                @fclose($conn);
                continue;
            }
            stream_set_blocking($conn, false);
            $clients[(int) $conn] = ['sock' => $conn, 'buf' => '', 'open' => false, 'user' => 0, 'subs' => [], 'since' => time(), 'seen' => time()];
            continue;
        }
        $id = (int) $sock;
        $chunk = @fread($sock, 8192);
        if ($chunk === '' || $chunk === false) {
            if (feof($sock)) {
                $drop($id);
            }
            continue;
        }
        $c = &$clients[$id];
        $c['buf'] .= $chunk;
        $c['seen'] = time();
        if (!$c['open']) {
            $end = strpos($c['buf'], "\r\n\r\n");
            if ($end === false) {
                if (strlen($c['buf']) > 8192) {
                    unset($c);
                    $drop($id);
                }
                unset($c);
                continue;
            }
            $user = $handshake($sock, substr($c['buf'], 0, $end));
            if ($user === null) {
                unset($c);
                $drop($id);
                continue;
            }
            $c['open'] = true;
            $c['user'] = $user;
            $c['buf'] = (string) substr($c['buf'], $end + 4);
        }
        try {
            while (($f = ws_read_frame($c['buf'])) !== null) {
                [$op, $data] = $f;
                if ($op === 0x8) {
                    ws_send($c, '', 0x8);
                    throw new RuntimeException('close');
                }
                if ($op === 0x9) {
                    ws_send($c, $data, 0xA);
                    continue;
                }
                if ($op !== 0x1) {
                    continue;
                }
                $msg = json_decode($data, true);
                $g = is_array($msg) ? (string) ($msg['sub'] ?? '') : '';
                if (preg_match('~^[a-f0-9-]{36}$~', $g) === 1 && count($c['subs']) < MAX_SUBS) {
                    $c['subs'][$g] = true;
                    $bySub[$g][$id] = true;
                }
            }
        } catch (Throwable) {
            unset($c);
            $drop($id);
            continue;
        }
        unset($c);
    }

    // Сигналы из БД → подписчикам.
    try {
        while (($note = $pdo->pgsqlGetNotify(PDO::FETCH_ASSOC, 0)) !== false) {
            $g = (string) ($note['payload'] ?? '');
            if (!isset($bySub[$g])) {
                continue;
            }
            $msg = json_encode(['t' => 'game', 'id' => $g]);
            foreach (array_keys($bySub[$g]) as $cid) {
                if (isset($clients[$cid])) {
                    ws_send($clients[$cid], $msg);
                }
            }
        }
    } catch (Throwable $e) {
        Log::exception($e, 'ws: потеряна связь с БД');
        $pdo = null;
    }

    // Пинги держат соединение через nginx; молчащих и не завершивших рукопожатие — закрываем.
    $now = time();
    if ($now - $lastPing >= PING_EVERY) {
        $lastPing = $now;
        // Пульс для страницы состояния: сколько соединений и подписок на партии.
        try {
            if ($pdo !== null) {
                \Stain\Services\StatusService::beat($pdo, 'ws', ['clients' => count($clients), 'games' => count($bySub)]);
            }
        } catch (Throwable $e) {
            Log::exception($e, 'ws: пульс');
        }
        foreach ($clients as $cid => $c) {
            if (!$c['open'] && $now - $c['since'] > HANDSHAKE_TIMEOUT) {
                $drop($cid);
            } elseif ($c['open'] && $now - $c['seen'] > PING_EVERY * 3) {
                $drop($cid);
            } elseif ($c['open']) {
                ws_send($clients[$cid], 'p', 0x9);
            }
        }
    }
}

foreach (array_keys($clients) as $cid) {
    if ($clients[$cid]['open']) {
        ws_send($clients[$cid], '', 0x8);
    }
    $drop($cid);
}
Log::info('ws: остановлен');
