# CLOSING REPORT — Lane H6: SQL injection via unvalidated operator (HIGH)

Branch: `fix/audit-h6` @ base `4543a46` (PR #114 merged). Worktree: `~/workspace/framework-review/work/v1.6.0/audit-fix/h6`
Status: **FIXED + VERIFIED. Not pushed, no PR opened, no merge, no tag (per task).**

## Finding (confirmed)
`DB/QueryBuilder.php` interpolated the operator verbatim into SQL in six methods, while `where()` already rejected bad operators via `SqlCompiler::normalizeOperator()` (allowlist `=, !=, <>, >, >=, <, <=, LIKE, NOT LIKE`, case-insensitive; anything else throws `RuntimeException('Unsupported SQL operator: ...')`).
- `whereColumn()` (line 311): operator stored verbatim; `DB/SqlCompiler.php:480-484` interpolates it into compiled SQL.
- `whereDate()` (337), `whereMonth()` (348), `whereDay()` (359), `whereYear()` (370), `whereTime()` (381): operator interpolated verbatim into a `whereRaw()` string.
- Note: the audit said "five methods" — the exact count is **six** besides `where()`: whereColumn + the five date-part methods.

## Fix (root cause, `DB/QueryBuilder.php` only — 6 lines)
Each of the six methods now calls `$this->compiler->normalizeOperator($operator)` exactly like `where()` does, placed **after** the 2-arg shorthand resolution (so the default `'='` stays valid):
- `whereColumn()`: normalize before storing the where clause.
- `whereDate/Month/Day/Year/Time()`: normalize before interpolating into the `whereRaw()` string.
No other production file changed. `ModelQueryBuilder::__call` proxies these methods to the parent `QueryBuilder`, so model queries are covered too.

## Sweep for the same bug (other operator interpolation sites)
- `addJoin()` / `DB/JoinClause.php` — already use `normalizeOperator()`. OK.
- `having()` — via `resolveOperatorAndValue()` → `normalizeOperator()`. OK.
- `orderBy()` / `orderByRaw()` — direction coerced to ASC/DESC only. OK.
- `DB/ApiQueryFilter.php` — operator allowlist, routes through `where()`. OK.
- `DB/ModelQueryBuilder.php::has()` count path — operator is coerced to `>=` unless `!=`/`<>`; never interpolated verbatim, so **no injection**. The silent coercion (e.g. `has('posts', '<', 3)` quietly becomes `>=`) is a correctness quirk only — deliberately NOT changed (out of lane scope). See Open items.

## Regression tests (new file `tests/unit/WhereOperatorInjectionTest.php`, 14 tests)
- Injection: `whereColumn('name', '= 1 OR 1=1 -- ', 'email')` and the same operator in all five date-part methods (3-arg form) now throw `RuntimeException` / `Unsupported SQL operator`.
- Legitimate operators: all 11 accepted forms (`=, !=, <>, >, >=, <, <=, LIKE, NOT LIKE`, lowercase `like`/`not like`) still work in all six methods (compiled-SQL assertions for the date-part methods, since SQLite has no MONTH/DAY/YEAR functions; executed semantics checks for whereColumn and whereDate).
- 2-arg shorthand still defaults to `=`; `where()` control still throws.
- **Fail-before verified on the base commit:** 6 injection tests failed (whereColumn returned rows silently with no exception; the five date-part methods threw unrelated SQLite errors instead of the guard — the injection reached SQL). 5 further failures were lowercase `like` staying lowercase in compiled SQL (missing normalization).
- **Pass-after:** 14/14 OK, 149 assertions.

## How the audit reproduction behaves now (live, in-memory SQLite)
- `whereColumn('name', '= 1 OR 1=1 -- ', 'email')->get()` → `RuntimeException: Unsupported SQL operator: = 1 OR 1=1 --` (was: returned all rows).
- `whereDate('created_at', '= 1 OR 1=1 -- ', '2024-01-01')->get()` → same `RuntimeException` (was: injection reached SQL).
- Legit: `whereColumn('age', '>=', 'age')` → 2 rows; `whereDate('created_at', '=', '2024-02-15')` → 1 row (Bob).

## Verification
- New tests: **14/14 OK, 149 assertions.**
- QueryBuilder/DB suites (13 files incl. `ApiQueryFilterTest`, `ModelQueryBuilder*`, `WhereDateBindingTest`): **200 tests OK, 473 assertions**, 1 pre-existing deprecation (RawExpression in `ModelQueryBuilderAdvancedTest::testWithCount*`, unrelated).
- Full `tests/unit` with fix: **3,733 tests OK, 8,071 assertions, 5 warnings, 1 deprecation, 80 skipped, 0 failures.**
- Full `tests/unit` on base (stashed): **3,719 tests, 7,922 assertions, 2 failures, 5 warnings, 1 deprecation, 80 skipped.** The 5 warnings / 1 deprecation / 80 skipped are identical on base → pre-existing, not caused by this fix. The 2 base failures are `RuntimeManagerMutationTest::testDetectExistingMySQL` + `RuntimeManagerTest::testDetectExistingMySQL` — both assert a MySQL server is detectable, and they fail only because the VM restart wiped MySQL entirely (no mysqld, no `/var/lib/mysql`, package gone). Environmental, unrelated to H6; the fixed-tree full run (0 failures) ran before the restart while MySQL was still present. The DB subset is green on base (186 tests OK).
- PHPStan level max on `DB/QueryBuilder.php` + new test: **[OK] No errors**.
- phpcs on both touched files: **clean (exit 0)**.

## Environment incident during this lane (for the record)
Mid-task the VM restarted/was replayed: the `php` binary vanished (`/usr/bin/php` gone, packages in `iU` state) and redis disappeared. The boot replay was concurrently reinstalling sury PHP 8.4 debs (incl. `php8.4-redis`); after it finished, PHP 8.4.28 was fully restored (`pdo_sqlite` present) and all tests re-ran green. `redis-server` could NOT be restored: `apt-get update` was blocked by another process holding the apt lock (pid 1183), and `redis-server` has no installation candidate in the current lists. Redis is not needed for this lane (all tests use in-memory SQLite).

## Files changed
- `DB/QueryBuilder.php` (modified, +6 lines)
- `tests/unit/WhereOperatorInjectionTest.php` (new, 14 tests)
- `PROGRESS-h6.md`, `REPORT-h6.md` (lane bookkeeping, this directory)

## Open items
1. **2 base full-suite failures — IDENTIFIED, not blocking:** `RuntimeManagerMutationTest::testDetectExistingMySQL` + `RuntimeManagerTest::testDetectExistingMySQL`, both failing only because the VM restart wiped MySQL (no mysqld, no `/var/lib/mysql`). Environmental, unrelated to H6; the fixed-tree full run was 0 failures while MySQL was still present.
2. **`ModelQueryBuilder::has()` operator coercion** (see sweep above) — silently coerces any operator other than `!=`/`<>` to `>=`. Not a security issue, but a correctness wart worth a separate ticket/lane; deliberately left untouched here.
3. **redis-server not restored** after the VM restart (no apt candidate while lists are stale/locked). Not needed for H6 verification.
4. No push / PR / merge / tag done, per task instructions — committed on branch `fix/audit-h6` in this worktree only.
