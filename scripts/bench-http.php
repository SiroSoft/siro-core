<?php

/**
 * HTTP benchmark suite (P0-8).
 *
 * One command, no external tools: starts a real `php -S` server running the
 * framework's full per-request path (App::boot() -> loadRoutes() ->
 * App::run()) and drives it with curl_multi.
 *
 *   php scripts/bench-http.php [--duration=10] [--concurrency=10] [--port=8123]
 *                              [--workloads=hello,crud,auth] [--log=path | --no-log]
 *   composer bench:http
 *
 * Workloads (all real framework paths, SQLite seed of 12 products):
 *   hello  GET /bench/hello    — routing + JSON response, no DB, no auth.
 *   crud   GET /bench/products — routing + real SELECT (12 rows, LIMIT 20).
 *   auth   GET /bench/me       — ApiKeyMiddleware validates X-Api-Key against
 *                                the seeded SQLite DB (SHA-256 lookup +
 *                                bcrypt verify) and returns the key's plan.
 *
 * Server: `php -S` is single-threaded, so req/s here is ~1/service time and
 * p50 latency is inflated by queueing — use these numbers to compare
 * workloads and releases on the same machine, not as production capacity.
 * FrankenPHP / RoadRunner are NOT bundled: if either binary is on PATH the
 * script reports it, but the baseline stays php -S (see BENCHMARK.md).
 * For a cross-framework comparison (SiroPHP vs Laravel vs Slim) use
 * scripts/bench-compare.php instead — same client, rotating target order,
 * median-of-rounds summary.
 *
 * Exit code: 0 when every request returned 200, 1 otherwise (server failed
 * to start, readiness timeout, or any non-200 response).
 *
 * Implementation lives in bench-http-lib.php (this file is execution only,
 * so the PSR-1 side-effects rule stays happy); bench-routes.php holds the
 * three routes the server serves.
 */

declare(strict_types=1);

namespace Siro\Benchmark;

require __DIR__ . DIRECTORY_SEPARATOR . 'bench-http-lib.php';

// Serve mode: this file is the `php -S` router script. It runs once per
// request, in a fresh process, exactly like a production front controller.
if (PHP_SAPI === 'cli-server') {
    benchServe();
    return;
}

exit(benchMain($argv ?? []));
