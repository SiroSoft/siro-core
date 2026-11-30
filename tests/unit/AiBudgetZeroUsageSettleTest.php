<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Ai\Agent;
use Siro\Core\Ai\AiException;
use Siro\Core\Ai\Budget\BudgetTracker;
use Siro\Core\Ai\LlmProvider;
use Siro\Core\Ai\ToolRegistry;
use Siro\Core\Tests\TestCase;

/**
 * Audit #2 R1B N1 (H3 re-break) — daily budget refunded to zero by any
 * provider that omits usage.
 *
 * `settle()` used to reconcile as `used = max(0, used + actual − reserved)`,
 * so a successful call whose provider reported zero usage (Gemini
 * embeddings always return zeros; any OpenAI-compatible vendor omitting
 * `usage` does the same) refunded its whole reservation: 20 consecutive
 * `Agent::run()` calls against a 100-token budget left `usedToday() = 0`.
 *
 * Correct behaviour: a successful call with no reported usage is charged
 * at least its estimate — `settle()` treats missing/zero usage as
 * `actual = reserved` and never refunds below the reservation. Only a
 * FAILED provider call keeps the reservation (the agent never calls
 * `settle()` when the provider throws, so that behaviour is unchanged).
 *
 * Every test here FAILS on the base commit (except the failed-call guard,
 * which pins behaviour that must not change) and PASSES after the fix.
 */
final class AiBudgetZeroUsageSettleTest extends TestCase
{
    private const TMP_DIR = '/tmp/audit2-n1';

