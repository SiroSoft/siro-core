<?php

/**
 * Implementation for scripts/bench-http.php (P0-8).
 *
 * Symbols only — no top-level execution. The entry point (bench-http.php)
 * calls benchServe() under `cli-server` SAPI and benchMain() otherwise.
 */

declare(strict_types=1);

namespace Siro\Benchmark;

use Siro\Core\App;
use Siro\Core\Auth\ApiKey;
use Siro\Core\Database;
use Siro\Core\Router;
use Siro\Core\Middleware\ApiKeyMiddleware;

/**
 * Serve one request: full front-controller path on the repo root, with the
 * database pointed at this run's seeded file DB.
 */
function benchServe(): void
{
    $basePath = dirname(__DIR__);
    require $basePath . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';

    // A stale cached route file would make loadRoutes() skip bench-routes.php.
    $routeCache = $basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR
        . 'framework' . DIRECTORY_SEPARATOR . 'routes.php';
    if (is_file($routeCache)) {
        @unlink($routeCache);
    }

    Router::setMiddlewareAliases(['apikey' => ApiKeyMiddleware::class]);

    $app = new App($basePath);
    $app->boot();

    // Point the (already configured) database at this run's seeded file DB.
    $dbFile = getenv('SIRO_BENCH_DB');
    if (is_string($dbFile) && $dbFile !== '') {
        Database::configure([
            'driver' => 'sqlite',
            'database' => $dbFile,
            'slow_query_threshold' => 500,
        ]);
    }

    $app->loadRoutes(__DIR__ . DIRECTORY_SEPARATOR . 'bench-routes.php');
    $app->run();
}

/** @param array<int, string> $argv */
function benchArg(array $argv, string $name, string $default): string
{
    foreach ($argv as $arg) {
        $prefix = '--' . $name . '=';
        if (str_starts_with($arg, $prefix)) {
            return substr($arg, strlen($prefix));
        }
    }
    return $default;
}

/** @param array<int, string> $argv */
function benchHasFlag(array $argv, string $name): bool
{
    return in_array('--' . $name, $argv, true);
}

function benchFreePort(): int
{
    $socket = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($socket === false) {
        throw new \RuntimeException('Could not pick a free port: ' . $errstr . ' (' . $errno . ')');
    }
    $name = (string) stream_socket_get_name($socket, false);
    fclose($socket);
    $port = (int) substr((string) strrchr($name, ':'), 1);
    if ($port <= 0) {
        throw new \RuntimeException('Could not pick a free port (parsed "' . $name . '").');
    }
    return $port;
}

/** @return array{port: int, pid: int, resource: resource} */
function benchStartServer(string $routerFile, string $dbFile, string $logFile, int $port, string $cwd): array
{
    $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $descriptors = [
        0 => ['file', $null, 'r'],
        1 => ['file', $logFile, 'w'],
        2 => ['file', $logFile, 'w'],
    ];
    $env = [
        'SIRO_BENCH_DB' => $dbFile,
        'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
    ];
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $port, $routerFile],
        $descriptors,
        $pipes,
        $cwd,
        $env
    );
    if (!is_resource($process)) {
        throw new \RuntimeException('Failed to start php -S server.');
    }
    $status = proc_get_status($process);
    return ['port' => $port, 'pid' => (int) ($status['pid'] ?? 0), 'resource' => $process];
}

function benchWaitReady(string $url, float $timeoutSeconds): bool
{
    $deadline = microtime(true) + $timeoutSeconds;
    while (microtime(true) < $deadline) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 2,
            CURLOPT_CONNECTTIMEOUT => 2,
        ]);
        curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($code === 200) {
            return true;
        }
        usleep(200000);
    }
    return false;
}

/**
 * Drive one workload for $durationSeconds at $concurrency in flight.
 *
 * @param array<int, string> $headers list of "Name: value" header lines
 * @return array{count: int, errors: int, statuses: array<int, int>, latencies: array<int, float>, elapsed: float}
 */
