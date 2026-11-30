# Audit #3 fix round — provider lane report

- **Lane:** provider (`fix/audit3-provider`)
- **Base:** merged main `6c9cb126605fa1711f57cf3c0774a79d9231d831` (verified
  `git rev-parse origin/main` still equals `6c9cb12` before creating the
  worktree; no rebase needed)
- **Worktree:** `~/workspace/framework-review/work/v1.6.0/audit3-fix/provider`
- **Items:** R1A-NEW-1, R1A-NEW-2, R1B-C7, R1B-N8
- **No push / PR / merge / tag** (local branch only, per contract)
- **No real provider keys exist** — all verification is mock/fake-transport
  payload capture only. In particular the NEW-1 live-400 (Google rejecting
  `role:"function"`) is **unproven against the live API**; the fix is proven
  only against Google's published `generateContent` shape (Content.role
  allows only `user`/`model`).

## Files changed

| File | Change |
|---|---|
| `Ai/GeminiProvider.php` | NEW-1: `chat()` translates legacy `role:"function"` messages to `functionResponse` parts in a `role:"user"` content (new `functionMessageParts()` helper); consecutive function messages merge into one `user` content so user/model alternation holds. Docblock + comments fixed (R2-N7): no longer bless the legacy passthrough. NEW-2: embeddings count validation call. |
| `Ai/AbstractProvider.php` | N8: `normalizeUsage()` clamps every usage field to zero (`max(0, …)`), mirroring `Agent::usageInt()`; derived total now uses the clamped parts. NEW-2: new shared `requireEmbeddingCount()` helper. |
| `Ai/OpenAiCompatibleProvider.php` | NEW-2: embeddings count validation call. |
| `Ai/Agent.php` | C7: `toWireToolCalls()` encodes empty arguments as `"{}"` instead of `"[]"` (non-empty args unchanged). |
| `tests/unit/AiAudit3ProviderTest.php` | **New**, 11 regression tests (one per item + edges + positive control). |
| `tests/unit/AiAgentTest.php` | Updated `testFollowUpRequestUsesOpenAiWireShapeForToolCalls` expectation `'[]'` → `'{}'` — the old assertion encoded the C7 bug itself. |

Not touched: `CHANGELOG.md` / `UPGRADE.md` (docs lane owns them — behaviour
changes are listed below instead). No doc page contradicted the fixes
(`docs/*.md` contain no `role:"function"` claim and no usage/embeddings-count
claim; R2 already verified N7 is code-comment only), so no doc-page edits.

## Behaviour changes (for the coordinator's CHANGELOG entry)