    /** @var list<string> */
    private array $storeFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!is_dir(self::TMP_DIR)) {
            mkdir(self::TMP_DIR, 0775, true);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->storeFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    private function storePath(): string
    {
        $path = self::TMP_DIR . '/budget-' . uniqid('', true) . '.json';
        $this->storeFiles[] = $path;
        return $path;
    }

    // --- settle() never refunds below the reservation ---

    public function testSettleWithZeroUsageKeepsReservation(): void
    {
        $tracker = new BudgetTracker(1000, $this->storePath());

        $tracker->reserve(10);
        $this->assertSame(10, $tracker->usedToday());

        // Provider reports zero usage: the reservation stands, not refunded.
        $tracker->settle(10, ['total_tokens' => 0]);
        $this->assertSame(10, $tracker->usedToday());
    }

    public function testSettleWithMissingUsageKeepsReservation(): void
    {
        $tracker = new BudgetTracker(1000, $this->storePath());

        $tracker->reserve(10);
        // No usage reported at all (vendor omitted `usage`): same as zero.
        $tracker->settle(10, []);
        $this->assertSame(10, $tracker->usedToday());
    }

    public function testSettleWithUsageBelowReservationKeepsReservation(): void
    {
        $tracker = new BudgetTracker(1000, $this->storePath());

        $tracker->reserve(10);
        // Provider really spent 8 — under the old code this refunded 2.
        // The estimate is the floor: a successful call is never cheaper
        // than what was reserved for it.
        $tracker->settle(10, ['total_tokens' => 8]);
        $this->assertSame(10, $tracker->usedToday());
    }

    public function testSettleWithNegativeUsageKeepsReservation(): void
    {
        $tracker = new BudgetTracker(1000, $this->storePath());

        $tracker->reserve(10);
        $tracker->settle(10, ['total_tokens' => -50]);
        $this->assertSame(10, $tracker->usedToday());
    }

    public function testSettleWithUsageAboveReservationChargesActual(): void
    {
        $tracker = new BudgetTracker(1000, $this->storePath());

        $tracker->reserve(10);
        // Real usage above the estimate is still charged in full.
        $tracker->settle(10, ['total_tokens' => 12]);
        $this->assertSame(12, $tracker->usedToday());

        $tracker->reserve(10);
        $tracker->settle(10, ['total_tokens' => 500]);
        $this->assertSame(512, $tracker->usedToday());
    }

    // --- the audit repro, end to end through the Agent ---

    public function testTwentyZeroUsageAgentRunsAreNotFree(): void
    {
        $budget = new BudgetTracker(100, $this->storePath());
        $provider = $this->zeroUsageProvider();
        $agent = new Agent($provider, new ToolRegistry(), '', ['budget' => $budget]);

        // Audit repro: 20 consecutive runs, ~50-char prompts, provider
        // reports usage all zeros. Each run reserves ceil(80/4) = 20
        // tokens, so the 100-token budget admits exactly 5 runs and
        // blocks the remaining 15 before the provider is reached.
        $blocked = 0;
        for ($i = 0; $i < 20; $i++) {
            try {
                $agent->run([['role' => 'user', 'content' => str_repeat('a', 50)]]);
            } catch (AiException $e) {
                $this->assertStringContainsString('budget exhausted', $e->getMessage());
                $blocked++;
            }
        }

        $this->assertSame(5, count($provider->calls), 'Only 5 runs may reach the provider.');
        $this->assertSame(15, $blocked, 'The remaining 15 runs must be blocked by the budget.');
        $this->assertSame(100, $budget->usedToday(), 'The budget must be fully charged, not refunded to 0.');
        $this->assertGreaterThan(0, $budget->usedToday());
    }

    // --- failed calls keep the reservation (documented behaviour, unchanged) ---

    public function testFailedProviderCallKeepsReservation(): void
    {
        $budget = new BudgetTracker(100000, $this->storePath());
        $provider = $this->throwingProvider();
        $agent = new Agent($provider, new ToolRegistry(), '', ['budget' => $budget]);

        try {
            $agent->run([['role' => 'user', 'content' => 'Hi']]);
            $this->fail('Expected AiException was not thrown.');
        } catch (AiException $e) {
            $this->assertSame('provider boom', $e->getMessage());
        }

        // 'Hi' estimates to ceil(32/4) = 8 tokens; the provider threw, so
        // settle() never ran and the 8-token reservation stands.
        $this->assertSame(8, $budget->usedToday());
        $this->assertSame(1, count($provider->calls));
    }

    // --- helpers ---

    /**
     * Scripted LlmProvider: every call succeeds but reports usage all
     * zeros — the Gemini-embeddings / usage-omitting-vendor shape.
     */
    private function zeroUsageProvider(): LlmProvider
    {
        return new class implements LlmProvider {
            /** @var list<array{messages: list<array<string, mixed>>, options: array<string, mixed>}> */
            public array $calls = [];

            public function name(): string
            {
                return 'fake-zero-usage';
            }

            /**
             * @param list<array{role: string, content: string}> $messages
             * @param array<string, mixed> $options
             * @return array<string, mixed>
             */
            public function chat(array $messages, array $options = []): array
            {
                $this->calls[] = ['messages' => $messages, 'options' => $options];
                return [
                    'content' => 'ok',
                    'model' => 'fake-model',
                    'finish_reason' => 'stop',
                    'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
                ];
            }

            /**
             * @param list<string> $texts
             * @param array<string, mixed> $options
             * @return array<string, mixed>
             */
            public function embeddings(array $texts, array $options = []): array
            {
                return [
                    'embeddings' => array_map(static fn (): array => [0.1, 0.2], $texts),
                    'model' => 'fake',
                    'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
                ];
            }

            public function testConnection(): bool
            {
                return true;
            }

            public function lastError(): ?string
            {
                return null;
            }
        };
    }

    private function throwingProvider(): LlmProvider
    {
        return new class implements LlmProvider {
            /** @var list<array{messages: list<array<string, mixed>>, options: array<string, mixed>}> */
            public array $calls = [];

            public function name(): string
            {
                return 'fake-throwing';
            }

            /**
             * @param list<array{role: string, content: string}> $messages
             * @param array<string, mixed> $options
             * @return array<string, mixed>
             */
            public function chat(array $messages, array $options = []): array
            {
                $this->calls[] = ['messages' => $messages, 'options' => $options];
                throw new AiException('provider boom');
            }

            /**
             * @param list<string> $texts
             * @param array<string, mixed> $options
             * @return array<string, mixed>
             */
            public function embeddings(array $texts, array $options = []): array
            {
                throw new AiException('provider boom');
            }

            public function testConnection(): bool
            {
                return true;
            }

            public function lastError(): ?string
            {
                return null;
            }
        };
    }
}
