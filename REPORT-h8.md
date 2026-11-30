# H8 — Route facade silently drops routes — closing report

Lane: H8 (HIGH). Worktree `~/workspace/framework-review/work/v1.6.0/audit-fix/h8`,
branch `fix/audit-h8`, base `4543a46` (PR #114 merged). No push / PR / merge / tag (per task).

## Decision: BOUND the facade (did NOT de-document)

The documented `Route::get()/post()` usage now actually works. Binding was safe:
no existing test boots an `App` and then uses the facade, and every production
`loadRoutes()` caller already boots first, so the binding only changes the
previously-broken path.

## The bug

`Route::registerRoute()` auto-created a throwaway `new Router()` when no router
was set, and no production code ever called `Route::setRouter()` (only tests
did). A route file using only the documented facade therefore registered on a
router nobody dispatches: `App::$router` had 0 routes → dispatch 404,
`route:list` printed "No routes defined."

## Files changed

- `App.php` (+11 lines)
  - `boot()`: `Route::setRouter($this->router)` right after the container binds
    the App's router — the facade delegates to the App's real router from boot on.
  - `loadRoutes()`: `Route::setRouter($this->router)` before the route-cache
    check / `require` — the single place route files are loaded, so binding
    holds even for a caller that loads routes without booting, and re-binds
    correctly if a later App instance loads routes.
- `tests/unit/RouteFacadeBindingTest.php` (new, 5 tests, 16 assertions)
  1. Audit reproduction: scratch app whose `routes/api.php` uses ONLY
     `Route::get/post` → boot + loadRoutes → `GET /facade-only` 200 with
     `{"facade": true}`, `POST /facade-post` 200, App router holds 2 routes.
  2. Same reproduction via `route:list` (Console): output lists both paths,
     no "No routes defined."
  3. After boot, `Route::getRouter()` is the same instance as `$app->router`;
     a facade route registered after boot dispatches 200.
  4. `loadRoutes()` without `boot()` also binds the facade and dispatches 200.
  5. Facade chaining (`->middleware(['json'])->name(...)`) lands on the App
     router; `Route::url('facade.named')` resolves.
- `docs/PERFORMANCE.md` — the custom-benchmark snippet showed facade usage that
  still would not work after the fix (`new App()` with no argument — fatal —
  and `Route::get()` before any boot, so it measured 404s on a throwaway
  router). Fixed to `new App(__DIR__ . '/..')` + `$app->boot()` before
  `Route::get()`. Other docs (ARCHITECTURE.md:142, JWT.md, ROUTER.md,
  SECURITY.md, api/Router.md) show the facade in route-file context, which
  works after the fix; ROUTER.md:444's manual `Route::setRouter($router)`
  example remains valid. No other doc changes needed.

## Verification

- Fail-before: new tests on base commit → 5/5 FAIL (0 routes, "No routes
  defined.", facade unbound). Re-verified by `git stash push -- App.php`:
  5 failures; stash pop restores the fix.
- After fix: new tests → **5/5 PASS (16 assertions)**.
- Targeted suites (Route/Router/RouteAttribute/Attributes/AppRun/AppBranchMutation/
  AppRunMutation/ArchitectureFixes/ScheduleListAndRouteCache/FullLifecycle/
  ThrottleHeaders/ApiCrud): **139 tests / 321 assertions PASS** (1 pre-existing
  mass-assignment warning in ApiCrudTest, unrelated).
- PHPStan level max on touched files: **[OK] No errors**. phpcs on touched
  files: **clean**.
- Full suite: **22,682 tests / 41,766 assertions, 2 failures, 12 warnings,
  1 deprecation, 95 skipped**. The 2 failures are both
  `testDetectExistingMySQL` (RuntimeManagerTest:198, RuntimeManagerMutationTest:77)
  — PROVEN pre-existing: they fail identically on the base commit with all H8
  changes stashed. Cause is environmental: the VM restart wiped MySQL entirely
  (no mysqld binary, no `/var/lib/mysql`, nothing on 3306).

## How the audit reproduction now behaves

Scratch app, route file containing only `Route::get('/facade-only', ...)`:
`$app->boot(); $app->loadRoutes('routes/api.php');` → App router holds the
route, dispatch returns 200 with the handler's JSON, `php siro route:list`
lists it. Before the fix: 0 routes, dispatch 404, "No routes defined."

## Environment incident (mid-task)

A VM/runtime restart wiped PHP and redis and lost the first full-suite run's
output file (`/tmp/audit-h8-full.txt`). Recovered from the apt cache per
AGENTS.md: sury php-common 2:108 + php8.4 (cli/common/sqlite3/redis/gd/zip/
intl/mbstring/curl/xml/mysql/opcache/readline/bcmath) and redis-server 7.0.15
on 6379 (PONG). PHP 8.4.28 verified. Worktree files survived intact; the
full suite was re-run after recovery (results above).

## Open items

- The 2 `testDetectExistingMySQL` failures are environmental (no MySQL server
  on this VM after the restart). Restoring MySQL 8.0 (install from cache,
  init datadir, start daemon) is outside lane H8; the tests fail on base too,
  so they are not an H8 regression.
- `Route::registerRoute()` / `resource()` still auto-create a throwaway Router
  when the facade is used with no App at all (standalone scripts, pre-boot
  calls). That fallback is kept intentionally: existing unit tests and
  standalone snippets rely on it, and the documented App flow is now bound.
  A route registered before `boot()` is still orphaned when boot rebinds —
  same as before; not changed by this fix.
