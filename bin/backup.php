<?php
declare(strict_types=1);

/**
 * Резервная копия базы и чистка старых журналов.
 *
 * Cron (раз в сутки, ночью):
 *   15 4 * * * php /path/to/bin/backup.php >/dev/null 2>&1
 *
 * Способ выбирается сам:
 *  - pg_dump есть в PATH (VPS) → monostain-YYYYmmdd-HHMMSS.dump в формате custom, восстановление: pg_restore -d <база> --clean файл.dump
 *  - pg_dump нет (shared-хостинг) → monostain-YYYYmmdd-HHMMSS.sql.gz: только данные, COPY по таблицам в порядке внешних ключей;
 *    восстановление: php bin/migrate.php (создаст схему), затем gunzip -c файл.sql.gz | psql <база>.
 *    Таблицы очищаются и заполняются в одной транзакции: ошибка — и база остаётся как была.
 * Файл пишется во временный *.part и переименовывается, когда готов — неполных копий в каталоге не бывает.
 *
 * Настройки (.env): BACKUP_DIR (по умолчанию storage/backups), BACKUP_KEEP_DAYS (14), LOG_KEEP_DAYS (30).
 * Каталог копий не должен быть доступен из веба. Копии содержат данные игроков: храните их как секрет.
 * Аргумент --php принудительно включает способ без pg_dump.
 */
require_once dirname(__DIR__) . '/src/bootstrap.php';

use Stain\Config;
use Stain\Database;
use Stain\Log;

$dir = Config::get('BACKUP_DIR', dirname(__DIR__) . '/storage/backups');
$keepDays = max(1, (int) Config::get('BACKUP_KEEP_DAYS', '14'));
$logDays = max(1, (int) Config::get('LOG_KEEP_DAYS', '30'));
$forcePhp = in_array('--php', $argv, true);

if (!is_dir($dir) && !mkdir($dir, 0700, true) && !is_dir($dir)) {
    fwrite(STDERR, "Не удалось создать каталог {$dir}\n");
    exit(1);
}
$stamp = gmdate('Ymd-His');
$started = microtime(true);

try {
    $pgDump = $forcePhp ? null : findPgDump();
    $file = $pgDump !== null ? dumpWithPgDump($pgDump, $dir, $stamp) : dumpWithPhp($dir, $stamp);
    $size = filesize($file) ?: 0;
    $removed = prune($dir, $keepDays);
    $logsRemoved = Log::rotate($logDays);
    Log::info('резервная копия готова', [
        'file' => basename($file), 'bytes' => $size, 'method' => $pgDump !== null ? 'pg_dump' : 'php',
        'seconds' => round(microtime(true) - $started, 1), 'pruned' => $removed, 'logs_pruned' => $logsRemoved,
    ]);
    echo 'backup: ' . basename($file) . ' (' . number_format($size / 1024, 0, ',', ' ') . " КБ), удалено старых: {$removed}\n";
} catch (\Throwable $e) {
    Log::exception($e, 'резервная копия не удалась');
    fwrite(STDERR, 'backup: ошибка — ' . $e->getMessage() . "\n");
    exit(1);
}

function findPgDump(): ?string
{
    if (!function_exists('proc_open')) {
        return null;
    }
    foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $p) {
        if ($p !== '' && is_executable($p . '/pg_dump')) {
            return $p . '/pg_dump';
        }
    }
    return null;
}

function dumpWithPgDump(string $bin, string $dir, string $stamp): string
{
    $target = "{$dir}/monostain-{$stamp}.dump";
    $part = $target . '.part';
    $cmd = [$bin, '--format=custom', '--no-owner', '--no-privileges', '--file=' . $part,
        '--host=' . Config::get('DB_HOST', 'localhost'), '--port=' . Config::get('DB_PORT', '5432'),
        '--username=' . Config::get('DB_USER', 'postgres'), Config::get('DB_NAME', 'monostain')];
    // Пароль только через окружение процесса: в командной строке его видно в списке процессов.
    $env = getenv();
    $env['PGPASSWORD'] = Config::get('DB_PASS', '');
    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
    if (!is_resource($proc)) {
        throw new RuntimeException('pg_dump не запустился');
    }
    stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0) {
        @unlink($part);
        throw new RuntimeException('pg_dump завершился с кодом ' . $code . ': ' . trim((string) $err));
    }
    rename($part, $target);
    @chmod($target, 0600);
    return $target;
}

