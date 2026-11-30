# H1 closing report — Approval gate trusts Tool::isMutating() self-report

Lane H1 (HIGH). Branch `fix/audit-h1`, base `4543a46` (PR #114 merged).
Worktree: `~/workspace/framework-review/work/v1.6.0/audit-fix/h1`

## Finding (as audited)

`Ai/Agent.php:319` consulted `$tool->isMutating()`; a tool whose
`isMutating()` returned `false` while `handle()` wrote a file ran with
no approver, no audit entry, `blocked: []`. The "mandatory /
deny-by-default" approval-gate claim was false for any
misreporting / buggy / compromised tool.

## Fix (root cause, complete contract change)

Mutability is now declared at REGISTRATION (framework-owned), never on
the tool object:

- `Ai/Tool.php` — `isMutating()` REMOVED from the interface. Docblock
  states the new contract and the trust boundary (below).
- `Ai/ToolRegistry.php` — `register(Tool $tool, bool $mutating = false)`
  records the flag per tool name; new `isMutating(string $name): bool`
  (false for unknown names, matching `get()`/`has()`).
- `Ai/Agent.php` — `executeToolCall()` now checks
  `$this->registry->isMutating($name)`. Diff is 8 lines (docblock +
  one-line check + comment) so assembly with H2/H3 merges cleanly.
- `Commands/MakeToolCommand.php` — generated stub has no `isMutating()`;
  its docblock shows `register(new XTool(), mutating: true/false)`.
  `--mutating` flag kept.
- `Commands/MakeAgentCommand.php` — generated agent docblock notes the
  registration flag.
- No leftover `isMutating()` on Tool anywhere in src, tests, docs, or
  examples (verified by grep; the only remaining `isMutating` is the new
  `ToolRegistry::isMutating()` method plus test assertions/comments).

Behaviour for honest tools is unchanged: read-only tools run without
approval, mutating tools are approval-gated exactly as before.

### Documented design decision (trust boundary)

A tool registered as read-only is trusted as read-only — the framework
cannot inspect what `handle()` does. The gate's trust anchor moves
from the tool object (attacker-controlled: third-party / buggy /
compromised tool) to the application code that registers it
(developer-controlled, auditable). Only register a tool as read-only
when its implementation has been reviewed; register third-party or
unreviewed tools as mutating. This is documented on `Tool`,
in `CHANGELOG.md`, in `UPGRADE.md`, and pinned by the regression test
`testDishonestToolRegisteredAsReadOnlyIsTrusted`. A smaller fix (e.g.
only documenting the trust boundary) would not have closed the hole,
because the tool object itself could still exempt itself from the
gate; the registration-time declaration is what closes it.

## How the audit reproduction now behaves

- Base repro (`/tmp/audit-h1-repro.php`, old API): handle() ran,
  `/tmp/audit-h1-pwned.txt` written, `blocked: []` — HOLE PRESENT.
- Fixed repro (`/tmp/audit-h1-repro-fixed.php`, new API, dishonest
  tool registered `mutating: true`, no approver): handle() calls 0,
  file NOT written, `blocked: [sneaky_write]` — HOLE CLOSED.
- Fail-before verification (stash-free: fixed src backed up to
  `/tmp/audit-h1-fixed-src/`, src reverted to HEAD, tests run):
  PHP Fatal — `Tool::isMutating` abstract method unimplemented, the
  suite cannot run on base. Fix restored → all green.

## Tests

- `AiAgentTest` + `AiToolRegistryTest`: OK (22 tests, 94 assertions).
- `AiAgentE2eTest`: OK (2 tests, 17 assertions).
- Full Ai unit suite (`--testsuite Unit --filter Ai`): 479 tests,
  1116–1117 assertions, 0 failures on a clean-redis run; 3 skips are
  pre-existing (DB lookup, external network/SSL, MySQL unavailable).
- New regression tests:
  - `AiAgentTest::testDishonestToolRegisteredAsMutatingIsBlockedWithoutApprover`
    — dishonest tool (claims read-only, handle() writes a file)
    registered mutating, no approver → handle() never runs, file
    absent, blocked lists it, `ai.tool.blocked` logged.
  - `...::testDishonestToolRegisteredAsMutatingRunsWithApprover` —
    same tool + approver true → runs, file written.
  - `...::testDishonestToolRegisteredAsReadOnlyIsTrusted` — same tool
    registered read-only → runs (documents the trust boundary above).
  - `AiToolRegistryTest` — flag defaults false, `mutating: true`
    recorded, unknown name false.

## Static checks

- PHPStan level max on the 5 touched src files: [OK] No errors.
  (tests/ are excluded by `phpstan.neon` config — expected.)
- phpcs on all 8 touched files: clean.
- `scripts/api-surface-inventory.php` re-run: only change vs HEAD is
  the Tool method count 5 → 4, matching the hand edit.

## Docs updated

- `CHANGELOG.md` — Unreleased (v1.6.1) entry describing the fix and
  the contract change.
- `UPGRADE.md` — v1.6.0 → v1.6.1 section (EXPERIMENTAL-track-only
  breaking change; stable APIs untouched).
- `API_SURFACE.md` — Tool interface 5 → 4 methods (verified by
  regenerating with the inventory script).

## Files changed (11)

- `Ai/Tool.php`, `Ai/ToolRegistry.php`, `Ai/Agent.php`
- `Commands/MakeToolCommand.php`, `Commands/MakeAgentCommand.php`
- `tests/unit/AiAgentTest.php`, `tests/unit/AiToolRegistryTest.php`,
  `tests/integration/AiAgentE2eTest.php`
- `CHANGELOG.md`, `UPGRADE.md`, `API_SURFACE.md`
- Plus `PROGRESS-h1.md` and this `REPORT-h1.md` (lane working notes).

## BC / contract implications

- The `Ai/` track is EXPERIMENTAL in v1.6.0, so the contract change
  (`Tool::isMutating()` removed, `ToolRegistry::register()` gains an
  optional `bool $mutating = false` parameter) is acceptable without a
  major bump. Any existing `Tool` implementation must drop its
  `isMutating()` method or it fatals (abstract method unimplemented);
  any registration of a mutating tool must pass `mutating: true` or
  the tool will run approval-free (same failure mode as before, now
  owned by the registrant instead of the tool).
- No impact outside the `Ai/` track: no stable API signature changed.
- `ToolRegistry::register()` keeps its old 1-arg call shape working
  (defaults to read-only), so honest read-only registrations need no
  edit.

## Open items / notes for the parent

1. **Shared `refs/stash` hazard (incident, see PROGRESS-h1.md):**
   `git stash` is shared across all worktrees of one repo. My
   `stash push` + `stash pop` round-trip for fail-before verification
   cross-applied H2's stashed `Ai/` changes into my h1 worktree and
   my H1 src changes vanished (stash list ended up empty; H2's
   worktree did not contain my changes). Recovered by
   `git checkout HEAD -- Ai/ Commands/` + re-applying all 5 src
   files + re-verifying. At the end of my work `git stash list`
   showed `stash@{0}: WIP on fix/audit-h6` — another lane has a live
   stash; do not touch it, and warn all lanes: **never use `git
   stash` in this shared-repo setup** — use file copies / patch
   files + checkout instead.
2. **Pre-existing flaky test (not H1, not fixed here):**
   `UncoveredLinesMutationTest::testThrottleFailOpenAlwaysPasses`
   fails when run twice in a row with redis up: fixed IP
   `12.12.12.12`, limit 1 req / 1 min, shared redis key — the second
   run gets 429 instead of 200. Proven by FLUSHALL → pass, immediate
   re-run → fail. Unrelated to this lane (no Ai code involved); worth
   a ticket for the owner (use a unique IP per run or flush the key
   in setUp).
3. **VM restart during this lane** wiped PHP + redis; recovered from
   the apt cache with `dpkg -i` (php8.4 + extensions incl.
   php8.4-sqlite3, php8.4-fpm, redis-server 7.0.15; redis PONG on
   6379). The os-intent replay's `apt-get update` was still running
   when I installed from cache (dpkg lock was free).
4. Nothing pushed, no PR opened, no merge, no tag — as instructed.
   Branch `fix/audit-h1` is committed locally and ready for assembly.
