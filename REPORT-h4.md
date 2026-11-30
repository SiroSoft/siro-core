# H4 (HIGH) — Logger redaction broken — CLOSING REPORT

Branch: `fix/audit-h4` (base `4543a46`, PR #114 merged). No push / PR / merge / tag — local commit only, per lane instructions.

## What was wrong

`Logger/LoggerInstance.php` claimed automatic sanitization, but four holes leaked secrets to disk:

- (a) `sanitize()` gate `/\b(password|secret|token|key|auth)\b/i` never fired on `api_key`/`secret_key`/`apikey` — `_` is a word character, so there is no `\b` between `_` and `key`. `sanitizeJsonBody()` redacted only `token` among the api-key variants, and `sanitizeHeaders()` had no `Api-Key` entry.
- (b) `debug()`/`security()` `json_encode()`d their `$context` raw — markers found verbatim in `debug-*.log` / `security-*.log` on disk.
- (c) `trace()` leaked form-encoded bodies verbatim — `sanitizeJsonBody()` returned non-JSON input unchanged.
- (d) `security()` never called `sanitize()` at all.

## Files changed

- `Logger/LoggerInstance.php` — the fix (see below).
- `tests/unit/LoggerRedactionTest.php` — new, 11 regression tests.
- `docs/LOGGER.md` — sanitization lists corrected to the fixed behaviour + scope notes.
- `PROGRESS-h4.md` — lane progress log (this file's sibling).

## The fix (root cause)

- **Gate:** substring matching instead of `\b...\b` (`key` as a substring covers `api_key`, `apikey`, `secret_key`, bare `key=`); added `bearer`, `passwd` to the gate. Regex patterns extended: `secret(_-)?key`, `(access|refresh)[_-]?token`, `passwd`, bare `\bkey\s*[:=]`, JSON `"apiKey"` / `"key"` / `"secret_key"` / `"access_token"` / `"refresh_token"`.
- **Token-based field matching:** new `isSensitiveKey()` / `isSensitiveField()` / `fieldTokens()` split keys on `_`, `-` and camelCase boundaries. Bare `key` now matches `api_key` / `apiKey` / `Api-Key` but NOT `monkey` / `keyboard`; `pin` matches `user_pin` but NOT `shipping`. Used by `sanitizeHeaders()`, `sanitizeRecursive()`, `sanitizeContext()`, `sanitizeFormBody()` and `trace()` query-param redaction. Default body list gained `api_key`, `apikey`, `api-key`, `key`, `secret_key`, `secretkey`, `access_token`, `refresh_token`, `passwd`, `auth`, `authorization`, `bearer`; headers gained `api-key`, `apikey`; query gained `apikey`.
- **Contexts:** new `sanitizeContext()` recursively redacts `debug()` / `security()` context before `json_encode`; string values also run through pattern redaction.
- **Form bodies:** `sanitizeJsonBody()` non-JSON branch now goes through new `sanitizeFormBody()`, which redacts sensitive `key=value` pairs in place (rest of the string byte-for-byte preserved) and then applies the generic patterns.
- **`security()`:** event string now runs through `sanitize()`; context redacted via `sanitizeContext()`.
- **`sanitizeRecursive()`:** values under a sensitive key are now redacted whatever their type (previously only strings; `{"otp": 123456}` leaked). Free-form string values get pattern redaction via new private `redactPatterns()` — same gate + patterns as `sanitize()` but without newline escaping, so a real newline inside a JSON value stays data instead of becoming a literal `\n`.
- **Redaction marker:** unchanged everywhere — `[REDACTED]` (cards still `[REDACTED-CARD]`).
- No existing logger test encoded the buggy behaviour; none needed changing.

## Verification

- Reproduction script (`/tmp/audit-h4-repro.php`, 9 checks): **9/9 leaks on base → 0 leaks after fix**.
- New regression tests `tests/unit/LoggerRedactionTest.php`: **11 tests / 39 assertions, PASS**. Fail-before verified by stashing the source fix only: **10/11 FAIL on base** (the one passing test is the lookalike guard — `monkey`/`keyboard`/`shipping` must stay visible — which also passes on base, as expected).
- Logger suite (`LoggerTest` + `LoggerFacadeTest` + `LoggerRedactionTest`): **25 tests / 65 assertions, OK**.
- Logger-adjacent sweep (LogReplay ×4, LogCommandsMutation, DebugTraceData, DebugTest, LogDebugCommands, SmokeFixLogs): **147 tests / 346 assertions, OK**, 1 pre-existing risky test (see open items).
- PHPStan level max on both touched files: **[OK] No errors**.
- phpcs on both touched files: **0 errors, 0 warnings**.
- Full gate (22k tests) NOT run in this lane; left to the release gate.

## How the audit reproduction now behaves

- `sanitize('api_key=MARKER')` → `api_key=[REDACTED]` (same for `apikey`, `api-key`, `secret_key`, bare `key`).
- `sanitizeJsonBody()` on nested JSON redacts `api_key` / `apikey` / `apiKey` / `key` at any depth, keeps `email` visible.
- `sanitizeHeaders(['Api-Key' => ...])` → `[REDACTED]` (also `X-Api-Key`).
- `debug()` / `security()` with `['api_key' => 'MARKER', ...]` write no marker to the daily log files on disk; non-sensitive context values still logged.
- `trace()` with `request_body = 'user=bob&api_key=MARKER&plan=free'` writes a trace JSON with no marker, `user`/`plan` intact.
- `security('auth.failed password=MARKER', [])` writes `[REDACTED]`, no marker.

## Intentional non-redaction left (documented in `docs/LOGGER.md`)

- Redaction covers `request_headers`, `request_body`, `response_body` and `query_params` in traces only. Other trace fields (e.g. a `path` or `url` that itself embeds a query string such as `?api_key=...`) are written as-is — callers must not put credentials there.
- Object values inside `debug()` / `security()` contexts are not introspected (only arrays/scalars); pass secrets as arrays or scalars under sensitive keys.
- `setSanitizeConfig()` still *replaces* the default lists wholesale — a custom config that omits `api_key` etc. will not redact them. That is pre-existing API behaviour, not changed in this lane.
- Matching changed from substring to token-based for structured keys: a custom field like `secret` no longer matches a key spelled `topsecret` (one token). Deliberate precision trade-off; documented via the lookalike regression test.

## Open items / notes for the parent

- Pre-existing test gap (not this lane, flagged): `tests/debug/DebugTest.php::testLogSanitizationHidesPasswords` never asserts anything — it looks for `error-<date>.log` directly under the log dir, but Logger writes daily logs to `daily/<Y-m>/`, so `file_exists()` is false and the test is reported risky. It also boots Logger against the repo root and leaves a custom sanitize config on the singleton.
- No push/PR/merge/tag done, per instructions. Commit on `fix/audit-h4` to follow this report.
