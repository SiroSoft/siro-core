# M20 lane — closing report

Branch `fix/audit3-m20`, worktree `~/workspace/framework-review/work/v1.6.0/audit3-fix/m20`.
Base: merged main `6c9cb126605fa1711f57cf3c0774a79d9231d831` (verified `git rev-parse origin/main` = `6c9cb12` before creating the worktree; main had not moved). No push / PR / merge / tag.

## What M20 was

`DB/Blueprint.php` auto-generated index/unique names (`idx_<table>_<cols>`,
`uq_<table>_<cols>`) with no length cap and emitted them unquoted. Audit #3
re-proved it live: a 133-char auto index name fails on MySQL 8.0.46 with
`ERROR 1059 (42000): Identifier name ... is too long`. The whole gate runs on
SQLite, so nothing caught it — a production-equivalence hole (same failure
class as SiroCommerce v0.3.10).

## Fix (code) — `DB/Blueprint.php`

- New `Blueprint::MAX_INDEX_NAME_LENGTH = 64` (bytes — the MySQL/MariaDB
  identifier limit; PostgreSQL truncates at 63 with a notice instead of
  erroring, so 64 is safe there too) and public static
  `Blueprint::autoIndexName(string $prefix, string $table, array $columns)`.
- Names that fit (≤64 bytes) are returned **unchanged** (backwards
  compatible). Longer names are truncated to 55 bytes + `_` + the first 8
  hex chars of `sha256(full candidate name)` = exactly 64 bytes — so the
  result is **deterministic** (same input → same name, every run/process)
  and **collision-free for distinct indexes** (distinct full names hash
  differently instead of colliding on a shared truncated prefix).
- Auto-generated names are now **quoted** in all four emission sites
  (`unique`/`index` × inline/standalone) via `$this->quote()` — the audit
  noted columns were quoted but index names were not.
- Explicit user-supplied names are **never renamed** (only quoted); only
  auto-generated names go through the cap. `Column::unique()` delegates to
  `Blueprint::unique()`, so it is covered by the same path. FK constraints
  get no auto name (MySQL generates one) — out of scope.
- Docblocks on `index()`/`unique()`/`autoIndexName()` describe the cap.

Example (audit repro): `idx_very_long_table_name_for_orders_…_billing_address_line_one`
(133 chars) →
`` `idx_very_long_table_name_for_orders_customer_account_re_a254b630` ``
(64 bytes), created live on MySQL 8.0.46.

## Existing generated migrations — checked, none needed fixing

Scanned every `->index(`/`->unique(` call site in non-test code plus the
generator templates and `database/migrations/`:
- `make:auth`: `uq_users_email` (15), `uq_refresh_tokens_jti` (21) — short.
- `make:queue-table` raw MySQL DDL: `idx_jobs_available`, `idx_jobs_priority` — short.
- `make:migration` template and `database/migrations/2026_11_29_082415_create_ai_conversations_tables.php`: no indexes.
- `Commands/DbWhyCommand.php:383` builds an `idx_…` string only as a
  *suggestion text* in diagnostics, never DDL — left alone.

## Gate — `scripts/mysql-migration-gate.php` (new, standalone)

Follows the Siro EC precedent (`backend/scripts/check-mysql-migrations.php`:
exit 0 PASS / 1 FAIL / 2 BLOCKED, `TEST_DB_*` env names accepted as
fallback, optional `MYSQL_GATE_EVIDENCE_FILE` JSON, autoloader guard
refusing a symlinked vendor). It does **not** touch
`scripts/release-check.php` (cli lane owns it); the coordinator wires the
invocation at assembly.

- Runs, in scratch DB `siro_audit3_m20` (default; created fresh, dropped
  afterwards unless `--keep-db`):
  1. every `database/migrations/*.php` via its real `up(PDO $db)`;
  2. Blueprint-compiled MySQL DDL mirroring the generators — make:auth
     (users/jobs/failed_jobs/refresh_tokens), make:queue-table raw DDL,
     make:migration template shape;
  3. the three M20 regression probes (long auto index inline CREATE, long
     auto unique inline CREATE, long auto index standalone CREATE INDEX
     via `compileAlter`), then verifies via `information_schema.STATISTICS`
     that the landed `idx_*` names are all ≤64 bytes.
- On failure prints the failing statement + server error and exits 1.
- Config (all optional, password never printed): `MYSQL_GATE_HOST`
  (default 127.0.0.1), `MYSQL_GATE_PORT` (3306), `MYSQL_GATE_SOCKET`
  (default `/var/run/mysqld/mysqld.sock` when it exists — stock Ubuntu
  MySQL authenticates root via auth_socket, so TCP login as root is
  refused with SQLSTATE 1698; set to `''` to force TCP),
  `MYSQL_GATE_USER` (root), `MYSQL_GATE_PASSWORD` (empty),
  `MYSQL_GATE_DATABASE` (`siro_audit3_m20`), `MYSQL_GATE_EVIDENCE_FILE`.
  `TEST_DB_HOST/PORT/USERNAME/PASSWORD` accepted as fallbacks.
- Usage: `php scripts/mysql-migration-gate.php [--keep-db]`

## Evidence (both directions proven)

Environment: PHP 8.4.28, MySQL `8.0.46-0ubuntu0.24.04.5`, redis PONG.
Scratch DB `siro_audit3_m20` only; dropped after every run (verified absent).

