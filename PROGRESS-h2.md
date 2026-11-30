# H2 Progress — Agent tool loop is OpenAI-only

Branch: `fix/audit-h2` @ `4543a46` (PR #114 merged). Worktree: `~/workspace/framework-review/work/v1.6.0/audit-fix/h2`.

## Finding
`Ai/Agent.php` builds tool-round history in OpenAI shape only (assistant `tool_calls` wire
shape + `role: "tool"` result messages). Anthropic receives an invalid `role: "tool"` message
and its `tool_calls` are dropped (no `tool_use`/`tool_result` blocks) → real vendor 400.
Gemini receives the tool result as plain user text, `functionCall` dropped, no
`functionResponse`.

## Design (decided 30 Nov ~10:15 ICT)
- Translation lives in the Agent loop: `run()` keeps the canonical OpenAI-shaped
  history in `$working` (return contract unchanged) and translates a copy per round
  via `translateMessagesForProvider()` based on `$provider->name()`.
  - `openai` (and unknown): identity — behaviour exactly as today.
  - `anthropic`: assistant+tool_calls → content blocks (`text` + `tool_use`
    `{id, name, input}`); `tool` → `role: "user"`, content `[tool_result
    {tool_use_id, content}]`. Never a `role: "tool"` message.
  - `gemini`: assistant+tool_calls → `role: "model"`, parts (`text` +
    `functionCall {name, args}`); `tool` → `role: "function"`, parts
    `[functionResponse {name, response: {content}}]`.
- Minimal provider-side acceptance (request building only — NO response-parsing
  changes): `AbstractProvider::requireMessages()` must accept `content` as
  string|list (it currently requires string); `GeminiProvider::chat()` conversion
  loop must pass through `model`/`function` roles and array content as parts.
  `AnthropicProvider` already passes content through verbatim. Docblocks on
  `LlmProvider::chat()` widened to `content: string|list<array<string, mixed>>`.
- Alternative rejected: translating inside each provider's `chat()` — contradicts
  the task (translation belongs in the Agent loop) and duplicates the mapping.

## Steps
- [x] Read Agent.php, AnthropicProvider.php, GeminiProvider.php, AbstractProvider.php,
      OpenAiCompatibleProvider.php, LlmProvider.php, AiAgentTest.php,
      AiProviderToolCallsTest.php, ProviderFactory.php. Environment OK (PHP 8.4.28,
      pdo_sqlite, redis, curl; composer shim on PATH).
- [x] Write regression tests (new `tests/unit/AiAgentProviderTranslationTest.php`)
      using REAL providers + fake transports capturing round-2 payloads.
- [x] Verify tests FAIL on base commit — done TWICE: first via stash (4 failures),
      then re-done via the patch method per parent instruction (never stash again):
      `git diff > /tmp/audit-h2-fix.patch`, `git checkout -- Ai/`, tests 4 fail /
      1 pass, `git apply` restores fix, tests 5 pass. Diff stat identical after
      re-apply (6 files, +223/−10). The live `WIP on fix/audit-h6` stash was not
      touched.
- [x] Implement fix in Agent.php (+ minimal provider acceptance).
- [x] Run AiAgentTest + AiProvider tests, PHPStan max + phpcs on touched files.
- [x] Check Ai docs for claims the agent works with all providers; update if needed.
- [x] Full `tests/unit` suite re-run (earlier run lost to VM restart; re-running in
      background, log `/tmp/audit-h2-full-unit.log`).
- [x] Full `tests/unit`: **3,724 tests / 7,966 assertions / 0 failures / EXIT 0**
      (5 warnings, 1 deprecation, 80 skipped — attribution run in progress,
      log `/tmp/audit-h2-full-unit-display.log`).
- [x] Warnings attributed — all pre-existing, outside Ai: DatabaseCommand
      (missing .env fixture), MassAssignmentTest (intentional), RawExpression
      deprecation. None in Ai code.
- [x] Write REPORT-h2.md, commit on `fix/audit-h2`.

## Verification results (post-restart, all re-run)
- New `AiAgentProviderTranslationTest`: 5 tests / 44 assertions OK; 4 fail on base
  (patch method), 0 fail after fix.
- Ai unit + integration: 80 tests / 321 assertions OK (AiAgentTest, AiProviderTest,
  AiProviderToolCallsTest, AiBudgetTest, AiChatSessionTest, AiConversationMemoryTest,
  AiEmbeddingsTest, AiAgentE2eTest, AiMcpE2eTest).
- PHPStan level max on all 7 touched files: [OK] No errors.
- phpcs on all 7 touched files: exit 0.
- Full `tests/unit`: 3,724 tests / 7,966 assertions / 0 failures / EXIT 0.

## VM restart recovery (30 Nov ~10:2x ICT)
- VM restarted mid-task: PHP wiped, sury keyring gone, full-unit run lost
  (empty log, result unknown — re-running). Re-added sury repo (apt.gpg →
  /usr/share/keyrings/deb.sury.org-php.gpg, chmod 644); the os-intent replay
  held the apt lock ~10 min (apt-get update, then reinstalling recorded
  packages) — waited instead of fighting it. Replay restored PHP 8.4.28,
  pdo_sqlite, curl, mbstring, redis ext + redis-server (PONG on 6379), so no
  manual package install was needed. Worktree diff survived intact.
