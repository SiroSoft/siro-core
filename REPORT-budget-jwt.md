# Audit #3 Fix — budget-jwt lane (R1B-C5, R1B-C6, R1B-C8)

- **Branch:** `fix/audit3-budget-jwt` (worktree `audit3-fix/budget-jwt`)
- **Base:** merged main `6c9cb12` (verified `git rev-parse origin/main` = `6c9cb126605fa1711f57cf3c0774a79d9231d831` before creating the worktree; main had not moved)
- **Status:** DONE — all three fixes implemented, regression tests fail on base / pass after, full suite + PHPStan green. No open items except the out-of-scope notes below.
- **No push / PR / merge / tag.** Local branch only. CHANGELOG.md / UPGRADE.md untouched (docs lane owns them).
- **Environment incident during this lane:** a VM restart mid-work wiped PHP/redis/MySQL and killed the in-flight full-suite re-run (no confirmed result; `/tmp` log lost). Env recovered per `~/AGENTS.md` — the os-intent replay restored PHP 8.4.28 + extensions, redis-server, mysql-server-8.0; MySQL 8.0.46 started, `test_siro` DB created, all worktree files intact. Full suite re-run from scratch after recovery.

## Fixes

### C5 (LOW) — `rotateKey('tiny')` bricked JWT entirely
- **File:** `Auth/JWT.php` (`rotateKey()`)
- **Root cause:** rotation mutated state (secret + version bump to 2) with no validation; `JWT::secret()` then threw "too weak" on every sign/verify, so old and new tokens alike were rejected with no rollback.
- **Fix:** validate the new secret FIRST with the same `isWeakSecret()` rule the D-04 previous-secret check uses (≥ 32 chars, no `change_this` / `please_set` / `your_secret` placeholder). A weak secret throws `RuntimeException('Cannot rotate JWT key: new secret is too weak. Use at least 32 characters.')` before any state is mutated — version stays, old secret stays, old tokens keep verifying, new tokens keep minting. A failed rotation also leaves a passed `$envPath` file untouched. Docblock updated (it previously claimed the new secret "is not validated here").
- **Behaviour change (for CHANGELOG, docs lane):** `JWT::rotateKey()` now rejects weak new secrets instead of accepting them and breaking auth on next use. Any caller that relied on rotating to a < 32-char secret will now get an exception at rotation time.
- **Docs updated (this lane's finding touches them):** `docs/JWT.md` (rotation section) and `docs/SECURITY.md` (key-rotation bullet) both previously stated `rotateKey()` does not validate the new secret — corrected to state it validates with the same rule before mutating state.

### C6 (LOW) — `DocsHighAudit2Test` tearDown poisoned `$_ENV['JWT_ALGORITHM']`
- **File:** `tests/unit/DocsHighAudit2Test.php` (this lane owns it)
- **Root cause:** `setUp()` saved `(string) getenv('JWT_ALGORITHM')` — `''` when unset (bootstrap never sets it) — and `tearDown()` wrote that `''` back into `$_ENV` + `putenv`. `Env::get()` checks `$_ENV` first, so `JWT::algorithm()` returned `''` instead of the `HS256` default and every later JWT test in the process threw `Unsupported JWT algorithm: `.
- **Fix:** saved values are now `?string` (`null` = unset, read from `$_ENV` first, then `getenv()`); `tearDown()` restores via a helper that `unset($_ENV/$key, $_SERVER/$key)` + `putenv($key)` when the original was unset, and restores the value otherwise. Applied to all four JWT vars (`JWT_SECRET`, `JWT_KEY_VERSION`, `JWT_PREVIOUS_SECRET`, `JWT_ALGORITHM`), not just the algorithm one — the same empty-string pattern was used for all of them. `JWT::setKeyVersion()` now uses `$orig ?? '1'`.
- **Behaviour change:** test-only; no product-code behaviour change. Any other test file using the same "save as string, restore as empty" pattern would have the same bug — only this file was in scope.

### C8 (LOW) — `BudgetTracker::settle()` trusted its `$reservedTokens` argument
- **File:** `Ai/Budget/BudgetTracker.php` (`settle()`, `reserve()`, `reset()`)
- **Root cause:** `settle()` reconciled `used += max(reserved, actual) - reserved` against whatever the caller passed, never verifying that amount was reserved: `settle(-5, 100)` on a fresh tracker minted 100 tokens; `reserve(10)` + `settle(100, 500)` charged 410 instead of 500; settling the same reservation twice double-charged.
- **Fix:** per-instance outstanding-reservation ledger (`$outstandingReserved`). `reserve()` adds to it only after the atomic admission succeeds (a rejected reserve records nothing). `settle()` clamps the claimed reservation to the outstanding total and consumes it; a settle with no matching reservation is a no-op (never mints, never under-charges). `reset()` clears the ledger. The N1 settle floor is unchanged: below-estimate usage still charges the reservation, above-estimate still charges actual in full.
- **Behaviour change (for CHANGELOG, docs lane):** `settle()` is now a no-op when called with no matching prior `reserve()` on the same instance, and over-claimed reservations are clamped to what was actually reserved. Reserve and settle must be paired on one tracker instance — all in-framework callers (`Ai/Agent.php`, `Ai/ChatSession.php`) already do this; a caller that reserves on one instance and settles on another will see the settle ignored (previously it would have moved the shared counter). The counter itself stays in the shared store file; only the ledger is per-instance, so the 5-fork reserve+settle race behaviour is unchanged.
- **Scope note:** the ledger cannot catch a caller that reserves on instance A and settles on instance B, or two processes sharing one logical call — both are documented in the `settle()` docblock as the pairing contract.

## Files changed
- `Auth/JWT.php` — pre-rotation strength validation in `rotateKey()` + docblock.
- `Ai/Budget/BudgetTracker.php` — reservation ledger + `settle()` clamp/no-op + `reset()` clears ledger + docblocks.
- `tests/unit/DocsHighAudit2Test.php` — nullable save/restore with unset semantics (C6); `testRotateKeyWithWeakNewSecretStillEnforcedAtUse` rewritten as `testRotateKeyRejectsWeakNewSecretWithoutMutatingState` (old test asserted the C5 bug as correct behaviour).
- `tests/unit/JWTDeepMutationTest.php`, `tests/unit/JWTExtraMutationTest.php` — two existing rotation-mechanics tests used < 32-char secrets incidentally (`'secret_1234567890_abcdefghijk'` 29 chars; `'new_super_long_secret_12345678'` 30 chars) and broke under the intended C5 behaviour change; both now use ≥ 32-char secrets with the same assertions. Found by the full-suite run (2 errors, both this cause) and fixed.
- `tests/unit/Audit3BudgetJwtTest.php` — NEW regression tests (9 tests).
- `docs/JWT.md`, `docs/SECURITY.md` — rotation-validation claims corrected.
- NOT touched: `CHANGELOG.md`, `UPGRADE.md` (docs lane).

## Tests

### Fail-on-base / pass-after (proven in a detached base worktree at `6c9cb12`, new test file + updated `DocsHighAudit2Test` copied in)
- `Audit3BudgetJwtTest` on base: **9 tests, 7 failures** (the 2 passes are positive controls: strong-secret rotation still works; N1 settle floor). Failing on base: `testRotateKeyRejectsWeakNewSecretWithoutMutatingState`, `testRotateKeyWithWeakSecretDoesNotTouchEnvFile`, `testDocsHighAudit2TearDownRestoresUnsetJwtAlgorithm`, `testSettleWithoutReserveAddsNothing`, `testSettleWithOverClaimedReservationChargesActualInFull`, `testSettleSameReservationTwiceCannotDoubleCharge`, `testSettleOnDifferentInstanceIsIgnored`.
  - Note: the first base run of the C6 test passed spuriously because the FIXED `DocsHighAudit2Test.php` had been copied into the base worktree along with the new file; re-ran with the true base `DocsHighAudit2Test.php` restored — C6 test then failed on base (`getenv('JWT_ALGORITHM')` returned `''`, not `false`). Scratch worktree removed afterwards.
- `DocsHighAudit2Test::testRotateKeyRejectsWeakNewSecretWithoutMutatingState` on base: **1 failure** (old code accepted `'short'`).
- `Audit3BudgetJwtTest` after fix: **OK (9 tests, 43 assertions)**.
- Standalone repro `/tmp/a3bj-repro.php` — base: `rotateKey('tiny')` accepted, version 2, old+new tokens rejected; `settle(-5,100)` → 100; `settle(100,500)` after `reserve(10)` → 410; double-settle → 1000. After fix: throws "too weak", version 1, tokens fine; settle → 0 / 500 / 510-stays-510.

### Combined run (C6 end-to-end proof)
- Base: `vendor/bin/phpunit --filter 'DocsHighAudit2Test|JWTTest'` → **82 tests, 40 errors, 9 failures** (reproduced exactly as the audit reported).
- After fix: **OK (91 tests, 185 assertions)** — 82 original + 9 new `Audit3BudgetJwtTest` tests (matched by the filter).
- After the two collateral test-secret updates: re-ran the combined filter — **OK (91 tests, 185 assertions)** (re-verified; see full-suite note below).

### Related suites (after fix, stdin `< /dev/null`)
- `AiBudgetEnforcementTest|AiBudgetTest|AiBudgetZeroUsageSettleTest|AiAgentTest|Audit3BudgetJwtTest|DocsHighAudit2Test|JWTTest|AuthFixesTest`: **OK (180 tests, 483 assertions)**.
- `AiChatSessionTest|AiAgentTest|AiBudget*`: **OK (53 tests, 235 assertions)** (N1 settle-floor regressions + Agent/ChatSession budget paths).
- **Full PHPUnit suite (final tree, after recovery re-run): exit 0 — OK, 22,861 tests, 42,527 assertions, 0 errors, 0 failures, 12 warnings, 1 deprecation, 95 skipped.** (An earlier full run before the two collateral test-secret updates showed the same 12 warnings / 1 deprecation with 2 errors — both errors were the weak-secret rotation tests, now fixed. Skipped dropped 97 → 95 because the recovered env has the `test_siro` DB, so the MySQL integration tests run instead of skipping. Log: `~/workspace/a3bj-full-phpunit2.log`.)
- **Full PHPStan level max (whole project, final tree): exit 0 — [OK] No errors.** (Log: `~/workspace/a3bj-phpstan.log`.) phpcs on all changed files: **clean**.
- PHPStan on the 4 originally changed files was also run separately: [OK] No errors. (Note: a later attempt to run phpstan on two individual test files printed "No files found to analyse" — a phpstan CLI quirk, not a code issue; the full-project run covers those files and is green.)

## Failures / open items
- None open for this lane. Full `scripts/release-check.php` gate (Psalm taint, fuzz, chaos, infection ≥80% MSI, benchmarks, load test) NOT run — out of lane scope; the full PHPUnit suite + full PHPStan max + phpcs evidence above is the lane-level gate.
- No live provider key exists (per contract): provider behaviour verified with mock/fake transports only, as in the audit rounds.
- Env: PHP 8.4.28, redis PONG on 6379, MySQL 8.0.46 — recovered after a mid-work VM restart (see header). Vendor hardlink-copied, never symlinked. No `git stash` used.
