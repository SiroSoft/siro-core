# Onboarding — Siro Core

New here? This guide takes you from zero to a running API with a test in
about ten minutes. It assumes you know PHP and Composer. Siro Core is the
framework engine; most people start from the full application skeleton,
which already wires the engine, the `siro` CLI entry point, and the default
directory layout together.

> **Requirements:** PHP 8.4.1+ (`php -v` to check), `ext-pdo`, `ext-json`,
> `ext-mbstring`. SQLite works out of the box for development; MySQL 8.0+ /
> PostgreSQL for production. See [README.md](README.md#requirements).

---

## 1. Install

```bash
# Full skeleton (recommended) — app + engine + CLI, ready to run
composer create-project sirosoft/api my-app
cd my-app

# Or engine only, inside an existing project
composer require sirosoft/core
```

Check the install:

```bash
php siro list          # 105 commands (run from the app root)
php siro doctor        # system health check — fix anything it flags
```

## 2. Configure the environment

Copy the example env file and set the two secrets. Both must be at least
32 characters; the app refuses to boot with a weak `JWT_SECRET`.

```bash
cp .env.example .env   # if your skeleton ships one; otherwise create .env
php siro key:generate  # generates APP_KEY
```

```dotenv
APP_ENV=local
APP_DEBUG=true
APP_URL=http://127.0.0.1:8000
JWT_SECRET=<at-least-32-random-characters>
DB_CONNECTION=sqlite
DB_DATABASE=database/database.sqlite
```

Validate it:

```bash
php siro env:check     # validates required keys and values
```

## 3. Your first route

Routes live in `routes/api.php`. Add one:

```php
<?php

use Siro\Core\Route;

Route::get('/hello', fn() => ['message' => 'Hello, Siro!']);
```

Handlers return an array (rendered as JSON), a `Response`, or `null`
(204 No Content). Start the dev server and hit it:

```bash
php siro serve
curl http://127.0.0.1:8000/hello
# {"message":"Hello, Siro!"}
```

`serve` binds `127.0.0.1` by default; pass `--host=0.0.0.0` only when you
need LAN access (see `php siro serve --help`).

## 4. Your first resource (model + migration + CRUD)

One command scaffolds the model, migration, controller, and routes:

```bash
php siro make:crud products
php siro migrate
php siro api:test GET /api/products
```

`make:crud` also accepts `--api-only`, `--with-tests`, and `--force`
(`php siro make:crud --help` lists all six flags). Read the generated
files — they are the fastest way to learn the conventions:
`app/Models/Product.php`, the migration in `database/migrations/`,
`app/Controllers/ProductController.php`, `routes/api.php`.

## 5. Your first test

```bash
php siro make:test ProductTest --unit
php vendor/bin/phpunit --filter ProductTest
```

Run the whole suite the way the gate does:

```bash
php vendor/bin/phpunit
php vendor/bin/phpstan analyse --level=max   # static analysis, level max
php scripts/release-check.php               # full gate: tests + PHPStan + audit
```

The gate is 23,279 tests / 45,260 assertions, 0 failures
(verified 30 Nov 2026 on the post-v1.6.1 fix round, unreleased;
v1.6.1 released at 22,940 / 42,808). Keep it green — see [COVERAGE.md](COVERAGE.md).

## 6. When something fails — the debug workflow

Siro's killer feature is understanding what happened, not just writing code:

```bash
php siro api:test POST /api/auth/login email=bad password=wrong   # fails (422)
php siro why                      # why? exception + middleware + SQL
php siro replay <trace_id>        # replay the failed request (risk-aware)
php siro replay <trace_id> --diff # compare before/after a fix
php siro test:regression         # catch regressions across all traces
```

Every failed request writes a **trace** (request, response, SQL, outbound
HTTP, timing, exception). Before replaying, Siro analyzes the trace for
side-effect risks (DB writes, external HTTP calls, queued jobs); risky
traces are blocked by default and need `--force`.

## 7. Where to read next

| You want… | Read |
|---|---|
| All guides, indexed | [docs/INDEX.md](docs/INDEX.md) |
| Public API contract (what is STABLE vs EXPERIMENTAL) | [API_SURFACE.md](API_SURFACE.md) |
| Models, query builder, relations, casts | [docs/DATABASE.md](docs/DATABASE.md) · [docs/api/Model.md](docs/api/Model.md) |
| Routing + middleware | [docs/api/Router.md](docs/api/Router.md) · [docs/ROUTER.md](docs/ROUTER.md) |
| Auth: JWT, API keys, OAuth2, RBAC | [docs/SECURITY.md](docs/SECURITY.md) · [docs/JWT.md](docs/JWT.md) · [docs/OAUTH2.md](docs/OAUTH2.md) |
| Validation rules | [docs/VALIDATION.md](docs/VALIDATION.md) |
| CLI reference (all 105 commands) | `php siro list` · [docs/CLI.md](docs/CLI.md) |
| Performance numbers + how they were measured | [docs/PERFORMANCE.md](docs/PERFORMANCE.md) · [BENCHMARK.md](BENCHMARK.md) |
| What changed, version by version | [CHANGELOG.md](CHANGELOG.md) |
| Upgrading / compatibility policy | [UPGRADE.md](UPGRADE.md) · [MIGRATION.md](MIGRATION.md) |
| Known issues + workarounds | [KNOWN_ISSUES.md](KNOWN_ISSUES.md) |
| Architecture decisions (ADRs) | [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md) |

Two things to know early:

- **Compatibility policy:** core is semver-stable (deprecate-then-remove);
  the `Ai/` track and anything marked EXPERIMENTAL may change in a minor
  release. See [MIGRATION.md](MIGRATION.md).
- **Sessions over plain HTTP:** the session cookie is `Secure` only when
  the request is HTTPS, so sessions work on the plain-HTTP dev server and
  are protected in production. See [docs/SECURITY.md](docs/SECURITY.md#session-cookie).

Stuck? `php siro doctor` first, then `php siro why`, then the
[issue tracker](https://github.com/SiroSoft/siro-core/issues).
