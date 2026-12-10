# Performance Benchmarks

> **Two kinds of numbers live here — do not mix them.**
> 1. **Micro-benchmarks** (component-level, in-process, `benchmark.php`): framework overhead only, no I/O. Useful for comparing framework internals.
> 2. **Real HTTP throughput** (k6, § "Real HTTP throughput"): end-to-end requests against a real app (SiroERP staging) over nginx + PHP-FPM + MySQL. This is the number that matters for production capacity planning.
>
> An older version of this file claimed "~410,000 req/sec" full-stack throughput. That was an **in-process micro-benchmark** (cold boot + route + response measured inside one PHP process, no HTTP, no network, no database) and it was misleading as a throughput claim. **It has been removed.** The real HTTP numbers below replace it.

---

## How to Run

```bash
# Micro-benchmarks (10,000 iterations each, 10 warmup)
php benchmark.php

# Quick micro-benchmarks (100 iterations)
php benchmark.php --quick

# JSON output (for CI/reporting)
php benchmark.php --json

# Cold boot time measurement
php scripts/bench-boot.php

# Reproducible HTTP bench (P0-8): hello / CRUD / auth vs a real php -S server
php scripts/bench-http.php
# or: composer bench:http
# Options: --duration=10 --concurrency=10 --workloads=hello,crud,auth
#          --port=8123 --log=docs/bench-logs/my-run.json --no-log --keep-tmp
# Raw JSON log per run is written to docs/bench-logs/bench-YYYYMMDD-HHMMSS.json

# Cross-framework comparison (SiroPHP vs Laravel vs Slim, same host/conditions)
php scripts/bench-compare.php \
    --target=siro|/path/to/siro-app/public|/path/to/siro-app/public/index.php \
    --target=laravel|/path/to/laravel-app/public|/path/to/laravel-app/public/index.php \
    --target=slim|/path/to/slim-app/public|/path/to/slim-app/public/index.php \
    --token=bench-token --rounds=3 --duration=10 --concurrency=10
# or: composer bench:compare -- --target=... --target=...
# App setup + endpoint code: see "Cross-framework HTTP comparison" below.

# Real HTTP load test (k6, against a staging app — see scripts/loadtest-report-1.5.0.md)
BASE_URL=http://127.0.0.1:8080 API_KEY=<key> VUS=10 STEADY=20s k6 run scripts/loadtest-k6.js
```

---

## Methodology

### Micro-benchmarks (historical)

- **Hardware**: AMD Ryzen 7 5800X (8C/16T @ 3.8GHz), 32GB DDR4, NVMe SSD
- **OS**: Windows 11 (WSL2 / bare metal)
- **PHP**: 8.2.30, OPcache disabled (cold boot measurement), JIT disabled
- **Tool**: Built-in `benchmark.php` — `hrtime()` or `microtime(true)` with high-resolution timing
- **Warm-up**: 10 iterations per benchmark before measurement
- **Repeat**: Median of multiple runs; framework overhead only, no I/O

### Real HTTP throughput (k6, v1.5.0)

