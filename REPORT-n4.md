# Lane N4 — Closing Report: `ModelQueryBuilder::has()` operator coercion (audit #2 R1B N4)

Branch: `fix/audit2-n4` · Base: main `757f6691` · Date: 2026-11-30

## Finding (summary)
`DB/ModelQueryBuilder.php::has()` silently rewrote every operator except `!=`/`<>`/`>=`
to `>=` (`$safeOp = in_array($operator, ['!=','<>'], true) ? $operator : '>=';`).
`has('pets','<',2)` compiled to `COUNT >= 2` and returned Alice instead of Bob+Charlie —
silent wrong rows, no error.

## Fix (root cause, `DB/ModelQueryBuilder.php::has()` only + docblock)
- The operator is now validated up front through `SqlCompiler::normalizeOperator()`
  (H6 allow-list: `= != <> > >= < <= LIKE NOT LIKE`) and used verbatim in the COUNT
  subquery SQL. Anything outside the allow-list throws
  `RuntimeException('Unsupported SQL operator: …')`.
- Normalization happens before the `>=`+1 EXISTS fast path, so an unsupported
  operator throws even for that shape and the fast-path check sees the canonical
  operator.
- The coercion lines (`$disallowed`/`$safeOp`) are deleted; the docblock documents
  the allow-list and the throw.
- Implementation note: `QueryBuilder::$compiler` is `private` (`DB/QueryBuilder.php:54`),
  so `ModelQueryBuilder` cannot use `$this->compiler`. Widening its visibility
  would touch a file outside this lane's scope, so the fix uses
  `(new SqlCompiler())->normalizeOperator($operator)` — same namespace
  (`Siro\Core\DB`), no-arg constructor, stateless method. No behaviour difference
  vs. the shared compiler for this method.

## Files changed
- `DB/ModelQueryBuilder.php` — `has()` + docblock (11 insertions, 3 deletions).
- `tests/unit/ModelQueryBuilderHasOperatorTest.php` — NEW regression test (9 tests),
  audit's exact fixture: SQLite `:memory:`, owners Alice/Bob/Charlie, pets 2/1/0.
- No other files touched. No docs touched (see Doc impacts).

## Tests
### New regression test — `tests/unit/ModelQueryBuilderHasOperatorTest.php`
| Test | Expectation |
|---|---|
| `testHasLessThan` | `<2` → Bob, Charlie |
| `testHasEquals` | `=1` → Bob |
| `testHasGreaterThan` | `>1` → Alice |
| `testHasLessThanOrEqual` | `<=1` → Bob, Charlie |
| `testHasNotEquals` | `!=1` → Alice, Charlie |
| `testHasNotEqualsAngle` | `<>1` → Alice, Charlie |
| `testHasGreaterThanOrEqual` | `>=2` → Alice |
| `testHasDefaultIsExistenceCheck` | `has('pets')` → Alice, Bob (EXISTS fast-path guard) |
| `testHasUnknownOperatorThrows` | `~~` throws `RuntimeException` / `Unsupported SQL operator` |

- **On base (before fix): FAIL — 9 tests, 5 failures** (`<`, `=`, `>`, `<=` returned the
  audit's wrong rows; unknown operator did not throw). `!=`, `<>`, `>=`, default
  passed on base, as the audit reported.
- **After fix: OK — 9 tests, 10 assertions.**

### Related suite (DB / query builder)
17 files (`ModelQueryBuilder*`, `ModelProxyMutationTest`, all `QueryBuilder*`,
`ModelTest`, `ModelDatabaseTest`):
**248 tests, 396 assertions, OK** — 1 pre-existing deprecation (`RawExpression` in
`ModelQueryBuilderAdvancedTest::testWithCount`, `withCount` path, unrelated to `has()`).

### Full Unit suite (safety net)
**3854 tests, 8436 assertions, 1 failure, 5 warnings, 1 deprecation, 82 skipped.**
The 1 failure is `HttpSsrfTest::testStreamRedirectToLoopbackBlocked`, a live-network
test (`https://tinyurl.com/2cfu49ot`): in the full run the tinyurl hop returned HTTP 403
with a Cloudflare "Just a moment..." body instead of redirecting, so the test hard-failed
on the response; run in isolation it SKIPS (inconclusive transport error, per the test's
own docblock acknowledging this VM's flaky egress proxy). Zero code-path overlap with
`has()`. Pre-existing/flaky, not caused by this fix. (Base-check performed via patch file
`/tmp/audit2-n4/fix.patch` + `git checkout --` + `git apply` — no `git stash` used.)

## Caller audit
Only other `ModelQueryBuilder::has()`/`orHas()` callers in tests are
`ModelQueryBuilderExecuteTest` (default + `>=`) and
`ModelQueryBuilderAdvancedTest:192` (`orHas('pets','>=',2)`) — all green in the
suite run. No caller depended on the old coercion. `whereHas()`/`orWhereHas()` use
the separate `buildNestedExists()` path and are unaffected. `orHas()` delegates to
`has()`, so it inherits the validation.

## Failures / open items
- None for this finding. All acceptance criteria met.
- Out of scope / not fixed: the pre-existing flaky `HttpSsrfTest` network test
  (belongs to the HTTP/SSRF area, not this lane).

## Doc impacts
- None to `docs/` or `CHANGELOG.md` (code lanes do not edit docs per contract).
- Suggested doc note for the assembly/docs lane (not applied here): `has()` now
  throws `RuntimeException('Unsupported SQL operator: …')` for operators outside
  `= != <> > >= < <= LIKE NOT LIKE`; previously unsupported operators were silently
  treated as `>=`. If any user-facing query-builder docs list `has()` operators,
  they should state the allow-list.
