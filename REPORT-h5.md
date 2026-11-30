# H5 — AuthGuard accepts REFRESH tokens as access tokens — CLOSING REPORT

Branch: `fix/audit-h5` (base `4543a46`, PR #114 merged). Worktree: `~/workspace/framework-review/work/v1.6.0/audit-fix/h5`.
Status: **FIXED and verified. Committed on `fix/audit-h5`. Not pushed (per task instructions).**

## Finding (recap)

`Auth/AuthGuard.php::resolve()` decoded the Bearer token with `JWT::decode()` and checked only `ver` against the user's `token_version`, never `claims['type']`. A refresh token (`JWT::encodeRefresh(7, 1)`) plus a stub provider returning `token_version` 1 was accepted as an authenticated user — identical to an access token. Only the `AuthGuard` / `Request::user()` path was affected (`AuthMiddleware` and `AuthorizationServer::validateRequest()` already checked `type === 'access'`).

## Fix (root cause, single place)

- `Auth/JWT.php` — `decode()` gained an optional second parameter: `decode(string $token, ?string $expectedType = null)`. After the existing type-whitelist check (which already rejects missing/unknown types), it throws `RuntimeException('Invalid token type: expected <type> token.')` when an expected type is given and the claim mismatches. Default `null` leaves every existing caller unchanged.
- `Auth/AuthGuard.php:92` — `JWT::decode(trim($matches[1]), JWT::TYPE_ACCESS)`. The thrown exception is caught by `resolve()`'s existing `catch (\Throwable)`, which logs and returns `null` — a refresh token now yields "not authenticated", exactly like an expired or invalid token. Legitimate access-token flows are untouched (same decode path, type matches).

## Other `JWT::decode()` callers audited — no same-bug cases

- `Middleware/AuthMiddleware.php:36` — already checks `type === TYPE_ACCESS` (403). Deliberately NOT migrated to the new param: that would turn its 403 into a 401 (decode throw is caught as 401).
- `Auth/OAuth2/AuthorizationServer.php:345` (`validateRequest`) — already checks `type === TYPE_ACCESS`.
- `Commands/MakeAuthCommand.php:623` (generated `RefreshTokenService::verifyAndRotate`) — already checks `type === TYPE_REFRESH`.

## Regression tests — `tests/unit/AuthGuardRefreshTokenTest.php` (6 tests)

| Test | Result on base | Result after fix |
|---|---|---|
| `testResolveRejectsRefreshToken` — `encodeRefresh(7, 1)` + stub provider → `resolve()` null (audit reproduction) | **FAIL** (returned user array) | PASS |
| `testResolveAcceptsAccessToken` — `encodeAccess(7, 1)` + same provider → user id 7 | PASS | PASS |
| `testResolveRejectsTokenWithoutTypeClaim` — `JWT::encode([...no type...])` → null | PASS | PASS |
| `testDecodeRejectsWrongExpectedType` — `decode($refresh, TYPE_ACCESS)` throws | **FAIL** (no exception) | PASS |
| `testDecodeAcceptsMatchingExpectedType` | PASS | PASS |
| `testDecodeWithoutExpectedTypeKeepsExistingBehaviour` | PASS | PASS |

Fail-before was verified by running the new tests on the unmodified base first (2 failures, exactly the two that encode the bug). No legitimate typeless tokens exist: `decode()` already rejected them before this fix, and both `encodeAccess()`/`encodeRefresh()` always set `type` — the typeless test documents that behaviour rather than changing it.

## Verification

- New tests: **OK (6 tests, 13 assertions)** — also re-run green after the VM restart and after the stash/pop comparison cycle.
- Auth/AuthGuard/JWT suites (JWT*, AuthGuard*, AuthFixes, AuthMiddleware*, AuthOAuth2, FuzzJWT, FullLifecycle, Penetration, PenTest150, Mutation*): **OK — 709 tests, 1278 assertions, 10 skipped**.
- Full Unit suite: **3725 tests, 7935 assertions, 4 failures** — all 4 pre-existing and unrelated, proven identical on the stashed base and with the fix: 2× `testDetectExistingMySQL` (MySQL not running in this env after the restart) and 2× throttle tests (`testThrottleFailOpenAlwaysPasses`, `testThrottleDisabledAlwaysPasses`, 429 vs 200, Redis-state/order-dependent).
- PHPStan level max on touched files: **[OK] No errors**.
- phpcs on touched files: **clean (3/3 files)**.

## Audit reproduction now

`JWT::encodeRefresh(7, 1)` + stub provider (`token_version` 1) → `AuthGuard::resolve()` returns `null`, `check()` is false, `user()` is null. An access token for the same user still resolves to id 7 with `claims['type'] === 'access'`.

## Environment note (VM restart during verification)

A runtime restart mid-verification wiped PHP/MySQL and killed the first full-Unit run (no result recorded). Recovered per `~/AGENTS.md`: PHP 8.4.28 restored by the os-intent replay (all extensions incl. `pdo_sqlite`, `redis`); dead `mirror.cogentco.com` URI removed from `ubuntu.sources`; redis-server reinstalled from the apt cache (`libjemalloc2` from cache, `liblzf1` via apt) and started daemonized on 6379 (PONG). MySQL was NOT restored — it is not needed for this lane, and the 2 MySQL-detection test failures above are the visible consequence.

## Files changed

- `Auth/JWT.php` (+10/−3): `decode()` optional `$expectedType` param + mismatch rejection.
- `Auth/AuthGuard.php` (+3/−1): `resolve()` requires `TYPE_ACCESS`.
- `tests/unit/AuthGuardRefreshTokenTest.php` (new, 6 tests).
- `PROGRESS-h5.md`, `REPORT-h5.md` (this file).

## Open items

- None for H5. The 4 full-Unit failures are pre-existing environment/state issues (missing MySQL server; throttle tests) — out of this lane's scope, flagged here for the parent.
- Follow-up suggestion (not done, to avoid changing 403/401 behaviour): `AuthMiddleware` and `AuthorizationServer::validateRequest()` could later be migrated to `decode($token, JWT::TYPE_ACCESS)` for uniformity, but only with a deliberate decision about the 403-vs-401 distinction in `AuthMiddleware`.
