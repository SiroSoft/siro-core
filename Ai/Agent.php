<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

use Siro\Core\Ai\Budget\BudgetTracker;
use Siro\Core\Audit;
use Siro\Core\Logger;

/**
 * Tool-calling agent loop (G9 A3).
 *
 * Runs a provider chat turn, executes any requested tools via the
 * registry, and feeds the results back to the provider until it answers
 * in plain text or the round cap is reached.
 *
 * Approval is mandatory and deny-by-default: before a mutating tool runs,
 * the configured approver is consulted; with no approver, or an approver
 * that returns false, the tool is NOT executed — a tool-result message
 * saying so is appended instead, the tool name is recorded in `blocked`,
 * and the event is audit-logged. Read-only tools run without approval.
 * Whether a tool is mutating is declared by the application at
 * registration time (ToolRegistry::register() with `mutating: true`);
 * the agent never asks the tool object — a tool cannot self-report as
 * read-only to dodge the gate.
 *
 * Every tool execution and every block is audit-logged via
 * {@see Logger::security()} with redacted arguments (key/token/password/
 * secret-like fields are replaced with `[REDACTED]` — keys are never
 * logged) and via the tamper-evident JSONL trail
 * {@see \Siro\Core\Audit::log()} (`ai.tool.executed` / `ai.tool.blocked` /
 * `ai.tool.error`, same redacted arguments). An optional
 * {@see BudgetTracker} reserves the estimated tokens before each provider call (atomically, so parallel agents
 * cannot both pass the budget) and settles the reservation against the
 * provider-reported actual usage after it. A failed provider call keeps
 * its reservation: the estimate was already admitted against the
 * budget, so failures are fail-safe rather than free.
 *
 * Tool-call ids: a provider may omit the id, send `""`, or (Gemini)
 * reuse the tool name — all three are normalised here to a generated
 * unique id (`call_…`, see {@see ToolCallId}), so the assistant message
 * and the tool-result message always carry a distinct, non-empty id.
 *
 * Result shape: `run()` returns `content`, `messages`, `usage`,
 * `rounds`, `blocked`, and `truncated`. `truncated` is true only when
 * the loop stopped at `maxRounds` while the provider still wanted
 * another tool round (the last round's tool results ARE in `messages`,
 * but no final answer was produced). A tool (or the approver) that
 * throws does NOT abort the run: the exception is converted into a
 * tool-result message (`Tool '<name>' failed: <message>`) so the
 * provider can react, and the loop continues.
 *
 * Tool-round history is translated per provider before each call: the
 * agent keeps its own history in the canonical OpenAI shape (assistant
 * messages carry OpenAI wire `tool_calls`, tool results are `role: "tool"`
 * messages), but Anthropic gets `tool_use`/`tool_result` content blocks
 * and Gemini gets `functionCall`/`functionResponse` parts — sending the
 * OpenAI shape to either native provider is a vendor 400 on round 2.
 * All tool results of one round merge into a single message/content:
 * Anthropic requires strict user/assistant alternation, and Gemini
 * requires all `functionResponse` parts in one `user` content, in the
 * same order as the `functionCall` parts (its `Content.role` is only
 * `user`/`model` — the legacy `role: "function"` is never sent).
 * OpenAI-compatible providers get the history unchanged. The history
 * returned by run() stays in the canonical OpenAI shape.
 *
 * @package Siro\Core\Ai
 */
class Agent
{
    private int $maxRounds;

    /** @var (callable(string, array<string, mixed>): bool)|null */
    private $approver;

    private ?BudgetTracker $budget;

    /**
     * @param array<string, mixed> $options Supported keys: 'maxRounds' (int,
     *   default LlmProvider::MAX_TOOL_ROUNDS), 'approver'
     *   (callable(string $toolName, array $arguments): bool | null),
     *   'budget' (BudgetTracker | null).
     *
     * @throws AiException when an option is invalid.
     */
    public function __construct(
        private readonly LlmProvider $provider,
        private readonly ToolRegistry $registry,
        private readonly string $instructions = '',
        array $options = []
    ) {
        $maxRoundsRaw = $options['maxRounds'] ?? LlmProvider::MAX_TOOL_ROUNDS;
        if (!is_numeric($maxRoundsRaw)) {
            throw new AiException('Agent option "maxRounds" must be an integer.');
        }
        $maxRounds = (int) $maxRoundsRaw;
        if ($maxRounds < 1) {
            throw new AiException('Agent option "maxRounds" must be at least 1.');
        }
        $this->maxRounds = $maxRounds;

        $approver = $options['approver'] ?? null;
        if ($approver !== null && !is_callable($approver)) {
            throw new AiException('Agent option "approver" must be a callable.');
        }
        /** @var (callable(string, array<string, mixed>): bool)|null $approver */
        $this->approver = $approver;

        $budget = $options['budget'] ?? null;
        if ($budget !== null && !$budget instanceof BudgetTracker) {
            throw new AiException('Agent option "budget" must be a BudgetTracker or null.');
        }
        $this->budget = $budget;
    }

