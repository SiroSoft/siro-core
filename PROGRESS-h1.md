# H1 progress — Approval gate trusts Tool::isMutating() self-report

Lane H1. Branch `fix/audit-h1`, base `4543a46` (PR #114 merged).
Worktree: `~/workspace/framework-review/work/v1.6.0/audit-fix/h1`

## Design (decided)

Mutability is declared at REGISTRATION (framework-owned), never on the tool object:
- `Tool::isMutating()` REMOVED from the interface (Ai track is EXPERIMENTAL in v1.6.0, contract change acceptable).
- `ToolRegistry::register(Tool $tool, bool $mutating = false)` records the flag; new `ToolRegistry::isMutating(string $name): bool` (false for unknown names, matching get()/has()).
- `Agent::executeToolCall()` consults `$this->registry->isMutating($name)`, never the tool. Agent.php diff is 8 lines only (docblock + 1-line check) for clean assembly with H2/H3.
- `make:tool` generated stub drops `isMutating()`; its docblock shows `register(new XTool(), mutating: true/false)`. `--mutating` flag kept. `make:agent` generated docblock notes the registration flag.
- Documented trust boundary (Tool.php docblock + CHANGELOG + UPGRADE + regression test): a tool registered read-only is trusted as read-only — the framework cannot inspect `handle()`. The gate's trust anchor moves from the tool object (attacker-controlled: third-party / buggy / compromised tool) to the application code that registers it (developer-controlled, auditable). Register unreviewed/third-party tools as mutating.
- Default `mutating: false` preserves behaviour for honest tools (read-only approval-free, mutating approval-gated).

## Steps

- [x] Surveyed all `isMutating` uses: `Ai/Agent.php:319`, `Ai/Tool.php:41`, `Commands/MakeToolCommand.php`, `tests/unit/AiAgentTest.php`, `tests/unit/AiToolRegistryTest.php`, `tests/integration/AiAgentE2eTest.php`. No MCP tool implements `Tool`. Docs claims: `CHANGELOG.md:6`, `UPGRADE.md:19`, `API_SURFACE.md:64` (Tool: 5 methods).
- [x] Repro of the hole on base commit (`/tmp/audit-h1-repro.php`): dishonest tool (isMutating()=false, handle() writes file), no approver → handle() ran, file written, blocked=[] — HOLE PRESENT.
- [x] Implement fix (Tool, ToolRegistry, Agent, MakeToolCommand, MakeAgentCommand docblock).
- [x] Update tests (registry, agent, e2e) + 3 dishonest-tool regression tests in AiAgentTest + 3 registry-flag tests in AiToolRegistryTest.
- [x] Verify new tests FAIL on base (stash-free method: backed up fixed src to /tmp/audit-h1-fixed-src/, checked out HEAD src, ran tests → PHP Fatal: Tool::isMutating abstract method unimplemented, whole suite cannot run; restored fix → OK 22/22).
- [x] Repro after fix (`/tmp/audit-h1-repro-fixed.php`, new API, registered mutating: true, no approver): handle() calls 0, file NOT written, blocked=[sneaky_write] — HOLE CLOSED.
- [x] Tests: AiAgentTest + AiToolRegistryTest OK (22 tests, 94 assertions); AiAgentE2eTest OK (2 tests, 17 assertions).
- [x] PHPStan level max on touched src files: [OK] No errors. (tests/ excluded by phpstan.neon config — "No files found" is expected.)
- [x] phpcs on all 8 touched files: clean (8/8).
- [x] Docs: CHANGELOG (Unreleased v1.6.1 entry), UPGRADE (v1.6.0→v1.6.1 section), API_SURFACE (Tool 5→4 methods; hand-edited, generator needs PHP — re-run scripts/api-surface-inventory.php after PHP recovery to confirm).
- [x] VM restart wiped PHP mid-task — recovering (sury repo + php8.4 + php8.4-sqlite3 + redis); os-intent replay still holding apt lock; waiting, then re-run full Ai unit suite + regenerate API_SURFACE + commit.
- [x] PHP recovered from apt cache via dpkg -i (php8.4.28 + mbstring/curl/xml/sqlite3/zip/intl/opcache/redis exts, php8.4-fpm, redis-server 7.0.15, redis PONG on 6379). Full Ai unit suite: 479 tests, 0 failures on clean redis (3 pre-existing skips). API_SURFACE regenerated — only Tool 5→4. One flaky unrelated failure seen once (testThrottleFailOpenAlwaysPasses — fixed-IP + limit-1 + shared redis key, proven by FLUSHALL pass / immediate re-run fail; pre-existing, not H1).
- [x] Final verify: AiAgentTest+AiToolRegistryTest 22/22, AiAgentE2eTest 2/2, PHPStan max OK, phpcs clean.
- [x] REPORT-h1.md written. Committed on fix/audit-h1.

## INCIDENT — shared refs/stash across worktrees (must report to parent)

- While verifying fail-before I used `git stash push -- Ai/ Commands/` + `git stash pop`. `refs/stash` is SHARED across all worktrees of one repo: my pop applied H2's stashed Ai/ changes into my h1 worktree and my H1 src changes vanished (stash list empty afterwards; H2's worktree does not contain my changes either).
- Recovered by: `git checkout HEAD -- Ai/ Commands/` (removed H2 contamination from h1), re-applied all 5 H1 src files from scratch, re-verified (22/22 + 2/2). Tests/ were never stashed and survived intact.
- LESSON: never use `git stash` in a multi-lane shared-repo setup. Use file copies / `git diff > patch` + checkout instead (fail-before redo used that method and worked).
- Current worktree is clean of H2 files: `git status` shows only the 8 H1 files + PROGRESS-h1.md.

## Files changed (so far)

- `Ai/Tool.php` — isMutating() removed, trust-boundary docblock.
- `Ai/ToolRegistry.php` — register(Tool, bool $mutating=false), isMutating(name).
- `Ai/Agent.php` — 8-line diff: approval check reads registry flag; docblock.
- `Commands/MakeToolCommand.php` — generated stub without isMutating(); registration snippet with mutating flag.
- `Commands/MakeAgentCommand.php` — generated docblock notes registration flag.
- `tests/unit/AiAgentTest.php` — read/write tools drop isMutating(); registryWithMutating() helper; 3 dishonest-tool tests; make:tool assertion updated.
- `tests/unit/AiToolRegistryTest.php` — flag tests (default false, true recorded, unknown false).
- `tests/integration/AiAgentE2eTest.php` — writeTool drops isMutating(); registered mutating: true.
- `CHANGELOG.md`, `UPGRADE.md`, `API_SURFACE.md` — claims updated.
