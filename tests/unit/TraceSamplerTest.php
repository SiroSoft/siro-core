<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Debug\TraceSampler;

/**
 * TRACE_SAMPLE_RATE: production tracing measured ~21% throughput cost
 * at full fidelity (2026-12-31); sampling must be exact at the edges
 * (0 = never, 1 = always) and fail safe to full tracing on typos.
 */
final class TraceSamplerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        unset($_ENV['TRACE_SAMPLE_RATE']);
        putenv('TRACE_SAMPLE_RATE');
    }

    protected function tearDown(): void
    {
        unset($_ENV['TRACE_SAMPLE_RATE']);
        putenv('TRACE_SAMPLE_RATE');
        parent::tearDown();
    }

    public function testRateDefaultsToFullTracingWhenUnset(): void
    {
        self::assertSame(1.0, TraceSampler::rateFromEnv());
    }

    public function testRateParsesFraction(): void
    {
        $_ENV['TRACE_SAMPLE_RATE'] = '0.1';
        self::assertSame(0.1, TraceSampler::rateFromEnv());
    }

    public function testRateClampsOutOfRangeValues(): void
    {
        $_ENV['TRACE_SAMPLE_RATE'] = '10';
        self::assertSame(1.0, TraceSampler::rateFromEnv());

        $_ENV['TRACE_SAMPLE_RATE'] = '-0.5';
        self::assertSame(0.0, TraceSampler::rateFromEnv());
    }

    public function testRateFallsBackToFullOnNonNumericTypo(): void
    {
        $_ENV['TRACE_SAMPLE_RATE'] = 'ten-percent';
        self::assertSame(1.0, TraceSampler::rateFromEnv());
    }

    public function testShouldSampleEdgesAreExact(): void
    {
        self::assertTrue(TraceSampler::shouldSample(1.0, 0.999999));
        self::assertFalse(TraceSampler::shouldSample(0.0, 0.0));
    }

    public function testShouldSampleComparesRollAgainstRate(): void
    {
        self::assertTrue(TraceSampler::shouldSample(0.1, 0.0999));
        self::assertFalse(TraceSampler::shouldSample(0.1, 0.1));
        self::assertFalse(TraceSampler::shouldSample(0.1, 0.5));
    }
}
