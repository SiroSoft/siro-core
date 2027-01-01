<?php

declare(strict_types=1);

namespace Siro\Core\Debug;

use Siro\Core\Env;

/**
 * Per-request trace sampling decision.
 *
 * Full-fidelity tracing of every request measured ~21% throughput cost
 * (2026-12-31, docs/LOGGER.md). TRACE_SAMPLE_RATE lets production keep
 * TRACE_ENABLED on while persisting only a fraction of traces:
 * 1.0 (default) = every request, 0.1 = ~10%, 0 = none (5xx responses
 * still write a basic trace — see App::run()).
 *
 * The decision is made per request, not at boot, so long-running
 * workers (FrankenPHP/RoadRunner) sample each request independently.
 *
 * @package Siro\Core\Debug
 */
final class TraceSampler
{
    /**
     * Parse TRACE_SAMPLE_RATE. Missing or non-numeric values fall back
     * to 1.0 (previous behaviour: trace everything); numeric values
     * are clamped to [0.0, 1.0] so a typo like "10" (meaning 10%)
     * cannot silently disable or over-enable sampling beyond full.
     */
    public static function rateFromEnv(): float
    {
        $raw = Env::get('TRACE_SAMPLE_RATE');
        if ($raw === null || trim($raw) === '' || !is_numeric(trim($raw))) {
            return 1.0;
        }

        return max(0.0, min(1.0, (float) trim($raw)));
    }

    /**
     * @param float      $rate Fraction of requests to trace, [0.0, 1.0].
     * @param float|null $roll Uniform roll in [0.0, 1.0); injectable for tests.
     */
    public static function shouldSample(float $rate, ?float $roll = null): bool
    {
        if ($rate >= 1.0) {
            return true;
        }
        if ($rate <= 0.0) {
            return false;
        }
        $roll ??= random_int(0, 999_999) / 1_000_000;

        return $roll < $rate;
    }
}
