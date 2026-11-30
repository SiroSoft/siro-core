# H2 Closing Report — Agent tool loop is OpenAI-only (HIGH)

Branch: `fix/audit-h2` @ base `4543a46` (PR #114 merged). Worktree:
`~/workspace/framework-review/work/v1.6.0/audit-fix/h2`. No push / PR / merge / tag
(per task scope).

## Finding (as assigned)
`Ai/Agent.php` built tool-round history in OpenAI shape only (assistant `tool_calls`
wire shape + `role: "tool"` result messages). Anthropic received an invalid
`role: "tool"` message with its `tool_calls` dropped (no `tool_use`/`tool_result`
blocks) → real vendor 400. Gemini received the tool result as plain user text,
`functionCall` dropped, no `functionResponse`.

## Fix (root cause, translation preferred — no refusal needed)
The Agent keeps its working history in the canonical OpenAI shape (return
contract of `run()` unchanged) and translates a copy per round, by provider
`name()`, before each `chat()` call (`translateMessagesForProvider()` in
`Ai/Agent.php`):
- **Anthropic**: assistant+tool_calls → content blocks (`text` if non-empty, then
  `tool_use {id, name, input}` per call); `tool` message → `role: "user"` with a
  `tool_result {tool_use_id, content}` block. Never a `role: "tool"` message.
  Empty `input` encodes as `{}` (object), not `[]`.
- **Gemini**: assistant+tool_calls → `role: "model"` with parts (`text` if
  non-empty, then `functionCall {name, args}` per call); `tool` message →
  `role: "function"` with a `functionResponse {name, response: {content}}` part.
  Empty `args` encodes as `{}`. The result is never sent as plain user text.
- **OpenAI-compatible** (and any unknown provider): history unchanged — the #114
  wire shape is preserved exactly.

Minimal provider-side acceptance was required for the translated shapes to reach
the wire (there is no other channel — the Agent only talks to providers via
`chat()`). No response parsing was changed:
- `Ai/AbstractProvider.php::requireMessages()` now accepts `content` as
  string **or** list (it required a string, which would have rejected every
  translated message).
- `Ai/GeminiProvider.php::chat()` conversion loop passes through native roles
  (`model`/`function`) and list content as parts; plain role/content pairs behave
  exactly as before (assistant→`model`, else `user`, wrapped in one text part).
- `Ai/AnthropicProvider.php`: no code change — it already passes content through
  verbatim.
- Docblocks widened on `LlmProvider::chat()` + the three providers:
  `content: string|list<array<string, mixed>>`.

Rejected alternative: translating inside each provider's `chat()` — contradicts
the task (translation belongs in the Agent loop) and duplicates the mapping.

## Files changed (6 source + 1 test + 2 lane files)
| File | Change |
|---|---|
| `Ai/Agent.php` (+188/−~10) | `translateMessagesForProvider()`, `translateForAnthropic()`, `translateForGemini()`, `wireCallToNormalized()`; one call-site line in `run()`; class docblock paragraph. No unrelated lines reformatted (H1/H3 also edit this file). |
| `Ai/AbstractProvider.php` | `requireMessages()` accepts string\|list content. |
| `Ai/GeminiProvider.php` | Conversion loop passes through `model`/`function` roles + parts lists. |
| `Ai/AnthropicProvider.php`, `Ai/LlmProvider.php`, `Ai/OpenAiCompatibleProvider.php` | Docblock type widening only. |
| `tests/unit/AiAgentProviderTranslationTest.php` (new) | 5 regression tests, real providers + fake transports capturing round-2 payloads. |
| `PROGRESS-h2.md`, `REPORT-h2.md` | Lane progress / this report. |

## Tests
- **New tests — fail-before verified twice, both without relying on a stash:**
  first run on base: 4 failures / 1 pass (OpenAI already correct). Redone via
  the patch method per parent instruction (`git diff > /tmp/audit-h2-fix.patch`,
  `git checkout -- Ai/`, run, `git apply` — diff stat identical after re-apply):
  **4 fail on base, 5/5 pass after fix** (44 assertions). The live
  `WIP on fix/audit-h6` stash was not touched; no `git stash` was used after the
  parent's warning.
  - Anthropic round 2: no `role: "tool"` message; `tool_use` block with id
    `toolu_1`, name `read_time`, input `['zone' => 'UTC']`; `tool_result` block
    with matching `tool_use_id` and content `12:00`. Base payload instead
    contained `{"role":"tool","content":"12:00"}` and dropped the call.
  - Gemini round 2: `functionCall` present in the `model` message;
    `functionResponse` present in a `function`-role message with name
    `read_time` and result `12:00`; result never appears as user text. Base
    payload instead had `{"role":"model","parts":[{"text":""}]}` and
    `{"role":"user","parts":[{"text":"12:00"}]}`.
  - OpenAI round 2: wire shape unchanged (`id call_1`, `type function`,
    `arguments '{"zone":"UTC"}'`, `role: "tool"` + `tool_call_id`).
  - Empty-arguments cases assert `"input":{}` / `"args":{}` on the wire.
- **Ai suites (unit + integration): 80 tests / 321 assertions, OK** —
  AiAgentTest, AiAgentProviderTranslationTest, AiProviderTest,
  AiProviderToolCallsTest, AiBudgetTest, AiChatSessionTest,
  AiConversationMemoryTest, AiEmbeddingsTest, AiAgentE2eTest, AiMcpE2eTest.
- **Full `tests/unit`: 3,724 tests / 7,966 assertions / 0 failures / EXIT 0.**
  5 warnings + 1 deprecation + 80 skipped are all pre-existing and outside Ai:
  `DatabaseCommandBranchMutationTest` (missing `.env.example`/`.env` in the
  worktree), `MassAssignmentTest` (intentional discard warning), `RawExpression`
  deprecation in Controller/ModelQueryBuilder tests.
- **PHPStan level max** on all 7 touched files: `[OK] No errors` (3 initial
  errors fixed: `wireCallToNormalized` param widened to `array<mixed, mixed>`,
  redundant `array_values` dropped).
- **phpcs** on all 7 touched files: exit 0.

## Docs
No Ai doc claims the agent works with all providers (checked `docs/`,
`README.md`, `config/ai.php` — the only "Agent" doc hit is `docs/AI_MCP.md`'s
unrelated workflow section). No doc file change needed; the behaviour is
documented in the `Agent` class docblock.

## How the audit reproduction now behaves
Scripted 2-round runs through the real Anthropic/Gemini providers with fake
transports: round 2 now carries the exact native wire shapes above instead of
the malformed OpenAI-shaped payloads. The previously failing assertions all
pass; the OpenAI path is byte-identical to before.

## Open items / notes for assembly
- Merge note: H1 and H3 also edit `Ai/Agent.php`. My Agent.php edits are
  localized to the `run()` call site (1 line + comment), the class docblock,
  and 4 new private methods inserted after `toWireToolCalls()`; no unrelated
  lines were reformatted.
- The Gemini `functionResponse.response` shape used is `{content: <result>}`
  (per Google's documented REST function-calling example; `response` is a free
  Struct, so any key is API-valid).
- Tool calls with a missing id fall back to `''` for Anthropic `tool_use`/`tool_result`
  ids (consistent on both sides since both derive from the same stored id);
  in practice providers always return an id.
- VM restart mid-task wiped PHP; recovered via sury repo re-add (keyring chmod
  644) + waiting out the os-intent replay lock (~10 min); replay restored PHP
  8.4.28, pdo_sqlite, redis (PONG). The earlier full-unit run was lost to the
  restart and was re-run to completion afterwards. Worktree diff survived intact.
