# REPORT — docs-high lane (`fix/audit2-docs-high`)

Worktree: `~/workspace/framework-review/work/v1.6.0/audit2-fix/docs-high`, base `757f6691`, branch `fix/audit2-docs-high`.
Env: PHP 8.4.28, redis on 6379 (PONG). Probes in `/tmp/audit2-docs-high/` (probe-base.php, fix.patch).

## Decision table (per D-item)

| # | Decision | Why |
|---|----------|-----|
| D-01 | DOC re-scoped. CHANGELOG v1.6.0 no longer claims a "redacted JSONL audit log"; it now states tool calls are recorded as redacted `[SECURITY]` log lines via `Logger::security()` (`ai.tool.blocked` / `ai.tool.executed`) — not JSONL, not HMAC-chained — and points at `Audit::log()` for a tamper-evident JSONL trail. | Wiring `Ai/Agent.php` into `Audit::log()` would touch the h2 lane's owned file (CONTRACT ownership); deleting the claim is the accepted alternative. |
| D-02 | DOC re-scoped + dead code removed. `docs/SECURITY.md` "Double-Submit Cookie (Stateless API)" section replaced with "No stateless (double-submit-cookie) fallback" (session-based CSRF only; no `Origin`/`Referer` validation; no `csrf_token` cookie is ever set; session failure → 419). Dead `$origin`/`$referer` reads + misleading comment removed from `Middleware/CsrfMiddleware.php`; the stateless branch itself kept (removing it would change the exception-path 419 behaviour) with a truthful comment. | Implementing the fallback properly is a new behaviour surface, not a root-cause fix of a false claim; `Session::start()` never returns false, so the branch is unreachable in practice. |
| D-03 | CODE FIXED. `JWT::decode()` now rejects a token with a missing, non-numeric, or `<= 0` `iat` (`JWT token missing required "iat" claim…`). Docs (`SECURITY.md`, `JWT.md`) now also state the remaining true leniencies: `exp == now` is accepted (only `exp < now` rejects) and `iss` is set on encode but never checked on decode. | BC impact is nil for framework-issued tokens — `encodeAccess`/`encodeRefresh` always set `iat`. Externally minted tokens without `iat` are non-conforming to the documented contract. |
| D-04 | CODE FIXED, both sub-items. (a) `rotateKey()` now writes `$_ENV`/`$_SERVER` in addition to `putenv()` for `JWT_SECRET`, `JWT_KEY_VERSION`, and `JWT_PREVIOUS_SECRET` (= old secret, in-process only — NOT written to the `.env` file, preserving the existing test asserting the old secret is absent from the file; cross-process grace still needs the operator to set `JWT_PREVIOUS_SECRET`). Verified live: after rotation `Env::get('JWT_SECRET')` returns the new secret, new-secret tokens decode, old tokens still decode via the recorded previous secret. (b) `previousSecret()` applies the same strength rules as `secret()` (≥ 32 chars, no placeholder substrings); a weak previous secret is ignored, never trusted. Docs (`SECURITY.md`, `JWT.md`) updated to match. | Makes documented rotation work in-process instead of being a silent no-op; closes the 5-char-`short` / placeholder previous-secret hole. |
| D-05 | CODE FIXED (N5 + N6) + doc scoped. N5: `request()`/`slowRequest()` now pass the path through `redactUrl()`, which redacts sensitive query-string values using the same key list as trace `query_params` (path segments and non-sensitive pairs preserved byte-for-byte). N6: the `Authorization:` pattern now matches `Bearer <token>` as one value and runs before the standalone `Bearer` pattern; on-disk line is exactly `Authorization: Bearer [REDACTED]`. Docs (`SECURITY.md` §Logger Sanitization, `LOGGER.md` §Log Sanitization) now scope redaction per path and state the residual limit (a secret in a path *segment* is not redacted). | The leaks were the root cause; the blanket claim could not stand until they were fixed. Verified with integer `substr_count` on files on disk (never eyeballed — the tool-output layer masks secrets in displayed output). |
| D-06 | CODE FIXED. `Session::regenerate()` now deletes the old id on the Redis driver too (`deleteFromRedis($oldId)`; `deleteFromRedis()` gained an optional id parameter, `destroy()` unchanged). The `THREAT_MODEL.md` claim ("regenerates ID + saves data + deletes old") is now true as written, so no doc change was needed. Verified live against Redis: old key gone, a fresh session presenting the old id sees no `user_id`. | One-line root-cause fix; the doc claim is the correct behaviour. |
| D-07 | DOC re-scoped. `THREAT_MODEL.md` 1.2 now reads "partially mitigated: session cookies carry the `Secure` flag; HTTPS/HSTS itself is the deployer's responsibility — the framework enforces no HTTPS redirect and sends no HSTS header". | No HTTPS enforcement exists in the framework; nothing to fix in code. |

## Deliberately NOT done (scope decisions)

- `rotateKey()` does **not** validate the new secret's strength. I added that check first; it broke 2 existing tests that rotate 29/30-char secrets for version/file mechanics (`JWTDeepMutationTest::testRotateKeyNonexistentFileStillWorks`, `JWTExtraMutationTest::testRotateKeyWithOldAndNewSecrets`). Validating the new secret is a behaviour change outside D-04's finding; strength is still enforced by `secret()` at sign/verify time (pinned by new test `testRotateKeyWithWeakNewSecretStillEnforcedAtUse`). Docs state this.
- D-01 wiring (`Audit::log()` from the agent) not done — `Ai/Agent.php` belongs to the h2 lane (see D-01 row).
- No changes to D-08–D-27 (out of scope per CONTRACT).

