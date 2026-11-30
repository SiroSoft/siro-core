# PROGRESS — docs-high lane (`fix/audit2-docs-high`)

Worktree: `~/workspace/framework-review/work/v1.6.0/audit2-fix/docs-high`, base `757f6691`.
Temp: `/tmp/audit2-docs-high/`. Env: PHP 8.4.28, redis PONG.

## Decisions (per D-item)

| # | Decision | Why |
|---|----------|-----|
| D-01 | DOC re-scope: delete "redacted JSONL audit log" from CHANGELOG v1.6.0; state the true trail (`[SECURITY]` lines via `Logger::security()` on `ai.tool.blocked`/`ai.tool.executed`, not JSONL, not HMAC-chained). | Wiring `Ai/Agent.php` into `Audit::log()` would touch the h2 lane's owned file (CONTRACT ownership); the accepted alternative is deleting the claim. |
| D-02 | DOC delete fallback section + CODE remove dead Origin/Referer reads in `CsrfMiddleware.php` (no lane owns it; task explicitly asks). Keep the stateless branch code itself (removing it would change the exception-path 419 behaviour); doc states truthfully: session-based CSRF only, no working stateless fallback, no `csrf_token` cookie is ever set. | Implementing the fallback properly (set cookie + validate Origin/Referer) is a new behaviour surface, not a root-cause fix of a false claim; `Session::start()` never returns false so the branch is unreachable in practice. |
| D-03 | CODE FIX: `JWT::decode()` rejects a token with missing/non-numeric/`<=0` `iat`. Doc updated to the remaining true lenient semantics (`exp == now` accepted; `iss` set on encode, never checked on decode). | BC impact is nil for framework-issued tokens: `encodeAccess`/`encodeRefresh` always set `iat`. Externally minted tokens without `iat` are non-conforming to the documented contract. |
| D-04 | CODE FIX both sub-items: (a) `rotateKey()` writes `$_ENV`/`$_SERVER` (in addition to `putenv`) for `JWT_SECRET`, `JWT_KEY_VERSION`, and `JWT_PREVIOUS_SECRET` (= old secret, in-process only — NOT written to the `.env` file, preserving the existing test asserting the old secret is absent from the file; cross-process grace still needs the operator to set `JWT_PREVIOUS_SECRET`); validates the new secret with the same strength rules as `secret()` before rotating. (b) `previousSecret()` applies the same strength rules; a weak/placeholder previous secret is ignored (never trusted). Docs updated to match. | Makes the documented rotation actually work in-process instead of being a silent no-op; strength-checking the previous secret closes the 5-char-`short` hole. |
| D-05 | CODE FIX N5 + N6, then doc scoping. N5: `request()`/`slowRequest()` redact the query string (same sensitive-key list as trace `query_params`). N6: the `Authorization:` pattern matches `Bearer <token>` as one value and runs before the standalone `Bearer` pattern, so the secret is redacted, not the word `Bearer`. Docs scoped to the true per-path behaviour. | Code leaks are the root cause; the blanket doc claim cannot stand until they are fixed. Verified with integer `substr_count` probes (tool-output layer masks secrets in displayed output). |
| D-06 | CODE FIX: `Session::regenerate()` deletes the old id on the Redis driver too (`deleteFromRedis` for the old id). Doc claim then true as written. | One-line root-cause fix; the doc claim is the correct behaviour. |
| D-07 | DOC re-scope only: HTTPS/HSTS is the deployer's responsibility; session cookies carry `Secure`. | No HTTPS enforcement exists in the framework; nothing to fix in code. |

## Steps

- [x] Read CONTRACT.md, R2 D-01–D-07, R1B N5/N6, and the code/docs in question.
- [x] Reproduce each code failure on base (probes in `/tmp/audit2-docs-high/`).
- [x] Fix code (LoggerInstance N5/N6, JWT D-03/D-04, Session D-06, CsrfMiddleware dead reads).
- [x] Re-scope docs (CHANGELOG, SECURITY, JWT, LOGGER, THREAT_MODEL).
- [x] Add regression tests (new file `tests/unit/DocsHighAudit2Test.php`); verify FAIL on base / PASS after.
- [x] Run logger/session/JWT suites; record counts.
- [x] Write REPORT-docs-high.md; commit on `fix/audit2-docs-high`.

## Final results

- New regression file `tests/unit/DocsHighAudit2Test.php`: 16 tests / 44 assertions — 13 fail on base, 16/16 pass after.
- Related suites: 399 tests / 651 assertions, OK.
- Full Unit suite: 3,861 tests / 8,470 assertions, 1 failure — `HttpSsrfTest::testStreamRedirectToLoopbackBlocked`, passes in isolation, live-network flake, zero lines of `Http.php` in this diff.
- PHPStan on the 4 changed PHP files: OK, no errors.
- Course correction recorded above (rotateKey new-secret validation dropped; one existing test given an `iat`).

## Course correction (30 Nov, after first suite run)

First run of the related suites: 399 tests, 3 errors — all from two of my
own strictness additions, not from the audit fixes:
1. `rotateKey()` new-secret strength validation broke 2 existing tests that
   rotate 29/30-char secrets (`JWTDeepMutationTest::testRotateKeyNonexistentFileStillWorks`,
   `JWTExtraMutationTest::testRotateKeyWithOldAndNewSecrets`). Validating the
   new secret in `rotateKey()` is a behaviour change outside D-04's finding
   (D-04 asks for the in-process fix + previous-secret strength check).
   DROPPED the validation; strength is still enforced by `secret()` at
   sign/verify time. New regression test pins that instead
   (`testRotateKeyWithWeakNewSecretStillEnforcedAtUse`). Docs updated to say
   so. The previous-secret strength check (M11) stays and breaks nothing.
2. `decode()` rejecting a missing `iat` broke
   `JWTExtraMutationTest::testBlacklistExpiredNotRevoked`, which hand-builds
   a payload without `iat` (incidental — the test is about blacklist
   expiry, not `iat` leniency). Updated that one test to include
   `'iat' => time()`; the `iat` rejection itself stays (it IS the D-03 fix).
- After the correction: related suites 399 tests / 651 assertions, OK.
- PHPStan (level max, config) on the 4 changed PHP files: OK, no errors.
- Full Unit suite running in background (`/tmp/audit2-docs-high/unit-full.log`).
