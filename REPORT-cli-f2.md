# REPORT — lane cli-f2: `make:auth` on a fresh app (F2) + routes overwrite (F3)

Branch: `fix/cli-f2` (base main `757f6691`). No push / PR / merge / tag.
Worktree: `~/workspace/framework-review/work/v1.6.0/audit2-fix/cli-f2`

## What was wrong (audit CLI full-test F2 HIGH + F3 MEDIUM)
- F2: `make:auth` on a fresh app generated an `add_auth_fields_to_users_table`
  migration but no `create_users_table` migration, so the very next step it
  prints (`php siro migrate`) failed with `no such table: users`, and the jobs
  migration was never reached, so `Queue::push()` fataled with
  `no such table: jobs`.
- F3: `make:auth` replaced `routes/api.php` wholesale (a pre-existing
  `/api/health` route was deleted) and re-running it generated a second set of
  auth migrations with new timestamps.

## Files changed (scope: `Commands/MakeAuthCommand.php` + tests only)
- `Commands/MakeAuthCommand.php` (+356/−16)
  - `generateMigrations()`: now generates, in filename order, `create_users_table`
    (base columns only: id, name, email unique, password, status, token_version,
    login_attempts, locked_until, timestamps), `create_refresh_tokens_table`,
    `add_auth_fields_to_users_table`, `create_jobs_table` (Schema-based, jobs +
    failed_jobs, same columns as `make:queue-table`). Each is skipped — with an
    `Exists: ... (skipped)` line — when an existing migration already provides
    it, detected by filename suffix AND file content (`Schema::create('users'`,
    `Schema::create('refresh_tokens'`, `Schema::table('users'` +
    `verification_token`, `Schema::create('jobs'` / `CREATE TABLE IF NOT EXISTS
    jobs` for a `make:queue-table` migration). New files share one base
    timestamp with strictly increasing offsets, so create_users always sorts
    before add_auth_fields (`migrate` runs files in filename order).
  - Ordering guard found while testing the skip case: `make:migration` writes
    `Y_m_d_His` filenames, which sort AFTER `YmdHis` filenames — a pre-existing
    underscore-format create_users migration would run after a plain-format
    add_auth_fields file. `timestampPlan()` makes this run's files follow the
    existing create-users file's timestamp format and start after its
    timestamp.
  - `updateRoutes()`: missing file → full template (unchanged); file already
    containing `AuthController` → skip (unchanged); otherwise MERGE — existing
    content is kept verbatim, missing `use` imports (AuthController,
    CorsMiddleware, JsonMiddleware) are inserted after `declare`, and the auth
    `/api` group is appended using the file's own router style (`$app->router`
    preferred, `$router` fallback). A second `/api` group is safe:
    `Router::group()` restores prefix/middleware after the callback.
- `tests/cli/MakeAuthFreshAppTest.php` (new, 4 tests, 57 assertions) — see below.
- `PROGRESS-cli-f2.md`, `REPORT-cli-f2.md` (this file) — lane bookkeeping, not
  framework code.

## Regression tests (new file `tests/cli/MakeAuthFreshAppTest.php`)
- `testFreshAppMakeAuthThenMigrateSucceedsAndQueueWorks` — fresh app:
  `make:auth` exit 0, exactly 4 migrations (1 each), create_users sorts before
  add_auth_fields, `migrate` exit 0, users/refresh_tokens/jobs/failed_jobs exist,
  users has all 14 columns incl. the 4 auth fields, `Queue::push()` inserts a job.
- `testMakeAuthPreservesExistingRoutes` — pre-existing `/api/health` survives,
  all auth routes added, merged file passes `php -l`.
- `testRerunningMakeAuthDoesNotDuplicateMigrationsOrClobberRoutes` — second run:
  still 4 migrations, routes file byte-identical, `/auth/login` appears once.
- `testMakeAuthSkipsCreateUsersWhenOneAlreadyExists` — app that already ran
  `make:migration create_users_table` (underscore format): no duplicate
  create_users migration, add_auth_fields still sorts after it, `migrate` exit 0.
- FAIL-on-base verified: command file reverted to HEAD via a patch file
  (`/tmp/audit2-cli-f2/makeauth-fix.patch`, no `git stash`), **all 4 tests
  FAILED**; patch re-applied, **all 4 PASS**.

## End-to-end scratch-app verification (`/tmp/audit2-cli-f2/app-fresh`)
Separate-process Console runner, file SQLite DB, pre-existing `/api/health`:
`make:auth` exit 0 → `migrate` exit 0 (4/4 migrated) → `Queue::push()` OK
(jobs=1; users/refresh_tokens/jobs/failed_jobs all exist) → `route:list` shows
`/api/health` plus all 8 auth routes → re-run `make:auth`: still 4 migrations,
routes md5 unchanged, `migrate` exit 0 ("Nothing to migrate").

## Test counts
- New tests: 4 tests / 57 assertions — PASS after fix, FAIL on base.
- Cli suite: **667 tests / 4236 assertions / 0 failures / 2 skipped** (base was
  663; +4 new; same 2 skips as the audit report).
- Unit `MakeCommandsTest`: 43/43 OK. Cli `MakeCommandsTest`: 39/39 OK.
- PHPStan level max on `Commands/MakeAuthCommand.php`: no errors.
- phpcs on both changed files: 0 errors, 0 warnings.

## Failures
None. No flakes observed.

## Open items / limitations
- A create-users migration with NO timestamp prefix (e.g. a hand-written
  `create_users_table.php`) still sorts after the generated `2...`-prefixed
  add_auth_fields file, so `migrate` would fail in that corner. All framework
  generators timestamp their files, so this is a hand-crafted-file edge only;
  left as a documented limitation rather than inventing a non-timestamped
  filename scheme.
- Detection of "an existing users table" is via migration files (the source of
  truth for `migrate`), not a live-DB probe — a hand-created table with no
  migration is out of scope. The generated create uses `CREATE TABLE IF NOT
  EXISTS`, so it is harmless if the table already exists.
- Live-provider verification: none needed (no provider involved).

## Doc impacts
- None made (code lanes do not edit docs). Doc note for the assembly/coordinator:
  `docs/CLI.md` could mention that `make:auth` now also creates the users and
  jobs tables and merges (rather than overwrites) `routes/api.php`, and is safe
  to re-run. No doc file was changed by this lane.
