<?php

/**
 * Small-hosting bench: sustained mixed workload under a 1-CPU budget.
 *
 * Each target app runs under `php -S` pinned to ONE cpu via taskset(1)
 * (when available) with a configurable worker count
 * (PHP_CLI_SERVER_WORKERS, forked workers — the closest local analogue of
 * a php-fpm pool). There is no cgroup/docker cap on every host, so RAM is
 * not hard-capped: peak RSS of the whole server process tree is sampled
 * every 200 ms and reported against the 512 MiB budget — a configuration
 * whose peak RSS exceeds the budget is reported as not fitting, which is
 * the tuning question a 512 MB host actually asks. Pin the driver itself
 * to a different CPU (`taskset -c 1 php scripts/bench-small-host.php ...`)
 * so the client does not steal the server's core.
 *
 * Mixed workload (locked ratio, deterministic 10-request pattern):
 *   60% GET  /bench/products  (CRUD list, 20 rows from SQLite)
 *   30% GET  /bench/me        (Bearer token -> SHA-256 lookup in SQLite)
 *   10% POST /bench/login     (bcrypt password_verify, cost 10)
 * Route code for SiroPHP/Laravel/Slim: BENCHMARK.md, "Small-hosting bench".
 *
 *   taskset -c 1 php scripts/bench-small-host.php \
 *       --target=siro|/path/siro-app/public|/path/siro-app/public/index.php \
 *       --target=laravel|... --target=slim|... \
 *       --workers=4 --duration=60 --rounds=2 --concurrency=20 \
 *       --server-cpu=0 --memory-limit=128M --token=bench-token \
 *       [--env=KEY=VALUE ...] [--log=path|--no-log]
 *   composer bench:small-host -- --target=...
 *
 * Reports per target: sustained req/s (median of rounds), p50/p95 overall
 * and per workload class, errors, peak RSS, host load before/after.
 * On a shared/noisy host only ordering + ratios are meaningful.
 *
 * Exit code: 0 when every request returned 200, 1 otherwise.
 */

declare(strict_types=1);

/** @param array<int, string> $argv */
function smallArg(array $argv, string $name, string $default): string
{
    foreach ($argv as $arg) {
        if (str_starts_with($arg, '--' . $name . '=')) {
            return substr($arg, strlen($name) + 3);
        }
    }
    return $default;
}

/** @param array<int, string> $argv */
function smallFlag(array $argv, string $name): bool
{
    return in_array('--' . $name, $argv, true);
}

/**
 * @param array<int, string> $argv
 * @return array<int, array{name: string, docroot: string, router: string}>
 */
function smallTargets(array $argv): array
{
    $targets = [];
    foreach ($argv as $arg) {
        if (!str_starts_with($arg, '--target=')) {
            continue;
        }
        $parts = explode('|', substr($arg, strlen('--target=')), 3);
        if (count($parts) !== 3) {
            throw new InvalidArgumentException("Malformed --target '{$arg}' (name|docroot|router).");
        }
        $targets[] = ['name' => $parts[0], 'docroot' => $parts[1], 'router' => $parts[2]];
    }
    return $targets;
}

/**
 * @param array<int, string> $argv
 * @return array<string, string>
 */
function smallEnv(array $argv): array
{
    $env = [];
    foreach ($argv as $arg) {
        if (!str_starts_with($arg, '--env=')) {
            continue;
        }
        $pair = substr($arg, strlen('--env='));
        $eq = strpos($pair, '=');
        if ($eq !== false && $eq > 0) {
            $env[substr($pair, 0, $eq)] = substr($pair, $eq + 1);
        }
    }
    return $env;
}

/** Sum RSS (bytes) of pid + all descendants, from /proc. */
function smallTreeRss(int $rootPid): int
{
    $children = [];
    foreach (glob('/proc/[0-9]*/stat') ?: [] as $statFile) {
        $stat = @file_get_contents($statFile);
        if ($stat === false) {
            continue;
        }
        // comm may contain spaces/parens; fields after last ')' are state, ppid, ...
        $close = strrpos($stat, ')');
        if ($close === false) {
            continue;
        }
        $rest = explode(' ', trim(substr($stat, $close + 1)));
        $pid = (int) basename(dirname($statFile));
        $ppid = (int) ($rest[1] ?? 0);
        $children[$ppid][] = $pid;
    }
    $total = 0;
    $stack = [$rootPid];
    $seen = [];
    while ($stack !== []) {
        $pid = array_pop($stack);
        if (isset($seen[$pid])) {
            continue;
        }
        $seen[$pid] = true;
        $status = @file_get_contents("/proc/{$pid}/status");
        if ($status !== false && preg_match('/^VmRSS:\s+(\d+)\s+kB/m', $status, $m) === 1) {
            $total += (int) $m[1] * 1024;
        }
        foreach ($children[$pid] ?? [] as $child) {
            $stack[] = $child;
        }
    }
    return $total;
}

