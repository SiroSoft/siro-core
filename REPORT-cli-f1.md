# REPORT — lane cli-f1: `make:crud --force` corrupting `routes/api.php`

Branch: `fix/cli-f1` (worktree `~/workspace/framework-review/work/v1.6.0/audit2-fix/cli-f1`, base main `757f6691`). No push/PR/merge/tag.

## Finding
CLI full-test F1 (HIGH): `make:crud Widget` then `make:crud Widget --force` on a fresh app left `routes/api.php` unparseable (`PHP Parse error: Unclosed '{'`), breaking `route:list`, `api:contract`, and `make:docs`.

## Root cause
`Commands/MakeCrudCommand.php::generateRoutes()` removed the old block with
`/…make:crud Widget.*?(?=\n\s*\/\/ Generated|$)/s`. When the block was the last
generated block, the `$` alternative only matched at EOF, so `.*?` consumed the
`/api` group's closing `});` and everything after it. The fresh block was then
inserted before the last remaining `});` (the `/health/ready` closer), landing
inside that closure and leaving `/api` unclosed.

## Fix
- `Commands/MakeCrudCommand.php` — replaced the unbounded regex with a new
  private `removeGeneratedRoutesBlock(string $content, string $resource): string`.
  Removal is line-bounded to the resource's OWN block: consume from the marker
  line until the delete route's terminating `;` (including its
  `->middleware(...);` continuation line), then one trailing blank line.
  Fallbacks for a hand-edited block without a recognisable delete line stop at
  the first blank line, the next `// Generated` marker, a group closer
  (`});`), or EOF — nothing past the block is ever consumed. Loops over
  repeated blocks for the same resource.
- No other behaviour changed (insertion point, RBAC/simple flags, other
  generators untouched). No other files touched.

## Files changed
- `Commands/MakeCrudCommand.php` (+69/−3: new helper, regex call replaced)
- `tests/unit/MakeCrudCommandTest.php` (+104: 3 regression tests + 2 helpers)
- `PROGRESS-cli-f1.md`, `REPORT-cli-f1.md` (lane bookkeeping, this worktree only)

## Tests
New regression tests in `tests/unit/MakeCrudCommandTest.php` (each asserts
`php -l` clean via `PHP_BINARY`, exactly 1 Widget block, pre-existing routes
intact, `/api` group closed with 3× `});`):
- `testForceRegenerationKeepsRoutesFileValid` — audit-exact template
  (`/health`, `/health/ready`, `/api` group last): Widget → Widget `--force`.
- `testForceWhenBlockIsNotLast` — Widget, Gadget, then Widget `--force`;
  Gadget block survives intact.
- `testForceTwiceInARowKeepsRoutesFileValid` — Widget → `--force` → `--force`.

Base verification (before fix, filtered run): **2 failures**
(`testForceRegeneration…`, `testForceTwice…` — `Unclosed '{'`, Widget block
inside the `/health` closure, `/api` unclosed — the audit repro exactly).
`testForceWhenBlockIsNotLast` passed on base, as expected (old regex stopped
at the next Generated marker).

After fix:
- `tests/unit/MakeCrudCommandTest.php`: **20/20 OK, 101 assertions**.
- `tests/cli/MakeCommandsTest.php` + `tests/unit/MakeCrudCommandTest.php`: **59/59 OK, 290 assertions**.
- `tests/cli/CliTest.php`: **153 tests OK, 1903 assertions, 2 skipped** (pre-existing env skips, e.g. `testSiroScriptExists` — "SiroPHP skeleton not present").
- Scratch-app check via the real `Console` (`/tmp/audit2-cli-f1/run-scratch.php`,
  audit-style routes file): `make:crud Widget` → `--force` → `--force`, all
  exit 0; `php -l` clean; 1 Widget block inside `/api`; `/auth/login` and
  `/health/ready` intact.
- `php -l Commands/MakeCrudCommand.php` clean; PHPStan on the file: `[OK] No errors`.
  PHPCS: 4 warnings, all pre-existing long lines in untouched seeder/controller
  templates (lines 298–300, 361); no new warnings from this change.

## Failures / open items
- None. All suites above green.

## Doc impacts
- None (code lane; no docs touched). Behaviour restored to what the docs/CLI
  already promise (`--force` overwrites only the resource's own generated
  routes); no doc change needed. Note for the coordinator: the insertion
  heuristic (insert before the LAST `});` in the file) is unchanged and still
  assumes the `/api` group is the last closure in the file — a file with a
  closure after the `/api` group would misplace new routes, but that is
  outside F1's scope and was not changed.
