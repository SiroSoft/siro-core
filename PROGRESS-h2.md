# H2 progress — Gemini/Anthropic agent tool-loop translation

Branch `fix/audit2-h2`, worktree `audit2-fix/h2`, base `757f6691`.

## Step 1 — Read contract + code (done)
- CONTRACT.md: H2 owns `Ai/Agent.php` (translators + docblocks) + Ai translation tests only.
- Finding: `translateForGemini` emits `role:"function"` per tool result (legacy; Google docs: `Content.role` is only `user`/`model`, `functionResponse` goes in a `user` content, parallel calls = ALL parts in ONE content in order). `translateForAnthropic` emits one `user` message per tool result → 2-tool round gives roles `[user, assistant, user, user]`, violating Anthropic strict alternation (400).
- Checked `Ai/GeminiProvider.php`: role passthrough already maps `user` → `user` (only `model`/`function` are kept as-is), so no provider change needed — Agent emitting `role:"user"` with a parts list flows through untouched. `Ai/AnthropicProvider.php` passes messages through verbatim. Leaving both providers untouched (outside H2 ownership).
- Audit source: `audit-3round-2/reports/R1B-ai-auth-logger-db.md` N2/N3 (incl. limitation: no live key, Gemini shape is doc-based, not live-verified).

## Step 2 — Regression tests first (done, FAIL on base proven)
- Updated existing Gemini single-tool test to expect `role:"user"` (was asserting legacy `function` role).
- Added `testAnthropicTwoToolCallsMergeIntoOneUserMessage` and `testGeminiTwoToolCallsMergeIntoOneUserContent` (+ second read-only tool `read_date`).
- Base run: 7 tests, 3 failures — Anthropic 2-tool roles `[user, assistant, user, user]`; Gemini single `function` vs expected `user`; Gemini 2-tool roles `[user, model, function, function]`. Exactly the finding, reproduced.

## Step 3 — Fix (done)
- `Ai/Agent.php`: both translators now accumulate consecutive tool results and flush them as ONE message/content in call order — Anthropic: one `user` message with all `tool_result` blocks; Gemini: one `role:"user"` content with all `functionResponse` parts. Single-tool rounds use the same path (no legacy `function` role anywhere). Docblocks updated (class doc, `translateMessagesForProvider`, `translateForAnthropic`, `translateForGemini`).
- No change to `Ai/GeminiProvider.php` / `Ai/AnthropicProvider.php` / `Ai/Budget/BudgetTracker.php` / any docs file.

## Step 4 — Verification (done)
- Translation tests: OK (7 tests, 66 assertions).
- Ai suites: `AiAgentProviderTranslationTest + AiAgentTest + AiProviderTest + AiProviderToolCallsTest + AiBudgetTest + AiBudgetEnforcementTest + AiChatSessionTest + AiToolRegistryTest + AiStructuredOutputTest + AiStreamingTest + AiEmbeddingsTest` — OK (118 tests, 452 assertions); `AiConversationMemoryTest + AiSimilaritySearchTest + AiMcpClientTest` — OK (43 tests, 161 assertions).
- PHPStan level max on `Ai/Agent.php`: no errors. PHPCS on both changed files: clean.

## Step 5 — Report + commit (done)
- `REPORT-h2.md` written; committed on `fix/audit2-h2`. No push/PR/merge/tag.
