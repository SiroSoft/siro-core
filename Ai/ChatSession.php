<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

use Siro\Core\Ai\Budget\BudgetTracker;
use Siro\Core\Http;

/**
 * Multi-turn chat session over an LlmProvider (G9 A2).
 *
 * `ask()` runs a normal (non-streaming) turn; `streamAsk()` streams the
 * reply as Server-Sent Events. Streaming needs a streamable endpoint:
 * pass its URL as `$options['stream_url']` (or `'url'`) together with
 * optional `'payload'` and `'headers'`. Without a URL, `streamAsk()`
 * falls back to the provider's `chat()` and delivers the whole reply as
 * a single token, so sessions stay testable without network I/O.
 *
 * An optional {@see BudgetTracker} enforces the daily token budget: the
 * estimated tokens are reserved atomically before each provider call
 * and settled against the provider-reported actual usage after it (the
 * same reserve/settle pair the Agent uses). On the SSE path the streamed
 * usage metadata (when the vendor sends it, usually on the final chunk)
 * is used to settle; when the stream carries no usage the reservation
 * stands as the charge for that turn. Without a budget the session is
 * unenforced — use {@see ProviderFactory::chatSession()} to get a session with the
 * configured budget already attached.
 *
 * History is mutated only after a turn succeeds: the user message is
 * sent as part of a request copy, and appended to the session (with
 * the assistant reply) only once the call returns — a failed call or
 * a retry can never duplicate it (R1B-N9 / R3B-N11).
 *
 * @package Siro\Core\Ai
 */
final class ChatSession
{
    /** @var list<array{role: string, content: string}> */
    private array $messages;

    /**
     * @param list<array{role: string, content: string}> $messages
     * @param BudgetTracker|null $budget Daily token budget to enforce, or
     *   null for an unenforced session.
     */
    public function __construct(
        private LlmProvider $provider,
        array $messages = [],
        private ?BudgetTracker $budget = null
    ) {
        $this->messages = $messages;
    }

    /**
     * Send one user message and append the assistant's reply.
     *
     * The user message is appended to the session only after the
     * provider call succeeds: on failure the history is untouched, so
     * a retry sends the message exactly once (R1B-N9).
     *
     * @param array<string, mixed> $options
     * @return array{content: string, model: string, finish_reason: string|null,
     *               usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int}}
     */
    public function ask(string $message, array $options = []): array
    {
        $userMessage = ['role' => 'user', 'content' => $message];
        $requestMessages = [...$this->messages, $userMessage];
        $estimate = $this->budget !== null ? $this->estimateTokens($requestMessages) : 0;
        if ($this->budget !== null) {
            $this->budget->reserve($estimate);
        }
        $result = $this->provider->chat($requestMessages, $options);
        if ($this->budget !== null) {
            $this->budget->settle($estimate, self::usageArray($result['usage']));
        }
        $this->messages = [...$requestMessages, ['role' => 'assistant', 'content' => $result['content']]];
        return $result;
    }