function benchRunWorkload(string $url, array $headers, int $durationSeconds, int $concurrency): array
{
    $multi = curl_multi_init();
    /** @var array<int, array{handle: \CurlHandle, started: float}> $inFlight */
    $inFlight = [];
    $latencies = [];
    $statuses = [];
    $errors = 0;
    $count = 0;

    $spawn = function () use ($multi, $url, $headers, &$inFlight): void {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_HTTPHEADER => $headers,
        ]);
        curl_multi_add_handle($multi, $ch);
        $inFlight[spl_object_id($ch)] = ['handle' => $ch, 'started' => microtime(true)];
    };

    for ($i = 0; $i < $concurrency; $i++) {
        $spawn();
    }

    $startedAt = microtime(true);
    $deadline = $startedAt + $durationSeconds;
    do {
        $status = curl_multi_exec($multi, $running);
        if ($status !== CURLM_OK) {
            break;
        }
        while (($info = curl_multi_info_read($multi)) !== false) {
            $handle = $info['handle'];
            $id = spl_object_id($handle);
            $slot = $inFlight[$id] ?? null;
            if ($slot === null) {
                continue;
            }
            unset($inFlight[$id]);
            $code = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $statuses[$code] = ($statuses[$code] ?? 0) + 1;
            $count++;
            if ($code !== 200) {
                $errors++;
            }
            $latencies[] = (microtime(true) - $slot['started']) * 1000.0;
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
            if (microtime(true) < $deadline) {
                $spawn();
            }
        }
        if ($running > 0) {
            curl_multi_select($multi, 0.05);
        }
    } while (microtime(true) < $deadline || $inFlight !== []);

    // Drain anything still in flight after the deadline.
    while ($inFlight !== []) {
        curl_multi_exec($multi, $running);
        while (($info = curl_multi_info_read($multi)) !== false) {
            $handle = $info['handle'];
            $id = spl_object_id($handle);
            $slot = $inFlight[$id] ?? null;
            if ($slot === null) {
                continue;
            }
            unset($inFlight[$id]);
            $code = (int) curl_getinfo($handle, CURLINFO_HTTP_CODE);
            $statuses[$code] = ($statuses[$code] ?? 0) + 1;
            $count++;
            if ($code !== 200) {
                $errors++;
            }
            $latencies[] = (microtime(true) - $slot['started']) * 1000.0;
            curl_multi_remove_handle($multi, $handle);
            curl_close($handle);
        }
        if ($inFlight !== []) {
            curl_multi_select($multi, 0.05);
        }
    }
    curl_multi_close($multi);

    return [
        'count' => $count,
        'errors' => $errors,
        'statuses' => $statuses,
        'latencies' => $latencies,
        'elapsed' => microtime(true) - $startedAt,
    ];
}

/**
 * @param array<int, float> $latencies
 * @return array{count: int, rps: float, avg: float, min: float, max: float, p50: float, p95: float, p99: float}
 */
function benchStats(array $latencies, float $elapsed): array
{
    $sorted = $latencies;
    sort($sorted);
    $n = count($sorted);
    $pick = static function (float $q) use ($sorted, $n): float {
        if ($n === 0) {
            return 0.0;
        }
        return (float) $sorted[min($n - 1, (int) floor($n * $q))];
    };
    return [
        'count' => $n,
        'rps' => $elapsed > 0 ? $n / $elapsed : 0.0,
        'avg' => $n > 0 ? array_sum($sorted) / $n : 0.0,
        'min' => $n > 0 ? (float) $sorted[0] : 0.0,
        'max' => $n > 0 ? (float) $sorted[$n - 1] : 0.0,
        'p50' => $pick(0.50),
        'p95' => $pick(0.95),
        'p99' => $pick(0.99),
    ];
}

function benchRemoveDir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $iterator = new \RecursiveIteratorIterator(
        new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
        \RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $file) {
        /** @var \SplFileInfo $file */
        if ($file->isDir()) {
            @rmdir($file->getPathname());
        } else {
            @unlink($file->getPathname());
        }
    }
    @rmdir($dir);
}

