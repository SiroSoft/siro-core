# H2 closing report — Gemini/Anthropic agent tool-loop translation

Branch `fix/audit2-h2`, worktree `audit2-fix/h2`, base `757f6691` (v1.6.0 + PR #114 + PR #115).
Finding: audit #2 R1B + R3B (H2) and R1B N2/N3 (`audit-3round-2/reports/R1B-ai-auth-logger-db.md`).

## What was wrong (root cause)
`Ai/Agent.php` translated each canonical `role: "tool"` result message into its own
provider message, one per tool call:
- Gemini: one `role: "function"` content per result — legacy role (`Content.role`
  supports only `user`/`model` per Google's current documented shape), and with
  2 tool calls it emitted two consecutive `function` contents, breaking
  user/model alternation and the requirement that parallel calls return ALL
  `functionResponse` parts in ONE content in matching order.
- Anthropic: one `role: "user"` message per result — a 2-tool round produced
  roles `[user, assistant, user, user]`, violating Anthropic's strict
  user/assistant alternation (400).

## Fix (`Ai/Agent.php` only)
Both translators now accumulate consecutive tool results and flush them as a
single message/content, in call order:
- `translateForAnthropic()`: one `user` message carrying all `tool_result`
  blocks of the round.
- `translateForGemini()`: one `role: "user"` content carrying all
  `functionResponse` parts of the round. The legacy `role: "function"` is
  never emitted (single-tool rounds use the same path).
- Docblocks updated: class doc, `translateMessagesForProvider()`,
  `translateForAnthropic()`, `translateForGemini()` — they now describe the
  `user`-role / merged shape instead of the legacy shape.
- No change was needed in `Ai/GeminiProvider.php` (its passthrough already
  maps `user` → `user`) or `Ai/AnthropicProvider.php` (verbatim passthrough);
  both left untouched (outside H2 ownership). The agent's returned history
  stays in the canonical OpenAI shape; the OpenAI path is unchanged.

## Files changed
- `Ai/Agent.php` — translators + docblocks.
- `tests/unit/AiAgentProviderTranslationTest.php` — regression tests (see below).
- `PROGRESS-h2.md`, `REPORT-h2.md` — this lane's notes (worktree-local).

## Tests
New/updated tests in `tests/unit/AiAgentProviderTranslationTest.php`
(fake-transport payload capture, end-to-end through `Agent::run()`):
- `testGeminiRoundTwoUsesFunctionCallAndFunctionResponse` (UPDATED — was
  asserting the legacy `function` role; now asserts `role: "user"`).
- `testGeminiTwoToolCallsMergeIntoOneUserContent` (NEW) — 2-tool round:
  contents roles `[user, model, user]`, one merged `user` content with both
  `functionResponse` parts in order (`read_time` → `12:00`, `read_date` →
  `2026-11-30`).
- `testAnthropicTwoToolCallsMergeIntoOneUserMessage` (NEW) — 2-tool round:
  messages roles `[user, assistant, user]`, one merged `user` message with
  both `tool_result` blocks in order (`toolu_1` → `12:00`, `toolu_2` →
  `2026-11-30`).
- Existing single-tool Anthropic, empty-args (Anthropic + Gemini), and
  OpenAI wire-shape tests unchanged and still passing.

Fail-on-base proof (before fix, 7 tests): 3 failures — Anthropic 2-tool
roles `[user, assistant, user, user]`; Gemini single `function` vs expected
`user`; Gemini 2-tool roles `[user, model, function, function]`.

Results after fix:
- `AiAgentProviderTranslationTest`: OK (7 tests, 66 assertions).
- Ai suites combined (`AiAgentTest`, `AiProviderTest`,
  `AiProviderToolCallsTest`, `AiBudgetTest`, `AiBudgetEnforcementTest`,
  `AiChatSessionTest`, `AiToolRegistryTest`, `AiStructuredOutputTest`,
  `AiStreamingTest`, `AiEmbeddingsTest` + translation test): OK (118 tests,
  452 assertions).
- `AiConversationMemoryTest` + `AiSimilaritySearchTest` + `AiMcpClientTest`:
  OK (43 tests, 161 assertions).
- PHPStan level max on `Ai/Agent.php`: no errors. PHPCS on both changed
  files: clean.
- Failures: none.

## Limitations (explicit)
- **No live provider key exists.** Verification is fake-transport payload
  capture + Google's published docs only. The Gemini `user`-role shape is
  doc-based, NOT live-verified against Google's API (same limitation the
  audit itself stated for N3; Google's own older docs/examples conflicted
  on the legacy `function` role). A live Gemini round-2 check with 2
  function calls is still owed before shipping the multi-tool path, per
  the audit — needs a real key.
- Anthropic alternation behaviour is per its documented Messages API
  contract (400 on non-alternating roles); also fake-transport only.

## Open items / doc impacts
- Docs lane: no doc files touched (per contract). Doc impact to note —
  any user-facing AI docs describing Gemini tool results as
  `role: "function"` are now stale; the correct shape is a single
  `role: "user"` content with all `functionResponse` parts in order.
  (Docs-high lane owns docs; flagging here, not editing.)
- `Ai/GeminiProvider.php` docblock/comment still mentions the `function`
  role as a passthrough case (`'function' for a functionResponse`);
  harmless (the code passes any role through; Agent no longer emits it),
  but a follow-up cleanup could reword it. Left untouched — outside H2
  file ownership.
- Did NOT touch `Ai/Budget/BudgetTracker.php` (N1 lane) or any docs files.

## Commit
Committed on branch `fix/audit2-h2`. No push / PR / merge / tag (per contract).