function dumpWithPhp(string $dir, string $stamp): string
{
    $pdo = Database::pdo();
    $target = "{$dir}/monostain-{$stamp}.sql.gz";
    $part = $target . '.part';
    $gz = gzopen($part, 'wb6');
    if ($gz === false) {
        throw new RuntimeException('Не удалось открыть файл копии');
    }
    gzwrite($gz, "-- Моностейн: резервная копия " . gmdate('c') . "\nSET client_encoding = 'UTF8';\nBEGIN;\n");
    // Нежурналируемые и служебные таблицы не нужны: лимиты запросов восстанавливать незачем.
    $tables = $pdo->query("SELECT c.relname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace
        WHERE n.nspname = 'public' AND c.relkind = 'r' AND c.relpersistence = 'p' ORDER BY c.relname")->fetchAll(PDO::FETCH_COLUMN);
    $tables = orderByForeignKeys($pdo, $tables);
    $quoted = array_map(static fn($t): string => '"' . str_replace('"', '""', (string) $t) . '"', $tables);
    if ($quoted !== []) {
        gzwrite($gz, 'TRUNCATE ' . implode(', ', $quoted) . " CASCADE;\n");
    }
    $pdo->exec('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');
    foreach ($quoted as $q) {
        gzwrite($gz, "COPY {$q} FROM stdin;\n");
        $rows = $pdo->pgsqlCopyToArray($q);
        foreach ($rows ?: [] as $line) {
            gzwrite($gz, $line);
        }
        gzwrite($gz, "\\.\n");
    }
    // Счётчики serial/identity, чтобы новые строки не столкнулись с восстановленными.
    $seqs = $pdo->query("SELECT format('SELECT setval(%L, %s, true);', s.schemaname || '.' || s.sequencename, COALESCE(s.last_value, 1))
        FROM pg_sequences s WHERE s.schemaname = 'public' AND s.last_value IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);
    $pdo->exec('COMMIT');
    gzwrite($gz, implode("\n", $seqs) . "\nCOMMIT;\n");
    gzclose($gz);
    rename($part, $target);
    @chmod($target, 0600);
    return $target;
}

/** Родительские таблицы раньше дочерних, чтобы COPY не нарушал внешние ключи. */
function orderByForeignKeys(PDO $pdo, array $tables): array
{
    $deps = array_fill_keys($tables, []);
    $rows = $pdo->query("SELECT c.conrelid::regclass::text AS child, c.confrelid::regclass::text AS parent
        FROM pg_constraint c JOIN pg_namespace n ON n.oid = c.connamespace WHERE c.contype = 'f' AND n.nspname = 'public'")->fetchAll();
    foreach ($rows as $r) {
        $child = trim((string) $r['child'], '"');
        $parent = trim((string) $r['parent'], '"');
        if ($child !== $parent && isset($deps[$child], $deps[$parent])) {
            $deps[$child][] = $parent;
        }
    }
    $out = [];
    $state = [];
    $visit = static function (string $t) use (&$visit, &$deps, &$out, &$state): void {
        if (($state[$t] ?? 0) !== 0) {
            return; // уже добавлена или цикл — тогда порядок внутри цикла не важен
        }
        $state[$t] = 1;
        foreach ($deps[$t] as $p) {
            $visit($p);
        }
        $state[$t] = 2;
        $out[] = $t;
    };
    foreach (array_keys($deps) as $t) {
        $visit($t);
    }
    return $out;
}

function prune(string $dir, int $keepDays): int
{
    $border = time() - $keepDays * 86400;
    $files = array_merge(glob($dir . '/monostain-*.dump') ?: [], glob($dir . '/monostain-*.sql.gz') ?: [], glob($dir . '/*.part') ?: []);
    $n = 0;
    foreach ($files as $f) {
        if (filemtime($f) < $border && @unlink($f)) {
            $n++;
        }
    }
    return $n;
}
