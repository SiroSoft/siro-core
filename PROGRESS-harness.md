# PROGRESS — harness lane (fix/audit2-harness)

## Step 0 — Read CONTRACT + finding (30 Nov ~12:25 ICT)
- CONTRACT read. Lane owns `scripts/release-check.php` only (+ header-comment note).
- Finding R3C-N9: `scripts/release-check.php:14` runs bare `composer audit --no-interaction`;
  in non-interactive shells `composer` is not on PATH (shim lives in `~/workspace/bin/composer`),
  so the step fails exit 127 and the gate is red as-run.
- Worktree branch `fix/audit2-harness` at base `757f6691`, clean. PHP 8.4.28 present.
- Composer locations confirmed present:
  - `~/workspace/bin/composer` — POSIX shim, execs `php <repo>/composer.phar` (target phar exists).
  - `~/.local/bin/composer` — real PHP phar, executable.
  - Current shell PATH does NOT include either location — reproduces the as-run condition.
- `/tmp/audit2-harness/` created for own temp paths.

## Step 1 — Baseline reproduction (before fix)
- `env -i PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin sh -c 'composer audit --no-interaction'` → exit 127 (`composer: not found`), confirming the finding's mechanism.
- Note: `env -i` also drops HOME, so any `~/...` fallback must resolve the home dir
  without relying on `$HOME` (use `posix_getpwuid(posix_getuid())` as fallback).

## Step 2 — Fix (done)
- Plan: add a `resolveComposer()` in `scripts/release-check.php` (header comment documents
  the chain): 1) `composer` on PATH, 2) `$COMPOSER` env var if set, 3) `~/workspace/bin/composer`,
  4) `~/.local/bin/composer`. Use the resolved absolute path (escaped) for the audit step,
  so behaviour when composer IS found is unchanged (`composer audit --no-interaction`,
  same pass/fail semantics). If nothing resolves, print a clear actionable error naming
  every location checked + how to fix (install composer / add to PATH / set `$COMPOSER`),
  count the step as failed, and continue the remaining steps — never a bare exit 127.
- `.phar` candidates without the exec bit are run via `PHP_BINARY`.
- IMPLEMENTED (only file touched: `scripts/release-check.php`, +187/-1):
  - Header comment documents the 5-step chain (added a 5th step during implementation:
    `bin/composer` found by walking up from the repo root — needed because the process
    runs as root (uid 0) with `HOME=/home/hatch`, so under `env -i` HOME is unset AND
    the passwd fallback gives `/root`, which is wrong; the walk finds
    `/home/hatch/workspace/bin/composer` without relying on HOME at all).
  - `releaseCheckHomeDir()` (`$HOME` → `$_SERVER['HOME']` → passwd entry, last resort only),
    `releaseCheckExpandHome()`, `releaseCheckFindOnPath()`, `releaseCheckComposerCommand()`,
    `releaseCheckResolveComposer()` returning `{command, source, checked}`.
  - Step loop: missing composer prints `[FAIL] Composer audit: composer not found`,
    the full checked list, and fix instructions; counts as one failure and continues.
    Found composer prints `(using <source>)` under the step header.
- `php8.4 -l scripts/release-check.php` → no syntax errors. `git diff --stat`: 1 file, +187/-1.

## Step 4 — Verification results (DONE 30 Nov ~12:55 ICT)
- Test A v2 (no composer on PATH, no HOME, clean env + proxy vars): COMPOSER AUDIT PASSED.
  `(using /home/hatch/workspace/bin/composer (found by walking up from the repository root))`,
  `No security vulnerability advisories found.`, `[OK] Composer audit`. PHPStan max also
  `[OK] No errors`. Overall TEST-A-EXIT=1 only because PHPUnit had 1 failure:
  `HttpSsrfTest::testRedirectToLoopbackBlocked301` (22,803 tests, 42,253 assertions,
  1 failure, 12 warnings, 1 deprecation, 97 skipped) — the test got a Cloudflare
  "Just a moment..." 403 page via the egress proxy; unrelated to this lane (diff touches
  only `scripts/release-check.php`; the test file is unmodified in this worktree).
- Test B (composer on PATH, normal env): FULL GATE GREEN — `Release check passed.`,
  TEST-B-EXIT=0. Composer audit resolved via PATH
  `(using composer on PATH (/home/hatch/workspace/bin/composer))`, same `No security
  vulnerability advisories found.` PHPStan `[OK] No errors`; PHPUnit 22,803 tests,
  42,255 assertions, 0 failures (the SSRF test passed on re-run — flaky/network-dependent,
  confirming it is unrelated to this change).
- Test C (no composer anywhere): clear actionable error, no exit 127 (see Step 3).
- Logs: /tmp/audit2-harness/run-A.log, run-B.log, run-C.log (kept out of the repo;
  note run-A/B logs contain test-generated tokens printed by PHPUnit — /tmp only).
- Full final file re-read and reviewed before commit. `php8.4 -l` clean.
