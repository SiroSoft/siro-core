# CLI lane — closing report (audit #3 fix round)

Branch: `fix/audit3-cli`, base `6c9cb12` (verified `origin/main` still `6c9cb12` at setup).
Worktree: `~/workspace/framework-review/work/v1.6.0/audit3-fix/cli`, vendor hardlink-copied.
No push / PR / merge / tag (local branch only, per contract).

## Items fixed

### R1C-C7 (LOW) — `make:*` generators emit unparseable PHP for digit-leading names

**Root cause:** no generator validated the derived class name; `studly()` only
mangles. `make:model 123` wrote `final class 123` and exited 0.

**Fix (shared, not model-only):** new `CommandSupport::requireValidClassName()`
checks the FINAL class name (after any suffix) against `^[A-Za-z_][A-Za-z0-9_]*$`
plus a PHP reserved-word list, printing a clear error; callers return 1 before
writing anything. The reserved list was verified empirically with `php -l`
on PHP 8.4.28 (every listed word makes `final class <Word> {}` a parse error;
`enum` is deliberately absent — `final class Enum {}` lints clean).
Applied to 19 generators: model, controller, job, event, mail, factory,
listener, middleware, observer, repository, request, resource, rule, seeder,
service, webhook, agent, tool, test, crud. NOT changed (no class-name hole):
`make:migration` (anonymous class, snake filename), `make:lang` (already
H7-validated segments), `make:apikey` (DB label, not code), `make:auth` /
table commands (no user class name).

### R1C-C8 (LOW) — `new`'s scaffold copy leaks runtime files

**Root cause:** `NewCommand::copySkeleton()` excluded only a fixed list
(`storage/app/database.sqlite`, `storage/logs`, `.env*`, …); a stray root
`db.sqlite` (and any other database/log/cache file) was cloned.

**Fix:** in `copySkeleton()`, skip at any depth `*.sqlite`, `*.sqlite3`,
`*.db` (+ SQLite `-journal`/`-wal`/`-shm` sidecars) and `*.log`; skip the
whole `storage/` subtree except authored translations under `storage/lang/`
(storage is runtime-writable: caches, uploads, rate limits, backups; the
storage dirs + `.gitkeep`s are recreated by the command itself). `.env` was
already excluded and regenerated — verified no secret leaks.

### R1C-C2 (LOW) — release-check composer resolver trusts the wrong composer

**Root cause:** `scripts/release-check.php:99-177` trusted the first `composer`
on PATH with no check, silently ignored a bad explicit `$COMPOSER`, and walked
ancestors all the way to `/`.

**Fix:**
- Resolver extracted to `scripts/release-check-composer.php` (required by
  `release-check.php`) so the real resolver is unit-testable without running
  the 3-minute gate.
- Every candidate must pass `<candidate> --version` (exit 0 + a
  `Composer version X.Y` line, 10 s timeout); stubs are rejected and the
  chain moves on.
- An explicit `$COMPOSER` now takes precedence over PATH and fails loudly
  (no fall-through) when missing, unusable, or unverifiable; the gate prints
  the explicit error plus every location checked.
- The ancestor walk stops at the first directory containing `composer.json`
  or `.git` — it never leaves the repo.
- R3C-N9 chain preserved: a clean shell with no composer on PATH still
  resolves via `~/workspace/bin/composer`, and `composer audit` runs with
  0 advisories on this tree.

## Files changed

Modified (23):
- `Commands/CommandSupport.php` — `RESERVED_PHP_CLASS_NAMES` + `requireValidClassName()`
- 20 `Commands/Make*Command.php` (Agent, Controller, Crud, Event, Factory, Job,
  Listener, Mail, Middleware, Model, Observer, Repository, Request, Resource,
  Rule, Seeder, Service, Test, Tool, Webhook) — one validation call each
- `Commands/NewCommand.php` — runtime-file exclusions in `copySkeleton()`
- `scripts/release-check.php` — resolver extracted; header + composer-failure
  output updated

New (3):
- `scripts/release-check-composer.php` — the resolver (verified candidates,
  loud `$COMPOSER` failure, repo-bounded walk)
- `tests/cli/Audit3CliFixTest.php` — regression tests (see below)
- `PROGRESS-cli.md` — progress log

NOT touched: `CHANGELOG.md` / `UPGRADE.md` (docs lane owns them).
Behaviour changes for the coordinator to record are listed in
"Behaviour changes" below.

## Tests

### New regression tests — `tests/cli/Audit3CliFixTest.php`: 30 tests / 113 assertions, OK

- C7: 23 data-provider cases (every generator × `123` / `9lives`, plus
  reserved words `class` / `list`) assert exit 1, "Invalid" in output, and
  no file created; positive controls (`User`, `user_profile` → `UserProfile`,
  `user2` → `User2`) assert exit 0 + `php -l` clean.
