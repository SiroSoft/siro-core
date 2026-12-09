<?php

/**
 * Cross-framework HTTP benchmark (SiroPHP vs Laravel vs Slim, or any set of
 * PHP apps implementing the same three endpoints).
 *
 * One command, no external tools: starts each target app under `php -S`
 * (single-threaded, OPcache on, identical flags), one target at a time,
 * and drives it with the same curl_multi client as scripts/bench-http.php.
 * Target order rotates every round so host-load drift does not favour
 * whichever framework runs first; the summary reports the median of rounds
 * plus CV (round-to-round variation) as the stability signal.
 *
 *   php scripts/bench-compare.php \
 *       --target=siro|/path/to/siro-app/public|/path/to/siro-app/public/index.php \
 *       --target=laravel|/path/to/laravel-app/public|/path/to/laravel-app/public/index.php \
 *       --target=slim|/path/to/slim-app/public|/path/to/slim-app/public/index.php \
 *       --token=bench-token --rounds=3 --duration=10 --concurrency=10
 *   composer bench:compare -- --target=... --target=...
 *
 * Options: --workloads=hello,crud,auth --auth-header=Authorization
 *          --auth-prefix=Bearer --env=KEY=VALUE (repeatable, passed to every
 *          server) --php=/path/to/php --max-load=2.0 [--strict-load]
 *          --log=path | --no-log
 *
 * Endpoint contract (copy-paste route code for SiroPHP/Laravel/Slim is in
 * BENCHMARK.md, "Cross-framework HTTP comparison"):
 *   hello  GET /bench/hello    — routing + JSON, no DB, no auth.
 *   crud   GET /bench/products — list of 20 rows read from SQLite.
 *   auth   GET /bench/me       — bearer-token lookup (SHA-256) in SQLite.
 *
 * Server caveat: `php -S` is single-threaded, so req/s is ~1/service time
 * and p50 latency is inflated by queueing. Ratios between targets measured
 * back-to-back on the same host are the signal; absolute numbers are not
 * production capacity (nginx/PHP-FPM/FrankenPHP differ). If CV is above
 * ~15%, the host was too noisy — re-run on a quieter machine instead of
 * publishing the median. --strict-load aborts rather than measuring when
 * the 1-minute load average exceeds --max-load.
 *
 * Exit code: 0 when every request returned 200, 1 otherwise (bad options,
 * server failed to start, strict-load abort, or any non-200 response).
 *
 * Implementation lives in bench-compare-lib.php (this file is execution
 * only, so the PSR-1 side-effects rule stays happy), reusing the driver
 * from bench-http-lib.php.
 */

declare(strict_types=1);

namespace Siro\Benchmark;

require __DIR__ . DIRECTORY_SEPARATOR . 'bench-compare-lib.php';

exit(benchCompareMain($argv ?? []));
