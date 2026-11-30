# H4 — Logger redaction fix — PROGRESS

Branch: `fix/audit-h4` @ `4543a46` (PR #114 merged). Worktree: `~/workspace/framework-review/work/v1.6.0/audit-fix/h4`.

## Step 1 — Recon (done)
- Read `Logger/LoggerInstance.php` (sanitize gate, patterns, sanitizeRecursive, sanitizeHeaders, sanitizeJsonBody, debug/security/trace).
- Read `Logger.php` facade, `Logger/LoggerInterface.php`, `tests/unit/LoggerTest.php`, `tests/unit/LoggerFacadeTest.php`, `docs/LOGGER.md` (§ sanitization lines ~191–273).
- Confirmed root causes match the finding:
  - (a) `sanitize()` gate `/\b(password|secret|token|key|auth)\b/i` never fires on `api_key`/`secret_key` (`_` is a word char, so no `\b` between `_` and `key`); `sanitizeJsonBody` body list lacks `api_key`/`apikey`/`apiKey`/`key`; headers list lacks `api-key`.
  - (b) `debug()`/`security()` `json_encode($context)` raw.
  - (c) `sanitizeJsonBody` returns non-JSON input unchanged → form-encoded bodies leak in `trace()`.
  - (d) `security()` never calls `sanitize()`.
- PHP 8.4.28 available; vendor present.

## Step 2 — Baseline reproduction (done)
Repro script `/tmp/audit-h4-repro.php`: **9/9 leaks reproduced on base** — sanitize api_key/secret_key/apikey, nested JSON api_key variants, headers Api-Key, debug()/security() context on disk, trace() form-encoded body, security() event.

## Step 3 — Fix `Logger/LoggerInstance.php` (done)
- (a) gate widened to substring matching (incl. `bearer`, `passwd`); `api_key`/`apikey`/`api-key`/`key`/`secret_key`/`secretkey`/`access_token`/`refresh_token`/`auth`/`authorization`/`bearer` added to body list; `api-key`/`apikey` added to headers list; new token-based `isSensitiveKey()`/`isSensitiveField()`/`fieldTokens()` (camelCase + separator split, so bare `key` matches `api_key`/`apiKey` but not `monkey`/`keyboard`, `pin` not `shipping`); `sanitizeHeaders()` + `trace()` query params now use it; JSON/key=value regexes extended (`secret_key`, `access_token`/`refresh_token`, `passwd`, bare `key`, `apiKey`).
- (b) new `sanitizeContext()` recursively redacts `debug()`/`security()` context before `json_encode`.
- (c) `sanitizeJsonBody()` non-JSON branch → new `sanitizeFormBody()` redacts sensitive `key=value` pairs in place, then `redactPatterns()`; `sanitizeRecursive()` now redacts any value type under a sensitive key and runs `redactPatterns()` on free-form string values.
- (d) `security()` now runs `sanitize()` on the event and redacts context.
- New private `redactPatterns()` (gate + patterns without newline escaping) so JSON/context string values keep real newlines as data.
- Repro re-run after fix: **0 leaks**.

## Step 4 — Regression tests (done)
New `tests/unit/LoggerRedactionTest.php` (11 tests, 39 assertions) — **11/11 PASS with fix**.
Fail-before verified by `git stash push -- Logger/LoggerInstance.php`: **10/11 FAIL on base** (only the lookalike guard passes on base, as expected — it guards against over-redaction). Fix restored with `git stash pop`.

## Step 5 — Verify + docs (done)
- Logger suite (LoggerTest + LoggerFacadeTest + LoggerRedactionTest): **25 tests, 65 assertions, OK**.
- Logger-adjacent sweep (LogReplay ×4, LogCommandsMutation, DebugTraceData, DebugTest, LogDebugCommands, SmokeFixLogs): **147 tests, 346 assertions, OK** (1 pre-existing risky test: `DebugTest::testLogSanitizationHidesPasswords` performs no assertions because it looks for `error-<date>.log` directly under the log dir while Logger writes daily logs to `daily/<Y-m>/` — path bug in the test, unrelated to this fix).
- PHPStan level max on `Logger/LoggerInstance.php` + `tests/unit/LoggerRedactionTest.php`: **[OK] No errors** (1 error fixed along the way: `fieldTokens()` docblock `@return array<int, string>`).
- phpcs on both touched files: **0 errors, 0 warnings** (3 line-length warnings fixed by wrapping).
- `docs/LOGGER.md`: sanitization lists updated to the fixed defaults; added notes that debug()/security() contexts are recursively redacted, non-JSON bodies are redacted per key=value pair, and the intentional scope limits (other trace fields such as `path`/`url`, object values in contexts).
- TODO: commit on `fix/audit-h4`; write `REPORT-h4.md`.
- DONE: committed as `52dff6c` on `fix/audit-h4` (5 files, +463/−34); `REPORT-h4.md` written. No push/PR/merge/tag.
