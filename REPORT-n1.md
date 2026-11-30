# REPORT — lane n1 (BudgetTracker settle zero-usage refund, audit #2 R1B N1)

## Summary
Fixed the H3 re-break: `BudgetTracker::settle()` refunded a successful call whose provider reported
zero/missing usage back to zero, making the daily budget unenforceable whenever the provider omits
`usage` (Gemini embeddings always report zeros; any OpenAI-compatible vendor omitting `usage` does
the same). A successful call is now charged at least its reservation. Failed calls still keep their
reservation (unchanged — the agent never calls `settle()` when the provider throws).

## Files changed
- `Ai/Budget/BudgetTracker.php` — `settle()`: `$actual = max($reserved, max(0, (int) ($usage['total_tokens'] ?? 0)))`
  (was `$actual = max(0, ...)`). Class-level and `settle()` docblocks updated to the new semantics.
  This is the entire production change — one line of logic.
- `tests/unit/AiBudgetZeroUsageSettleTest.php` — NEW, 7 regression tests (see below).
- `tests/unit/AiBudgetEnforcementTest.php` — 4 pre-existing tests updated: they asserted the old
  refund behaviour, which the finding supersedes:
  - `testReserveAndSettleReconcileToActualUsage`: `settle(10, 8)` now leaves 10 (was 8);
    `settle(5, 0)` now leaves 15 (was 8); added above-reservation case `settle(10, 12)` → 27.
  - `testAgentWithNegativeProviderUsageDoesNotReduceBudget`: negative usage now leaves the
    8-token 'Hi' reservation standing (was asserted 0).
  - `testChatSessionRecordsActualUsage`: reported 2 < 9-token estimate → 9 (was 2).
  - `testChatSessionStreamFallbackRecordsActualUsage`: reported 2 < 8-token estimate → 8 (was 2).
- No other files touched. `Ai/Agent.php` untouched (H2 lane), no docs touched.

## Tests
New file `tests/unit/AiBudgetZeroUsageSettleTest.php` (7 tests, all fail-on-base except the two
noted guards, all pass after fix):
1. `testSettleWithZeroUsageKeepsReservation` — reserve 10, settle(10, 0) → 10. FAILED on base (0).
2. `testSettleWithMissingUsageKeepsReservation` — reserve 10, settle(10, []) → 10. FAILED on base (0).
3. `testSettleWithUsageBelowReservationKeepsReservation` — settle(10, 8) → 10. FAILED on base (8).
4. `testSettleWithNegativeUsageKeepsReservation` — settle(10, −50) → 10. FAILED on base (0).
5. `testSettleWithUsageAboveReservationChargesActual` — settle(10, 12) → 12; then settle(10, 500) → 512.
   Passed on base too (guard: excess usage still charged in full).
6. `testTwentyZeroUsageAgentRunsAreNotFree` — the audit repro: `BudgetTracker(100)` + zero-usage
   provider, 20× `Agent::run()` with 50-char prompts → exactly 5 provider calls, 15 blocked with
   'budget exhausted', `usedToday() = 100`. FAILED on base (20 calls, `usedToday() = 0`).
7. `testFailedProviderCallKeepsReservation` — throwing provider → `usedToday() = 8` (the 'Hi'
   estimate), 1 provider call. Passed on base too (guard: failed-call behaviour unchanged).

## Test counts
- Baseline (base `757f6691`): `AiBudgetTest` + `AiBudgetEnforcementTest` — 24 tests, 104 assertions, OK.
- New regression file on base: 5 failures / 2 passes (see above).
- After fix, new + budget suites: **31 tests, 134 assertions, OK**.
- Wider Ai suite after fix (`AiAgentTest`, `AiAgentProviderTranslationTest`, `AiChatSessionTest`,
  `AiStreamingTest`, `AiEmbeddingsTest`, `AiProviderTest`, `AiProviderToolCallsTest`,
  `AiStructuredOutputTest`, `AiToolRegistryTest`, `AiConversationMemoryTest`,
  `AiSimilaritySearchTest`, `AiMcpClientTest`): **135 tests, 487 assertions, OK**.
- PHPStan on `Ai/Budget/BudgetTracker.php`: `[OK] No errors`.

## Failures
None after the fix. No failures in any suite run.

## Open items
- None for this lane. The fix is confined to `settle()`; the SSE path (`ChatSession::streamAsk`)
  never settles and keeps the reservation, which is already the correct behaviour and is out of
  scope (M10 covers streamed usage as a separate finding).

## Doc impacts
- `docs/` NOT touched (per contract, docs-high lane owns docs). Doc impact to note for assembly:
  the budget behaviour documented in `Ai/Budget/BudgetTracker.php` docblocks (now updated in code)
  — any user-facing doc stating that `settle()` refunds unused reservation tokens (e.g. "settles to
  the actual usage") is now inaccurate: a successful call is charged at least its estimate, and
  only usage *above* the estimate is charged on top. The `record()` path is unchanged.
- No live-provider verification was possible (no keys exist); verification is fake-transport only,
  per the contract limitation.
