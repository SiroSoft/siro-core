<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

use Siro\Core\Ai\Budget\BudgetTracker;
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
 *
 * Every tool execution and every block is audit-logged via
 * {@see Logger::security()} with redacted arguments (key/token/password/
 * secret-like fields are replaced with `[REDACTED]` — keys are never
 * logged). An optional {@see BudgetTracker} reserves the estimated
 * tokens before each provider call (atomically, so parallel agents
 * cannot both pass the budget) and settles the reservation against the
 * provider-reported actual usage after it. A failed provider call keeps
 * its reservation: the estimate was already admitted against the
 * budget, so failures are fail-safe rather than free.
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
     *   rounds: int, blocked: list<string>}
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
            /** @var list<array{role: string, content: string}> $chatMessages */
            $chatMessages = $working;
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
        }

        return [
            'content' => $content,
            'messages' => $working,
            'usage' => $usage,
            'rounds' => $rounds,
            'blocked' => $blocked,
        ];
    }

    /**
     * Encode parsed tool calls back to the OpenAI wire shape, for
     * inclusion in the assistant message of the follow-up request.
     *
     * @param list<array{id: string|null, name: string, arguments: array<string, mixed>}> $toolCalls
     * @return list<array{id: string, type: string, function: array{name: string, arguments: string}}>
     */
    private static function toWireToolCalls(array $toolCalls): array
    {
        $wire = [];
        foreach ($toolCalls as $call) {
            $encoded = json_encode($call['arguments']);
            $wire[] = [
                'id' => $call['id'] ?? '',
                'type' => 'function',
                'function' => [
                    'name' => $call['name'],
                    'arguments' => $encoded === false ? '{}' : $encoded,
                ],
            ];
        }
        return $wire;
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
     * @return list<array{id: string|null, name: string, arguments: array<string, mixed>}>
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
            /** @var array<string, mixed> $arguments */
            $id = $entry['id'] ?? null;
            $calls[] = [
                'id' => is_string($id) ? $id : null,
                'name' => $name,
                'arguments' => $arguments,
            ];
        }

        return $calls;
    }

    /**
     * Execute one parsed tool call, enforcing the approval gate.
     *
     * @param array{id: string|null, name: string, arguments: array<string, mixed>} $call
     * @param list<string> $blocked
     * @return array<string, mixed> The tool-result message to append.
     */
    private function executeToolCall(array $call, array &$blocked): array
    {
        $name = $call['name'];
        $arguments = $call['arguments'];

        // parseToolCalls() already verified the tool exists.
        $tool = $this->registry->get($name);
        if ($tool === null) {
            throw new AiException("Unknown tool '{$name}'.");
        }

        if ($tool->isMutating()) {
            $approved = $this->approver !== null && ($this->approver)($name, $arguments) === true;
            if (!$approved) {
                $blocked[] = $name;
                Logger::security('ai.tool.blocked', [
                    'tool' => $name,
                    'arguments' => self::redactArguments($arguments),
                ]);
                return $this->toolMessage($call, "Tool '{$name}' requires approval and was not run.");
            }
        }

        $result = $tool->handle($arguments);
        Logger::security('ai.tool.executed', [
            'tool' => $name,
            'arguments' => self::redactArguments($arguments),
        ]);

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
