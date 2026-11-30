# PROGRESS — Lane H6: SQL injection via unvalidated operator

Branch: `fix/audit-h6` @ `4543a46` (PR #114 merged). Worktree: `~/workspace/framework-review/work/v1.6.0/audit-fix/h6`

## Step 1 — Triage / scope (done)
- Confirmed the bug in `DB/QueryBuilder.php`:
  - `whereColumn()` (line 311) stores `$operator` verbatim; `DB/SqlCompiler.php:480-484` interpolates it into SQL.
  - `whereDate()` (337), `whereMonth()` (348), `whereDay()` (359), `whereYear()` (370), `whereTime()` (381) interpolate `$operator` verbatim into a `whereRaw()` string.
  - `where()` (via `addWhere` → line 1602) and `having()` (via `resolveOperatorAndValue`) already route through `SqlCompiler::normalizeOperator()`, which allowlists `=, !=, <>, >, >=, <, <=, LIKE, NOT LIKE` (case-insensitive) and throws `RuntimeException('Unsupported SQL operator: ...')` otherwise.
  - Exact list is **six** methods besides `where()`: whereColumn, whereDate, whereMonth, whereDay, whereYear, whereTime (audit said "five" — it miscounted; whereColumn + the five date-part methods).
- Sweep for other operator interpolation (same-bug check):
  - `addJoin()` / `JoinClause` — already use `normalizeOperator()`. OK.
  - `orderBy()` / `orderByRaw()` — direction coerced to ASC/DESC only. OK.
  - `ModelQueryBuilder::has()` count path — operator coerced to `>=` unless `!=`/`<>`; never interpolated verbatim. No injection; silent coercion is a correctness quirk only — NOT changed (out of lane scope, reported as open item).
  - `DB/ApiQueryFilter.php` — operator allowlist + routes through `where()`. OK.
  - `ModelQueryBuilder::__call` proxies whereColumn/whereDate/etc. to parent `QueryBuilder`, so fixing `QueryBuilder` covers models too.
- Fix plan: call `$this->compiler->normalizeOperator($operator)` in all six methods, exactly like `where()` does, after the 2-arg shorthand resolution (so the shorthand default `'='` stays valid).

## Step 2 — Regression tests (writing)
- New file: `tests/unit/WhereOperatorInjectionTest.php` (in-memory SQLite, same setup as `QueryBuilderAdvancedTest`).
- Tests: injection operator `'= 1 OR 1=1 -- '` throws `RuntimeException` in all six methods (whereColumn + five date-part methods, 3-arg form); legitimate operators (`=, !=, <>, >, >=, <, <=, LIKE, NOT LIKE`, lowercase `like`/`not like`) still work in all six methods; `where()` control still throws.

## Step 3 — Fail-before verified (done)
- Ran `tests/unit/WhereOperatorInjectionTest.php` on the BASE commit (before fix): 14 tests, 6 failures + 3 errors.
  - All 6 injection tests failed: whereColumn returned rows silently (no exception); the five date-part methods threw unrelated SQLite errors (`no such function: MONTH/DAY/YEAR`, `column index out of range`) instead of the guard — i.e. the injection reached SQL.
  - 3 errors were the legitimate-operator `->get()` calls on whereMonth/Day/Year (SQLite has no MONTH/DAY/YEAR functions) — test bug, not code bug. Fixed the test to assert on compiled SQL (`toCompiled()`, as `WhereDateBindingTest` does) for the date-part methods, keeping one executed semantics check on whereDate (DATE() exists in SQLite).
  - 5 further failures were lowercase `like`/`not like` staying lowercase in compiled SQL on base — also fail-before evidence of the missing normalization.

## Step 4 — Fix applied (done)
- `DB/QueryBuilder.php` only: added `$this->compiler->normalizeOperator($operator)` in all six methods, after the 2-arg shorthand resolution (so the default `'='` stays valid):
  - `whereColumn()` line ~311: normalize before storing the where clause.
  - `whereDate()` / `whereMonth()` / `whereDay()` / `whereYear()` / `whereTime()`: normalize before interpolating into the `whereRaw()` string.
- No other files changed. `ModelQueryBuilder::__call` proxies these methods to the parent, so models are covered. `has()` coercion quirk NOT changed (out of scope — see open items).

## Step 5 — Pass-after + verification (done, except full unit suite running)
- New tests: 14/14 OK, 149 assertions.
- QueryBuilder/DB suites (13 files incl. ApiQueryFilterTest, ModelQueryBuilder*): 200 tests OK, 473 assertions, 1 pre-existing deprecation (RawExpression in `ModelQueryBuilderAdvancedTest::testWithCount*`, unrelated).
- PHPStan level max on `DB/QueryBuilder.php` + new test: `[OK] No errors`.
- phpcs on both touched files: clean (exit 0).
- Live repro script (`/tmp/audit-h6-repro.php`, in-memory SQLite): whereColumn injection → `RuntimeException: Unsupported SQL operator: = 1 OR 1=1 --`; whereDate injection → same; legit `whereColumn('age','>=','age')` → 2 rows; legit `whereDate('created_at','=','2024-02-15')` → 1 row (Bob).
- Full `tests/unit` suite: **3,733 tests OK, 8,071 assertions, 5 warnings, 1 deprecation, 80 skipped, 0 failures** (session proc_f2aa80cec42c).

## Step 6 — Full-suite comparison + environment incident (done)
- Full `tests/unit` on BASE (git stash): **3,719 tests, 7,922 assertions, 2 failures, 5 warnings, 1 deprecation, 80 skipped.** Warnings/deprecation/skipped identical on base → pre-existing. A second base re-run also showed 2 failures (7,921 assertions, 81 skipped — skipped count varies run to run).
- **2 base failures IDENTIFIED** (`/tmp/audit-h6-base-failures.txt`): `RuntimeManagerMutationTest::testDetectExistingMySQL` + `RuntimeManagerTest::testDetectExistingMySQL` — both assert a MySQL server is detectable. Cause is environmental: the VM restart wiped MySQL entirely (no mysqld, no `/var/lib/mysql`, package gone). Unrelated to H6; the fixed-tree full run (0 failures) ran before the restart while MySQL was still present. DB subset green on base (186 tests OK).
- **VM restart mid-task:** `php` binary vanished (packages `iU`), redis gone. Boot replay was reinstalling sury PHP 8.4 debs incl. `php8.4-redis`; waited for the dpkg lock to free — PHP 8.4.28 fully restored (`pdo_sqlite` present), tests re-ran green. `redis-server` NOT restorable: apt lock held by pid 1183, and no installation candidate in current lists. Not needed for this lane (SQLite-only tests).
- Note: two earlier stash-compare attempts failed spuriously (`php: command not found` in the background shell) — that was the restart wiping PHP, not a repo problem. Worktree verified intact after every stash pop.
- Note: `--display-failures` is not a valid PHPUnit 13 option (hence an earlier empty grep).

## Step 7 — Finalize (done)
- REPORT-h6.md updated with the failure identification.
- Committed on branch `fix/audit-h6`. No push / PR / merge / tag, per task.
