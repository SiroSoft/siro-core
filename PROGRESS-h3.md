# H3 progress — Budget defeasible + not wired to config

Branch: `fix/audit-h3`, base `4543a46` (PR #114 merged).
Worktree: `~/workspace/framework-review/work/v1.6.0/audit-fix/h3`.

## Plan
1. `Ai/Budget/BudgetTracker.php` — clamp usage >= 0 (record/check/read normalisation,
   constructor limit); add atomic `reserve()` (check+record under one flock) and
   `settle()` (reconcile a reserve with actual usage, result floored at 0);
   locked (LOCK_SH) reads for check/usedToday/remaining so a torn write can't
   be observed as 0; verify the fopen('c+') creation path under parallel load.
2. `Ai/Agent.php` (minimal, localised — H1/H2 also edit this file) — replace
   check()+record() with reserve()+settle(); clamp provider usage ints >= 0.
3. `Ai/ChatSession.php` — optional `?BudgetTracker $budget` ctor param; reserve
   before each provider call, settle after (SSE path: reservation stands, usage
   unknown).
4. `Ai/ProviderFactory.php` — `budgetTracker()` from config (`daily_token_budget`
   + new `budget_store_path`), plus `chatSession()` / `agent()` conveniences
   that wire the budget in, so a default app enforces it.
5. `config/ai.php` — fix the false "Enforced by the A6 budget check" comment;
   document `budget_store_path` and the actual enforcement points.
6. Tests (fail-before first, then fix): new `tests/unit/AiBudgetEnforcementTest.php`.

## Steps
- [x] Read BudgetTracker, Agent, ChatSession, ProviderFactory, config/ai.php,
      AiBudgetTest, AiAgentTest (budget tests), AiChatSessionTest, FakeEchoProvider,
      ProcessConversationJob. No Ai budget docs exist outside docblocks +
      config comments (checked README/docs/llms.txt/CHANGELOG).
- [x] Wrote `tests/unit/AiBudgetEnforcementTest.php` (17 tests) FIRST, ran on
      base: 8 errors + 8 failures (only the already-correct sequential
      overspend case passed). Fail-before confirmed again later via
      `git stash` of the fix (identical 8/8 result), then popped.
- [x] Implemented the fix (BudgetTracker reserve/settle + clamps + LOCK_SH
      reads; Agent reserve/settle + usageInt clamp; ChatSession optional
      budget; ProviderFactory budgetTracker/chatSession/agent; config/ai.php
      comments + `budget_store_path`).
- [x] New tests: 17/17 pass (88 assertions), stable across 3 repeat runs
      (15 two-process reserve races, all exactly-one-wins, usedToday == 60).
- [x] Neighbours: AiBudgetTest 7/7, AiAgentTest 12/12, AiChatSessionTest 7/7,
      AiProviderTest 26/26, AiConversationMemoryTest 7/7, AiStreamingTest 10/10;
      full Ai unit group 148/148 (530 assertions).
- [x] PHPStan level max on all 5 touched files: OK, no errors (one fix:
      dropped redundant `?? []` on guaranteed `usage` key in ChatSession).
- [x] phpcs on all 5 touched files + config/ai.php: clean (fixed 1 error +
      3 line-length warnings).
- [x] VM restart mid-task wiped PHP; os-intent replay restored php8.4
      (sqlite3/pdo_sqlite/curl/mbstring present) — no manual reinstall needed.
      All suites re-run green after the restart.
- [x] REPORT-h3.md written; committed on `fix/audit-h3`.