- C8: `testNewExcludesRuntimeFiles` — source app with root `db.sqlite`,
  `data.db`, `debug.log`, `database/dump.sqlite`, `storage/app/*`,
  `storage/cache/*`, `storage/logs/*`, `storage/rate_limit/*`, `.env` with a
  secret marker; asserts none leak, templates + `storage/lang` still copy,
  generated `.env` has no source secret.
- C2: 5 tests calling the real `releaseCheckResolveComposer()` with stub
  composers — PATH stub rejected; bad `$COMPOSER` (missing path and existing
  text file) fails loudly even with a valid composer on PATH; ancestor stub
  never selected (walk never leaves the repo); valid PATH composer accepted;
  clean shell falls back to `~/workspace/bin/composer`.

### FAIL-on-base evidence (same test file, pristine `6c9cb12` worktree)

30 tests: **24 failures + 5 errors**. All 23 C7 cases failed (exit 0, files
written) and C8 failed (`db.sqlite` leaked). The 5 C2 tests errored because
`scripts/release-check-composer.php` does not exist on base; the three C2
base behaviours were proven separately with an extracted-function harness
(`/tmp/c2-base-fns.php`: PATH stub trusted; ancestor stub selected; bad
`$COMPOSER` silently ignored). Base repros for C7/C8:
`/tmp/cli-c7-repro.php`, `/tmp/cli-c8-repro.php` (all exit 0 + leaks on base,
exit 1 / clean after the fix).

### Existing suites (fixed tree)

- Cli testsuite: **697 tests / 4,349 assertions, 2 skipped — OK**
  (second run; see "Failures / flakes" for the first run).
- Related unit: `MakeCommandsTest` + `NewLiveCommandMutationTest` +
  `VersionDriftTest` + `ConsoleTest`: **85 tests / 163 assertions, 1 skipped — OK**.
- PHPStan level max: **[OK] No errors**.
- Full release gate (`php scripts/release-check.php`): **exit 0 — passed**.
  Version gate OK (1.6.0); Composer audit OK via
  `/home/hatch/workspace/bin/composer`, "No security vulnerability advisories
  found"; PHPStan OK; PHPUnit **22,882 tests / 42,585 assertions, 0 failures**
  (12 warnings / 1 deprecation / 95 skipped — same unattributed warnings as
  the R3C gate; +30 tests / +114 assertions vs R3C is this lane's 30 tests).

## Behaviour changes (for CHANGELOG/UPGRADE — docs lane)

1. `make:*` generators now reject invalid class names (digit-leading or PHP
   reserved words) with exit 1 and a clear error instead of writing
   unparseable PHP and exiting 0. Valid names are unaffected.
2. `php siro new` no longer copies database files (`*.sqlite`/`*.sqlite3`/
   `*.db` + SQLite sidecars), `*.log` files, or anything under `storage/`
   except `storage/lang/` translations into a new project.
3. `scripts/release-check.php` composer resolution: every candidate is
   `--version`-verified; an explicit `$COMPOSER` now wins over PATH and
   fails loudly when unusable (previously silently ignored); the ancestor
   walk never leaves the repository.
4. Known limitation: a bare `env -i` run as a different user than the
   workspace owner (e.g. root) no longer resolves the workspace shim — the
   ancestor walk was the only mechanism for that case, and it now fails
   loudly with the locations checked instead of running a parent
   directory's composer. No test or CI invokes the gate with `env -i`;
   the normal clean-shell case (HOME set) still resolves via the shim.

## Failures / flakes (all pre-existing, none caused by this lane)

- `CliSmallFixesTest::testTriesOverrideAppliesToRedisJobs` failed once in a
  full Cli run (shared-Redis assertion), then passed 3/3 in isolation.
  Shared-Redis interference (the queue lane works the same Redis); my diff
  touches no queue/Redis code.
- The Cli suite hung once post-restart in
  `SmokeFixServerTest::testLiveFailsFastWhenPortAlreadyInUse`:
  `LiveCommand::startServer()` claimed "Server started" on a busy port (the
  child was slow to exit under load, so the 500 ms liveness re-check passed)
  and the watch loop never re-checks child liveness, so it ran forever.
  Killed the run; re-ran green (697/4349). Pre-existing race in
  `LiveCommand`, out of scope (CLI F4–F14 / live family) — not fixed here.
- VM restart mid-task wiped PHP/redis/MySQL; recovered per `AGENTS.md`
  (sury re-add — note the downloaded `apt.gpg` is already binary, so
  `gpg --dearmor` fails on it; the keyring file itself is valid — and the
  replay installed php8.4.28 / MySQL 8.0.46 / redis itself; the apt cache
  had been purged by the replay). Post-restart: PHP 8.4.28 + extensions
  incl. pdo_sqlite, redis PONG on 6379, MySQL `8.0.46` running (fresh
  datadir, no MariaDB takeover).

## Open items

- None for this lane. The env-`env -i`-as-other-user limitation (item 4 above)
  is a deliberate, documented consequence of the repo-bounded walk; flagging
  it here rather than fixing it, since the task requires the confinement.
- No provider keys exist; this lane has no provider tests (N/A).