/** @param array<int, string> $argv */
function benchMain(array $argv): int
{
    $repoRoot = dirname(__DIR__);
    $duration = max(1, (int) benchArg($argv, 'duration', '10'));
    $concurrency = max(1, (int) benchArg($argv, 'concurrency', '10'));
    $port = (int) benchArg($argv, 'port', '0');
    $workloadArg = benchArg($argv, 'workloads', 'hello,crud,auth');
    $wanted = array_values(array_filter(array_map(
        static fn (string $w): string => strtolower(trim($w)),
        explode(',', $workloadArg)
    )));
    $known = ['hello', 'crud', 'auth'];
    foreach ($wanted as $w) {
        if (!in_array($w, $known, true)) {
            fwrite(STDERR, "Unknown workload '{$w}' (known: " . implode(', ', $known) . ").\n");
            return 1;
        }
    }
    if ($wanted === []) {
        $wanted = $known;
    }
    $noLog = benchHasFlag($argv, 'no-log');
    $logPath = benchArg($argv, 'log', '');

    if (!extension_loaded('curl')) {
        fwrite(STDERR, "ext-curl is required for the bench client.\n");
        return 1;
    }

    $loadStart = sys_getloadavg();
    $loadStartStr = is_array($loadStart) ? implode(', ', array_map(
        static fn (float $v): string => number_format($v, 2),
        array_slice($loadStart, 0, 3)
    )) : 'n/a';

    // --- Seed: file SQLite DB with 12 products + 1 partner-plan API key. ---
    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-bench-' . getmypid();
    if (!mkdir($tmpDir, 0777, true) && !is_dir($tmpDir)) {
        fwrite(STDERR, "Could not create temp dir {$tmpDir}.\n");
        return 1;
    }
    $dbFile = $tmpDir . DIRECTORY_SEPARATOR . 'bench.sqlite';
    $serverLog = $tmpDir . DIRECTORY_SEPARATOR . 'server.log';
    require $repoRoot . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
    Database::purgeAll();
    Database::configure([
        'driver' => 'sqlite',
        'database' => $dbFile,
        'slow_query_threshold' => 500,
    ]);
    Database::execute(
        'CREATE TABLE bench_products (id INTEGER PRIMARY KEY AUTOINCREMENT, name VARCHAR(255) NOT NULL, '
        . 'price INTEGER NOT NULL, created_at INTEGER NOT NULL)'
    );
    $now = time();
    for ($i = 1; $i <= 12; $i++) {
        Database::execute(
            'INSERT INTO bench_products (name, price, created_at) VALUES (?, ?, ?)',
            ['Product ' . $i, $i * 100, $now]
        );
    }
    ApiKey::createTable();
    $apiKey = ApiKey::create('Bench', 'read', 1, 0, 'partner');
    $token = $apiKey['token'];

    // --- Serve. ---
    if ($port <= 0) {
        $port = benchFreePort();
    }
    echo "Siro HTTP bench — php " . PHP_VERSION . " | server: php -S (single-threaded) 127.0.0.1:{$port}\n";
    echo "Duration: {$duration}s per workload | concurrency: {$concurrency} | load avg at start: {$loadStartStr}\n";
    echo "Workloads: " . implode(', ', $wanted) . "\n\n";

    $routerFile = __DIR__ . DIRECTORY_SEPARATOR . 'bench-http.php';
    $server = benchStartServer($routerFile, $dbFile, $serverLog, $port, $repoRoot);
    $baseUrl = 'http://127.0.0.1:' . $port;
    if (!benchWaitReady($baseUrl . '/bench/hello', 15.0)) {
        fwrite(STDERR, "Server did not become ready on {$baseUrl} (see {$serverLog}).\n");
        proc_terminate($server['resource']);
        proc_close($server['resource']);
        return 1;
    }

    // Warmup (not measured): prime opcache + the seeded DB connection path.
    benchRunWorkload($baseUrl . '/bench/hello', [], 1, 1);

    $paths = [
        'hello' => '/bench/hello',
        'crud' => '/bench/products',
        'auth' => '/bench/me',
    ];
    $results = [];
    $failed = false;
    foreach ($wanted as $workload) {
        $headers = $workload === 'auth' ? ['X-Api-Key: ' . $token] : [];
        $run = benchRunWorkload($baseUrl . $paths[$workload], $headers, $duration, $concurrency);
        $stats = benchStats($run['latencies'], $run['elapsed']);
        $results[$workload] = array_merge($stats, [
            'errors' => $run['errors'],
            'statuses' => $run['statuses'],
            'latencies' => $run['latencies'],
        ]);
        if ($run['errors'] > 0) {
            $failed = true;
        }
        printf(
            "%-6s %6.1f req/s | n=%d errors=%d | avg %7.2f ms | p50 %7.2f | p95 %7.2f | p99 %7.2f\n",
            $workload,
            $stats['rps'],
            $stats['count'],
            $run['errors'],
            $stats['avg'],
            $stats['p50'],
            $stats['p95'],
            $stats['p99']
        );
    }

    proc_terminate($server['resource']);
    proc_close($server['resource']);

    $loadEnd = sys_getloadavg();
    $loadEndStr = is_array($loadEnd) ? implode(', ', array_map(
        static fn (float $v): string => number_format($v, 2),
        array_slice($loadEnd, 0, 3)
    )) : 'n/a';
    echo "\nLoad avg at end: {$loadEndStr}\n";
    echo "Caveat: php -S is single-threaded — req/s here is ~1/service time and\n";
    echo "p50 latency is inflated by queueing. Compare runs on the same machine;\n";
    echo "do not quote these numbers as production capacity.\n";
    $franken = trim((string) shell_exec('which frankenphp 2>/dev/null'));
    $rr = trim((string) shell_exec('which roadrunner 2>/dev/null'));
    echo 'FrankenPHP: ' . ($franken !== '' ? $franken : 'not available on this machine') . "\n";
    echo 'RoadRunner: ' . ($rr !== '' ? $rr : 'not available on this machine') . "\n";

    // --- Raw log. ---
    if (!$noLog) {
        $gitCmd = 'git -C ' . escapeshellarg($repoRoot) . ' rev-parse --short HEAD 2>/dev/null';
        $gitHead = trim((string) shell_exec($gitCmd));
        $log = [
            'tool' => 'scripts/bench-http.php',
            'date' => date('c'),
            'php' => PHP_VERSION,
            'server' => 'php -S (single-threaded)',
            'host' => '127.0.0.1:' . $port,
            'git_head' => $gitHead !== '' ? $gitHead : null,
            'duration_seconds' => $duration,
            'concurrency' => $concurrency,
            'load_avg_start' => $loadStartStr,
            'load_avg_end' => $loadEndStr,
            'opcache_enabled' => ini_get('opcache.enable_cli') === '1',
            'workloads' => [],
        ];
        foreach ($results as $w => $row) {
            /** @var array<int, float> $latencies */
            $latencies = $row['latencies'];
            unset($row['latencies']);
            $row['latencies_ms'] = $latencies;
            $log['workloads'][$w] = $row;
        }
        $logDir = $logPath !== ''
            ? dirname($logPath)
            : $repoRoot . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'bench-logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0777, true);
        }
        $logFile = $logPath !== '' ? $logPath : $logDir . DIRECTORY_SEPARATOR . 'bench-' . date('Ymd-His') . '.json';
        $encoded = json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || file_put_contents($logFile, $encoded . "\n") === false) {
            fwrite(STDERR, "Warning: could not write bench log to {$logFile}.\n");
        } else {
            echo "Raw log: {$logFile}\n";
        }
    }

    if (!benchHasFlag($argv, 'keep-tmp')) {
        benchRemoveDir($tmpDir);
    } else {
        echo "Temp dir kept: {$tmpDir}\n";
    }

    return $failed ? 1 : 0;
}