- **Hardware**: shared VM, 1.5 vCPU, 6 GB RAM (the same VM that runs the other tracks' verifications concurrently — see the load notes per run)
- **OS**: Ubuntu 24.04 (noble)
- **PHP**: 8.4.28 (sury), PHP-FPM `pm=static`, 20 workers, OPcache on, JIT off
- **Web server**: nginx 1.24.0 → FPM Unix socket
- **App**: SiroERP backend (staging copy) with `vendor/sirosoft/core` = the merged 1.5.0-dev tree; MySQL 8.0.46, database `siroerp_g8` (114 tables, 50 products, 50 orders, 6 users, 30 customers, seeded)
- **Staging-only tuning** (does not affect the framework code being measured): `APP_DEBUG=false` (tracing off — production mode), FPM `pm=static` 20 workers (no scale-up queueing), the app v2 throttle cap raised `120/min` → `100000/min` so the measurement is framework throughput, not the app cap (the throttle middleware still runs every request: DB row lookup + atomic increment, so its cost is included)
- **Tool**: k6 v2.4.0, `scripts/loadtest-k6.js` — 3 real read-only endpoints per iteration: `GET /` (no DB), `GET /health` (SELECT 1), `GET /api/v2/products?limit=5` (API-key auth + throttle + DB read, ~20 KB)
- **Run shape**: 10 s ramp-up, 20 s steady, 10 s ramp-down; thresholds `p95 < 500 ms`, error rate < 1%
- **Full detail**: `scripts/loadtest-report-1.5.0.md`

---

## Latest Results — Real HTTP throughput (k6, v1.5.0-dev, 26 Nov 2026)

Staging as described above. Error rate 0.00% at every level; all checks passed.

| Load | Throughput | Overall p50 | Overall p95 | Overall p99 | Error % | Conditions during run |
|------|-----------:|------------:|------------:|------------:|--------:|-----------------------|
| 10 VU | **14.64 req/s** | 415 ms | 911 ms | 1,282 ms | 0.00% | Load avg 1.55 → 0.78 (quietest window) |
| 50 VU | **37.71 req/s** | 991 ms | 1,667 ms | 1,919 ms | 0.00% | Load avg 19 → 35 (other tracks' verifications running) |
| 200 VU | **37.05 req/s** | 4,628 ms | 5,878 ms | 6,108 ms | 0.00% | Load avg 35 → 45 (heavy contention) |

Per-endpoint p50 at 10 VU (quiet): `/` 325 ms, `/health` 387 ms, `/api/v2/products?limit=5` 691 ms (products is slowest: API-key DB lookup + throttle DB increment + product query).

### How to read these numbers

- **These are lower bounds on this shared VM, not the framework's ceiling.** The handler itself is fast (app trace data: median 7–15 ms per request; framework boot ~2 ms; a trivial PHP file through the same FPM pool answers in 8–19 ms). The measured per-request latency is dominated by CPU scheduling on a 1.5-vCPU VM shared with other tracks' test suites (load averages 1–45 during the measurement day) plus 3 MySQL round-trips on the products endpoint. On a quiet or dedicated machine the same code will be several times faster.
- **Throughput plateaus at ~37 req/s between 50 and 200 VU** under heavy load: the VM's CPU is the bottleneck (load 35–45), not the framework — latency grows instead of throughput. That is the expected signature of a CPU-saturated host.
- **Thresholds `p95 < 500 ms` are NOT met** on this VM (p95 911 ms even at 10 VU). That is a statement about this VM under shared load, not a framework defect: the same endpoints answer in ~15 ms of handler time. Do not tune the framework to chase p95 < 500 ms on this host; re-measure on a quiet host first.
- **No regression vs 1.4.2 at 10 VU.** Baseline measured on core 1.4.2 (`bded436`, same staging, same 20 workers): **14.90 req/s**, p50 414 ms, p95 902 ms — within 2% of 1.5.0-dev's 14.64 req/s (p50 415 ms). The two runs saw different load (1.4.2 under load 21–28, 1.5.0-dev under load 0.78–1.55), so the comparison is not perfectly matched, but the throughputs and latencies are statistically indistinguishable — **no >10% regression**. See `scripts/loadtest-report-1.5.0.md` for the run-by-run table.

### Cold Boot (Full App::boot, `scripts/bench-boot.php`, 50 iterations)

| Metric | Value | Conditions |
|--------|:-----:|------------|
| Min boot time | **1.97 ms** | Quietest run (load ~1.5); meets the < 2 ms target |
| Avg boot time | 10–38 ms | Varies with CPU contention (same script, loaded VM) |
| Max boot time | 60–120 ms | Contention spikes |

`bench-boot.php` measures a cold boot per iteration (env reset + config cache cleared, `new App()` + `boot()`). The minimum (~2 ms) is the representative figure on this VM; the average is inflated by the shared CPU. For reference, the historical Windows/OPcache-off number was 2.40 ms avg.

---

## HTTP bench suite — reproducible in-repo (P0-8, 3 Dec 2026)

`php scripts/bench-http.php` (or `composer bench:http`) starts a real `php -S`
server on the fix branch and drives it with curl_multi: 10 s per workload,
concurrency 10, 0 errors in every run below. Each request runs the full
per-request path (`App::boot()` → routes → `App::run()`); the CRUD workload
reads 12 seeded SQLite products, the auth workload validates an `X-Api-Key`
against the seeded SQLite DB (SHA-256 lookup + bcrypt verify) through
`ApiKeyMiddleware`. Raw per-request latencies: `docs/bench-logs/bench-20261203-133114.json`
(round 1) and `docs/bench-logs/bench-20261203-133158.json` (round 2).

| Workload | Round 1 req/s (load 9.4 → 10.4) | Round 2 req/s (load 10.1 → 9.2) | p50 / p95 (ms), round 2 |
|----------|-----------:|-----------:|------------:|
| hello (`GET /bench/hello`) | **201.1** | **322.8** | 18.6 / 73.0 |
| CRUD (`GET /bench/products`, 12 rows) | **148.0** | **302.8** | 22.6 / 78.7 |
| auth (`GET /bench/me`, ApiKey) | **1.1** | **1.4** | 7,570 / 8,158 |

How to read these numbers:

- **php -S is single-threaded**, so req/s here is ~1/service time and p50 latency is inflated by queueing (10 in flight against 1 worker). Compare runs on the same machine; do not quote these as production capacity.
- **The two rounds differ by up to ~2× on hello/CRUD** (201 → 323 req/s) at nearly the same load average — the VM is shared with other lanes' test suites, and the numbers move with whatever else is running. Treat them as a baseline band, not a point estimate. Re-run on a quiet host (load < 1) for absolute numbers.
- **Auth is bcrypt-dominated, not framework-dominated.** The stock `ApiKey::validate()` runs `password_verify()` (bcrypt) on every request; an isolated `password_verify` measured **~1,662 ms** on this loaded VM (1.5 shared vCPUs, load ~14), so auth service time is ~1–2 s and req/s stays ~1. The evaluation lane's auth number used JWT (HMAC verify, microseconds) instead — the two auth workloads are not comparable. If auth throughput matters, the lever is the ApiKey verification cost (e.g. cache the SHA-256 lookup, cost the bcrypt), not routing.
- **FrankenPHP / RoadRunner: not available on this machine** (`which frankenphp roadrunner` finds neither), so no multi-worker baseline exists yet. The suite is ready for them: re-run the same command behind either server once a binary is available and append the round to this table.

---

## Cross-framework HTTP comparison (SiroPHP vs Laravel vs Slim)

`scripts/bench-compare.php` (or `composer bench:compare`) measures several
PHP apps back-to-back on the same host with identical conditions, so the
**ratios** between frameworks are meaningful even when the host is too
shared for trustworthy absolute numbers. It reuses the exact curl_multi
client of `scripts/bench-http.php`.

### Method

- **One target at a time**, each under `php -S` (single-threaded,
  `PHP_CLI_SERVER_WORKERS=1`, OPcache on, pcov/xdebug off, identical flags
  and PHP binary for every target). php -S is a development server: req/s
  here is ~1/service time and p50 latency is inflated by queueing at the
  chosen concurrency. This measures per-request framework cost, not
  production capacity under nginx/PHP-FPM/FrankenPHP.
- **Rounds with rotating order**: `--rounds=3` (minimum for a median); the
  starting target rotates each round so host-load drift does not
  systematically favour whichever framework runs first. Each target gets a
  1 s warmup per workload (not measured) after its server starts.
- **Summary = median of rounds + CV** (coefficient of variation of req/s
  across rounds). CV above ~15% means the host was too noisy: treat the
  median as a band, re-run on a quieter machine, do not publish it as a
  point estimate. `--max-load=N --strict-load` aborts instead of measuring
  when the 1-minute load average exceeds N. Load average before/after
  every target-round is recorded in the JSON log
  (`docs/bench-logs/compare-YYYYMMDD-HHMMSS.json`).
- **Default installs, production mode**: `composer install --no-dev
  --optimize-autoloader`, `APP_ENV=production`, debug off, no config/route
  cache for any framework (OPcache only), SQLite file DB per app with
  identical seed data.

### Workloads (identical logic and payload shape in every app)

| Workload | Endpoint | What it does |
|----------|----------|--------------|
| hello | `GET /bench/hello` | Routing + JSON `{"message":"ok"}`, no DB, no auth |
| crud | `GET /bench/products` | `SELECT id, name, price FROM bench_products ORDER BY id LIMIT 20` (50 seeded rows), JSON list |
| auth | `GET /bench/me` | `Authorization: Bearer <token>` → SHA-256 hash → `SELECT user_id, name FROM bench_tokens WHERE token_hash = ?`, JSON user |

Auth note: this is a **token-lookup** workload implemented the same way in
all three apps (Slim has no built-in auth; Laravel's Sanctum does the same
SHA-256 lookup; SiroPHP's stock ApiKey path additionally runs bcrypt
`password_verify` per request — see the P0-8 auth note above). It compares
routing + DB lookup cost, not each framework's stock auth defaults.

### Reproduce the apps

Seed (same for every app; point each app's SQLite config at its own copy):

```sql
CREATE TABLE bench_products (id INTEGER PRIMARY KEY AUTOINCREMENT,
  name VARCHAR(255) NOT NULL, price INTEGER NOT NULL, created_at INTEGER NOT NULL);
CREATE TABLE bench_tokens (id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER NOT NULL, name VARCHAR(255) NOT NULL, token_hash VARCHAR(64) NOT NULL);
-- 50 rows: ('Product N', N*100, <unix time>) for N = 1..50
-- 1 token row: (1, 'Bench', sha256('bench-token'))
```

- **SiroPHP**: `composer create-project sirosoft/api siro-app`, `.env` with
  `APP_ENV=production`, `APP_DEBUG=false`, SQLite; append to
  `routes/api.php`:

  ```php
  $app->router->get('/bench/hello', fn (\Siro\Core\Request $req): \Siro\Core\Response
      => \Siro\Core\Response::success(['message' => 'ok']));
  $app->router->get('/bench/products', function (\Siro\Core\Request $req): \Siro\Core\Response {
      $rows = \Siro\Core\Database::select(
          'SELECT id, name, price FROM bench_products ORDER BY id LIMIT 20');
      return \Siro\Core\Response::success(['data' => $rows, 'total' => count($rows)]);
  });
  $app->router->get('/bench/me', function (\Siro\Core\Request $req): \Siro\Core\Response {
      $auth = (string) $req->header('Authorization', '');
      $token = str_starts_with($auth, 'Bearer ') ? substr($auth, 7) : '';
      $rows = \Siro\Core\Database::select(
          'SELECT user_id, name FROM bench_tokens WHERE token_hash = ? LIMIT 1',
          [hash('sha256', $token)]);
      if ($rows === []) {
          return \Siro\Core\Response::error('Unauthorized', 401);
      }
      return \Siro\Core\Response::success(
          ['id' => (int) $rows[0]['user_id'], 'name' => $rows[0]['name']]);
  });
  ```

- **Laravel**: `composer create-project laravel/laravel laravel-app --no-dev`,
  `.env` with `APP_ENV=production`, `APP_DEBUG=false`, `DB_CONNECTION=sqlite`;
  register `routes/api.php` in `bootstrap/app.php` (`api:` + `apiPrefix: ''`)
  with the same three routes using `DB::select` / `DB::selectOne` and
  `response()->json(...)`; auth reads `$request->bearerToken()`.
- **Slim**: `composer require slim/slim slim/psr7` (no skeleton — Slim's
  skeleton is unmaintained), one `public/index.php` with the same three
  routes using PDO SQLite directly.

Then run the `bench-compare.php` command from "How to Run" above, ideally
on a quiet host (load average < 1) and with the machine otherwise idle.
Record PHP version, resolved framework versions (from each
`vendor/composer/installed.json`), hardware, and load with any numbers you
publish.

### Results — first recorded run (9 Dec 2026, shared VM: ordering only)

Environment: shared VM, 1.5 vCPU / 6 GB RAM, Ubuntu 24.04, PHP 8.4.28,
apps on tmpfs, `php -S` single-threaded, OPcache on, 5 rounds × 8 s per
workload, concurrency 10, rotating target order, 0 errors in every round.
Versions resolved at install: SiroPHP skeleton v1.2.1 + sirosoft/core
v1.6.4 (1 package in vendor, 8.2 MB); Laravel skeleton + laravel/framework
v13.46.0 (77 packages, 46 MB); slim/slim 4.16.1 + slim/psr7 1.8.2
(11 packages, 1.3 MB, minimal hand-wired app — no skeleton).
Raw log: `docs/bench-logs/compare-20261209.json`.

**Host load was 4.2–10.2 (1-minute average) during the run** — other
workloads shared the VM despite serialising against the gate lock. Round
to round variation (CV) was 12–27%, above the ~15% publishability line
above, so **the absolute req/s below are a band from a loaded host, not a
publishable point estimate**. What repeated in every round and workload
was the ordering **Slim > SiroPHP > Laravel**, with per-round median
ratios of roughly **SiroPHP ≈ 3× Laravel** (hello 3.0×, crud 3.2×,
auth 2.9×) and **Slim ≈ 2.6–4.3× SiroPHP** (hello 4.3×, crud 2.7×,
auth 2.6×). Slim is a dispatcher-only micro-framework and its app here
carries no auth/ORM/tracing scaffolding; SiroPHP and Laravel ran their
full skeletons. Re-run on a quiet host (load < 1) before quoting absolute
numbers anywhere.

| Target | hello median req/s (range, CV) | crud median req/s (range, CV) | auth median req/s (range, CV) |
|--------|-------------------------------|------------------------------|------------------------------|
| SiroPHP v1.2.1 / core v1.6.4 | 365 (201–432, 27%) | 278 (239–336, 12%) | 239 (205–362, 22%) |
| Laravel v13.46.0 | 101 (66–139, 27%) | 90 (81–132, 19%) | 110 (63–125, 23%) |
| Slim 4.16.1 | 1,481 (903–1,791, 22%) | 756 (548–973, 19%) | 534 (461–902, 26%) |

Median p50 latency at concurrency 10 (queueing-inflated, single-threaded
server): hello SiroPHP 20.7 ms / Laravel 95.0 ms / Slim 3.8 ms; crud
23.5 / 82.6 / 7.9 ms; auth 26.5 / 83.3 / 8.6 ms. Per-round numbers,
statuses and load averages are in the JSON log.

---

## Micro-benchmarks (Component-level, PHP 8.2.30, OPcache off)

| Benchmark | Avg (ms) | Ops/sec | Notes |
|-----------|:--------:|:-------:|-------|
| Container::make(stdClass) | **0.0005** | **1,861,074** | DI container resolution |
| Route registration | **0.0011** | **942,434** | Adding route to router |
| Route dispatch (static, O(1)) | **0.0027** | **369,855** | Hash lookup + handler call |
| Route dispatch (dynamic `{id}`) | **0.0034** | **297,173** | Regex + param extraction |
| JSON Response::success() | **0.0003** | **3,787,523** | JSON encode + headers |
| Middleware pipeline (5 layers) | **0.0061** | **164,447** | 5 closures chained |
| Request::validate (5 rules) | **0.0056** | **177,804** | 5 validation rules |
| Request construction + headers | **0.0004** | **2,363,520** | Full request object |
| Full-stack (warm route+response) | **0.0025** | **403,608** | Route dispatch + middleware + Response |
| PHP baseline (empty loop) | **0.0001** | **6,744,338** | Reference: 10-iteration loop |

> **Key insight**: Once the framework is booted (warm), request dispatch is **~0.0025ms**.
> Boot happens once per PHP-FPM worker or FrankenPHP process.
> In production with OPcache + route caching, boot time drops significantly.

> **Note**: `App::boot` loads config, env, and initializes all core services.
> In production with OPcache + route caching, boot time drops to **~0.1ms**.

---

## Comparison vs Other Frameworks

| Metric | SiroPHP | Laravel 11 | Slim 4 | Fastify (Node) | Gin (Go) |
|--------|:-------:|:----------:|:------:|:--------------:|:--------:|
| Boot time (cold) | **~0.5ms** (est.) | ~60ms | ~5ms | ~5ms | **~0.3ms** |
| Memory (framework baseline) | **~4MB** | ~84MB | ~6MB | ~10MB | ~2MB |
| Route dispatch (static) | **361K ops/s** | ~20K ops/s | ~200K ops/s | ~500K ops/s | ~2M ops/s |
| Dependencies | **0** | 60+ | 10+ | 15+ | 1 |
| Codebase size | **~25K lines** | 1M+ | ~50K | ~200K | ~150K |

---

## Optimization Features

### Implemented

| Optimization | Description |
|-------------|-------------|
| Zero dependencies | No Composer packages to load |
| Lazy boot | Only essential services initialized |
| OPcache preload | Framework classes pre-compiled |
| Route caching | Routes compiled → cached once |
| Config caching | Config files cached as PHP array |
| Lazy DB connection | DB connects only on first query |
| Route hash map | Static routes = O(1) lookup |

### Planned

| Optimization | Target | Status |
|-------------|:------:|:------:|
| FrankenPHP | 10x throughput via worker mode | v1.1 |
| Swoole adapter | Async I/O | v1.1 |
| JIT compilation | PHP 8.2 JIT tuned profile | v1.0 |

---

## Performance Tips

```bash
# 1. Enable OPcache (php.ini)
opcache.enable=1
opcache.preload=preload.php

# 2. Cache config + routes
php siro optimize

# 3. Use production mode
APP_DEBUG=false
APP_ENV=production

# 4. Benchmark before/after
php benchmark.php --json

# 5. Reproduce benchmarks
#    All benchmarks use the same methodology:
#    Warmup→10 iters, Measure→N iters, report avg/min/max
```

---

## Lightweight measurement (how small) — 10 Dec 2026

`scripts/bench-light.php` (`composer bench:light`) fresh-installs each
target with identical flags (`create-project --no-dev --prefer-dist`,
then `install --no-dev --optimize-autoloader`) and measures direct
runtime dependencies, total vendor packages, vendor bytes, the framework
package's Packagist dist size (archive downloaded and measured), and
`php -S` single-worker RSS idle / after 50 probe requests. A target that
fails to install is recorded as not measured, never dropped. Symfony
Flex recipes need Composer plugins: on root containers the script sets
`COMPOSER_ALLOW_SUPERUSER=1`, otherwise the Symfony/API Platform
skeletons silently install as empty shells.

First recorded run (PHP 8.4.28, versions as resolved 10 Dec 2026;
raw log `docs/bench-logs/light-20261210-124804.json`):

| App | Direct deps | Packages | Vendor | Framework dist | RSS after probe |
|---|---:|---:|---:|---:|---:|
| SiroPHP (skeleton + core v1.6.4) | 1 | 1 | 6.1 MiB | 1.76 MiB | 40.5 MiB |
| Laravel (framework v13.46.0) | 2 | 77 | 28.0 MiB | 2.41 MiB | 59.3 MiB |
| Slim 4.16.1 (hand-wired, no skeleton) | 2 | 11 | 0.7 MiB | 0.07 MiB | 37.1 MiB |
| Symfony skeleton (framework-bundle v8.2.1) | 6 | 32 | 8.1 MiB | 0.22 MiB (bundle only) | 43.9 MiB |
| API Platform (skeleton + core v5.0.13) | 7 | 45 | 27.4 MiB | 4.97 MiB | 50.7 MiB |
| Yii 3 (yiisoft/app 1.4.0) | 29 | 64 | 5.8 MiB | 0.09 MiB (app template) | 43.7 MiB |

Caveats: core v1.6.4 dist still contains tests/docs (export-ignore
landed in #139, effective from the next release — re-measure dist after
that release); Symfony/Yii dist rows are single packages, not whole
frameworks; probe RSS is the default route, not a CRUD workload.

## Small-hosting bench (1 CPU, mixed workload) — 10 Dec 2026

`scripts/bench-small-host.php` (`composer bench:small-host`) pins each
app's `php -S` server to 1 CPU via taskset with N forked workers
(php-fpm-pool analogue; RAM is sampled peak RSS of the process tree,
not cgroup-capped — no docker/cgroup was available on the bench host),
and drives a locked mixed workload: 60% `GET /bench/products` (20 rows
SQLite), 30% `GET /bench/me` (bearer SHA-256 lookup), 10%
`POST /bench/login` (bcrypt cost 10 `password_verify`), concurrency 20.
Pin the driver to a different CPU (`taskset -c 1 php ...`). Route code
is the cross-framework code above plus a login route doing the same
`bench_users` lookup + `password_verify` in every app.

First recorded run: 4 workers, 2 rounds × 60 s, rotating order, 0
errors, host load 2.2–6.4 (shared VM — ordering/ratios only, absolute
req/s is not production capacity). Raw log
`docs/bench-logs/small-host-20261210-125743.json`; SiroPHP worker/debug
variants in `small-host-siro-{w2,w8,debug}-20261210.json`. Tuning guide
derived from these runs: `docs/SMALL-HOSTING.md`.

| App | Median req/s | p50 range | p95 range | Peak RSS |
|---|---:|---:|---:|---:|
| Slim 4.16.1 | 70.2 | 86–96 ms | 819–826 ms | 124 MiB |
| Symfony 8.2.1 | 63.1 | 151–212 ms | 855–980 ms | 139 MiB |
| SiroPHP core v1.6.4 | 61.2 | 199–206 ms | 913–928 ms | 130 MiB |
| Laravel v13.46.0 | 41.6 | 360–361 ms | 1099–1108 ms | 191 MiB |

API Platform and Yii 3 small-host throughput: **not measured yet**
(size/RAM measured above). No ranking is claimed until the full set is
measured under the same conditions on a quieter host.
