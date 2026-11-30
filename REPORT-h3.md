# H3 closing report — Budget defeasible + not wired to config

Branch: `fix/audit-h3` (base `4543a46`, PR #114 merged). No push / PR / merge / tag
per lane instructions.

## Finding (as audited)
`Ai/Budget/BudgetTracker.php`, `Ai/Agent.php`, `config/ai.php`: (1) `record(-50)`
reduced usedToday 80→30; (2) check-before/record-after with no atomicity — one
run with limit 100 recorded 500 real tokens, and two parallel check(60)+record(60)
on limit 100 ended at 120 (3/3 reruns); (3) `daily_token_budget` was read nowhere
except a job-payload key — ProviderFactory never created a BudgetTracker and
ChatSession had zero budget references, so the config comment "Enforced by the
A6 budget check" was false for a default app. A single file-creation lost-update
flake (first run ended at 60 instead of 120 when the store file did not
pre-exist) was also flagged for checking.

## Fix (root cause, all three parts)
- **Clamp usage >= 0** — `BudgetTracker::record()` / `check()` / `reserve()` /
  `settle()` clamp their inputs; the constructor clamps a negative limit to 0;
  `readState()` / `readStateFromHandle()` clamp a tampered negative `used` in
  the store file to 0; `Agent::usageInt()` and `ChatSession::usageInt()` clamp
  provider-reported usage. A negative value can now never reduce the counter.
- **Atomic check-and-record** — new `BudgetTracker::reserve(int $estimate)`:
  check + record under one `flock(LOCK_EX)` critical section; throws (recording
  nothing) when used + estimate would exceed the limit. New
  `BudgetTracker::settle(int $reserved, array $usage)`: reconciles the
  reservation with actual usage as `used = max(0, used + actual - reserved)`
  under one lock, so exact accounting is kept without ever letting a negative
  delta drive the counter below zero. `check()` is kept for BC but documented
  as an advisory pre-flight probe only. Reads (`usedToday`/`check`/`remaining`)
  now take a shared lock, so they can never observe a half-written store file
  as 0. Mutate callbacks must not call the public read methods (documented —
  same-process second-handle deadlock).
- **Wiring** — `ProviderFactory::budgetTracker()` builds a BudgetTracker from
  config `daily_token_budget` (default 100000) + new `budget_store_path`
  (default `sys_get_temp_dir()/siro-ai-budget.json`); every tracker built from
  the same config shares that one store file, so Agent + ChatSession + queued
  jobs accumulate against the same daily total. New `ProviderFactory::chatSession()`
  and `ProviderFactory::agent()` attach it (an explicit `'budget' => null`
  option to `agent()` opts out). `ChatSession` takes an optional
  `?BudgetTracker $budget` ctor param: reserve before each provider call,
  settle after; on the SSE path the reservation stands as the charge (deltas
  carry no usage metadata). `Agent::run()` uses reserve/settle per round.
  `config/ai.php` comment corrected and `budget_store_path` documented.
  Existing `BudgetTracker` public API is unchanged (constructor/store-path/
  clock seams, `check`/`record`/`usedToday`/`remaining`/`reset` all keep
  their signatures); `reserve()`/`settle()` are additions.

## Files changed
- `Ai/Budget/BudgetTracker.php` — clamps, `reserve()`, `settle()`, LOCK_SH reads.
- `Ai/Agent.php` — 4 small hunks only (docblock, reserve before call, settle
  after call, `usageInt` clamp). No reformatting of unrelated lines (H1/H2
  also edit this file).
- `Ai/ChatSession.php` — optional budget param, reserve/settle in `ask()` and
  both `streamAsk()` paths, `estimateTokens`/`usageArray`/`usageInt` helpers.
- `Ai/ProviderFactory.php` — `budgetTracker()`, `chatSession()`, `agent()`.
- `config/ai.php` — corrected enforcement comment, new `budget_store_path` key.
- `tests/unit/AiBudgetEnforcementTest.php` — NEW, 17 tests (see below).

## Tests
- New `AiBudgetEnforcementTest`: **17/17 pass (88 assertions)**, stable across
  3 repeat runs. Fail-before verified twice: (a) written and run on the base
  commit before implementing — 8 errors + 8 failures (only the already-correct
  sequential-overspend case passed); (b) fix stashed via `git stash push --
  Ai/ config/` and re-run — identical 8 errors + 8 failures — then popped.
- Neighbours: AiBudgetTest 7/7, AiAgentTest 12/12, AiChatSessionTest 7/7,
  AiProviderTest 26/26, AiConversationMemoryTest 7/7, AiStreamingTest 10/10.
- Full Ai unit group: **148/148 (530 assertions)**.
- PHPStan level max on all 5 touched files: **OK, no errors**.
- phpcs on all 5 touched files + `config/ai.php`: **clean**.

## How the audit reproductions now behave
- `record(['total_tokens' => -50])` after 80 used: usedToday stays **80**
  (was 30). Fresh tracker + `record(-50)`: stays **0**.
- Two parallel `reserve(60)` on limit 100: exactly one admits, the other
  throws `AI daily token budget exhausted (100 tokens/day)`; final usedToday
  is **60**, not 120 — verified in 5 rounds per run × 4 runs, with the store
  file NOT pre-existing each round (the creation path the audit's flake
  pointed at). No lost update observed in 20 parallel rounds; the
  `fopen('c+')` + `flock` creation path is safe — the earlier 60-instead-of-120
  flake is explained by the non-atomic check+record pair, not by file
  creation. (Raw `check()` + `record()` as a pair is still non-atomic by
  construction; it is now documented advisory-only and no framework call site
  uses it as a gate.)
- One run with limit 100 whose provider really spends 500: the 500 are
  recorded (tokens already spent cannot be un-spent) and the **next** call is
  blocked before the provider is reached — post-call enforcement via the
  recorded overspend.
- Provider built from config with `daily_token_budget = 5`: both the
  `ProviderFactory::chatSession()` path and the `ProviderFactory::agent()` path
  throw before any provider call (0 transport calls). `ChatSession` with a
  budget of 5 likewise throws and never calls the provider; with a large
  budget it records the actual usage (2 tokens for the echo provider).
- A failed provider call keeps its reservation (documented fail-safe choice).

## Open items / notes for assembly
- `check()` + `record()` as a pair remains non-atomic by design (documented);
  only `reserve()`/`settle()` are atomic. `ProcessConversationJob` still uses
  post-hoc `record()` (correct there — usage already spent) and now benefits
  from the clamp; it shares the default store file with factory trackers.
- `ProviderFactory::agent()` with an explicit `'budget' => null` opts out of
  enforcement; callers that construct `Agent`/`ChatSession` directly must pass
  a budget themselves to be enforced.
- VM restart during this lane wiped PHP; the os-intent replay restored php8.4
  (sqlite3/pdo_sqlite/curl/mbstring present) and all suites were re-run green
  afterwards. No manual reinstall was needed.
- Not pushed; no PR opened (lane instructions). Commit on `fix/audit-h3`
  (see `git log`).
