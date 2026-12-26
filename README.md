<div align="center">
  <h1>⚡ Siro Core</h1>
  <p><strong>Core engine powering the Siro API Framework.</strong><br>
  Routing · ORM · CLI · Debug. Minimal runtime surface.</p>
</div>

<div align="center">

[![PHP 8.4+](https://img.shields.io/badge/php-%3E%3D8.4-brightgreen.svg)](https://php.net)
[![PHPStan](https://img.shields.io/badge/PHPStan-Level%20Max-brightgreen)](https://phpstan.org)
[![Tests](https://img.shields.io/badge/tests-24%2C158%20measured%204%20Dec%202026-brightgreen)](tests/)
[![License: MIT](https://img.shields.io/badge/license-MIT-blue)](LICENSE)

</div>

---

## Install

```bash
# Standalone engine
composer require sirosoft/core

# Or with full skeleton (recommended)
composer create-project sirosoft/api my-app
```

---


---

## Quickstart (5 commands)

```bash
# 1. Create a project
composer create-project sirosoft/api my-app
cd my-app

# 2. Generate a full CRUD API
php siro make:crud products

# 3. Run the migration + start the server
php siro migrate
php siro serve

# 4. Test the endpoint
php siro api:test GET /api/products

# 5. When something fails — why?
php siro why
```

---

## The Killer Feature: Debug workflow (Why → Replay → Fix → Test)

Siro is built around **understanding what happened**, not just writing code.

```bash
php siro api:test POST /api/auth/login email=bad password=x   # fails (422)
php siro why                                                    # why? shows exception + middleware + SQL
php siro replay <trace_id>                                     # replay (safe: auto-executes safe requests)
php siro replay <trace_id> --force                             # replay with side-effect risks (requires --force)
php siro replay <trace_id> --diff                              # compare before/after a fix
php siro replay <trace_id> --test                              # generate a regression test
php siro fix                                                    # watcher: auto-replays on file change
php siro test:regression                                       # catch regressions across all traces
```

Every failed request writes a **trace** (request, response, SQL, outbound HTTP, timing, exception).
Before replaying, Siro **analyzes the trace for side-effect risks** — DB writes, external HTTP calls, queued jobs.
Risky traces are blocked by default and require `--force` to execute.
Replay it, diff it, turn it into a test — built into the framework, not bolted on as a separate service.

---


## Debug production in 1 command

```bash
php siro api:why POST /api/orders
```

```
  Request
  ────────────────────────────────────────────────────────
  Route:    POST /api/orders
  Status:   ✗ 500
  Duration: 143ms

  Middleware Pipeline
    └ ✗ OrderMiddleware       35ms ⚠ slow

  SQL Queries
    └ ⚠ UPDATE inventory      102ms ⚠ slow

  Exception
    PDOException: Deadlock found when trying to get lock

  Possible Cause
    • Concurrent transaction conflict
    • Missing retry logic for deadlock scenarios

  Suggested Fix
    ▸ Wrap transaction in retry loop (max 3 attempts)

  Replay
    [r] php siro replay id --force
    [e] php siro replay id --edit
    [d] php siro replay id --diff
    [t] php siro make:test --from-trace=id

  ⚠ Side-effect risks detected: 2 DB writes, 1 outbound HTTP call
  → Replay blocked by default. Use --force to execute.
```

One command. Full context. Risk-aware replay.

---

## Full workflow

```
                        ┌─────────────────┐
                        │   HTTP Request   │
                        └────────┬────────┘
                                 ▼
                        ┌─────────────────┐
                        │  Router (O(1))   │
                        └────────┬────────┘
                                 ▼
                        ┌─────────────────┐
                        │   Middleware     │
                        └────────┬────────┘
                                 ▼
                        ┌─────────────────┐
                        │  Controller      │
                        │  → Service       │
                        │  → Model / DB    │
                        └────────┬────────┘
                                 ▼
                        ┌─────────────────┐
                        │  Resource / JSON │
                        └─────────────────┘
```

```bash
php siro make:crud Product   # Build
php siro why                 # Debug
php siro replay --diff       # Replay (risk-aware)
php siro fix                 # Fix & auto-test
```

---

## Features

| Layer | What's included |
|-------|----------------|
| **Router** | O(1) static dispatch, regex dynamic, groups, middleware pipeline, PHP 8 Attributes |
| **ORM** | Active Record, HasOne/HasMany/BelongsTo/BelongsToMany, eager loading, soft deletes, identity map, N+1 detection |
| **Auth** | JWT (HS256/RS256), key rotation, per-token revocation, refresh rotation, API keys, RBAC |
| **Security** | CSP + security headers, CSRF, CORS, rate limiting (Redis/file), audit logging — controls mapped to OWASP Top 10 categories (hardening, not a compliance certification) |
| **CLI** | 105 commands: `make:crud`, `migrate`, `db:why`, `api:why`, `log:replay`, `test:regression`, `fix` |
| **Debug** | Side-effect-aware request replay, outbound HTTP tracing, queue correlation, trace search (IP/path/status/time), `api:why`, `db:why`, N+1 detection, log sanitization |
| **Database** | Query Builder, Schema Builder, migrations, SQLite/MySQL/PostgreSQL, pagination, row locking |
| **Cache** | File + Redis drivers, HMAC-signed config cache |
| **Queue** | DB-based, exponential backoff, priority, timeout, failed job retry |
| **Mail** | SMTP (STARTTLS), sendmail, async queue, HTML + attachments |
| **Validation** | 15+ rules, custom rules + messages, FormRequest |
| **Storage** | Local filesystem, S3-compatible |
| **Events** | Pub/sub, wildcards, one-time listeners, model lifecycle hooks |
| **AI/MCP** | Optional `sirosoft/mcp-server` integration — audited AI project context and safe coding workflow |

---

## Performance

```
In-process re-boot (Linux, PHP 8.4, OPcache, no xdebug):  ~0.5 ms avg
  (min ~0.4 ms; ~6.5 ms avg with xdebug loaded)
Fresh-process cold start (interpreter + autoload + boot):  ~85–120 ms
Route dispatch (in-process, pre-built request):           ~0.06 ms (~16K ops/sec, microbenchmark — not HTTP throughput)
Memory (framework baseline, peak):                        ~4 MB allocated
```

Measured 30 Nov 2026 on the shared CI VM (PHP 8.4.28, Linux, OPcache
enabled) with `scripts/bench-boot.php` (50 iterations after 5 warmup) and
fresh `php` processes for the cold-start figure. The ~0.5 ms figure is a
warm, in-process re-boot minimum — it is NOT a cold start: a real cold
process start is ~85–120 ms, dominated by PHP startup and first-compile
(CLI OPcache has no cross-process cache). See [BENCHMARK.md](BENCHMARK.md)
for methodology and real HTTP throughput numbers.

---

## Quality

| Gate | Result |
|------|--------|
| PHPStan (Level Max) | **0 errors** |
| Unit + Integration tests | **24,158 tests / 48,298 assertions — 0 failures** (last full gate measured 4 Dec 2026, before the v1.6.7 security release; not re-counted for v1.6.7. v1.6.1 released at 22,940 / 42,808) |
| Mutation testing | MSI **~83%** (Auth 82%, Middleware 83%) — baseline measured at v0.40.0 (20 Aug 2026), not re-measured at v1.6.1; see [COVERAGE.md](COVERAGE.md) |
| Composer audit | **0 vulnerabilities** |

---

## Requirements

- PHP 8.4.1+
- `ext-pdo`, `ext-json`, `ext-mbstring`

---

## Ecosystem

| Project | Description |
|---------|-------------|
| [SiroPHP](https://github.com/SiroSoft/SiroPHP) | Full project skeleton — 7 controllers, 771 tests (skeleton v1.2.2, verified 2026-12-11) |
| [siro-mcp-server](https://github.com/SiroSoft/siro-mcp-server) | Optional AI agent integration — Claude/GPT/Copilot |

---

## License

MIT — see [LICENSE](LICENSE).
