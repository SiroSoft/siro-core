# M20 lane — progress

- Base `6c9cb12` verified (`git rev-parse origin/main` = `6c9cb12...`); worktree `audit3-fix/m20` on branch `fix/audit3-m20`; vendor hardlink-copied.
- Env: PHP 8.4.28, MySQL 8.0.46-0ubuntu0.24.04.5, redis PONG.
- Bug reproduced on base, live MySQL: `ERROR 1059 (42000)` for the 133-char auto index name.
- Regression tests `tests/unit/BlueprintIndexNameCapTest.php` (8 tests): FAIL on base (6 failures + 1 error), PASS after fix (8/8, 24 assertions).
- Fix in `DB/Blueprint.php`: `autoIndexName()` — cap 64 bytes, deterministic sha256-8 suffix on truncate, short names unchanged; auto names now quoted in emitted SQL. Explicit user names untouched (only quoted).
- Existing generated migrations scanned: only `uq_users_email`, `uq_refresh_tokens_jti` (short) + short raw-SQL indexes — none over-long, no migration file needed a fix.
- Gate `scripts/mysql-migration-gate.php`: PASS 13/13 on fixed tree, FAIL 9/13 (exit 1, ERROR 1059 on all 3 M20 probes) on base checkout. Scratch DB dropped in both runs.
- Related suites green: Schema/Blueprint unit 74/74, migrate CLI 66/66; PHPStan max clean on changed files. Full phpunit running.
- Pre-existing, unrelated: root `tests/SchemaTest.php` errors 6/6 identically on base (`Blueprint::getColumns()` does not exist) — not touched, out of scope.
- Gate aligned with Siro EC precedent (exit 0/1/2, TEST_DB_* fallback env, evidence JSON, autoloader guard); re-verified green 13/13 after alignment.
- Full suite: 22,860 tests / 42,492 assertions, 1 error + 2 failures — all 3 are pre-existing flakes (2 HttpSsrf live-redirector, 1 redis timing), all pass in isolation (redis one passes on base too). Full-repo PHPStan max: 0 errors.
- Base-check worktree + branch removed; scratch DB `siro_audit3_m20` dropped/absent. REPORT-m20.md written.
