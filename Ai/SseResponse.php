<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * Server-Sent Events (SSE) parsing for streamed LLM responses (G9 A2).
 *
 * Parses a raw SSE body into events and extracts the concatenated text
 * deltas from OpenAI-style or plain `{"content": ...}` JSON payloads.
 * `event: error` events are surfaced via extractError() (never swallowed
 * as an empty reply) and token usage via extractUsage().
 *
 * @package Siro\Core\Ai
 */
final class SseResponse
{
    /**
     * Parse an SSE body into events.
     *
     * Handles `data:` / `event:` fields, multi-line data (joined with
     * "\n"), ignores `:comment` lines and `[DONE]` terminators, and
     * skips blank / malformed lines silently.
     *
     * @return list<array{event: string|null, data: string}>
     */
    public static function parse(string $body): array
    {
        $normalized = str_replace("\r\n", "\n", $body);
        $normalized = str_replace("\r", "\n", $normalized);

        $events = [];
        $event = null;
        $dataLines = [];

        foreach (explode("\n", $normalized) as $line) {
            if ($line === '') {
                self::flushEvent($events, $event, $dataLines);
                $event = null;
                continue;
            }
            if (str_starts_with($line, ':')) {
                continue;
            }
            if (str_starts_with($line, 'data:')) {
                $value = substr($line, 5);
                if (str_starts_with($value, ' ')) {
                    $value = substr($value, 1);
                }
                $dataLines[] = $value;
                continue;
            }
            if (str_starts_with($line, 'event:')) {
                $value = substr($line, 6);
                if (str_starts_with($value, ' ')) {
                    $value = substr($value, 1);
                }
                $event = $value;
                continue;
            }
            // Unknown field (e.g. `id:`, `retry:`) — ignored per SSE spec.
        }
        self::flushEvent($events, $event, $dataLines);

        return $events;
    }

    /**
     * Flush one buffered event into $events (skips empty buffers and [DONE]).
     *
     * @param list<array{event: string|null, data: string}> $events
     * @param list<string> $dataLines
     */
    private static function flushEvent(array &$events, ?string $event, array &$dataLines): void
    {
        if ($dataLines === []) {
            return;
        }
        $data = implode("\n", $dataLines);
        $dataLines = [];
        if ($data === '[DONE]') {
            return;
        }
        $events[] = ['event' => $event, 'data' => $data];
    }

    /**
     * Concatenate the text deltas from parsed events.
     *
     * OpenAI-style `{"choices":[{"delta":{"content":"..."}}]}` and plain
     * `{"content":"..."}` payloads are supported; non-JSON data lines
     * are skipped silently. `event: error` events never contribute
     * text — see extractError().
     *
     * @param list<array{event: string|null, data: string}> $events
     */
    public static function extractText(array $events): string
    {
        $text = '';
        foreach ($events as $event) {
            if (($event['event'] ?? null) === 'error') {
                continue;
            }
            $decoded = json_decode($event['data'], true);
            if (!is_array($decoded)) {
                continue;
            }
            $choices = $decoded['choices'] ?? null;
            if (is_array($choices) && isset($choices[0]) && is_array($choices[0])) {
                $delta = $choices[0]['delta'] ?? null;
                if (is_array($delta) && isset($delta['content']) && is_string($delta['content'])) {
                    $text .= $delta['content'];
                    continue;
                }
            }
            if (isset($decoded['content']) && is_string($decoded['content'])) {
                $text .= $decoded['content'];
            }
        }
        return $text;
    }

    /**
     * Extract the first stream error, if any event is `event: error`.
     *
     * Understands OpenAI-style `{"error":{"message":...}}`, plain
     * `{"message":...}`, and a bare string payload. Returns null when
     * no event carries an error — an error event must never be silently
     * swallowed as an empty reply.
     *
     * @param list<array{event: string|null, data: string}> $events
     */
    public static function extractError(array $events): ?string
    {
        foreach ($events as $event) {
            if (($event['event'] ?? null) !== 'error') {
                continue;
            }
            $data = trim($event['data']);
            if ($data === '') {
                return 'stream error';
            }
            $decoded = json_decode($data, true);
            if (!is_array($decoded)) {
                return substr($data, 0, 200);
            }
            $error = $decoded['error'] ?? null;
            if (
                is_array($error) && isset($error['message'])
                && is_string($error['message']) && $error['message'] !== ''
            ) {
                return $error['message'];
            }
            if (is_string($error) && $error !== '') {
                return $error;
            }
            if (isset($decoded['message']) && is_string($decoded['message']) && $decoded['message'] !== '') {
                return $decoded['message'];
            }
            return substr($data, 0, 200);
        }
        return null;
    }

    /**
     * Extract token usage from parsed events.
     *
     * OpenAI-style chunks carry `usage: {prompt_tokens,
     * completion_tokens, total_tokens}` (usually on the final chunk);
     * Gemini-style chunks carry `usageMetadata` with
     * `promptTokenCount` / `candidatesTokenCount` / `totalTokenCount`.
     * When several chunks carry usage, the LAST one wins (usage is a
     * running total for the turn, not a per-chunk delta). Returns all
     * zeros when no event carries usage.
     *
     * @param list<array{event: string|null, data: string}> $events
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int}
     */
    public static function extractUsage(array $events): array
    {
        /** @var array{prompt_tokens: int, completion_tokens: int, total_tokens: int} $usage */
        $usage = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];
        foreach ($events as $event) {
            if (($event['event'] ?? null) === 'error') {
                continue;
            }
            $decoded = json_decode($event['data'], true);
            if (!is_array($decoded)) {
                continue;
            }
            $raw = $decoded['usage'] ?? null;
            if (is_array($raw)) {
                $usage = self::usageArray($raw);
                continue;
            }
            $meta = $decoded['usageMetadata'] ?? null;
            if (is_array($meta)) {
                $prompt = self::usageInt($meta, 'promptTokenCount');
                $completion = self::usageInt($meta, 'candidatesTokenCount');
                $total = self::usageInt($meta, 'totalTokenCount');
                $usage = [
                    'prompt_tokens' => $prompt,
                    'completion_tokens' => $completion,
                    'total_tokens' => $total !== 0 ? $total : $prompt + $completion,
                ];
            }
        }
        return $usage;
    }

    /**
     * @param array<mixed, mixed> $usage
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int}
     */
    private static function usageArray(array $usage): array
    {
        $prompt = self::usageInt($usage, 'prompt_tokens');
        $completion = self::usageInt($usage, 'completion_tokens');
        $total = self::usageInt($usage, 'total_tokens');
        return [
            'prompt_tokens' => $prompt,
            'completion_tokens' => $completion,
            'total_tokens' => $total !== 0 ? $total : $prompt + $completion,
        ];
    }

    /** @param array<mixed, mixed> $usage */
    private static function usageInt(array $usage, string $key): int
    {
        $value = $usage[$key] ?? 0;
        return max(0, is_numeric($value) ? (int) $value : 0);
    }
}
