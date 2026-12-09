<?php

/**
 * Implementation for scripts/bench-compare.php (cross-framework HTTP bench).
 *
 * Symbols only — no top-level execution. Reuses the curl_multi driver and
 * stats helpers from bench-http-lib.php (same namespace) so the Siro-only
 * suite and the comparison suite measure with identical client code.
 *
 * Endpoint contract every target app must implement (see BENCHMARK.md,
 * "Cross-framework HTTP comparison", for copy-paste route code):
 *   GET /bench/hello    -> 200 JSON, no DB, no auth
 *   GET /bench/products -> 200 JSON, list of 20 rows read from SQLite
 *   GET /bench/me       -> 200 JSON when the auth header carries the token
 */

declare(strict_types=1);

namespace Siro\Benchmark;

require_once __DIR__ . DIRECTORY_SEPARATOR . 'bench-http-lib.php';

/**
 * Parse `--target=name|docroot|router` options.
 *
 * @param array<int, string> $argv
 * @return array<int, array{name: string, docroot: string, router: string}>
 */
function benchCompareTargets(array $argv): array
{
    $targets = [];
    foreach ($argv as $arg) {
        if (!str_starts_with($arg, '--target=')) {
            continue;
        }
        $parts = explode('|', substr($arg, strlen('--target=')), 3);
        if (count($parts) !== 3 || $parts[0] === '' || $parts[1] === '' || $parts[2] === '') {
            throw new \InvalidArgumentException(
                "Malformed --target '{$arg}' (expected --target=name|docroot|router)."
            );
        }
        $targets[] = ['name' => $parts[0], 'docroot' => $parts[1], 'router' => $parts[2]];
    }
    return $targets;
}

/**
 * Parse repeatable `--env=KEY=VALUE` options.
 *
 * @param array<int, string> $argv
 * @return array<string, string>
 */
function benchCompareEnv(array $argv): array
{
    $env = [];
    foreach ($argv as $arg) {
        if (!str_starts_with($arg, '--env=')) {
            continue;
        }
        $pair = substr($arg, strlen('--env='));
        $eq = strpos($pair, '=');
        if ($eq === false || $eq === 0) {
            throw new \InvalidArgumentException("Malformed --env '{$arg}' (expected --env=KEY=VALUE).");
        }
        $env[substr($pair, 0, $eq)] = substr($pair, $eq + 1);
    }
    return $env;
}

/**
 * Start one target's php -S server with identical flags for every target.
 *
 * @param array{name: string, docroot: string, router: string} $target
 * @param array<string, string> $extraEnv
 * @return array{port: int, pid: int, resource: resource}
 */
function benchCompareStartServer(array $target, string $phpBinary, array $extraEnv, string $logFile): array
{
    $port = benchFreePort();
    $null = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    $descriptors = [
        0 => ['file', $null, 'r'],
        1 => ['file', $logFile, 'w'],
        2 => ['file', $logFile, 'w'],
    ];
    $env = array_merge(
        [
            'PATH' => (string) (getenv('PATH') ?: '/usr/bin:/bin'),
            // Single-threaded on purpose: identical for every target, and the
            // caveat is printed with the results. Multi-worker php -S would
            // measure worker count as much as framework cost.
            'PHP_CLI_SERVER_WORKERS' => '1',
        ],
        $extraEnv
    );
    $pipes = [];
    $process = proc_open(
        [
            $phpBinary,
            '-d', 'opcache.enable=1',
            '-d', 'opcache.enable_cli=1',
            '-d', 'pcov.enabled=0',
            '-d', 'xdebug.mode=off',
            '-S', '127.0.0.1:' . $port,
            '-t', $target['docroot'],
            $target['router'],
        ],
        $descriptors,
        $pipes,
        dirname($target['docroot']),
        $env
    );
    if (!is_resource($process)) {
        throw new \RuntimeException("Failed to start php -S for target '{$target['name']}'.");
    }
    $status = proc_get_status($process);
    return ['port' => $port, 'pid' => $status['pid'], 'resource' => $process];
}

/** 1-minute load average, or null when the platform does not report it. */
function benchCompareLoad1(): ?float
{
    $load = sys_getloadavg();
    return is_array($load) ? (float) $load[0] : null;
}

/**
 * Median of a non-empty list.
 *
 * @param array<int, float> $values
 */
function benchCompareMedian(array $values): float
{
    $sorted = $values;
    sort($sorted);
    $n = count($sorted);
    if ($n === 0) {
        return 0.0;
    }
    $mid = intdiv($n, 2);
    return $n % 2 === 1 ? (float) $sorted[$mid] : ((float) $sorted[$mid - 1] + (float) $sorted[$mid]) / 2.0;
}

/**
 * Coefficient of variation in percent (population stdev / mean * 100).
 * This is the stability signal: a median with CV above ~15% on a shared
 * host is a band, not a publishable point estimate.
 *
 * @param array<int, float> $values
 */