| Check | Base `6c9cb12` | Fixed tree |
|---|---|---|
| Regression tests `tests/unit/BlueprintIndexNameCapTest.php` (8 tests) | **6 failures + 1 error** (names 126–133 chars; `autoIndexName` missing) | **OK 8/8, 24 assertions** |
| Live repro `/tmp/m20.sql` on MySQL | `ERROR 1059 (42000)`, exit 1 | executes, index created, exit 0 |
| Gate `scripts/mysql-migration-gate.php` | **FAIL 9 passed / 4 failed, exit 1** — all 3 M20 probes `ERROR 1059`, verification check fails (no `idx_*` landed) | **PASS 13 checks, 0 failed, exit 0** — capped names on server: 6 indexes, max 64 bytes |

Base evidence was produced in a throwaway worktree at
`audit3-fix/m20-base-check` (branch `m20-base-check`, same gate script +
test file copied in, base `Blueprint.php` untouched) and the worktree +
branch were removed afterwards.

## Regression tests — `tests/unit/BlueprintIndexNameCapTest.php` (new, 8 tests)

1. `testLongAutoIndexNameIsCappedTo64Chars` (133-char fixture → ≤64)
2. `testLongAutoIndexNameIsStableAcrossRuns` (determinism)
3. `testDistinctLongIndexesGetDistinctNames` (one-char column difference → distinct capped names)
4. `testLongAutoUniqueNameIsCappedTo64Chars`
5. `testShortAutoIndexNameIsUnchanged` (`idx_users_email` byte-identical — backwards compat)
6. `testAutoIndexNameIsQuotedInMysqlCreate`
7. `testLongAutoIndexNameIsCappedInAlter` (standalone `CREATE INDEX`)
8. `testAutoIndexNameHelperIsDeterministicAndCapped` (public helper incl. short-name identity)

## Existing suites

- Schema/Blueprint unit: `tests/unit/SchemaTest.php` +
  `BlueprintMutationTest` + `SchemaDatabaseTest` + cap test — **OK 74 tests,
  146 assertions**.
- Migration CLI: `MigrateForceRecordTest` + `MigrateFreshProdGuardTest` +
  `MigrateFreshRerecordTest` + `DBCliCommandsTest` — **OK 66 tests,
  115 assertions**.
- Full PHPUnit: **22,860 tests / 42,492 assertions, 1 error + 2 failures,
  12 warnings, 1 deprecation, 97 skipped** — all three non-passes are
  pre-existing flakes, none caused by this lane (re-run in isolation → pass):
  - `HttpSsrfTest::testRedirectToLoopbackBlocked301` +
    `testRedirectLoopbackFollowedWhenPrivateIpAllowed` — live public
    redirector through the flaky VM egress proxy (Cloudflare 403 /
    connection reset); the same flake class R3C documented. Both OK in
    isolation (2 tests, 3 assertions).
  - `CliSmallFixesTest::testTriesOverrideAppliesToRedisJobs` — Redis
    retry-timing flake in the full run; OK in isolation on **both** base
    and the fixed tree.
- PHPStan level max, **full repo: [OK] No errors** (exit 0).
- Pre-existing, unrelated, untouched: root `tests/SchemaTest.php` errors
  6/6 identically on base (`Blueprint::getColumns()` does not exist) —
  stale legacy test, out of scope for this lane.

## Files changed (3)

- `DB/Blueprint.php` (+~50/−6): cap + hash-suffix helper + quoting.
- `scripts/mysql-migration-gate.php` (new, ~380 lines): live-MySQL gate.
- `tests/unit/BlueprintIndexNameCapTest.php` (new, 8 tests).
- `PROGRESS-m20.md`, `REPORT-m20.md`: lane working files (not part of the fix).
- **Not touched:** `CHANGELOG.md` / `UPGRADE.md` (docs lane owns them),
  `scripts/release-check.php` (cli lane owns it).

## Behaviour changes for CHANGELOG/UPGRADE (docs lane / coordinator)

1. Blueprint auto-generated index/unique names longer than 64 bytes are now
   truncated with a deterministic 8-char sha256 suffix (e.g.
   `idx_very_long_table_name_for_orders_customer_account_re_a254b630`).
   Short names are unchanged. Explicit names are never renamed.
2. Auto-generated index/unique names are now quoted in emitted SQL
   (backticks on MySQL/SQLite, double quotes on PostgreSQL).
3. New public API: `Blueprint::autoIndexName($prefix, $table, $columns)`
   and `Blueprint::MAX_INDEX_NAME_LENGTH` (64) — use the helper to compute
   the name to pass to `dropIndex()`/`dropUnique()` for a long auto-named
   index created after this change.
4. New gate script `scripts/mysql-migration-gate.php` (see above); needs a
   reachable MySQL 8.0 and `pdo_mysql`. **Migration-note caveat:**
   indexes auto-named by an *older* framework version keep their old
   (possibly >64-char — impossible, MySQL would have rejected them at
   creation) or truncated-by-hand names; only newly generated names use
   the capped form, so `dropIndex()` with a name computed by the old
   formula will not match a capped name — compute it with
   `autoIndexName()` instead.
5. The gate does not cover `smallint` default-range (MySQL error 1067)
   or other MySQL-vs-SQLite DDL divergences — it runs the DDL, so such a
   failure would surface as a FAIL, but no specific probe exists for it.

## Open items / follow-ups

- Wire `scripts/mysql-migration-gate.php` into `scripts/release-check.php`
  at assembly (coordinator; cli lane owns that file). Suggested: run it
  after PHPUnit, only when MySQL is reachable; exit 2 (BLOCKED) should
  fail the gate in CI where MySQL is expected, or warn where it is not.
- Root `tests/SchemaTest.php` (6 pre-existing errors, `getColumns()`)
  is stale — needs a lane of its own, not this one.
- The gate's generator mirrors are hand-maintained copies of the
  `make:auth` / `make:queue-table` templates; if those templates gain
  indexes, the gate's mirror section should gain them too.
