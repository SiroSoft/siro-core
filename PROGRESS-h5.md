# H5 — AuthGuard accepts REFRESH tokens as access tokens — PROGRESS

Branch: `fix/audit-h5` (base `4543a46`, PR #114 merged). Worktree: `~/workspace/framework-review/work/v1.6.0/audit-fix/h5`.

## Step 1 — Investigation (done)

- `Auth/AuthGuard.php:92` calls `JWT::decode($token)` and then checks only `ver` vs the user's `token_version`; it never checks `claims['type']`. Confirmed the audit reproduction path: `JWT::encodeRefresh(7, 1)` + stub `UserProvider` returning `['id' => 7, 'token_version' => 1]` → `resolve()` returns the user.
- `Auth/JWT.php::decode()` already rejects tokens whose `type` is missing or not in `{access, refresh}` (throws `RuntimeException('Invalid token type.')`), so a typeless token is already rejected at decode — no legitimate typeless tokens exist in this codebase (both `encodeAccess` and `encodeRefresh` always set `type`).
- Other `JWT::decode()` callers audited — none has the same omission:
  - `Middleware/AuthMiddleware.php:36` — checks `type === TYPE_ACCESS` after decode (returns 403). Already correct; NOT migrated to the new param because that would change its 403-vs-401 behaviour (a decode throw is caught as 401).
  - `Auth/OAuth2/AuthorizationServer.php:345` (`validateRequest`) — checks `type === TYPE_ACCESS`, returns null otherwise. Already correct.
  - `Commands/MakeAuthCommand.php:623` (generated `RefreshTokenService::verifyAndRotate`) — checks `type === TYPE_REFRESH` after decode. Already correct.
- Fix plan (root cause, single place): add optional `?string $expectedType = null` to `JWT::decode()`; when given, reject a mismatched `type` with `RuntimeException`. `AuthGuard::resolve()` calls `JWT::decode($token, JWT::TYPE_ACCESS)`. No other caller changes.

## Step 2 — Regression tests (new file `tests/unit/AuthGuardRefreshTokenTest.php`)

- `testResolveRejectsRefreshToken` — `JWT::encodeRefresh(7, 1)` + stub provider (`token_version` 1) → `resolve()` must return null. (Audit reproduction.)
- `testResolveAcceptsAccessToken` — `JWT::encodeAccess(7, 1)` + same stub provider → `resolve()` returns user id 7.
- `testResolveRejectsTokenWithoutTypeClaim` — `JWT::encode([...no type...])` → `resolve()` returns null (already rejected by `decode()`'s type whitelist; documents the behaviour).
- `testDecodeWithExpectedType` (JWT-level) — `decode($refresh, TYPE_ACCESS)` throws; `decode($access, TYPE_ACCESS)` ok; `decode($refresh, TYPE_REFRESH)` ok; `decode($access)` with no expected type still ok (back-compat for existing callers).

## Step 3 — Fail-before verified (base commit, before fix)

Ran the new tests on the unmodified base: **2 failures / 6 tests**, exactly as expected:
- `testResolveRejectsRefreshToken` FAILED — "A refresh token must not authenticate via AuthGuard. Failed asserting that an array is null." (audit reproduction confirmed live on base)
- `testDecodeRejectsWrongExpectedType` FAILED — no exception thrown (no expected-type param yet)
- Other 4 passed (access accepted; typeless already rejected by `decode()`'s whitelist; back-compat behaviour).

## Step 4 — Fix (done)

- `Auth/JWT.php` — `decode(string $token, ?string $expectedType = null)`: after the existing type-whitelist check, throws `RuntimeException('Invalid token type: expected <type> token.')` when `$expectedType` is given and mismatches. Default `null` keeps all existing callers' behaviour unchanged.
- `Auth/AuthGuard.php:92` — `JWT::decode(trim($matches[1]), JWT::TYPE_ACCESS)`. The thrown exception is caught by the existing `catch (\Throwable)` in `resolve()`, which logs and returns null — so a refresh token now yields "not authenticated", same as an expired/invalid token.
- Deliberately NOT changed: `AuthMiddleware` (already checks type, returns 403 for wrong type — migrating would downgrade that to 401), `AuthorizationServer::validateRequest()` (already checks), `MakeAuthCommand` refresh service (already checks `TYPE_REFRESH`). No other `JWT::decode()` callers exist in framework code.

## Step 5 — Verify (done, except full Unit suite running)

- New tests after fix: **OK (6 tests, 13 assertions)**.
- Auth/AuthGuard/JWT suites (filter: JWT*, AuthGuard*, AuthFixes, AuthMiddleware*, AuthOAuth2, FuzzJWT, FullLifecycle, Penetration, PenTest150, Mutation*): **OK — 709 tests, 1278 assertions, 10 skipped** (pre-existing skips).
- PHPStan level max on touched files (`Auth/JWT.php`, `Auth/AuthGuard.php`, `tests/unit/AuthGuardRefreshTokenTest.php`): **[OK] No errors**.
- phpcs on touched files: **clean (3/3 files, no errors)**.
- Full Unit testsuite: running in background (session proc_4585505df637) — result pending.

## Step 6 — VM restart mid-verification (recovery)

- A runtime restart killed the background full-Unit run before it finished (its log was 0 bytes — no result recorded; the run's effects are nil, it only reads). PHP had been wiped by the restart.
- Recovered per `~/AGENTS.md`: the os-intent replay restored PHP 8.4.28 itself (all extensions incl. `pdo_sqlite`, `redis`, `mbstring`, `curl`); removed the dead `mirror.cogentco.com` URI from `ubuntu.sources`; redis-server was NOT restored, so installed it from the apt cache (`dpkg -i redis-server` + `redis-tools` after installing cached `libjemalloc2`; `liblzf1` resolved via apt once the replay's `apt-get update` finished) and started it daemonized on 6379 (`redis-cli ping` → PONG). MySQL was also wiped — NOT restored (not needed for this lane; see pre-existing failures below).
- Re-ran the new tests post-restart: **OK (6 tests, 13 assertions)** — fix intact.
- Re-ran the full Unit suite (output to `/tmp/audit-h5-unit.log`): **3725 tests, 7935 assertions, 4 failures, 5 warnings, 1 deprecation, 80 skipped**.
- The 4 failures are PRE-EXISTING and unrelated to H5 — proven by running the same 4 tests on the stashed base and with the fix: identical results both ways (4 failures each):
  - `RuntimeManagerMutationTest::testDetectExistingMySQL` + `RuntimeManagerTest::testDetectExistingMySQL` — MySQL server is not running in this worktree env (wiped by the restart, not restored).
  - `UncoveredLinesMutationTest::testThrottleFailOpenAlwaysPasses` + `testThrottleDisabledAlwaysPasses` — throttle tests returning 429 instead of 200; Redis-state/order-dependent (one isolated base run showed only 2 failures, later back-to-back runs show the same 4 on base and with fix).
- Fix re-verified intact after the stash/pop comparison cycle (`git diff` shows only the two intended hunks); new tests green again.

## Done — ready to commit

- Files: `Auth/JWT.php`, `Auth/AuthGuard.php` (fix), `tests/unit/AuthGuardRefreshTokenTest.php` (new), `PROGRESS-h5.md`, `REPORT-h5.md`.