1. **NEW-1 — Gemini direct `chat()`:** a `role:"function"` message is no
   longer forwarded verbatim. String content becomes one `functionResponse`
   part (`name` from the message's `name`, `response.content` = the string)
   in a `role:"user"` content; list content (already-shaped
   `functionResponse` parts) passes through under `role:"user"`. Consecutive
   `function` messages merge into a single `user` content, in order — the
   same translation the Agent path (`translateForGemini`) already does.
   Direct callers passing `role:"tool"` messages to Gemini are still expected
   to go through the Agent (out of scope; see open items).
2. **NEW-2 — embeddings count:** `embeddings()` on both OpenAI-compatible
   and Gemini providers now throws `AiException` when the returned vector
   count differs from the input count
   (`"<provider>: embeddings response returned N embedding(s) for M text(s)."`).
   This covers direct provider callers, `Embeddings::embed()` /
   `embedOne()`, and `SimilaritySearch::index()` (whose downstream check
   stays as a second line of defence). Gemini embeddings usage stays
   hardcoded zero — Google's `batchEmbedContents` response carries no
   usage metadata, so zero is the honest value, not a bug.
3. **C7 — OpenAI wire:** the Agent's round-2 assistant message now carries
   `tool_calls[].function.arguments === "{}"` for empty arguments (was
   `"[]"`). Non-empty arguments encode exactly as before.
4. **N8 — negative usage:** all provider-reported usage is clamped to zero
   at the provider layer (`AbstractProvider::normalizeUsage()`), covering
   direct `chat()` on all three providers and OpenAI `embeddings()`. A
   missing `total_tokens` now derives from the clamped parts (e.g.
   prompt −5 / completion 2 → total 2, not −3).

## Tests

### New regression tests — `tests/unit/AiAudit3ProviderTest.php` (11 tests, 31 assertions)

| Test | Item |
|---|---|
| `testGeminiDirectChatTranslatesLegacyFunctionRoleToUser` | NEW-1 |
| `testGeminiDirectChatMergesConsecutiveFunctionMessages` | NEW-1 |
| `testGeminiDirectChatPassesThroughFunctionResponsePartsAsUser` | NEW-1 |
| `testOpenAiEmbeddingsCountMismatchThrows` | NEW-2 |
| `testGeminiEmbeddingsCountMismatchThrows` | NEW-2 |
| `testEmbeddingsCountMismatchAlsoThrowsThroughEmbedOne` | NEW-2 |
| `testEmbeddingsMatchingCountStillPasses` (positive control) | NEW-2 |
| `testAgentEmptyToolArgumentsEncodeAsObjectOnOpenAiWire` | C7 |
| `testDirectChatNegativeUsageClampedToZeroOnAllProviders` | N8 |
| `testOpenAiEmbeddingsNegativeUsageClampedToZero` | N8 |
| `testNegativeUsageWithoutTotalDerivesFromClampedParts` | N8 |

- **Fail-on-base proven:** on base `6c9cb12` the file ran **10 failures /
  1 pass** (only the matching-count positive control passed).
- **After fix:** **OK (11 tests, 31 assertions)**.

### Existing suites (all fake-transport; stdin `< /dev/null`)

16 Ai/provider files run together — `AiProviderTest`, `AiEmbeddingsTest`,
`AiSimilaritySearchTest`, `AiAgentTest`, `AiAgentProviderTranslationTest`,
`AiProviderToolCallsTest`, `AiChatSessionTest`, `AiBudgetTest`,
`AiBudgetEnforcementTest`, `AiBudgetZeroUsageSettleTest`, `AiStreamingTest`,
`AiStructuredOutputTest`, `AiConversationMemoryTest`, `AiMcpClientTest`,
`AiToolRegistryTest`, `AiAudit3ProviderTest`:
**OK (179 tests, 674 assertions)**.

One pre-existing test needed updating (see files table): `AiAgentTest::
testFollowUpRequestUsesOpenAiWireShapeForToolCalls` asserted the buggy
`"[]"`; updated to `"{}"` with a C7 comment. No other test encoded the old
behaviour (grep for `'[]'` near tool arguments across `tests/unit/Ai*.php`
found nothing else).

### Static analysis

- `vendor/bin/phpstan analyse Ai/AbstractProvider.php Ai/GeminiProvider.php
  Ai/OpenAiCompatibleProvider.php Ai/Agent.php --level=max` → **[OK] No errors**
  (one intermediate error on the new helper's return type fixed with
  precise `@var` annotations before re-running).
- `vendor/bin/phpcs` on the four source files + both touched test files →
  clean (one line-length warning in the new test fixed by re-wrapping).

## Failures / open items

- **None outstanding in this lane.** All four items fixed + regression-tested.
- **Limitations to carry forward:**
  - NEW-1 live-400 unproven (no real Gemini key) — payload shape + published
    docs only, same caveat as the audit reports.
  - Direct `role:"tool"` messages passed to `GeminiProvider::chat()` (or
    `AnthropicProvider::chat()`) bypassing the Agent are still sent with an
    invalid role — the Agent path is the supported route for canonical
    tool-round history; fixing direct `tool`-role translation was outside
    this lane's four items.
  - Gemini embeddings usage remains zero (API returns no usage metadata).
- Full release-check gate not run (assembly/coordinator's job); PHP 8.4.28
  present in the VM, no env recovery needed.
