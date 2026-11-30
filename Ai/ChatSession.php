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
 * deltas carry no usage metadata, so the reservation stands as the
 * charge for that turn. Without a budget the session is unenforced —
 * use {@see ProviderFactory::chatSession()} to get a session with the
 * configured budget already attached.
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
     * @param array<string, mixed> $options
     * @return array{content: string, model: string, finish_reason: string|null,
     *               usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int}}
     */
    public function ask(string $message, array $options = []): array
    {
        $this->messages[] = ['role' => 'user', 'content' => $message];
        $estimate = $this->budget !== null ? $this->estimateTokens($this->messages) : 0;
        if ($this->budget !== null) {
            $this->budget->reserve($estimate);
        }
        $result = $this->provider->chat($this->messages, $options);
        if ($this->budget !== null) {
            $this->budget->settle($estimate, self::usageArray($result['usage']));
        }
        $this->messages[] = ['role' => 'assistant', 'content' => $result['content']];
        return $result;
    }

    /**
     * Stream one user message as SSE, invoking $onToken per text delta.
     *
     * The SSE path returns the model that was actually used: `$options['model']`
     * when given, otherwise the `model` in the caller-supplied
     * `$options['payload']` (the stream itself carries no model field), or
     * `''` when neither is given. Usage stays zeroed: SSE text deltas
     * carry no usage metadata, so no token counts can be reported.
     *
     * @param callable(string $token): void $onToken
     * @param array<string, mixed> $options e.g. ['stream_url' => ..., 'payload' => [...],
     *               'headers' => [...], 'model' => ...]
     * @return array{content: string, model: string, finish_reason: string|null,
     *               usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int}}
     *
     * @throws AiException when the streaming endpoint returns an HTTP error.
     */
    public function streamAsk(string $message, callable $onToken, array $options = []): array
    {
        $this->messages[] = ['role' => 'user', 'content' => $message];

        $streamUrl = $options['stream_url'] ?? $options['url'] ?? null;
        if (!is_string($streamUrl) || $streamUrl === '') {
            $chatOptions = $options;
            unset($chatOptions['stream_url'], $chatOptions['url'], $chatOptions['payload'], $chatOptions['headers']);
            $estimate = $this->budget !== null ? $this->estimateTokens($this->messages) : 0;
            if ($this->budget !== null) {
                $this->budget->reserve($estimate);
            }
            $result = $this->provider->chat($this->messages, $chatOptions);
            if ($this->budget !== null) {
                $this->budget->settle($estimate, self::usageArray($result['usage']));
            }
            if ($result['content'] !== '') {
                $onToken($result['content']);
            }
            $this->messages[] = ['role' => 'assistant', 'content' => $result['content']];
            return $result;
        }

        // SSE deltas carry no usage metadata, so the reservation below
        // stands as the charge for this turn (it is never settled).
        if ($this->budget !== null) {
            $this->budget->reserve($this->estimateTokens($this->messages));
        }

        $payload = $options['payload'] ?? ['messages' => $this->messages, 'stream' => true];
        /** @var array<string, string> $headers */
        $headers = $options['headers'] ?? [];

        $content = '';
        $buffer = '';
        $onChunk = static function (string $chunk) use ($onToken, &$content, &$buffer): void {
            $buffer .= str_replace("\r\n", "\n", $chunk);
            while (($pos = strpos($buffer, "\n\n")) !== false) {
                $block = substr($buffer, 0, $pos);
                $buffer = substr($buffer, $pos + 2);
                $text = SseResponse::extractText(SseResponse::parse($block));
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
            $text = SseResponse::extractText(SseResponse::parse($buffer));
            if ($text !== '') {
                $content .= $text;
                $onToken($text);
            }
        }

        $this->messages[] = ['role' => 'assistant', 'content' => $content];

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
            'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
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
