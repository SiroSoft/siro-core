# Logger lane — audit #3 fix round: REPORT

**Branch:** `fix/audit3-logger` (worktree `audit3-fix/logger`, base `6c9cb12` = merged main `6c9cb126605fa1711f57cf3c0774a79d9231d831`; `git rev-parse origin/main` verified equal at setup — no rebase needed)
**Scope:** R1B-C1–C4 (all MEDIUM) + R2-N5 doc lists (+ R2-N9 `?otp=`/`?auth=`, same fix as C1)
**No push / PR / merge / tag** (per contract). CHANGELOG.md / UPGRADE.md untouched (docs lane owns them).

## Files changed

| File | Change |
|---|---|
| `Logger/LoggerInstance.php` | All four fixes (see below) |
| `tests/unit/LoggerAudit3RedactionTest.php` | NEW — 4 regression tests, one per gap |
| `docs/LOGGER.md` | R2-N5: all three redaction lists now complete; scope paragraph corrected |
| `docs/SECURITY.md` | R2-N5: §Logger Sanitization query list + Redacted Fields table Query row now complete; scope paragraph corrected |
| `PROGRESS.md` | Lane progress notes (untracked working file, not for merge) |

## What was fixed

### C1 — query redaction list narrower than body list
`sanitizeConfig['query']` was 8 keys; it is now the full body list + `code`
(27 keys: `password, passwd, pass, token, access_token, refresh_token, otp,
secret, secret_key, secretkey, api_key, apikey, api-key, key, auth,
authorization, bearer, credit_card, credit-card, card_number, cvv, pin, ssn,
passport, session_id, sessionid, code`). This also fixes R2-N9 (`?otp=` /
`?auth=`). `code` stays query-only on purpose: `{"code":200}` in a JSON body
is a status code, not a secret. Side find (same class, fixed too): the body
list lacked `pass`, `session_id`, `sessionid` — `{"session_id":"…"}` /
`{"pass":"…"}` leaked from JSON bodies (probed count 1 each on base);
`pin` was already covered. Headers list gained `session_id` / `sessionid`.

### C2 — free-text redaction gaps
- `Authorization:` now matches any scheme as one value (`Bearer`, `Basic`,
  `Basic` base64 credentials were the highest-value row, `Digest`,
  `Negotiate`, `NTLM`); a Digest `key="value"` pair sequence is redacted
  whole (username/realm/nonce/response), not just the first token.
- Bare `Bearer: <token>` (colon form) now redacted.
- `Cookie: … session=<v>` redacted (other cookies preserved).
- New `redactSpaceSeparated()` pass: `secret <v>`, `api_key <v>`,
  `password is <v>`, `my api key is <v>`, `x-api-key <v>`. Only token-shaped
  values are redacted (≥ 8 chars + a digit / uppercase letter / symbol), so
  plain lowercase prose ("password is required", "secret santa") is left
  alone — verified live.
- Free-text `[:=]` patterns extended to plurals (`tokens?`, `secrets?`,
  `api_keys?`, `session_ids?`, `passwords?`, `otps?`, `pins?`, `keys?`) and
  to `pass`, `session=` (equals only — bare `session:` prose stays intact),
  `auth=`, `pin:`; JSON `"key":"value"` patterns extended the same way plus
  `"auth"` / `"pin"`.

### C3 — plural keys unrecognised
`isSensitiveField()` now compares singularized tokens on both sides
(`singularizeToken()`: `tokens→token`, `keys→key`, `ids→id`,
`passwords→password`, `passes→pass`; `ss`/`us` endings left alone so `pass`
never becomes `pas`, `status` is untouched). Covers JSON bodies,
`trace()` `query_params` and `request_body`. Token-based matching semantics
unchanged: `monkey` / `keyboard` / `shipping` still NOT redacted (existing
test green; new C3 test asserts `monkey` preserved).

### C4 — `request()` fields + URL fragments / `;` params
- `request()` now runs `ip`, `traceId`, `userAgent` through `sanitize()`
  (UA still truncated to 60 chars, after sanitizing).
- `redactUrl()` rewritten around a shared `redactPairs()` helper: `;` is now
  a parameter separator alongside `&` (query strings and form bodies), and
  `#fragment` key=value pairs are redacted (`#x?api_key=…`,
  `#api_key=…`); fragments without `=` are untouched. Path *segments* are
  still not redacted (documented).
- Same class in `trace()`: the `trace_id` value stored in the trace JSON is
  now pattern-redacted (the filename keeps the raw id so the trace stays
  findable).

## Tests

### New regression tests — `tests/unit/LoggerAudit3RedactionTest.php` (4 tests, 40 assertions)
All verdicts via bare-integer `substr_count()` over log files / trace JSON
on disk (never eyeballed log text).