    /**
     * Stream one user message as SSE, invoking $onToken per text delta.
     *
     * The SSE path returns the model that was actually used: `$options['model']`
     * when given, otherwise the `model` in the caller-supplied
     * `$options['payload']` (the stream itself carries no model field), or
     * `''` when neither is given. Usage is the real streamed usage when
     * the vendor sends it (OpenAI `usage` / Gemini `usageMetadata`,
     * usually on the final chunk — see {@see SseResponse::extractUsage()}),
     * and zeroed only when the stream carries none.
     *
     * An `event: error` in the stream throws an AiException with the
     * vendor's message instead of being swallowed as an empty reply.
     * Like ask(), the user message is appended to the session only
     * after the stream succeeds — a failed stream or a retry never
     * duplicates it (R3B-N11).
     *
     * @param callable(string $token): void $onToken
     * @param array<string, mixed> $options e.g. ['stream_url' => ..., 'payload' => [...],
     *               'headers' => [...], 'model' => ...]
     * @return array{content: string, model: string, finish_reason: string|null,
     *               usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int}}
     *
     * @throws AiException when the streaming endpoint returns an HTTP error
     *   or an SSE error event.
     */
    public function streamAsk(string $message, callable $onToken, array $options = []): array
    {
        $userMessage = ['role' => 'user', 'content' => $message];
        $requestMessages = [...$this->messages, $userMessage];

        $streamUrl = $options['stream_url'] ?? $options['url'] ?? null;
        if (!is_string($streamUrl) || $streamUrl === '') {
            $chatOptions = $options;
            unset($chatOptions['stream_url'], $chatOptions['url'], $chatOptions['payload'], $chatOptions['headers']);
            $estimate = $this->budget !== null ? $this->estimateTokens($requestMessages) : 0;
            if ($this->budget !== null) {
                $this->budget->reserve($estimate);
            }
            $result = $this->provider->chat($requestMessages, $chatOptions);
            if ($this->budget !== null) {
                $this->budget->settle($estimate, self::usageArray($result['usage']));
            }
            if ($result['content'] !== '') {
                $onToken($result['content']);
            }
            $this->messages = [...$requestMessages, ['role' => 'assistant', 'content' => $result['content']]];
            return $result;
        }

        // SSE deltas may carry usage metadata (usually on the final
        // chunk); when they carry none, the reservation below stands
        // as the charge for this turn (it is never settled).
        $estimate = $this->budget !== null ? $this->estimateTokens($requestMessages) : 0;
        if ($this->budget !== null) {
            $this->budget->reserve($estimate);
        }

        $payload = $options['payload'] ?? ['messages' => $requestMessages, 'stream' => true];
        /** @var array<string, string> $headers */
        $headers = $options['headers'] ?? [];

        $content = '';
        $buffer = '';
        $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
        $streamError = null;
        $onChunk = static function (string $chunk) use ($onToken, &$content, &$buffer, &$usage, &$streamError): void {
            $buffer .= str_replace("\r\n", "\n", $chunk);
            while (($pos = strpos($buffer, "\n\n")) !== false) {
                $block = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 2);
                $events = SseResponse::parse($block);
                // An error event aborts the turn (thrown after the
                // stream returns, below) — it is never swallowed.
                $error = SseResponse::extractError($events);
                if ($error !== null && $streamError === null) {
                    $streamError = $error;
                }
                $blockUsage = SseResponse::extractUsage($events);
                if ($blockUsage['total_tokens'] !== 0) {
                    $usage = $blockUsage;
                }
                $text = SseResponse::extractText($events);
                if ($text !== '') {
                    $content .= $text;
                    $onToken($text);
                }
            }
        };
        $response = Http::stream('POST', $streamUrl, $payload, $headers, $onChunk);

        if ($response->status() >= 400) {
            throw new AiException('Streaming request failed with HTTP status ' . $response->status() . '.');
        }

        if ($buffer !== '') {
            $events = SseResponse::parse($buffer);
            $error = SseResponse::extractError($events);
            if ($error !== null && $streamError === null) {
                $streamError = $error;
            }
            $blockUsage = SseResponse::extractUsage($events);
            if ($blockUsage['total_tokens'] !== 0) {
                $usage = $blockUsage;
            }
            $text = SseResponse::extractText($events);
            if ($text !== '') {
                $content .= $text;
                $onToken($text);
            }
        }

        if ($streamError !== null) {
            throw new AiException('Streaming failed: ' . $streamError);
        }

        if ($this->budget !== null && $usage['total_tokens'] !== 0) {
            $this->budget->settle($estimate, $usage);
        }

        $this->messages = [...$requestMessages, ['role' => 'assistant', 'content' => $content]];

        // The provider exposes no model accessor, so the streamed model is
        // the one the caller asked for: $options['model'] first, then the
        // model in the caller-supplied stream payload, else ''.
        $model = '';
        if (is_string($options['model'] ?? null) && $options['model'] !== '') {
            $model = $options['model'];
        } elseif (is_array($payload) && is_string($payload['model'] ?? null) && $payload['model'] !== '') {
            $model = $payload['model'];
        }

        return [
            'content' => $content,
            'model' => $model,
            'finish_reason' => 'stop',
            'usage' => $usage,
        ];
    }

    /** @return list<array{role: string, content: string}> */
    public function messages(): array
    {
        return $this->messages;
    }

    /** @param list<array<string, mixed>> $messages */
    private function estimateTokens(array $messages): int
    {
        $encoded = json_encode($messages);
        return (int) ceil(strlen($encoded === false ? '' : $encoded) / 4);
    }

    /** @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int} */
    private static function usageArray(mixed $usage): array
    {
        $usage = is_array($usage) ? $usage : [];
        return [
            'prompt_tokens' => self::usageInt($usage, 'prompt_tokens'),
            'completion_tokens' => self::usageInt($usage, 'completion_tokens'),
            'total_tokens' => self::usageInt($usage, 'total_tokens'),
        ];
    }

    /** @param array<mixed, mixed> $usage */
    private static function usageInt(array $usage, string $key): int
    {
        $value = $usage[$key] ?? 0;
        // Negative provider-reported usage must never reduce the budget.
        return max(0, is_numeric($value) ? (int) $value : 0);
    }
}
