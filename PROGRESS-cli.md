# CLI lane — progress (audit #3 fix round)

Branch: `fix/audit3-cli`, base `6c9cb12` (verified `origin/main` still `6c9cb12` at setup).
Worktree: `~/workspace/framework-review/work/v1.6.0/audit3-fix/cli`, vendor hardlink-copied.

## Base reproductions (all confirmed, before any fix)

- **C7** (`/tmp/cli-c7-repro.php`): `make:model 123`, `make:model 9lives`, `make:job 9lives`,
  `make:controller 123` all exit 0 with "Generated: ..." and the files fail `php -l`
  (`final class 123`, `final class 9lives`, `9livesJob`, `123Controller`).
- **C8** (`/tmp/cli-c8-repro.php`): `new` from a source app leaks into the scaffold:
  root `db.sqlite`, root `data.db`, root `debug.log`, `storage/app/notes.txt`,
  `storage/cache/cached.php`, `storage/rate_limit/x.json`. Already excluded on base:
  `storage/app/database.sqlite`, `storage/logs/*`, `.env` (regenerated, no secret).
- **C2** (`/tmp/c2-base-fns.php`, resolver functions extracted verbatim from base):
  PATH stub trusted blindly; ancestor walk selected parent `bin/composer`;
  bad `$COMPOSER` silently ignored in favour of the ancestor stub.

## Scope decisions

- **C7 — shared validation, not model-only.** 19 generators derive a PHP class name
  from user input via `studly()` (model, controller, job, event, mail, factory,
  listener, middleware, observer, repository, request, resource, rule, seeder,
  service, webhook, agent, tool, test, crud). All get the same check in the shared
  `CommandSupport` trait (`requireValidClassName`), validated against the FINAL
  class name (after suffixes). NOT in scope: `make:migration` (anonymous class,
  snake filename only), `make:lang` (already H7-validated segments), `make:apikey`
  (DB label, not code), `make:auth` / table commands (no user class name).
  Reserved PHP words (e.g. `class`, `list`) are rejected too — they are equally
  unparseable as class names.
- **C8 — suffix + storage rules, not just `*.sqlite`.** Exclude at any depth:
  `*.sqlite`, `*.sqlite3`, `*.db` (+ SQLite `-journal`/`-wal`/`-shm` sidecars),
  `*.log`; exclude the whole `storage/` subtree except authored translations
  under `storage/lang/` (storage is runtime-writable: caches, uploads, rate
  limits, backups; `.gitkeep`s are recreated by the command itself).
- **C2 — extract resolver into `scripts/release-check-composer.php`** (required by
  `release-check.php`) so the real resolver is unit-testable without running the
  3-minute gate. Changes: every candidate must pass `<candidate> --version`
  (exit 0 + `Composer version X.Y` in output, 10 s timeout); an explicit
  `$COMPOSER` that is missing/unusable/unverifiable fails loudly with no
  fall-through (and now takes precedence over PATH); the ancestor walk stops at
  the first directory containing `composer.json`/`.git` (never leaves the repo).
  R3C-N9 chain preserved: clean shell still resolves via `~/workspace/bin/composer`.

## Status

- [x] Setup + base repros (C7, C8, C2)
- [x] C7 fix + tests (shared `requireValidClassName` in 19 generators; reserved words too)
- [x] C8 fix + tests (suffix + storage/ rules; `storage/lang` carve-out)
- [x] C2 fix + tests (extracted resolver, `--version` verification, loud `$COMPOSER`, repo-bounded walk)
- [x] FAIL-on-base proven (same test file on pristine 6c9cb12: 24 failures + 5 errors)
- [x] Cli suite green (697/4349), related unit green (85/163), PHPStan max OK
- [x] Full release gate exit 0 (22,882 tests / 42,585 assertions, 0 failures; composer audit 0 advisories)
- [x] REPORT-cli.md + commit
- VM restart mid-task: env recovered per AGENTS.md (PHP 8.4.28, redis PONG, MySQL 8.0.46 fresh datadir).
  Flakes seen (pre-existing, not mine): Redis shared-key flake in CliSmallFixesTest;
  LiveCommand startServer liveness race hung one Cli run (killed, re-ran green).
