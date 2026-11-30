# Docs lane — progress (audit #3 fix round)

Base: `6c9cb12` (verified `git rev-parse origin/main` == `6c9cb126605fa1711f57cf3c0774a79d9231d831`).
Branch: `fix/audit3-docs`, worktree `audit3-fix/docs`. Vendor hardlink-copied. PHP 8.4.28.

## Verification done (before editing)

- **N1**: all 9 PR #116 behaviour changes verified against merge commit `6c9cb12`
  message + code: settle floor (`Ai/Budget/BudgetTracker.php:88-100`, `$actual =
  max($reserved, …)`); JWT `iat` rejection (`Auth/JWT.php:238-244`); `has()`
  throwing (`DB/ModelQueryBuilder.php:261-275` + `SqlCompiler::normalizeOperator`);
  weak previous secret ignored (`Auth/JWT.php:360-367,440-452`); Redis
  `regenerate()` deletes old id (`Session.php:197-211`); Gemini/Anthropic
  tool-loop wire fix (merge message H2/N2/N3; `Ai/GeminiProvider.php:50-55`
  legacy `role:"function"` passthrough comment still present in code);
  scheduler mutex key (`ScheduleTask.php:165-171` `mutexKey()`, stable identity,
  no `spl_object_id()`); `make:auth` 4 migrations (merge message + live run);
  `make:crud --force` route-block bound (merge message, `removeGeneratedRoutesBlock`).
- **N2**: re-proven live (`/tmp/docs-val.php`, `Validator::make`): `required` on
  `[]` PASSES, `integer` on `true` PASSES, `date` on `2026-02-30` PASSES,
  `image` on string PASSES, `array` on string/int PASSES, `boolean` on `"yes"`
  PASSES, unknown rule `frobnicate` PASSES, `required_if:flag,1` with int `1`
  PASSES (string `'1'` FAILS), `required` on `false` PASSES, `required` on `0`
  PASSES. Code root causes: no `image`/`array`/`boolean` strategies registered
  in `Validator.php` (`initStrategies` only registers email/numeric/integer/date/
  url/file/min/max/confirmed/in/regex); unknown rules silently skipped in
  `validateValue`; `required` only rejects `null`/`''` (trimmed strings);
  `date` uses `strtotime` (normalises 2026-02-30 → 2026-03-02); `integer` uses
  `FILTER_VALIDATE_INT` (`true` → 1); `required_if` compares `===` against the
  string param. `unique`/`exists` ARE implemented (DB count checks).
  Decision: **docs-only fix** — implementing the rules is out of scope this round.
- **D-01 partial**: `grep -rn runId Ai/` → 0 hits in PHP code; `grep -rni jsonl Ai/
  docs/AI_MCP.md` → only hit is `docs/AI_MCP.md:29` itself. `Ai/Agent.php:27-28`
  docblock says tool events are audit-logged via `Logger::security()` — no JSONL,
  no `runId`. `Ai/Mcp/McpClient.php` has no audit/runId/JSONL references.
  `docs/AI_MCP.md:1-5` states the MCP integration is the separate
  `sirosoft/mcp-server` package. Fix = re-scope the bullet to that package.
- **N3**: confirmed — `Console.php:276-277` usage/desc omit the 3 flags;
  `Commands/MakeCrudCommand.php:32-33` no-arg usage lists all six; `list` prints
  the registry `usage` string (`Console.php:984-1012`), `help` prints desc+usage
  (`printCommandHelp`, `:1093-1104`).
- **N4**: confirmed — 0 `EXPERIMENTAL` hits in `docs/CLI.md`; live help descs have
  none; marking exists only in API_SURFACE.md/CHANGELOG/UPGRADE/`config/ai.php`.
- **N6**: confirmed — `docs/SECURITY.md:152` verbatim; dead branch
  `Middleware/CsrfMiddleware.php:36-50` still `hash_equals($cookieToken,
  $headerToken)` and would pass a self-set pair if ever run; `csrf_token` only
  ever read (`:40`), never set.
- **N8**: verified live in scratch app (`/tmp/docs-auth.php`, `Console::run`
  in-process): exit 0, exactly 4 migrations with strictly increasing
  timestamps — `…_create_users_table.php` (users), `…_create_refresh_tokens_table.php`
  (refresh_tokens), `…_add_auth_fields_to_users_table.php` (users:
  email_verified_at, verification_token, password_reset_token,
  password_reset_expires_at), `…_create_jobs_table.php` (jobs + failed_jobs).
  Templates confirmed in `Commands/MakeAuthCommand.php:1008-1155`.

## Edits (in progress)

- [x] R2-N1: CHANGELOG Unreleased "Changed" + UPGRADE v1.6.0→v1.6.1
- [x] R2-N2: docs/VALIDATION.md — rule table + file-validation note (docs-only)
- [x] D-01 partial: docs/AI_MCP.md:29 re-scope to external package
- [x] R2-N3: Console.php make:crud usage/desc (all six flags)
- [x] R2-N4: EXPERIMENTAL in Console.php descs (3 Ai commands) + docs/CLI.md rows
- [x] R2-N6: docs/SECURITY.md:152
- [x] R2-N8: docs/CLI.md make:auth row + subsection; Console.php make:auth desc
- [x] New regression test tests/cli/DocsAudit3HelpTest.php (N3/N4/N8 help text)
- [x] Cli suite green; phpcs clean; commit on fix/audit3-docs

## Test evidence

- `tests/cli/DocsAudit3HelpTest.php` (4 tests, 19 assertions): **4/4 FAIL on
  base `6c9cb12`** (scratch worktree `audit3-fix/docs-base-check`, since
  removed) and **4/4 PASS after the fix**.
- Full Cli suite: **671 tests / 4255 assertions / 0 failures / 2 skipped**
  (both skips pre-existing: `CliTest::testSiroScriptExists` + 1 sibling,
  "SiroPHP skeleton not present", environment-dependent, unrelated).
- phpcs on `Console.php` + new test: 0 errors, 0 warnings (one 122-char
  line fixed during the run).
- Live spot-checks: `help make:crud` / `list` show all six flags;
  `help ai:test-connection|make:agent|make:tool` show `[EXPERIMENTAL]`;
  `help make:auth` mentions "4 migrations"; `make:auth` live run in a
  scratch app exits 0 with exactly the 4 documented migrations.
