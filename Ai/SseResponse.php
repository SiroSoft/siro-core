<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * Server-Sent Events (SSE) parsing for streamed LLM responses (G9 A2).
 *
 * Parses a raw SSE body into events and extracts the concatenated text
 * deltas from OpenAI-style or plain `{"content": ...}` JSON payloads.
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
     * are skipped silently.
     *
     * @param list<array{event: string|null, data: string}> $events
     */
    public static function extractText(array $events): string
    {
        $text = '';
        foreach ($events as $event) {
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
}