| Test | On base `6c9cb12` | After fix |
|---|---|---|
| `testC1QueryRedactsPassAuthSessionIdOtpPin` | FAIL (count 3: request line + slow daily + slow main) | PASS, count 0 per key; `page=KEEPME` preserved |
| `testC2FreeTextRedactsBasicDigestCookieAndSpaceSeparated` | FAIL (count 1) | PASS, count 0 for all 10 markers; `theme=dark` preserved; `Authorization: Basic [REDACTED]` asserted |
| `testC3PluralKeysAreRedacted` | FAIL (count 1) | PASS, count 0 for `tokens`/`apiKeys`/trace plurals; `monkey` marker count 1 (preserved) |
| `testC4RequestFieldsAndUrlFragmentsAndSemicolons` | FAIL (count 1) | PASS, count 0 for all 7 markers; `KEEPME1`/`KEEPME2`/`Mozilla/5.0` preserved |

### Existing suites (each file run individually, all green)
- `LoggerTest` 3/3, `LoggerFacadeTest` 11/11, `LoggerRedactionTest` 12/12,
  `DocsHighAudit2Test` 16/16 (incl. D-05 Bearer tests), `LogReplayTest` 13,
  `LogReplayExecutionTest` 50, `LogReplayExtraMutationTest` 10,
  `LogReplayInteractiveTest` 17, `LogCommandsMutationTest` 10,
  `MailLogMutationTest` 5, `ApiStabilityTest` 3, `EscapedMutantsTest` 15
  (5 pre-existing skips).
- Full `tests/unit`: **exit 0 — 3894 tests, 8628 assertions, 0 failures**
  (5 warnings, 1 deprecation, 80 skipped — all pre-existing, none Logger:
  4 PHP warnings from `DatabaseCommandBranchMutationTest` (missing
  `.env.example` in worktree), 1 mass-assignment-discard warning across 17
  `MassAssignmentTest` tests (intentional), 1 `RawExpression` deprecation
  from DB tests; skips are env-dependent tests). Run on the final
  post-phpcs-fix code, 4m47s, with `--display-warnings
  --display-deprecations`.
- PHPStan level max on changed files: `[OK] No errors`. phpcs on changed
  files: clean (4 long-line hits of mine fixed by splitting lines;
  test-file formatting fixed with `phpcbf`; base file was clean).

## Behaviour changes for CHANGELOG / UPGRADE (docs lane / coordinator)
1. Query-string redaction now covers 27 keys (was 8): `pass`, `auth`,
   `session_id`, `sessionid`, `otp`, `pin`, `access_token`,
   `refresh_token`, `secret_key`, `secretkey`, `api-key`, `authorization`,
   `bearer`, `credit_card`, `credit-card`, `card_number`, `cvv`, `ssn`,
   `passport` added; `password`/`passwd` already present.
2. JSON body redaction now covers `pass`, `session_id`, `sessionid`, and
   plural keys (`tokens`, `apiKeys`, `api_keys`, `passwords`,
   `session_ids`, …).
3. Free-text redaction now covers `Authorization: Basic/Digest` (whole
   Digest pair sequence), `Cookie: … session=…`, and space-separated
   `secret <v>` / `api_key <v>` / `password is <v>` forms (token-shaped
   values only).
4. `request()` sanitizes `ip` / `traceId` / `userAgent`; URL fragments and
   `;`-separated query params are redacted; `trace()` redacts the stored
   `trace_id` value.
5. Deliberate non-changes: `{"code":…}` in JSON bodies is NOT redacted
   (status code); path-segment secrets still NOT redacted; bare `session:`
   prose and lowercase prose after space-separated keys are NOT redacted.

## Environment note — VM restart during this lane
- A runtime restart mid-lane wiped PHP/redis/MySQL and purged the apt cache
  (os-intent replay `autoclean`) and /tmp logs. The interrupted background
  full-suite re-run has no confirmed result (log file lost with /tmp).
- Recovered per `~/AGENTS.md`: sury repo re-added (key already present in
  binary form — `--dearmor` fails on it, copy as-is; duplicate
  `sury-php.sources` already existed from the replay), waited out the
  replay's apt locks, `apt-get install` php8.4 + extensions (incl.
  `php8.4-redis`, `php8.4-sqlite3`), `redis-server --daemonize yes`
  (PONG), MySQL 8.0.46 datadir verified as MySQL (no aria logs,
  `debian-5.7.flag`) and `mysqld --daemonize` started (version confirmed).
- Worktree files survived intact (`git status` unchanged). Final full-suite
  re-run on the committed code: exit 0, 3894 tests / 8628 assertions /
  0 failures (see Tests section).

## Failures / open items
- None in the logger code or tests. Open: (a) assembly/coordinator: fold
  the §Behaviour-changes list into CHANGELOG Unreleased (this lane did not
  touch CHANGELOG/UPGRADE); (b) the pre-existing full-suite warnings /
  deprecation / skips above are out of this lane's scope.