## Files changed

| File | Change |
|---|---|
| `CHANGELOG.md` | D-01 claim replaced with true `[SECURITY]`-trail wording |
| `docs/SECURITY.md` | D-02 section replaced; D-03 claim + leniencies; D-04 rotation wording; D-05 logger section scoped per path |
| `docs/JWT.md` | D-03 decode list (missing `iat` rejected) + leniencies; D-04 rotation steps |
| `docs/LOGGER.md` | D-05 scope paragraph (per-path redaction, path-segment limit) |
| `docs/THREAT_MODEL.md` | D-07 HTTPS re-scope (D-06 claim now true, unchanged) |
| `Logger/LoggerInstance.php` | N5 `redactUrl()` + use in `request()`/`slowRequest()`; N6 Authorization/Bearer pattern order + single-value match |
| `Auth/JWT.php` | D-03 `iat` required in `decode()`; D-04 `rotateKey()` writes `$_ENV`/`$_SERVER` + records previous secret; `previousSecret()` strength-checked; shared `isWeakSecret()` helper |
| `Session.php` | D-06 `regenerate()` deletes old Redis id; `deleteFromRedis(?string)` |
| `Middleware/CsrfMiddleware.php` | D-02 dead Origin/Referer reads removed; stateless-branch comment made truthful |
| `tests/unit/DocsHighAudit2Test.php` | NEW — 16 regression tests (see below) |
| `tests/unit/JWTExtraMutationTest.php` | 1-line fix: `testBlacklistExpiredNotRevoked` payload now includes `'iat' => time()` (its hand-built payload relied on the old missing-`iat` leniency; the test's intent — blacklist expiry — is unchanged) |

## Tests

New file `tests/unit/DocsHighAudit2Test.php` — 16 tests, 44 assertions:
`testChangelogNoLongerClaimsJsonlAuditLogForAgent`, `testSecurityDocNoLongerClaimsDoubleSubmitFallback`, `testCsrfMiddlewareHasNoDeadOriginRefererReads`, `testDecodeRejectsTokenWithMissingIat`, `testDecodeRejectsTokenWithZeroIat`, `testDecodeStillAcceptsFrameworkIssuedTokenAndExpEqualsNow`, `testRotateKeyTakesEffectInProcessAndPreservesOldTokens`, `testRotateKeyWithWeakNewSecretStillEnforcedAtUse`, `testWeakPreviousSecretIsNotTrusted`, `testStrongPreviousSecretStillAcceptedAfterRotation`, `testRequestLogRedactsQuerySecretsButKeepsOtherPairs`, `testSlowRequestLogRedactsQuerySecrets`, `testDebugRedactsBearerTokenAsOneValue`, `testSanitizeRedactsBareBearerAndPlainAuthorization`, `testRegenerateDeletesOldSessionOnRedis`, `testThreatModelNoLongerClaimsHttpsEnforced`.

- **FAIL on base / PASS after:** verified by saving the fix as a patch file (`/tmp/audit2-docs-high/fix.patch`, no `git stash`), reverting the 9 changed files to base, re-running: **13 failures / 16 tests** (the 3 passes on base are control/pinning tests that hold on base too: framework-issued token + `exp == now`, strong previous secret, bare-Bearer/plain-Authorization sanitize). Patch re-applied; **16/16 PASS**.
- **Related suites** (Logger + Session + JWT + CSRF + AuthFixes + AuthGuard-refresh + DocsHigh): **399 tests, 651 assertions, OK**.
- **Full Unit suite:** **3,861 tests, 8,470 assertions — 1 failure** (`HttpSsrfTest::testStreamRedirectToLoopbackBlocked`): the test hit a Cloudflare "Just a moment..." page from a live external URL during the full run. It **passes in isolation** on this tree, my diff touches zero lines of `Http.php`, and the test is live-network-dependent — a pre-existing flake, unrelated to this lane. (5 warnings, 1 deprecation, 81 skipped — as on base runs.)
- **PHPStan** (repo config, level max) on the 4 changed PHP files: **OK, no errors**.
- **Base probe** (`/tmp/audit2-docs-high/probe-base.php`, integer counts): before fix — N5 marker count 5, D-03 missing-`iat` accepted, D-04 `Env::get` still old secret, weak previous secret accepted, D-06 old Redis id alive with `user_id: 42`; after fix — marker count 0, missing-`iat` rejected, new secret live in-process, weak previous secret rejected, old Redis id deleted.

## Failures / open items

- None open in this lane. The single full-suite failure is the pre-existing flaky `HttpSsrfTest` network test above (not mine to fix in this lane).
- Residual note (not a false claim): the `CsrfMiddleware` stateless branch still exists but is effectively unreachable (`Session::start()` never fails) and no code sets the `csrf_token` cookie; the doc and the code comment now say so. Removing the branch entirely is a follow-up, not required to make any claim true.
- Residual note: `rotateKey()` does not persist `JWT_PREVIOUS_SECRET` to the `.env` file — cross-process rotation grace still requires the operator to set it (documented in code + docs).
