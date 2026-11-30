# H8 — Route facade silently drops routes — progress

Lane: H8 (HIGH). Worktree `~/workspace/framework-review/work/v1.6.0/audit-fix/h8`, branch `fix/audit-h8`, base `4543a46`.

## Diagnosis (read-only)

- `Route::registerRoute()` (`Route.php:208-220` area) auto-creates a throwaway `new Router()` when
  `self::$routerInstance` is null. `App` never calls `Route::setRouter()` — only tests do
  (13 call sites, all in `tests/`). So a route file using only `Route::get(...)` registers on a
  router nobody dispatches: `App::$router` has 0 routes → dispatch 404, `route:list` empty.
- `App::loadRoutes()` is the single place route files are `require`d (used by `RouteListCommand`,
  `RouteCacheCommand`, `RouteSearchCommand`, `ApiContractCommand`, `MakeOpenApiCommand`,
  `ApiTestCommand`, `MakePostmanCommand`, `Ai/Mcp/IntrospectionContract`). All production callers
  boot first, but `loadRoutes()` itself never binds the facade.
- Docs (`docs/ARCHITECTURE.md:142`, `docs/JWT.md:204-338`, `docs/PERFORMANCE.md:86,253-258`) teach
  bare `Route::get/post(...)` in route-file context — that usage is broken today.
- Risk check: no existing test both boots an `App` and uses the `Route` facade afterwards
  (only `RouteTest` uses the facade among App-booting test files, and it never boots an App),
  so binding in `boot()` is low-risk. Full suite run will confirm.

## Fix plan (bind, do NOT de-document)

1. `App::boot()`: `Route::setRouter($this->router)` — facade delegates to the App's real router
   from boot onward.
2. `App::loadRoutes()`: `Route::setRouter($this->router)` immediately before the cache check /
   `require` — the single route-loading place, so binding holds even for a caller that loads
   routes without booting, and re-binds correctly if a later App instance loads routes.

## Steps

- [x] Read `Route.php`, `App.php`, `Commands/RouteListCommand.php`, docs, existing tests.
- [x] Write regression tests (`tests/unit/RouteFacadeBindingTest.php`) — audit repro + route:list
      + boot binding + post-boot facade registration + loadRoutes-without-boot.
- [x] Run new tests on base commit → 5/5 FAIL (0 routes, "No routes defined.", facade unbound).
      Re-verified via `git stash push -- App.php`: 5 failures; stash pop restores fix.
- [x] Apply fix in `App.php` (boot + loadRoutes binding).
- [x] Re-run new tests → 5/5 PASS (16 assertions).
- [x] Routing/App/route:list suites: 139 tests / 321 assertions PASS (1 pre-existing
      mass-assignment warning in ApiCrudTest, unrelated).
- [x] PHPStan level max on touched files: [OK] No errors. phpcs on touched files: clean.
- [x] Docs: `docs/PERFORMANCE.md` benchmark snippet fixed (`new App()` → `new App(__DIR__.'..')`
      + `$app->boot()` before `Route::get`, so the shown facade usage now works). Other docs
      (ARCHITECTURE, JWT, ROUTER, SECURITY, api/Router) show facade use in route-file context,
      which works after the fix; ROUTER.md:444 manual `setRouter` example still valid.
- [x] VM restart mid-task wiped PHP/redis and the first full-suite run's output: recovered PHP
      8.4.28 from apt cache (sury php-common 2:108, sqlite3/redis/gd/zip/intl/mbstring/curl/xml/
      mysql/opcache) + redis-server 7.0.15 on 6379 (PONG). Worktree files survived intact.
- [x] Full suite re-run after recovery: 22,682 tests / 41,766 assertions, 2 failures — both
      `testDetectExistingMySQL` (RuntimeManagerTest + RuntimeManagerMutationTest). PROVEN
      pre-existing: same 2 fail on base commit with all H8 changes stashed (no MySQL server
      installed/running after the restart; nothing on 3306). Not an H8 regression.
- [x] Commit on `fix/audit-h8`; write `REPORT-h8.md`.
