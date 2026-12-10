# SiroPHP on a 512 MB host — tuning guide

Every number below was measured with `scripts/bench-small-host.php` and
`scripts/bench-light.php` on 10 Dec 2026 (PHP 8.4.28, shared VM, host load
2.2–6.4 during the runs — ordering and ratios are the signal, absolute
req/s is a band from a loaded host, not a capacity promise). Raw logs:
`docs/bench-logs/light-20261210-124804.json`,
`docs/bench-logs/small-host-20261210-125743.json`,
`docs/bench-logs/small-host-siro-w2-20261210.json`,
`docs/bench-logs/small-host-siro-w8-20261210.json`,
`docs/bench-logs/small-host-siro-debug-20261210.json`.

Method in one paragraph: the app runs under `php -S` pinned to **1 CPU**
(taskset) with N forked workers (the closest local analogue of a php-fpm
pool; no cgroup/docker cap was available on the bench host, so RAM is
*measured* peak RSS of the server process tree, not hard-capped). The
workload is locked: 60% CRUD list (20 rows from SQLite), 30% auth-me
(bearer-token SHA-256 lookup), 10% login (bcrypt `password_verify`,
cost 10), concurrency 20, 60 s rounds. Reproduce with
`composer bench:light` and `composer bench:small-host` (see BENCHMARK.md).

## What a fresh SiroPHP app costs (measured, --no-dev)

| Metric | SiroPHP | Laravel 13.46 | Slim 4.16 | Symfony 8.2 | API Platform 5.0 | Yii 3 (app 1.4) |
|---|---:|---:|---:|---:|---:|---:|
| Direct runtime deps (app) | 1 | 2 | 2 | 6 | 7 | 29 |
| Total vendor packages | **1** | 77 | 11 | 32 | 45 | 64 |
| Vendor size | 6.1 MiB | 28.0 MiB | 0.7 MiB | 8.1 MiB | 27.4 MiB | 5.8 MiB |
| Framework dist (Packagist) | 1.76 MiB (core 1.6.4) | 2.41 MiB | 0.07 MiB | 0.22 MiB (bundle only) | 4.97 MiB | 0.09 MiB (app template) |
| Server RSS after 50 probe req | 40.5 MiB | 59.3 MiB | 37.1 MiB | 43.9 MiB | 50.7 MiB | 43.7 MiB |

Notes, honestly: Slim's app is hand-wired minimal (no skeleton exists);
Symfony/API Platform/Yii dist rows are single packages, not whole
frameworks; SiroPHP's core dist still ships tests/docs in 1.6.4
(export-ignore landed after 1.6.4, effective from the next release).
Versions are what Composer resolved on 10 Dec 2026.

## Sustained mixed workload on 1 CPU (median of 2 × 60 s, 4 workers)

| App | req/s | p50 | p95 | Peak RSS (4 workers) |
|---|---:|---:|---:|---:|
| Slim 4.16 | 70.2 | 86–96 ms | 819–826 ms | 124 MiB |
| Symfony 8.2 | 63.1 | 151–212 ms | 855–980 ms | 139 MiB |
| **SiroPHP 1.6.4** | **61.2** | **199–206 ms** | **913–928 ms** | **130 MiB** |
| Laravel 13.46 | 41.6 | 360–361 ms | 1099–1108 ms | 191 MiB |

All four fit in 512 MiB at 4 workers. The 10% bcrypt login dominates
latency for everyone (login p95 ≈ 1.0–1.3 s under queueing on 1 CPU):
on a small host, password hashing — not framework routing — is the
ceiling. API Platform and Yii were measured for size/RAM above but
**not** for this workload yet (not measured, no number claimed).

## Tuning recommendations (each verified on the bench above)

1. **Worker count: 4 per CPU is the sweet spot at this workload.**
   SiroPHP measured: 2 workers = 55.7 req/s / 86 MiB peak RSS;
   4 workers = 61.2 req/s / 130 MiB; 8 workers = 56.2 req/s / 217 MiB
   (p95 worsened to 1397 ms — more workers than CPU just queue).
   For php-fpm: `pm = static`, `pm.max_children = 4` per vCPU, and
   budget ≈ 32 MiB RSS per worker (≈130 MiB total) plus OPcache.
   Even 8 workers (217 MiB) fits 512 MiB, it just does not help.
2. **`APP_DEBUG=false` in production — measured, not folklore.**
   Alternating 20 s runs, same app/workers: debug off 59.4 / 59.7 req/s
   vs debug on 44.0 / 37.2 req/s (≈26–38% throughput cost, host load was
   drifting up during the pairs, so treat the exact % as a band).
   Debug also writes trace files per request; keep it off on small disks.
3. **OPcache on, sized small.** The bench ran
   `opcache.memory_consumption=64` (MiB) with CLI OPcache enabled for
   every target; the whole 4-worker SiroPHP tree peaked at 130 MiB RSS
   including that. On php-fpm use `opcache.enable=1`,
   `opcache.memory_consumption=64`, `opcache.max_accelerated_files=10000`
   and restart FPM on deploy instead of timestamp validation
   (`opcache.validate_timestamps=0`) if your deploy process allows it —
   the validate-off variant was **not** separately measured here.
4. **`memory_limit=128M` per worker is enough for this workload class**
   (all bench targets ran with it, 0 errors). Raise it only for
   endpoints that actually need it (imports, image work).
5. **Protect the login endpoint.** At 10% of traffic, bcrypt cost 10
   already sets the p95 for the whole app. Keep the built-in throttle on
   auth routes, and do not raise bcrypt cost on a 1-CPU host without
   measuring: cost 12 quadruples hash CPU and will quarter login
   capacity. (Cost-12 variant not measured here — arithmetic, labelled
   as such.)
6. **File cache/session drivers are fine at this scale** — the bench
   apps ran SQLite + file defaults with 0 errors; add Redis only when
   you outgrow one host. (Redis variant not measured.)
7. **Install with `--no-dev --optimize-autoloader`.** That is how every
   number above was produced; a dev install ships PHPUnit/PHPStan into
   your 512 MB.

## What is NOT claimed

- No "top N" ranking: API Platform/Yii small-host throughput is not
  measured yet, and the host was loaded (load 2.2–6.4), so absolute
  req/s here must not be quoted as production capacity.
- php-fpm + nginx numbers will differ from `php -S` workers; re-run
  `composer bench:small-host` behind your real stack before sizing.
