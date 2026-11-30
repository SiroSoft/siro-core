# PROGRESS — lane cli-f2 (fix/cli-f2)

Base: main `757f6691`. Scope: `Commands/MakeAuthCommand.php` + tests only.

## Step 1 — Read contract + audit F2/F3 (done 12:23 ICT)
- F2: `make:auth` on fresh app generates `add_auth_fields_to_users_table` but no
  `create_users_table`, so `migrate` fails (`no such table: users`); jobs migration
  never reached → `Queue::push()` fatals (`no such table: jobs`).
- F3: `make:auth` overwrites `routes/api.php` wholesale (pre-existing `/api/health`
  deleted); re-run duplicates auth migrations with new timestamps.
- Checked: `MigrateCommand` runs `*.php` sorted by filename, calls `up($pdo)`
  (extra arg harmless to zero-arg `up()`); `Schema::create` uses
  `CREATE TABLE IF NOT EXISTS`; `Router::group()` restores prefix/middleware, so a
  second `/api` group append is safe; `loadRoutes()` always binds `$app` + `$router`.

## Step 2 — Fix design (done)
- `generateMigrations()`: detect existing migrations by filename suffix AND file
  content; skip each that exists. New files get strictly increasing timestamps
  from one base in order create_users → refresh_tokens → add_auth_fields → jobs.
  Also generate `create_jobs_table` (Schema-based, jobs + failed_jobs) when none
  exists. Extra ordering guard found while testing: `make:migration` writes
  `Y_m_d_His` names, which sort AFTER `YmdHis` names, so a pre-existing
  underscore-format create_users migration would run after a plain-format
  add_auth_fields file — new files now follow the existing create-users file's
  timestamp format and start after its timestamp (`timestampPlan()`).
- `updateRoutes()`: file missing → full template (unchanged). Contains
  `AuthController` → skip (unchanged). Otherwise MERGE: keep existing content,
  add missing `use` imports after `declare`, append an auth `/api` group block
  using the file's own router style (`$app->router` preferred, `$router` fallback).

## Step 3 — Implement (done)
- `Commands/MakeAuthCommand.php`: rewrote `generateMigrations()` + `updateRoutes()`;
  added `createUsersMigrationTemplate()` (base columns only: id, name, email unique,
  password, status, token_version, login_attempts, locked_until, timestamps — the 4
  auth columns stay in the existing add_auth_fields migration),
  `jobsMigrationTemplate()`, `authRoutesBlock()`, `insertUseStatement()`,
  `scanMigrationFiles()`, `nextMigrationFilename()`, `timestampPlan()`,
  `existingCreateUsersFilename()`, `has*Migration()` detectors. `php -l` clean,
  PHPStan level max clean, phpcs clean (2 long lines of mine wrapped).

## Step 4 — Regression tests (done)
- New `tests/cli/MakeAuthFreshAppTest.php` (4 tests, 57 assertions):
  `testFreshAppMakeAuthThenMigrateSucceedsAndQueueWorks`,
  `testMakeAuthPreservesExistingRoutes`,
  `testRerunningMakeAuthDoesNotDuplicateMigrationsOrClobberRoutes`,
  `testMakeAuthSkipsCreateUsersWhenOneAlreadyExists` (uses `make:migration`'s
  underscore format — this is what caught the ordering hazard above).
- FAIL-on-base verified: patch saved to `/tmp/audit2-cli-f2/makeauth-fix.patch`,
  command file reverted to HEAD, all 4 tests FAILED; patch re-applied, all 4 PASS.

## Step 5 — End-to-end scratch app (done, /tmp/audit2-cli-f2/app-fresh)
- Separate-process Console runner (`run.php`), file SQLite DB, pre-existing
  `/api/health` route: `make:auth` exit 0 (4 migrations) → `migrate` exit 0 (4/4)
  → `Queue::push()` OK (jobs=1; users/refresh_tokens/jobs/failed_jobs all exist;
  users has all 14 columns incl. auth fields) → `route:list` shows `/api/health`
  + all 8 auth routes → re-run `make:auth`: 4 migrations still, routes md5
  unchanged, `migrate` exit 0 ("Nothing to migrate").

## Step 6 — Suites (done)
- Cli suite: 667 tests / 4236 assertions / 0 failures / 2 skipped (base was 663;
  +4 new; same 2 skips as the audit report).
- Unit `MakeCommandsTest`: 43/43 OK. Cli `MakeCommandsTest`: 39/39 OK.
- No other files touched. No push/PR/merge/tag. No `git stash` used.

## Step 7 — Commit + report (done)
- Committed on branch `fix/cli-f2`; closing report at `REPORT-cli-f2.md`.