/**
 * Percentile (nearest-rank) of a non-empty list, ms values.
 *
 * @param array<int, float> $values
 */
function smallPercentile(array $values, float $p): float
{
    if ($values === []) {
        return 0.0;
    }
    $sorted = $values;
    sort($sorted);
    $idx = (int) ceil($p / 100.0 * count($sorted)) - 1;
    return (float) $sorted[max(0, min($idx, count($sorted) - 1))];
}

/**
 * Drive the mixed workload for $duration seconds at $concurrency.
 *
 * @return array<string, mixed>
 */
function smallDrive(string $baseUrl, string $token, int $duration, int $concurrency, int $serverPid): array
{
    // Locked ratio pattern: 6 crud / 3 me / 1 login per 10 requests.
    $pattern = ['crud', 'crud', 'me', 'crud', 'crud', 'me', 'crud', 'login', 'crud', 'me'];
    $specs = [
        'crud' => ['GET', '/bench/products', []],
        'me' => ['GET', '/bench/me', ['Authorization: Bearer ' . $token]],
        'login' => ['POST', '/bench/login', ['Content-Type: application/json']],
    ];
    $latencies = ['crud' => [], 'me' => [], 'login' => [], 'all' => []];
    $errors = 0;
    $statuses = [];
    $seq = 0;
    $peakRss = 0;
    $lastSample = 0.0;

    $mh = curl_multi_init();
    /** @var array<int, array{ch: CurlHandle, class: string}> $inflight */
    $inflight = [];
    $start = microtime(true);
    $deadline = $start + $duration;

    $spawn = static function () use (&$seq, $pattern, $specs, $baseUrl, $mh, &$inflight): void {
        $class = $pattern[$seq % count($pattern)];
        $seq++;
        [$method, $path, $headers] = $specs[$class];
        $ch = curl_init($baseUrl . $path);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_TIMEOUT => 30,
        ]);
        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            curl_setopt($ch, CURLOPT_POSTFIELDS, '{"email":"bench@example.com","password":"bench-password"}');
        }
        curl_multi_add_handle($mh, $ch);
        $inflight[(int) $ch] = ['ch' => $ch, 'class' => $class];
    };

    for ($i = 0; $i < $concurrency; $i++) {
        $spawn();
    }
    while (microtime(true) < $deadline || $inflight !== []) {
        $running = 0;
        curl_multi_exec($mh, $running);
        while ($info = curl_multi_info_read($mh)) {
            $ch = $info['handle'];
            $meta = $inflight[(int) $ch] ?? null;
            unset($inflight[(int) $ch]);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $ms = (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME) * 1000.0;
            $statuses[$code] = ($statuses[$code] ?? 0) + 1;
            if ($code !== 200 || $info['result'] !== CURLE_OK) {
                $errors++;
            }
            if ($meta !== null) {
                $latencies[$meta['class']][] = $ms;
                $latencies['all'][] = $ms;
            }
            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
            if (microtime(true) < $deadline) {
                $spawn();
            }
        }
        $now = microtime(true);
        if ($now - $lastSample >= 0.2) {
            $lastSample = $now;
            $peakRss = max($peakRss, smallTreeRss($serverPid));
        }
        if ($inflight !== []) {
            curl_multi_select($mh, 0.05);
        }
    }
    curl_multi_close($mh);
    $elapsed = microtime(true) - $start;
    $peakRss = max($peakRss, smallTreeRss($serverPid));

    $perClass = [];
    foreach (['crud', 'me', 'login', 'all'] as $class) {
        $perClass[$class] = [
            'count' => count($latencies[$class]),
            'p50_ms' => round(smallPercentile($latencies[$class], 50.0), 2),
            'p95_ms' => round(smallPercentile($latencies[$class], 95.0), 2),
        ];
    }
    return [
        'elapsed_seconds' => round($elapsed, 2),
        'requests' => count($latencies['all']),
        'req_per_second' => round(count($latencies['all']) / $elapsed, 2),
        'errors' => $errors,
        'statuses' => $statuses,
        'peak_rss_bytes' => $peakRss,
        'per_class' => $perClass,
    ];
}