    /**
     * Run the agent loop over the given conversation.
     *
     * The provider result is the LlmProvider::chat() shape, including the
     * optional `tool_calls` key in the normalized form
     * `list<array{id: string, name: string, arguments: array<string, mixed>}>`
     * (CONTRACT.md amendment); parseToolCalls() consumes exactly that shape.
     *
     * @param list<array<string, mixed>> $messages
     * @return array{content: string, messages: list<array<string, mixed>>,
     *   usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int},
     *   rounds: int, blocked: list<string>, truncated: bool}
     *
     * `truncated` is true when the loop hit `maxRounds` while the
     * provider still requested a tool round (no final answer was
     * produced); false when the provider answered in plain text. A
     * throwing tool/approver never aborts the run — see the class
     * docblock for the error-result shape.
     *
     * @throws AiException on budget exhaustion or a malformed provider response.
     */
    public function run(array $messages): array
    {
        $working = $messages;
        if ($this->instructions !== '') {
            array_unshift($working, ['role' => 'system', 'content' => $this->instructions]);
        }

        $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
        /** @var list<string> $blocked */
        $blocked = [];
        $content = '';
        $rounds = 0;
        $truncated = false;

        for ($round = 1; $round <= $this->maxRounds; $round++) {
            $rounds = $round;

            // Atomic admission: reserve() checks the estimate and records
            // it under one lock — a separate check() + record() pair
            // would let two parallel agents both pass and overspend.
            $estimate = $this->estimateTokens($working);
            if ($this->budget !== null) {
                $this->budget->reserve($estimate);
            }

            $options = [];
            $tools = $this->toolsPayload();
            if ($tools !== []) {
                $options['tools'] = $tools;
            }

            // The provider contract types messages as role/content pairs;
            // the agent additionally carries tool_calls / tool_call_id
            // entries through the same list for tool-capable providers.
            // Before each call the canonical history is translated into
            // this provider's native tool-message shape (Anthropic:
            // tool_use/tool_result blocks; Gemini:
            // functionCall/functionResponse parts). The working history
            // itself stays canonical.
            /** @var list<array{role: string, content: string|list<array<string, mixed>>}> $chatMessages */
            $chatMessages = $this->translateMessagesForProvider($working);
            $response = $this->provider->chat($chatMessages, $options);
            /** @var array<string, mixed> $data */
            $data = $response;

            $rawUsage = $data['usage'] ?? [];
            $rawUsage = is_array($rawUsage) ? $rawUsage : [];
            $callUsage = [
                'prompt_tokens' => self::usageInt($rawUsage, 'prompt_tokens'),
                'completion_tokens' => self::usageInt($rawUsage, 'completion_tokens'),
                'total_tokens' => self::usageInt($rawUsage, 'total_tokens'),
            ];
            $usage = [
                'prompt_tokens' => $usage['prompt_tokens'] + $callUsage['prompt_tokens'],
                'completion_tokens' => $usage['completion_tokens'] + $callUsage['completion_tokens'],
                'total_tokens' => $usage['total_tokens'] + $callUsage['total_tokens'],
            ];
            if ($this->budget !== null) {
                $this->budget->settle($estimate, $callUsage);
            }

            $rawContent = $data['content'] ?? '';
            $content = is_string($rawContent) ? $rawContent : '';

            $toolCalls = $this->parseToolCalls($data);
            $assistantMessage = ['role' => 'assistant', 'content' => $content];
            if ($toolCalls !== []) {
                // Re-encode to the OpenAI wire shape for the next request.
                // The provider returns tool_calls normalized ({id, name,
                // arguments: array}); strict OpenAI-compatible vendors
                // reject that shape on the follow-up call ("invalid
                // tool_call type") — they require {id, type: "function",
                // function: {name, arguments: "<json string>"}}.
                $assistantMessage['tool_calls'] = self::toWireToolCalls($toolCalls);
            }
            $working[] = $assistantMessage;

            if ($toolCalls === []) {
                break;
            }

            foreach ($toolCalls as $call) {
                $working[] = $this->executeToolCall($call, $blocked);
            }

            // The loop only reaches here when the provider requested
            // another tool round: if this was the last allowed round,
            // the run ends capped, with no final answer.
            if ($round === $this->maxRounds) {
                $truncated = true;
            }
        }

        return [
            'content' => $content,
            'messages' => $working,
            'usage' => $usage,
            'rounds' => $rounds,
            'blocked' => $blocked,
            'truncated' => $truncated,
        ];
    }

