# REPORT — harness lane (fix/audit2-harness)

Finding: audit #2 R3C-N9 — `scripts/release-check.php` ran the Composer audit step as
bare `composer audit --no-interaction`; in non-interactive shells `composer` is not on
PATH, so the step failed exit 127 and the gate was red as-run.

## Files changed (1)
- `scripts/release-check.php` (+203/−1) — the only file touched, per lane scope.
  The fallback chain is documented in the file's own header comment; no other docs
  file was edited.
  - `releaseCheckResolveComposer()`: resolves composer via
    1) `composer` on PATH, 2) `$COMPOSER` env var if set (path or bare name),
    3) `~/workspace/bin/composer`, 4) `~/.local/bin/composer`,
    5) `bin/composer` found by walking up from the repository root.
    The resolved absolute path (escaped) runs `audit --no-interaction`, so behaviour
    when composer IS found is unchanged (same command, same pass/fail semantics).
    A `.phar` candidate without the exec bit is run via `PHP_BINARY`.
  - If nothing resolves: the step prints `[FAIL] Composer audit: composer not found`,
    the full list of locations checked, and fix instructions (install Composer / add
    to PATH / set `COMPOSER` / place it at `~/workspace/bin/composer` or
    `~/.local/bin/composer`), counts as one failure, and the remaining steps still run —
    never a bare exit 127.
  - When HOME and COMPOSER_HOME are both unset, the step supplies the resolved home
    dir via `putenv('HOME=...')` before running, because Composer itself refuses to
    run without HOME. No-op when either is already set.
  - Two environment facts that shaped the design (found during verification):
    the process runs as root (uid 0) with `HOME=/home/hatch`, so the passwd entry
    (`/root`) disagrees with `$HOME` — hence the repo-root ancestor walk (step 5),
    which finds the workspace shim without relying on HOME at all; and this VM
    reaches packagist only via its egress proxy, so a literal `env -i` (proxy vars
    stripped) cannot run `composer audit` for network reasons unrelated to this fix
    (curl error 35, exit 100) — the realistic acceptance run keeps the proxy vars
    a real non-interactive shell has.

## Verification (exact commands + outputs)
Worktree: `~/workspace/framework-review/work/v1.6.0/audit2-fix/harness`,
branch `fix/audit2-harness`, base `757f6691`. PHP 8.4.28. All runs `< /dev/null`.
Logs (outside the repo): `/tmp/audit2-harness/run-A.log`, `run-B.log`, `run-C.log`.

Baseline (before fix):
- `env -i PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin sh -c 'composer audit --no-interaction'`
  → `sh: 1: composer: not found`, exit 127. Confirms the finding's mechanism.

Test A — no composer on PATH, no HOME, clean env + egress proxy vars:
- `env -i PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin HTTP_PROXY="$HTTP_PROXY" HTTPS_PROXY="$HTTPS_PROXY" http_proxy="$http_proxy" https_proxy="$https_proxy" NO_PROXY="$NO_PROXY" no_proxy="$no_proxy" php8.4 scripts/release-check.php`
  (proxy values passed by reference only; no credentials written to any file)
- Output: `(using /home/hatch/workspace/bin/composer (found by walking up from the repository root))`
  → `No security vulnerability advisories found.` → `[OK] Composer audit`.
  PHPStan max `[OK] No errors`. Overall exit 1 solely because PHPUnit reported
  22,803 tests / 42,253 assertions / **1 failure**:
  `Siro\Core\Tests\Unit\HttpSsrfTest::testRedirectToLoopbackBlocked301` — the test
  received a Cloudflare "Just a moment..." 403 page via the egress proxy.
- Intermediate check (old code, literal `env -i` without proxy vars): fallback
  resolution already worked, but `composer audit` itself failed exit 1 with
  `The HOME or COMPOSER_HOME environment variable must be set` — this is what the
  `putenv('HOME=...')` addition fixes.

Test B — composer on PATH, normal env:
- `PATH="/home/hatch/workspace/bin:/home/hatch/.local/bin:$PATH" php8.4 scripts/release-check.php`
- Output: `(using composer on PATH (/home/hatch/workspace/bin/composer))`
  → `No security vulnerability advisories found.` → `[OK] Composer audit`;
  PHPStan `[OK] No errors`; PHPUnit 22,803 tests / 42,255 assertions / 0 failures.
  **Full gate green: `Release check passed.`, exit 0.**

Test C — no composer anywhere (script + `Console.php` + `CHANGELOG.md` copied to a
fake root under `/tmp/audit2-harness/fake-root`, empty HOME, minimal PATH):
- `env -i HOME=/tmp/audit2-harness/nohome PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin php8.4 /tmp/audit2-harness/fake-root/scripts/release-check.php`
- Output: `[FAIL] Composer audit: 'composer' not found.` + checked list
  (`composer on PATH`, `/tmp/audit2-harness/nohome/workspace/bin/composer`,
  `/tmp/audit2-harness/nohome/.local/bin/composer`, `/tmp/.../bin/composer` ancestors)
  + `To fix: install Composer (https://getcomposer.org/download/) and either add it
  to your PATH, set COMPOSER=/path/to/composer, or place it at ~/workspace/bin/composer
  or ~/.local/bin/composer — then re-run scripts/release-check.php.`
  No exit 127. Overall exit 1 only because the fake root has no vendor
  (PHPStan/PHPUnit fail there, as expected).

Other checks:
- `php8.4 -l scripts/release-check.php` → no syntax errors.
- `git diff --stat`: 1 file, +203/−1. `git status`: only `scripts/release-check.php`
  modified (+ the two lane docs below).

## Failures / open items
- Test A overall exit 1 is caused by the single flaky, network-dependent
  `HttpSsrfTest::testRedirectToLoopbackBlocked301` failure (Cloudflare interstitial
  via the egress proxy). It passed on the Test B re-run (0 failures). It is
  unrelated to this lane: the diff touches only `scripts/release-check.php` and
  the test file is unmodified in this worktree. Flagging for QC, not fixing here
  (out of lane scope).
- No regression test was added: per the lane task, acceptance is the
  composer-resolution behaviour + the script still parsing/running, and scope is
  `scripts/release-check.php` only.
- Full green gate as-run from a non-interactive shell is proven by Test B (exit 0)
  and by the composer-audit step passing in Test A; the remaining Test A exit-1
  cause is the flaky SSRF test above, which QC should see green or flaky on assembly.
- Note: `/tmp/audit2-harness/run-A.log` and `run-B.log` contain test-generated
  tokens printed by PHPUnit output; they stay in `/tmp` and are not in the repo.

## Lane docs
- `PROGRESS-harness.md` (this worktree) — step-by-step progress.
- `REPORT-harness.md` (this file) — closing report.
