# Lane N4 — PROGRESS

Branch: `fix/audit2-n4` · Base: main `757f6691` · Worktree: `audit2-fix/n4`

## Step 1 — Read contract + finding (2026-11-30 ~12:25 ICT)
- Read `audit2-fix/CONTRACT.md` and R1B report section N4 (`audit-3round-2/reports/R1B-ai-auth-logger-db.md:175-190`).
- Confirmed bug in `DB/ModelQueryBuilder.php:271-320`: `$safeOp = in_array($operator, ['!=','<>'], true) ? $operator : '>=';` silently rewrites `<`, `=`, `>`, `<=` (etc.) to `>=`.
- Prescribed fix: route operator through `SqlCompiler::normalizeOperator()` (allow-list `= != <> > >= < <= LIKE NOT LIKE`, throws `RuntimeException('Unsupported SQL operator: …')` otherwise) and use it verbatim.
- Scoping note: `QueryBuilder::$compiler` is `private` (`DB/QueryBuilder.php:54`), so `ModelQueryBuilder` cannot use `$this->compiler`. Changing its visibility would touch a file outside this lane's scope, so the fix will use `(new SqlCompiler())->normalizeOperator($operator)` inside `has()` — same namespace (`Siro\Core\DB`), stateless method, no-arg constructor. Flagging here per contract; no shared-file change needed.
- `whereHas()`/`orWhereHas()` use a separate `buildNestedExists()` path and do not call `has()` — unaffected.
- Existing coverage: `tests/unit/ModelQueryBuilderExecuteTest.php` only probes `has('posts')` and `has('posts','>=',2)` (both take the correct paths), which is why the bug was never caught. Existing fixture there is Alice=2/Bob=1/Carol=0 posts — close to but not the audit fixture (owners/pets, Charlie).

## Step 2 — Regression test first (base, before fix)
- New file `tests/unit/ModelQueryBuilderHasOperatorTest.php` with the audit's exact fixture: `owners` Alice/Bob/Charlie, `pets` Alice=2, Bob=1, Charlie=0.
- Cases: `<2`→Bob,Charlie; `=1`→Bob; `>1`→Alice; `<=1`→Bob,Charlie; `!=1`→Alice,Charlie; `<>1`→Alice,Charlie; `>=2`→Alice; default `has('pets')`→Alice,Bob (EXISTS fast-path guard); unknown operator (`~~`) throws `RuntimeException` / `Unsupported SQL operator`.
- Status: writing the test now; will run it on base and expect failures on `<`, `=`, `>`, `<=` before applying the fix.

## Step 3 — Regression test on base: FAILS as expected (2026-11-30 ~12:28 ICT)
- `vendor/bin/phpunit tests/unit/ModelQueryBuilderHasOperatorTest.php` on base: **9 tests, 5 failures** — exactly the audit repro: `testHasLessThan` (got Alice), `testHasEquals` (got Alice,Bob), `testHasGreaterThan` (got Alice,Bob), `testHasLessThanOrEqual` (got Alice,Bob), `testHasUnknownOperatorThrows` (no exception). Passing on base: `!=`, `<>`, `>=`, default EXISTS — the paths the old code already handled.

## Step 4 — Fix applied (2026-11-30 ~12:29 ICT)
- `DB/ModelQueryBuilder.php::has()` only (+ docblock):
  - Added `$operator = (new SqlCompiler())->normalizeOperator($operator);` at the top of `has()`, before the EXISTS fast path — so an unsupported operator throws even for `('>=', 1)`-shaped calls, and the fast-path `=== '>='` check sees the canonical operator.
  - Deleted the coercion (`$disallowed`/`$safeOp` → `>=`) and now interpolates the validated `$operator` verbatim into the COUNT subquery SQL.
  - Docblock now documents the allow-list and the throw.
- No other files touched. `SqlCompiler` is in the same namespace (`Siro\Core\DB`), no-arg constructor, `normalizeOperator()` stateless — no import needed.
- Re-ran new test: **OK (9 tests, 10 assertions)**. `php -l DB/ModelQueryBuilder.php` clean.

## Step 5 — Related suite green (2026-11-30 ~12:30 ICT)
- DB/query-builder suite (17 files: all `ModelQueryBuilder*`, `ModelProxyMutationTest`, all `QueryBuilder*`, `ModelTest`, `ModelDatabaseTest`): **248 tests, 396 assertions, OK** — with 1 pre-existing deprecation (`RawExpression` in `ModelQueryBuilderAdvancedTest::testWithCount`, `withCount` path, unrelated to `has()`; matches the pre-existing deprecation noted in the R1B report).
- Caller audit: only other `ModelQueryBuilder::has()`/`orHas()` callers in tests are `ModelQueryBuilderExecuteTest` (default + `>=`, green) and `ModelQueryBuilderAdvancedTest:192` (`orHas('pets','>=',2)`, green). No caller depended on the old coercion. `whereHas()` uses the separate `buildNestedExists()` path — unaffected.
- Full Unit suite running in background as a safety net (session proc_7b1003d799da); result pending.

## Step 6 — Full Unit suite + pre-existing failure check (2026-11-30 ~12:35 ICT)
- Full Unit suite: **3854 tests, 8436 assertions, 1 failure, 5 warnings, 1 deprecation, 82 skipped**.
- The 1 failure is `HttpSsrfTest::testStreamRedirectToLoopbackBlocked` — a LIVE-network test (`https://tinyurl.com/2cfu49ot` → `Http::stream`): in the full run it got HTTP 403 with a Cloudflare "Just a moment..." body from the tinyurl hop itself, i.e. the redirector never redirected. The test's own docblock acknowledges this VM's flaky egress proxy and skips on inconclusive transport errors; run in isolation it SKIPS. Zero code-path overlap with `ModelQueryBuilder::has()`. Pre-existing/flaky, not caused by this fix.
- Base-check done without `git stash` (forbidden): saved the fix to `/tmp/audit2-n4/fix.patch`, `git checkout -- DB/ModelQueryBuilder.php`, ran the SSRF test alone (skipped — inconclusive transport), then `git apply /tmp/audit2-n4/fix.patch` and verified `normalizeOperator` is back at line 281.
- Re-ran the three `ModelQueryBuilder` files after the patch round-trip: **48 tests, 82 assertions, OK** (1 pre-existing deprecation).
- Done — writing REPORT-n4.md and committing.