    /**
     * Encode parsed tool calls back to the OpenAI wire shape, for
     * inclusion in the assistant message of the follow-up request.
     *
     * @param list<array{id: string, name: string, arguments: array<string, mixed>}> $toolCalls
     * @return list<array{id: string, type: string, function: array{name: string, arguments: string}}>
     */
    private static function toWireToolCalls(array $toolCalls): array
    {
        $wire = [];
        foreach ($toolCalls as $call) {
            // Empty arguments must encode as a JSON object ("{}"), never
            // a JSON array ("[]") — strict OpenAI-compatible vendors
            // reject a non-object arguments string.
            $encoded = $call['arguments'] === [] ? '{}' : json_encode($call['arguments']);
            $wire[] = [
                'id' => $call['id'],
                'type' => 'function',
                'function' => [
                    'name' => $call['name'],
                    'arguments' => $encoded === false ? '{}' : $encoded,
                ],
            ];
        }
        return $wire;
    }

    /**
     * Translate the canonical (OpenAI-shaped) working history into the
     * native tool-message shape of the configured provider.
     *
     * Anthropic has no `role: "tool"` message: the assistant's tool calls
     * become `tool_use` blocks and each result becomes a `tool_result`
     * block in a `role: "user"` message. Gemini wants the call as a
     * `functionCall` part in a `role: "model"` message and the results as
     * `functionResponse` parts in a single `role: "user"` content
     * (Google's current documented shape: `Content.role` is only
     * `user`/`model`, and parallel calls return all `functionResponse`
     * parts in one content, in matching order). Any other
     * provider (OpenAI-compatible) takes the history unchanged.
     *
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    private function translateMessagesForProvider(array $messages): array
    {
        $name = $this->provider->name();
        if ($name === 'anthropic') {
            return $this->translateForAnthropic($messages);
        }
        if ($name === 'gemini') {
            return $this->translateForGemini($messages);
        }
        return $messages;
    }

    /**
     * Anthropic Messages API shape: assistant content is a list of blocks
     * (`text` + `tool_use` with `input` as an object); a tool result is a
     * `tool_result` block (with the matching `tool_use_id`) inside a
     * `role: "user"` message. All `tool_result` blocks of one round merge
     * into a SINGLE `user` message, in call order: consecutive `user`
     * messages violate Anthropic's strict user/assistant alternation
     * (400). Plain user/system messages pass through.
     *
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    private function translateForAnthropic(array $messages): array
    {
        $translated = [];
        /** @var list<array<string, mixed>> $pendingResults */
        $pendingResults = [];
        $flush = static function () use (&$translated, &$pendingResults): void {
            if ($pendingResults === []) {
                return;
            }
            $translated[] = ['role' => 'user', 'content' => $pendingResults];
            $pendingResults = [];
        };
        foreach ($messages as $message) {
            $role = $message['role'] ?? '';
            if ($role === 'assistant' && isset($message['tool_calls']) && is_array($message['tool_calls'])) {
                $flush();
                $blocks = [];
                $content = $message['content'] ?? '';
                if (is_string($content) && $content !== '') {
                    $blocks[] = ['type' => 'text', 'text' => $content];
                }
                foreach ($message['tool_calls'] as $wireCall) {
                    if (!is_array($wireCall)) {
                        continue;
                    }
                    $call = self::wireCallToNormalized($wireCall);
                    $blocks[] = [
                        'type' => 'tool_use',
                        'id' => $call['id'] ?? '',
                        'name' => $call['name'],
                        // `input` must be an object on the wire, never [].
                        'input' => $call['arguments'] === [] ? new \stdClass() : $call['arguments'],
                    ];
                }
                $translated[] = ['role' => 'assistant', 'content' => $blocks];
                continue;
            }
            if ($role === 'tool') {
                $toolCallId = $message['tool_call_id'] ?? null;
                $content = $message['content'] ?? '';
                // Accumulate: flushed as one merged user message, so a
                // multi-tool round never emits consecutive user messages.
                $pendingResults[] = [
                    'type' => 'tool_result',
                    'tool_use_id' => is_string($toolCallId) ? $toolCallId : '',
                    'content' => is_string($content) ? $content : '',
                ];
                continue;
            }
            $flush();
            $translated[] = $message;
        }
        $flush();
        return $translated;
    }

    /**
     * Gemini generateContent shape: the assistant's tool calls become
     * `functionCall` parts (`args` as an object) in a `role: "model"`
     * message; tool results become `functionResponse` parts (with the
     * tool name and the result string) in a single `role: "user"` content.
     * `Content.role` supports only `user`/`model` — the legacy
     * `role: "function"` is never sent — and all `functionResponse` parts
     * of one round go in that one content, in the same order as the
     * `functionCall` parts, so user/model alternation holds. Plain
     * user/assistant messages pass through (the provider maps
     * assistant to `model`).
     *
     * @param list<array<string, mixed>> $messages
     * @return list<array<string, mixed>>
     */
    private function translateForGemini(array $messages): array
    {
        $translated = [];
        /** @var list<array<string, mixed>> $pendingResponses */
        $pendingResponses = [];
        $flush = static function () use (&$translated, &$pendingResponses): void {
            if ($pendingResponses === []) {
                return;
            }
            $translated[] = ['role' => 'user', 'content' => $pendingResponses];
            $pendingResponses = [];
        };
        foreach ($messages as $message) {
            $role = $message['role'] ?? '';
            if ($role === 'assistant' && isset($message['tool_calls']) && is_array($message['tool_calls'])) {
                $flush();
                $parts = [];
                $content = $message['content'] ?? '';
                if (is_string($content) && $content !== '') {
                    $parts[] = ['text' => $content];
                }
                foreach ($message['tool_calls'] as $wireCall) {
                    if (!is_array($wireCall)) {
                        continue;
                    }
                    $call = self::wireCallToNormalized($wireCall);
                    $parts[] = ['functionCall' => [
                        'name' => $call['name'],
                        // `args` must be an object on the wire, never [].
                        'args' => $call['arguments'] === [] ? new \stdClass() : $call['arguments'],
                    ]];
                }
                $translated[] = ['role' => 'model', 'content' => $parts];
                continue;
            }
            if ($role === 'tool') {
                $name = $message['tool'] ?? '';
                $content = $message['content'] ?? '';
                // Accumulate: flushed as one merged user content, so a
                // multi-tool round never emits consecutive contents and
                // the parts stay in call order.
                $pendingResponses[] = [
                    'functionResponse' => [
                        'name' => is_string($name) ? $name : '',
                        'response' => ['content' => is_string($content) ? $content : ''],
                    ],
                ];
                continue;
            }
            $flush();
            $translated[] = $message;
        }
        $flush();
        return $translated;
    }

    /**
     * Decode one assistant-message tool call (OpenAI wire shape, as stored
     * in the working history) back to the normalized
     * `{id, name, arguments}` form the per-provider translators need.
     * The normalized shape is accepted as a fallback.
     *
     * @param array<mixed, mixed> $wireCall
     * @return array{id: string|null, name: string, arguments: array<string, mixed>}
     */
    private static function wireCallToNormalized(array $wireCall): array
    {
        $function = $wireCall['function'] ?? null;
        if (is_array($function)) {
            $name = $function['name'] ?? '';
            $arguments = $function['arguments'] ?? [];
            if (is_string($arguments)) {
                $decoded = json_decode($arguments, true);
                $arguments = is_array($decoded) ? $decoded : [];
            }
        } else {
            $name = $wireCall['name'] ?? '';
            $arguments = $wireCall['arguments'] ?? [];
        }
        if (!is_array($arguments)) {
            $arguments = [];
        }
        /** @var array<string, mixed> $arguments */
        $id = $wireCall['id'] ?? null;
        return [
            'id' => is_string($id) ? $id : null,
            'name' => is_string($name) ? $name : '',
            'arguments' => $arguments,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function toolsPayload(): array
    {
        $tools = [];
        foreach ($this->registry->all() as $tool) {
            $tools[] = $tool->schema();
        }
        return $tools;
    }

    /** @param list<array<string, mixed>> $messages */
    private function estimateTokens(array $messages): int
    {
        $encoded = json_encode($messages);
        return (int) ceil(strlen($encoded === false ? '' : $encoded) / 4);
    }

    /** @param array<mixed, mixed> $usage */
    private static function usageInt(array $usage, string $key): int
    {
        $value = $usage[$key] ?? 0;
        // Negative provider-reported usage must never reduce the budget.
        return max(0, is_numeric($value) ? (int) $value : 0);
    }

    /**
     * Parse tool_calls out of a provider chat response.
     *
     * Consumes the normalized shape from the CONTRACT.md amendment:
     * `list<array{id: string, name: string, arguments: array<string, mixed>}>`.
     * The legacy OpenAI wire shape (`{function: {name, arguments}}` with
     * arguments as a JSON string) is also accepted, so providers that
     * still return it verbatim keep working.
     *
     * @param array<string, mixed> $data
     * @return list<array{id: string, name: string, arguments: array<string, mixed>}>
     *
     * @throws AiException on malformed tool_calls (not a list, missing
     *   name, non-object arguments, or an unknown tool name).
     */
    private function parseToolCalls(array $data): array
    {
        $raw = $data['tool_calls'] ?? null;
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw)) {
            throw new AiException('Malformed tool_calls in provider response: expected a list.');
        }

        $calls = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                throw new AiException('Malformed tool_call in provider response: expected an object.');
            }
            // Normalized shape: {id, name, arguments: array}.
            $name = $entry['name'] ?? null;
            $arguments = $entry['arguments'] ?? null;
            if (!is_string($name) || $name === '') {
                // Legacy OpenAI wire shape: {function: {name, arguments}}.
                $function = $entry['function'] ?? null;
                if (!is_array($function)) {
                    throw new AiException('Malformed tool_call in provider response: missing tool name.');
                }
                $name = $function['name'] ?? null;
                if (!is_string($name) || $name === '') {
                    throw new AiException('Malformed tool_call in provider response: missing tool name.');
                }
                $arguments = $function['arguments'] ?? [];
            }
            if (!$this->registry->has($name)) {
                throw new AiException("Unknown tool '{$name}' requested by the provider.");
            }

            if (is_string($arguments)) {
                $decoded = json_decode($arguments, true);
                if (!is_array($decoded) || (array_is_list($decoded) && $decoded !== [])) {
                    throw new AiException(
                        "Malformed tool_call arguments for tool '{$name}': expected a JSON object."
                    );
                }
                $arguments = $decoded;
            }
            if (!is_array($arguments)) {
                throw new AiException(
                    "Malformed tool_call arguments for tool '{$name}': expected an object."
                );
            }
            // A JSON array is not a tool-arguments object — the string
            // form ("[1,2,3]") was already rejected above; the
            // already-decoded array form ([1,2,3]) must be rejected
            // here too, not executed. An empty list ([]) is the empty
            // object, as elsewhere.
            if (array_is_list($arguments) && $arguments !== []) {
                throw new AiException(
                    "Malformed tool_call arguments for tool '{$name}': expected a JSON object."
                );
            }
            /** @var array<string, mixed> $arguments */
            // A missing or empty-string id is normalised to a generated
            // unique id (M4/R3B-N12): the wire shape and the tool
            // result must never carry "" (or the tool name, as Gemini
            // does), or two calls in one round collide.
            $id = $entry['id'] ?? null;
            $calls[] = [
                'id' => is_string($id) && $id !== '' ? $id : ToolCallId::generate(),
                'name' => $name,
                'arguments' => $arguments,
            ];
        }

        return $calls;
    }

    /**
     * Execute one parsed tool call, enforcing the approval gate.
     *
     * A throwing tool (or approver) never aborts the run: the exception
     * is converted into a tool-result message (`Tool '<name>' failed:
     * <message>`) so the provider can react, and the loop continues.
     * An approver that throws is fail-closed — the tool is not run.
     * Every outcome is audit-logged to the JSONL trail as well as to
     * the security logger (M26); arguments are redacted in both.
     *
     * @param array{id: string|null, name: string, arguments: array<string, mixed>} $call
     * @param list<string> $blocked
     * @return array<string, mixed> The tool-result message to append.
     */
    private function executeToolCall(array $call, array &$blocked): array
    {
        $name = $call['name'];
        $arguments = $call['arguments'];
        $redacted = self::redactArguments($arguments);

        // parseToolCalls() already verified the tool exists.
        $tool = $this->registry->get($name);
        if ($tool === null) {
            throw new AiException("Unknown tool '{$name}'.");
        }

        // Mutability comes from the registry's registration-time flag,
        // never from the tool object (a tool must not self-report).
        if ($this->registry->isMutating($name)) {
            try {
                $approved = $this->approver !== null && ($this->approver)($name, $arguments) === true;
            } catch (\Throwable $e) {
                // Fail closed, but do not abort the run: report the
                // approval failure as a tool error result.
                $message = "Tool '{$name}' failed: approval check failed: " . $e->getMessage();
                Logger::security('ai.tool.error', [
                    'tool' => $name,
                    'arguments' => $redacted,
                    'error' => substr($e->getMessage(), 0, 200),
                ]);
                Audit::log('ai.tool.error', [
                    'tool' => $name,
                    'arguments' => $redacted,
                    'error' => substr($e->getMessage(), 0, 200),
                ]);
                return $this->toolMessage($call, $message);
            }
            if (!$approved) {
                $blocked[] = $name;
                Logger::security('ai.tool.blocked', [
                    'tool' => $name,
                    'arguments' => $redacted,
                ]);
                Audit::log('ai.tool.blocked', ['tool' => $name, 'arguments' => $redacted]);
                return $this->toolMessage($call, "Tool '{$name}' requires approval and was not run.");
            }
        }

        try {
            $result = $tool->handle($arguments);
        } catch (\Throwable $e) {
            $message = "Tool '{$name}' failed: " . $e->getMessage();
            Logger::security('ai.tool.error', [
                'tool' => $name,
                'arguments' => $redacted,
                'error' => substr($e->getMessage(), 0, 200),
            ]);
            Audit::log('ai.tool.error', [
                'tool' => $name,
                'arguments' => $redacted,
                'error' => substr($e->getMessage(), 0, 200),
            ]);
            return $this->toolMessage($call, $message);
        }
        Logger::security('ai.tool.executed', [
            'tool' => $name,
            'arguments' => $redacted,
        ]);
        Audit::log('ai.tool.executed', ['tool' => $name, 'arguments' => $redacted]);

        return $this->toolMessage($call, self::resultToString($result));
    }

    /**
     * @param array{id: string|null, name: string, arguments: array<string, mixed>} $call
     * @return array<string, mixed>
     */
    private function toolMessage(array $call, string $content): array
    {
        $message = ['role' => 'tool', 'content' => $content, 'tool' => $call['name']];
        if ($call['id'] !== null) {
            $message['tool_call_id'] = $call['id'];
        }
        return $message;
    }

    private static function resultToString(mixed $result): string
    {
        if (is_string($result)) {
            return $result;
        }
        if (is_bool($result)) {
            return $result ? 'true' : 'false';
        }
        if ($result === null) {
            return '';
        }
        if (is_scalar($result)) {
            return (string) $result;
        }
        $encoded = json_encode($result);
        return $encoded === false ? '' : $encoded;
    }

    /**
     * Recursively replace secret-like argument values with '[REDACTED]'.
     * Any key containing key/token/password/passwd/secret/auth/credential
     * (case-insensitive) is redacted, at any depth.
     *
     * @param array<mixed, mixed> $arguments
     * @return array<mixed, mixed>
     */
    private static function redactArguments(array $arguments): array
    {
        $redacted = [];
        foreach ($arguments as $key => $value) {
            if (self::isSensitiveKey(strtolower((string) $key))) {
                $redacted[$key] = '[REDACTED]';
                continue;
            }
            $redacted[$key] = is_array($value) ? self::redactArguments($value) : $value;
        }
        return $redacted;
    }

    private static function isSensitiveKey(string $lowerKey): bool
    {
        foreach (['key', 'token', 'password', 'passwd', 'secret', 'auth', 'credential'] as $needle) {
            if (str_contains($lowerKey, $needle)) {
                return true;
            }
        }
        return false;
    }
}
