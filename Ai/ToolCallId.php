<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * Unique tool-call ids.
 *
 * Providers sometimes omit the per-call id (or send `""`, or — Gemini —
 * reuse the tool name, so two calls to the same tool in one round
 * collide). The Agent and all three providers normalise a missing/empty
 * id through here, so every tool call in a round carries a distinct,
 * non-empty id. The `call_` prefix matches the OpenAI convention.
 *
 * @package Siro\Core\Ai
 */
final class ToolCallId
{
    private static int $counter = 0;

    public static function generate(): string
    {
        self::$counter++;
        return 'call_' . self::$counter . '_' . bin2hex(random_bytes(8));
    }
}
