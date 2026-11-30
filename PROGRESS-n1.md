# PROGRESS — lane n1 (BudgetTracker settle zero-usage refund, audit #2 R1B N1)

## Step 1 — Read contract + finding + code (done)
- CONTRACT.md read: lane owns ONLY `Ai/Budget/BudgetTracker.php` (+ tests). No `Ai/Agent.php`, no docs.
- Finding N1 confirmed in report R1B §N1: `settle()` refunds a successful zero-usage call to zero
  (`used = max(0, used + 0 − reserved)`); 20× zero-usage `Agent::run()` vs 100-token budget → `usedToday() = 0`.
- Code read: `BudgetTracker::settle()` (lines 88-100), `Agent::run()` (reserve before call, settle after success only —
  a throwing provider never reaches `settle()`, so the reservation stands for failed calls), `ChatSession::ask/streamAsk`
  (same reserve/settle pair; SSE path never settles, reservation stands).
- Existing tests that assert the OLD (buggy) refund behaviour and will need updating to the new semantics:
  - `AiBudgetEnforcementTest::testReserveAndSettleReconcileToActualUsage` — `settle(10, 8) → 8`, `settle(5, 0) → 8`
    (refund below reservation).
  - `AiBudgetEnforcementTest::testAgentWithNegativeProviderUsageDoesNotReduceBudget` — asserts `usedToday() == 0`
    after a negative-usage call (estimate for 'Hi' is 8; new behaviour keeps the 8-token reservation).
  - `AiBudgetEnforcementTest::testChatSessionRecordsActualUsage` / `testChatSessionStreamFallbackRecordsActualUsage` —
    FakeEchoProvider reports total 2, estimates are 9 ('Hello') / 8 ('Hi'); new behaviour floors at the reservation.
  - Unaffected: `testBudgetRecordsUsageAfterEachCall` (AiAgentTest, estimate 8 == reported 8),
    `testAgentRecordsActualUsageEvenWhenItExceedsTheLimit` (reported 500 > estimate), parallel-reserve test.
- Fix design (root cause, in `settle()` only): `$actual = max($reserved, max(0, reported total))` — a successful call
  is charged at least its reservation; actual usage above the reservation is still charged in full; negative usage
  still clamped to 0 first. Failed calls keep the reservation because `Agent`/`ChatSession` never call `settle()`
  when the provider throws — no change needed there.

## Step 2 — Baseline test run (done)
- Base `757f6691`: `AiBudgetTest` + `AiBudgetEnforcementTest` green — **24 tests, 104 assertions**.

## Step 3 — Regression test written, FAILs on base (done)
- New `tests/unit/AiBudgetZeroUsageSettleTest.php` (7 tests): on base, **5 fail / 2 pass**
  (failures: zero-usage settle, missing-usage settle, below-reservation settle, negative-usage settle,
  20× zero-usage Agent probe — 20 provider calls, `usedToday() = 0`; passing: above-reservation settle,
  failed-call guard).

## Step 4 — Fix applied (done)
- `Ai/Budget/BudgetTracker.php::settle()`: `$actual = max($reserved, max(0, reported total))`.
  One-line root-cause change + docblock updates (class + `settle()`).
- 4 pre-existing tests in `AiBudgetEnforcementTest.php` asserted the old refund behaviour and were
  updated to the new semantics (see REPORT-n1.md for the exact expectations).

## Step 5 — Verification (done)
- New + budget suites: **31 tests, 134 assertions, OK**.
- Wider Ai suite (Agent, translation, ChatSession, streaming, embeddings, providers, tools, MCP, …):
  **135 tests, 487 assertions, OK**.
- PHPStan on `Ai/Budget/BudgetTracker.php`: `[OK] No errors`.
- `git status`: only `Ai/Budget/BudgetTracker.php`, `tests/unit/AiBudgetEnforcementTest.php`,
  `tests/unit/AiBudgetZeroUsageSettleTest.php` (+ PROGRESS/REPORT files). No other files touched.
- Committed on branch `fix/audit2-n1` (see REPORT-n1.md).
