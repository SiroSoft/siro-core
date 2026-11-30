# Docs lane — closing report (audit #3 fix round)

- **Branch:** `fix/audit3-docs` (worktree `audit3-fix/docs`), base `6c9cb12`
  (verified `git rev-parse origin/main` == `6c9cb126605fa1711f57cf3c0774a79d9231d831`
  before creating the worktree; main had not moved).
- **Scope:** R2-N1, R2-N2, D-01 partial, R2-N3, R2-N4, R2-N6, R2-N8. No push,
  PR, merge, or tag. `docs/LOGGER.md` untouched (logger lane owns it).
- **Env:** PHP 8.4.28 present; no VM-restart recovery needed. Vendor
  hardlink-copied, never symlinked. PHPUnit always run with `< /dev/null`.
  No `git stash` used anywhere (base-direction proof used a scratch
  worktree, since removed).

## Files changed

| File | Change |
|---|---|
| `CHANGELOG.md` | Unreleased (v1.6.1): new **"Changed"** section listing all 9 PR #116 behaviour changes, with the settle floor and `iat` rejection called out as silent changes |
| `UPGRADE.md` | v1.6.0 → v1.6.1 extended beyond H1: "Silent changes — check before deploying" (settle floor, `iat` rejection) + "Other changes" (all 7 remaining) |
| `docs/VALIDATION.md` | Rule table rewritten to the truth; new "Known limitations" section; file-validation `image` claim corrected; `avatar` example annotated |
| `docs/AI_MCP.md` | :29 bullet re-scoped: the `runId`/JSONL audit log is behaviour of the separate `sirosoft/mcp-server` package, not siro-core (0 references in this repo) |
| `docs/SECURITY.md` | :152 "Both strategies return HTTP 419" replaced with the truth (one strategy; dead fallback branch described, including that it would pass a self-set cookie+header pair if ever run) |
| `docs/CLI.md` | `[EXPERIMENTAL]` on the `make:agent`, `make:tool`, `ai:test-connection` rows; `make:auth` row + new "make:auth — the 4 migrations it creates" subsection |
| `Console.php` | `make:crud` usage/desc now list all six flags; `[EXPERIMENTAL]` in the 3 Ai command descs; `make:auth` desc mentions "4 migrations" |
| `tests/cli/DocsAudit3HelpTest.php` | **New** — 4 regression tests (N3/N4/N8 help text) |

## What was verified against the code (not copied blindly from the audit)

- **N1** — every one of the 9 items checked against merge commit `6c9cb12`
  (message + code): settle floor (`Ai/Budget/BudgetTracker.php:88-100`,
  `$actual = max($reserved, …)`); `iat` rejection (`Auth/JWT.php:238-244`);
  `has()` throwing (`DB/ModelQueryBuilder.php:261-275`); weak previous
  secret ignored (`Auth/JWT.php:360-367,440-452`); Redis `regenerate()`
  deleting the old id (`Session.php:197-211`); Gemini/Anthropic wire fix
  (merge message H2/N2/N3); scheduler mutex key (`ScheduleTask.php:165-171`,
  stable identity, no `spl_object_id()`); `make:auth` 4 migrations (merge
  message + live run); `make:crud --force` route-block bound (merge message).
- **N2** — re-proven live (`/tmp/docs-val.php`, `Validator::make`):
  `required` on `[]` PASSES, `integer` on `true` PASSES, `date` on
  `2026-02-30` PASSES, `image`/`array`/`boolean`/unknown rule all PASS,
  `required_if:flag,1` with int `1` PASSES (string `'1'` FAILS), `required`
  on `false` PASSES. Root causes in code: no `image`/`array`/`boolean`
  strategies registered (`Validator.php::initStrategies`); unknown rules
  silently skipped in `validateValue()`; `required` only rejects
  `null`/`''`; `date` uses `strtotime` (normalises 2026-02-30);
  `integer` uses `FILTER_VALIDATE_INT` (`true` → 1); `required_if`
  compares `===` against the string param. `unique`/`exists` ARE
  implemented (DB count checks) and are documented as such.
  **Docs-only fix — implementing the rules is out of scope this round
  (stated explicitly here, as tasked).**
- **D-01 partial** — `grep -rn runId Ai/` → 0 hits in PHP code;
  `grep -rni jsonl Ai/ docs/AI_MCP.md` → only hit is `AI_MCP.md:29`
  itself. `Ai/Agent.php:27-28` docblock says tool events are audit-logged
  via `Logger::security()` — no JSONL, no `runId`. `Ai/Mcp/McpClient.php`
  has no audit/runId/JSONL references.
- **N6** — dead branch `Middleware/CsrfMiddleware.php:36-50` still
  `hash_equals($cookieToken, $headerToken)`; `csrf_token` only ever read
  (`:40`), never set.
- **N8** — verified live in a scratch app (`Console::run` in-process,
  exit 0): exactly 4 migrations with strictly increasing timestamps —
  `…_create_users_table.php` (users), `…_create_refresh_tokens_table.php`
  (refresh_tokens), `…_add_auth_fields_to_users_table.php` (users:
  `email_verified_at`, `verification_token`, `password_reset_token`,
  `password_reset_expires_at`), `…_create_jobs_table.php` (jobs +
  `failed_jobs`). Templates confirmed in
  `Commands/MakeAuthCommand.php:1008-1155`; skip detection is filename
  suffix OR content (`Schema::create('users'` etc.), so the CLI.md
  re-run wording is accurate.
- **N3/N4** — `list` prints the registry `usage` string and `help`
  prints desc+usage (`Console.php:984-1012`, `printCommandHelp`
  `:1093-1104`); live help output spot-checked after the fix for all
  five commands.

## Tests

- `tests/cli/DocsAudit3HelpTest.php` — **4 tests / 19 assertions**:
  **4/4 FAIL on base `6c9cb12`** (proven in a scratch base worktree,
  since removed) and **4/4 PASS after the fix**.
- Full **Cli suite: 671 tests / 4255 assertions / 0 failures / 2 skipped**.
  Both skips are pre-existing and environmental
  (`CliTest::testSiroScriptExists` + 1 sibling, "SiroPHP skeleton not
  present"), unrelated to this change.
- phpcs on `Console.php` + new test file: **0 errors, 0 warnings**
  (one 122-char line fixed during the run).
- `php -l Console.php`: clean.

## Open items / notes for the coordinator

- **N2 is docs-only by design.** The validator rules themselves are still
  unimplemented; if a later lane implements them, `docs/VALIDATION.md`
  (table + "Known limitations" + `avatar` example) must change with the
  fix. The doc now says this explicitly.
- **D-26 (`docs/SECURITY.md:17` "redacted audit records") not touched** —
  same external-package claim class as the AI_MCP.md:29 bullet, but not
  in this lane's assigned items.
- The Gemini code comment still describing the legacy `role:"function"`
  passthrough (`Ai/GeminiProvider.php:32,50-55`) is R2-N7, code-comment
  only, not in this lane's items — left alone.
- `CHANGELOG.md` Unreleased still carries the pre-existing D-12/D-20
  falsehoods in the v1.6.0 "Added" entry ("validated with `Validator.php`",
  "embeddings + `SimilaritySearch`") — out of scope for this lane's items.
- Progress log: `PROGRESS-docs.md` in this worktree.