function benchCompareCv(array $values): float
{
    $n = count($values);
    if ($n < 2) {
        return 0.0;
    }
    $mean = array_sum($values) / $n;
    if ($mean <= 0.0) {
        return 0.0;
    }
    $variance = 0.0;
    foreach ($values as $value) {
        $variance += ($value - $mean) ** 2;
    }
    return sqrt($variance / $n) / $mean * 100.0;
}

/** @param array<int, string> $argv */
function benchCompareMain(array $argv): int
{
    if (!extension_loaded('curl')) {
        fwrite(STDERR, "ext-curl is required for the bench client.\n");
        return 1;
    }

    try {
        $targets = benchCompareTargets($argv);
        $extraEnv = benchCompareEnv($argv);
    } catch (\InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        return 1;
    }
    if (count($targets) < 2) {
        fwrite(STDERR, "Need at least two --target=name|docroot|router options to compare.\n");
        return 1;
    }
    foreach ($targets as $target) {
        if (!is_dir($target['docroot']) || !is_file($target['router'])) {
            fwrite(STDERR, "Target '{$target['name']}': docroot or router not found "
                . "({$target['docroot']} / {$target['router']}).\n");
            return 1;
        }
    }

    $rounds = max(1, (int) benchArg($argv, 'rounds', '3'));
    $duration = max(1, (int) benchArg($argv, 'duration', '10'));
    $concurrency = max(1, (int) benchArg($argv, 'concurrency', '10'));
    $token = benchArg($argv, 'token', 'bench-token');
    $authHeader = benchArg($argv, 'auth-header', 'Authorization');
    $authPrefix = benchArg($argv, 'auth-prefix', 'Bearer');
    $phpBinary = benchArg($argv, 'php', PHP_BINARY);
    $maxLoad = (float) benchArg($argv, 'max-load', '0');
    $strictLoad = benchHasFlag($argv, 'strict-load');
    $noLog = benchHasFlag($argv, 'no-log');
    $logPath = benchArg($argv, 'log', '');

    $known = ['hello' => '/bench/hello', 'crud' => '/bench/products', 'auth' => '/bench/me'];
    $wanted = array_values(array_filter(array_map(
        static fn (string $w): string => strtolower(trim($w)),
        explode(',', benchArg($argv, 'workloads', 'hello,crud,auth'))
    )));
    foreach ($wanted as $w) {
        if (!isset($known[$w])) {
            fwrite(STDERR, "Unknown workload '{$w}' (known: " . implode(', ', array_keys($known)) . ").\n");
            return 1;
        }
    }
    if ($wanted === []) {
        $wanted = array_keys($known);
    }

    $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-bench-compare-' . getmypid();
    if (!mkdir($tmpDir, 0777, true) && !is_dir($tmpDir)) {
        fwrite(STDERR, "Could not create temp dir {$tmpDir}.\n");
        return 1;
    }

    echo 'Cross-framework HTTP bench — php ' . PHP_VERSION
        . ' | server: php -S (single-threaded, OPcache on) per target, one at a time' . "\n";
    echo "Rounds: {$rounds} (target order rotates each round) | duration: {$duration}s/workload"
        . " | concurrency: {$concurrency}\n";
    echo 'Targets: ' . implode(', ', array_column($targets, 'name'))
        . ' | workloads: ' . implode(', ', $wanted) . "\n\n";

    /** @var array<string, array<string, array<int, array{rps: float, p50: float, p95: float}>>> $results */
    $results = [];
    $failed = false;
    $aborted = false;

    for ($round = 1; $round <= $rounds && !$aborted; $round++) {
        // Rotate the starting target each round so slow drift in host load
        // does not systematically favour whichever framework runs first.
        $offset = ($round - 1) % count($targets);
        $order = array_merge(array_slice($targets, $offset), array_slice($targets, 0, $offset));

        foreach ($order as $target) {
            $loadBefore = benchCompareLoad1();
            if ($maxLoad > 0.0 && $loadBefore !== null && $loadBefore > $maxLoad) {
                $msg = sprintf(
                    "Load avg %.2f exceeds --max-load=%.2f before %s round %d.",
                    $loadBefore,
                    $maxLoad,
                    $target['name'],
                    $round
                );
                if ($strictLoad) {
                    fwrite(STDERR, $msg . " Aborting (--strict-load): numbers would not be trustworthy.\n");
                    $aborted = true;
                    $failed = true;
                    break;
                }
                echo "WARNING: {$msg} Measuring anyway; treat results as a band.\n";
            }

            $serverLog = $tmpDir . DIRECTORY_SEPARATOR . $target['name'] . '-r' . $round . '.log';
            $server = benchCompareStartServer($target, $phpBinary, $extraEnv, $serverLog);
            $baseUrl = 'http://127.0.0.1:' . $server['port'];
            try {
                if (!benchWaitReady($baseUrl . '/bench/hello', 20.0)) {
                    fwrite(STDERR, "Target '{$target['name']}' did not become ready (see {$serverLog}).\n");
                    $failed = true;
                    continue;
                }
                // Warmup (not measured): prime OPcache + DB path per workload.
                foreach ($wanted as $workload) {
                    $headers = $workload === 'auth'
                        ? [$authHeader . ': ' . trim($authPrefix . ' ' . $token)]
                        : [];
                    benchRunWorkload($baseUrl . $known[$workload], $headers, 1, 2);
                }
                foreach ($wanted as $workload) {
                    $headers = $workload === 'auth'
                        ? [$authHeader . ': ' . trim($authPrefix . ' ' . $token)]
                        : [];
                    $run = benchRunWorkload($baseUrl . $known[$workload], $headers, $duration, $concurrency);
                    $stats = benchStats($run['latencies'], $run['elapsed']);
                    $row = array_merge($stats, [
                        'round' => $round,
                        'errors' => $run['errors'],
                        'statuses' => $run['statuses'],
                        'load_before' => $loadBefore,
                        'load_after' => benchCompareLoad1(),
                    ]);
                    $results[$target['name']][$workload][] = $row;
                    if ($run['errors'] > 0) {
                        $failed = true;
                    }
                    printf(
                        "r%d %-10s %-6s %8.1f req/s | n=%d errors=%d | p50 %7.2f ms | p95 %7.2f | load %.2f\n",
                        $round,
                        $target['name'],
                        $workload,
                        $stats['rps'],
                        $stats['count'],
                        $run['errors'],
                        $stats['p50'],
                        $stats['p95'],
                        $loadBefore ?? -1.0
                    );
                }
            } finally {
                proc_terminate($server['resource']);
                proc_close($server['resource']);
            }
        }
    }

    // --- Summary: median of rounds + stability (CV). ---
    echo "\nSummary (median of {$rounds} rounds; CV = round-to-round variation of req/s):\n";
    $summary = [];
    foreach ($targets as $target) {
        foreach ($wanted as $workload) {
            $rows = $results[$target['name']][$workload] ?? [];
            if ($rows === []) {
                continue;
            }
            $rps = array_map(static fn (array $r): float => (float) $r['rps'], $rows);
            $p50 = array_map(static fn (array $r): float => (float) $r['p50'], $rows);
            $p95 = array_map(static fn (array $r): float => (float) $r['p95'], $rows);
            $entry = [
                'median_rps' => benchCompareMedian($rps),
                'min_rps' => min($rps),
                'max_rps' => max($rps),
                'cv_percent' => benchCompareCv($rps),
                'median_p50_ms' => benchCompareMedian($p50),
                'median_p95_ms' => benchCompareMedian($p95),
                'rounds' => count($rows),
            ];
            $summary[$target['name']][$workload] = $entry;
            printf(
                "%-10s %-6s median %8.1f req/s | range %.1f-%.1f | CV %5.1f%% | p50 %7.2f ms | p95 %7.2f ms\n",
                $target['name'],
                $workload,
                $entry['median_rps'],
                $entry['min_rps'],
                $entry['max_rps'],
                $entry['cv_percent'],
                $entry['median_p50_ms'],
                $entry['median_p95_ms']
            );
        }
    }
    echo "\nCaveat: php -S is single-threaded — req/s here is ~1/service time and p50 latency\n";
    echo "is inflated by queueing at concurrency {$concurrency}. Ratios between targets on the\n";
    echo "same host are the signal; absolute numbers are not production capacity. A median\n";
    echo "with CV above ~15% is a band, not a publishable point estimate.\n";

    if (!$noLog) {
        $repoRoot = dirname(__DIR__);
        $log = [
            'tool' => 'scripts/bench-compare.php',
            'date' => date('c'),
            'php' => PHP_VERSION,
            'php_binary' => $phpBinary,
            'os' => PHP_OS_FAMILY . ' ' . php_uname('r'),
            'server' => 'php -S (single-threaded, PHP_CLI_SERVER_WORKERS=1, OPcache on, pcov/xdebug off)',
            'rounds' => $rounds,
            'duration_seconds' => $duration,
            'concurrency' => $concurrency,
            'workloads' => $wanted,
            'targets' => array_map(
                static fn (array $t): array => ['name' => $t['name'], 'docroot' => $t['docroot']],
                $targets
            ),
            'aborted_strict_load' => $aborted,
            'results' => $results,
            'summary' => $summary,
        ];
        $logDir = $logPath !== ''
            ? dirname($logPath)
            : $repoRoot . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'bench-logs';
        if (!is_dir($logDir)) {
            mkdir($logDir, 0777, true);
        }
        $logFile = $logPath !== '' ? $logPath : $logDir . DIRECTORY_SEPARATOR . 'compare-' . date('Ymd-His') . '.json';
        $encoded = json_encode($log, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($encoded === false || file_put_contents($logFile, $encoded . "\n") === false) {
            fwrite(STDERR, "Warning: could not write bench log to {$logFile}.\n");
        } else {
            echo "Raw log: {$logFile}\n";
        }
    }

    benchRemoveDir($tmpDir);
    return $failed ? 1 : 0;
}
