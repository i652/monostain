<?php
declare(strict_types=1);

namespace Stain;

/**
 * Журнал в формате JSON Lines: одна строка — одно событие.
 * Файлы по дням: storage/logs/app-YYYY-MM-DD.log (каталог меняется через LOG_DIR).
 * Если каталог недоступен для записи (shared-хостинг), пишет в error_log PHP.
 * Никогда не пишет тела запросов, cookie, токены и пароли: в контекст передавайте только идентификаторы.
 */
final class Log
{
    private const LEVELS = ['debug' => 0, 'info' => 1, 'warning' => 2, 'error' => 3];
    private const SECRET_KEYS = ['password', 'pass', 'token', 'secret', 'cookie', 'authorization', 'jwt', 'signature'];

    private static ?string $requestId = null;

    public static function requestId(): string
    {
        return self::$requestId ??= bin2hex(random_bytes(6));
    }

    public static function debug(string $msg, array $ctx = []): void { self::write('debug', $msg, $ctx); }
    public static function info(string $msg, array $ctx = []): void { self::write('info', $msg, $ctx); }
    public static function warning(string $msg, array $ctx = []): void { self::write('warning', $msg, $ctx); }
    public static function error(string $msg, array $ctx = []): void { self::write('error', $msg, $ctx); }

    public static function exception(\Throwable $e, string $msg = 'необработанная ошибка', array $ctx = []): void
    {
        self::write('error', $msg, $ctx + [
            'exception' => $e::class,
            'message' => mb_substr($e->getMessage(), 0, 500),
            'at' => basename($e->getFile()) . ':' . $e->getLine(),
        ]);
    }

    public static function write(string $level, string $msg, array $ctx = []): void
    {
        $min = self::LEVELS[strtolower(Config::get('LOG_LEVEL', 'info'))] ?? 1;
        if ((self::LEVELS[$level] ?? 1) < $min) {
            return;
        }
        $line = json_encode([
            'ts' => gmdate('Y-m-d\TH:i:s\Z'),
            'level' => $level,
            'msg' => $msg,
            'rid' => self::requestId(),
            'method' => $_SERVER['REQUEST_METHOD'] ?? (PHP_SAPI === 'cli' ? 'cli' : null),
            'path' => isset($_SERVER['REQUEST_URI']) ? (string) parse_url((string) $_SERVER['REQUEST_URI'], PHP_URL_PATH) : ($_SERVER['argv'][0] ?? null),
        ] + self::scrub($ctx), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";

        $dir = self::dir();
        if ($dir !== null && @file_put_contents($dir . '/app-' . gmdate('Y-m-d') . '.log', $line, FILE_APPEND | LOCK_EX) !== false) {
            return;
        }
        error_log(rtrim($line));
    }

    /**
     * Ошибки за последние $seconds секунд (для страницы состояния): читает хвост сегодняшнего файла.
     * @return array{count:int,last:list<array>}
     */
    public static function recentErrors(int $seconds = 3600, int $limit = 10): array
    {
        $dir = self::dir();
        $out = ['count' => 0, 'last' => []];
        if ($dir === null) {
            return $out;
        }
        $border = gmdate('Y-m-d\TH:i:s\Z', time() - $seconds);
        foreach ([gmdate('Y-m-d', time() - 86400), gmdate('Y-m-d')] as $day) {
            $f = $dir . '/app-' . $day . '.log';
            if (!is_file($f)) {
                continue;
            }
            $size = (int) filesize($f);
            $h = @fopen($f, 'rb');
            if ($h === false) {
                continue;
            }
            if ($size > 1_000_000) {
                fseek($h, $size - 1_000_000);
                fgets($h); // неполная строка
            }
            while (($line = fgets($h)) !== false) {
                $row = json_decode($line, true);
                if (!is_array($row) || ($row['level'] ?? '') !== 'error' || (string) ($row['ts'] ?? '') < $border) {
                    continue;
                }
                $out['count']++;
                $out['last'][] = ['ts' => (string) $row['ts'], 'msg' => (string) ($row['msg'] ?? ''), 'path' => (string) ($row['path'] ?? '')];
            }
            fclose($h);
        }
        $out['last'] = array_slice(array_reverse($out['last']), 0, $limit);
        return $out;
    }

    /** Удаляет файлы журнала старше $days дней. Возвращает число удалённых. */
    public static function rotate(int $days): int
    {
        $dir = self::dir();
        if ($dir === null) {
            return 0;
        }
        $n = 0;
        $border = time() - $days * 86400;
        foreach (glob($dir . '/app-*.log') ?: [] as $f) {
            if (filemtime($f) < $border && @unlink($f)) {
                $n++;
            }
        }
        return $n;
    }

    private static function dir(): ?string
    {
        static $dir = false;
        if ($dir !== false) {
            return $dir;
        }
        $d = Config::get('LOG_DIR', dirname(__DIR__) . '/storage/logs');
        if (!is_dir($d) && !@mkdir($d, 0750, true) && !is_dir($d)) {
            return $dir = null;
        }
        return $dir = is_writable($d) ? $d : null;
    }

    private static function scrub(array $ctx): array
    {
        foreach ($ctx as $k => $v) {
            if (is_string($k) && in_array(strtolower($k), self::SECRET_KEYS, true)) {
                $ctx[$k] = '***';
            } elseif (is_array($v)) {
                $ctx[$k] = self::scrub($v);
            }
        }
        return $ctx;
    }
}