/** @param array<int, string> $argv */
function smallMain(array $argv): int
{
    if (!extension_loaded('curl')) {
        fwrite(STDERR, "ext-curl is required.\n");
        return 1;
    }
    try {
        $targets = smallTargets($argv);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        return 1;
    }
    if ($targets === []) {
        fwrite(STDERR, "Need at least one --target=name|docroot|router.\n");
        return 1;
    }
    $workers = max(1, (int) smallArg($argv, 'workers', '4'));
    $duration = max(5, (int) smallArg($argv, 'duration', '60'));
    $rounds = max(1, (int) smallArg($argv, 'rounds', '2'));
    $concurrency = max(1, (int) smallArg($argv, 'concurrency', '20'));
    $serverCpu = smallArg($argv, 'server-cpu', '0');
    $memoryLimit = smallArg($argv, 'memory-limit', '128M');
    $token = smallArg($argv, 'token', 'bench-token');
    $extraEnv = smallEnv($argv);
    $hasTaskset = trim((string) shell_exec('command -v taskset')) !== '';

    echo 'Small-hosting bench — PHP ' . PHP_VERSION
        . " | server cpu pin: " . ($hasTaskset ? "taskset -c {$serverCpu}" : 'none (taskset missing)')
        . " | workers: {$workers} | memory_limit/worker: {$memoryLimit}\n";
    echo "Mixed workload: 60% crud / 30% me / 10% login(bcrypt cost 10)"
        . " | {$rounds} rounds x {$duration}s | concurrency {$concurrency}\n";
    echo 'Load avg start: ' . implode(' ', array_map(
        static fn ($v): string => number_format((float) $v, 2), sys_getloadavg() ?: [])) . "\n\n";

    $results = [];
    $failed = false;
    for ($round = 1; $round <= $rounds; $round++) {
        $offset = ($round - 1) % count($targets);
        $order = array_merge(array_slice($targets, $offset), array_slice($targets, 0, $offset));
        foreach ($order as $target) {
            $sock = stream_socket_server('tcp://127.0.0.1:0');
            $name = stream_socket_get_name($sock, false);
            fclose($sock);
            $port = (int) substr((string) $name, strrpos((string) $name, ':') + 1);
            $serverLog = sys_get_temp_dir() . '/siro-small-host-' . $target['name'] . '-r' . $round . '.log';
            $cmd = [];
            if ($hasTaskset) {
                $cmd = ['taskset', '-c', $serverCpu];
            }
            $cmd = array_merge($cmd, [
                PHP_BINARY,
                '-d', 'opcache.enable=1',
                '-d', 'opcache.enable_cli=1',
                '-d', 'opcache.memory_consumption=64',
                '-d', 'memory_limit=' . $memoryLimit,
                '-d', 'pcov.enabled=0',
                '-d', 'xdebug.mode=off',
                '-S', '127.0.0.1:' . $port,
                '-t', $target['docroot'],
                $target['router'],
            ]);
            $env = array_filter(array_merge($_SERVER, [
                'PHP_CLI_SERVER_WORKERS' => (string) $workers,
            ], $extraEnv), static fn ($v): bool => is_string($v));
            $descriptors = [0 => ['file', '/dev/null', 'r'],
                1 => ['file', $serverLog, 'w'], 2 => ['file', $serverLog, 'w']];
            $pipes = [];
            $loadBefore = sys_getloadavg()[0] ?? null;
            $process = proc_open($cmd, $descriptors, $pipes, dirname($target['docroot']), $env);
            if (!is_resource($process)) {
                fwrite(STDERR, "Target {$target['name']}: server start failed\n");
                $failed = true;
                continue;
            }
            $pid = proc_get_status($process)['pid'];
            $baseUrl = 'http://127.0.0.1:' . $port;
            try {
                $ready = false;
                $deadline = microtime(true) + 20.0;
                while (microtime(true) < $deadline) {
                    $r = @file_get_contents($baseUrl . '/bench/products');
                    if ($r !== false) {
                        $ready = true;
                        break;
                    }
                    usleep(200_000);
                }
                if (!$ready) {
                    fwrite(STDERR, "Target {$target['name']} not ready (log {$serverLog})\n");
                    $failed = true;
                    continue;
                }
                // Warmup 3s, not measured.
                smallDrive($baseUrl, $token, 3, $concurrency, $pid);
                $run = smallDrive($baseUrl, $token, $duration, $concurrency, $pid);
                $run['round'] = $round;
                $run['load_before'] = $loadBefore;
                $run['load_after'] = sys_getloadavg()[0] ?? null;
                $results[$target['name']][] = $run;
                if ($run['errors'] > 0) {
                    $failed = true;
                }
                printf("r%d %-12s %7.2f req/s | n=%d errors=%d | p50 %.1f ms p95 %.1f ms"
                    . " | login p95 %.0f ms | peak RSS %.1f MiB | load %.2f->%.2f\n",
                    $round, $target['name'], $run['req_per_second'], $run['requests'], $run['errors'],
                    $run['per_class']['all']['p50_ms'], $run['per_class']['all']['p95_ms'],
                    $run['per_class']['login']['p95_ms'], $run['peak_rss_bytes'] / 1048576,
                    $loadBefore ?? -1.0, $run['load_after'] ?? -1.0);
            } finally {
                // Kill worker children too: php -S forks PHP_CLI_SERVER_WORKERS.
                shell_exec('pkill -TERM -P ' . (int) $pid . ' 2>/dev/null');
                proc_terminate($process);
                proc_close($process);
            }
        }
    }

    echo "\nSummary (median req/s of {$rounds} rounds; peak RSS = max over rounds):\n";
    $summary = [];
    foreach ($targets as $target) {
        $rows = $results[$target['name']] ?? [];
        if ($rows === []) {
            continue;
        }
        $rps = array_map(static fn (array $r): float => (float) $r['req_per_second'], $rows);
        sort($rps);
        $median = $rps[intdiv(count($rps), 2)] ?? $rps[0];
        if (count($rps) % 2 === 0 && count($rps) >= 2) {
            $median = ($rps[count($rps) / 2 - 1] + $rps[count($rps) / 2]) / 2.0;
        }
        $peak = max(array_map(static fn (array $r): int => (int) $r['peak_rss_bytes'], $rows));
        $summary[$target['name']] = [
            'median_req_per_second' => round($median, 2),
            'peak_rss_bytes' => $peak,
            'fits_512mb' => $peak <= 512 * 1048576,
            'rounds' => count($rows),
        ];
        printf("%-12s median %7.2f req/s | peak RSS %.1f MiB | fits 512MiB: %s\n",
            $target['name'], $median, $peak / 1048576, $peak <= 512 * 1048576 ? 'yes' : 'NO');
    }
    echo "\nCaveat: 1 CPU via taskset pin, RAM measured not cgroup-capped; php -S workers\n";
    echo "approximate a php-fpm pool. On a shared host, ordering/ratios are the signal.\n";

    if (!smallFlag($argv, 'no-log')) {
        $logPath = smallArg($argv, 'log', '');
        $logFile = $logPath !== '' ? $logPath
            : dirname(__DIR__) . '/docs/bench-logs/small-host-' . date('Ymd-His') . '.json';
        if (!is_dir(dirname($logFile))) {
            mkdir(dirname($logFile), 0777, true);
        }
        $log = [
            'tool' => 'scripts/bench-small-host.php',
            'date' => date('c'),
            'php' => PHP_VERSION,
            'os' => PHP_OS_FAMILY . ' ' . php_uname('r'),
            'method' => 'php -S pinned to 1 CPU via taskset (when available), '
                . 'PHP_CLI_SERVER_WORKERS workers, OPcache on (64MiB), memory_limit per worker; '
                . 'RAM peak = sampled RSS of server process tree (not cgroup-capped); '
                . 'mixed workload 60% crud / 30% auth-me / 10% login bcrypt cost 10, '
                . 'deterministic pattern, 3s warmup per target-round',
            'workers' => $workers,
            'duration_seconds' => $duration,
            'rounds' => $rounds,
            'concurrency' => $concurrency,
            'server_cpu_pin' => $hasTaskset ? $serverCpu : null,
            'memory_limit_per_worker' => $memoryLimit,
            'targets' => array_map(static fn (array $t): array =>
                ['name' => $t['name'], 'docroot' => $t['docroot']], $targets),
            'results' => $results,
            'summary' => $summary,
        ];
        file_put_contents($logFile, json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
        echo "Raw log: {$logFile}\n";
    }
    return $failed ? 1 : 0;
}

exit(smallMain($argv));
