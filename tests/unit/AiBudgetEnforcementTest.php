<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Ai\Agent;
use Siro\Core\Ai\AiException;
use Siro\Core\Ai\Budget\BudgetTracker;
use Siro\Core\Ai\ChatSession;
use Siro\Core\Ai\LlmProvider;
use Siro\Core\Ai\ProviderFactory;
use Siro\Core\Ai\ToolRegistry;
use Siro\Core\Config;
use Siro\Core\HttpResponse;
use Siro\Core\Tests\TestCase;

/**
 * H3 (audit) — daily token budget enforcement.
 *
 * Regression coverage for the three root causes:
 *  (1) negative usage could reduce usedToday (record(-50) moved 80 -> 30);
 *  (2) check-before/record-after was not atomic — two parallel
 *      check(60)+record(60) on a 100-token limit ended at 120;
 *  (3) daily_token_budget was read nowhere except a job-payload key, so a
 *      default app never enforced it (ProviderFactory never created a
 *      BudgetTracker, ChatSession had zero budget references).
 *
 * Every test here FAILS (error or wrong value) on the base commit and
 * PASSES after the fix.
 */
final class AiBudgetEnforcementTest extends TestCase
{
    private const FAKE_KEY = 'sk-test-fake-key';

    private const TMP_DIR = '/tmp/audit-h3-enforcement';

    /** @var list<string> */
    private array $storeFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        Config::reset();
        require_once __DIR__ . '/FakeEchoProvider.php';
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
        Config::reset();
        parent::tearDown();
    }

    private function storePath(): string
    {
        $path = self::TMP_DIR . '/budget-' . uniqid('', true) . '.json';
        $this->storeFiles[] = $path;
        return $path;
    }

    // --- (1) negative usage must never reduce usedToday ---

    public function testRecordWithNegativeUsageDoesNotReduceUsedToday(): void
    {
        $tracker = new BudgetTracker(1000, $this->storePath());
        $tracker->record(['total_tokens' => 80]);

        $tracker->record(['total_tokens' => -50]);

        $this->assertSame(80, $tracker->usedToday());
    }

    public function testRecordWithNegativeUsageOnFreshTrackerStaysAtZero(): void
    {
        $tracker = new BudgetTracker(1000, $this->storePath());

        $tracker->record(['total_tokens' => -50]);

        $this->assertSame(0, $tracker->usedToday());
        $this->assertSame(1000, $tracker->remaining());
    }

    public function testTamperedNegativeUsedInStoreFileIsClampedToZero(): void
    {
        $path = $this->storePath();
        file_put_contents($path, (string) json_encode([
            'date' => (new \DateTimeImmutable('now'))->format('Y-m-d'),
            'used' => -50,
        ]));

        $tracker = new BudgetTracker(1000, $path);

        $this->assertSame(0, $tracker->usedToday());
    }

    // --- (2) atomic check-and-record ---

    public function testReserveAdmitsUnderLimitAndRejectsOverLimit(): void
    {
        $tracker = new BudgetTracker(100, $this->storePath());

        $tracker->reserve(60);
        $this->assertSame(60, $tracker->usedToday());

        try {
            $tracker->reserve(41);
            $this->fail('Expected AiException was not thrown.');
        } catch (AiException $e) {
            $this->assertStringContainsString('budget exhausted', $e->getMessage());
        }
        $this->assertSame(60, $tracker->usedToday(), 'A rejected reserve must not move the counter.');
    }

    public function testReserveWithNegativeEstimateIsIgnored(): void
    {
        $tracker = new BudgetTracker(100, $this->storePath());

        $tracker->reserve(-50);

        $this->assertSame(0, $tracker->usedToday());
    }

    public function testReserveAndSettleReconcileToActualUsage(): void
    {
        $tracker = new BudgetTracker(1000, $this->storePath());

        $tracker->reserve(10);
        $this->assertSame(10, $tracker->usedToday());

        // Provider really spent 8 — below the estimate, so the
        // reservation stands (audit #2 R1B N1: settle() never refunds
        // below the reservation; a successful call is charged at
        // least its estimate).
        $tracker->settle(10, ['total_tokens' => 8]);
        $this->assertSame(10, $tracker->usedToday());

        // Provider spent nothing: the whole reservation stands.
        $tracker->reserve(5);
        $this->assertSame(15, $tracker->usedToday());
        $tracker->settle(5, ['total_tokens' => 0]);
        $this->assertSame(15, $tracker->usedToday());

        // Provider spent more than the estimate: the excess is charged.
        $tracker->reserve(10);
        $tracker->settle(10, ['total_tokens' => 12]);
        $this->assertSame(27, $tracker->usedToday());
    }

    public function testParallelReserveCannotExceedLimit(): void
    {
        $worker = $this->reserveWorkerPath();

        // Five rounds; the store file does NOT pre-exist in any round, so
        // the fopen('c+') creation path is exercised every time. The audit
        // saw a lost update here (first run ended at 60 instead of 120
        // for the racy pair — and 120 for the racy pair is itself the bug:
        // two 60-token admissions against a 100-token limit must not both
        // pass).
        for ($round = 0; $round < 5; $round++) {
            $path = $this->storePath();
            $this->assertFileDoesNotExist($path);

            [$code1, $code2] = $this->runTwoReserves($worker, $path, 100, 60);

            $this->assertNotSame($code1, $code2, "Round {$round}: exactly one reserve must win.");
            $this->assertContains(0, [$code1, $code2], "Round {$round}: one reserve must succeed.");
            $this->assertContains(2, [$code1, $code2], "Round {$round}: one reserve must be blocked.");
            $this->assertSame(
                60,
                (new BudgetTracker(100, $path))->usedToday(),
                "Round {$round}: usedToday must be exactly one 60-token admission."
            );
        }
    }

    // --- (1)+(2) through the Agent ---

    public function testAgentWithNegativeProviderUsageDoesNotReduceBudget(): void
    {
        $budget = new BudgetTracker(100000, $this->storePath());
        $provider = $this->fakeProvider([[
            'content' => 'Hello.',
            'usage' => ['prompt_tokens' => -10, 'completion_tokens' => -40, 'total_tokens' => -50],
        ]]);
        $agent = new Agent($provider, new ToolRegistry(), '', ['budget' => $budget]);

        $result = $agent->run([['role' => 'user', 'content' => 'Hi']]);

        $this->assertSame('Hello.', $result['content']);
        // 'Hi' estimates to ceil(32/4) = 8 tokens; the negative reported
        // usage is clamped to 0 and then floored at the reservation, so
        // the 8-token reservation stands (audit #2 R1B N1).
        $this->assertSame(8, $budget->usedToday(), 'Negative provider usage must not refund the reservation.');
    }

    public function testAgentRecordsActualUsageEvenWhenItExceedsTheLimit(): void
    {
        $budget = new BudgetTracker(100, $this->storePath());
        $provider = $this->fakeProvider([
            ['content' => 'First.', 'usage' => [
                'prompt_tokens' => 250, 'completion_tokens' => 250, 'total_tokens' => 500,
            ]],
            ['content' => 'Second.', 'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2]],
        ]);
        $agent = new Agent($provider, new ToolRegistry(), '', ['budget' => $budget]);

        // Tokens already spent cannot be un-spent: the 500 are recorded,
        // and the NEXT call is blocked before the provider is reached.
        $agent->run([['role' => 'user', 'content' => 'Hi']]);
        $this->assertSame(500, $budget->usedToday());

        try {
            $agent->run([['role' => 'user', 'content' => 'Hi again']]);
            $this->fail('Expected AiException was not thrown.');
        } catch (AiException $e) {
            $this->assertStringContainsString('budget exhausted', $e->getMessage());
        }
        $this->assertSame(1, count($provider->calls), 'The blocked run must not reach the provider.');
    }

    // --- (3) ChatSession enforces the budget ---

    public function testChatSessionEnforcesBudget(): void
    {
        $provider = new FakeEchoProvider();
        $session = new ChatSession($provider, [], new BudgetTracker(5, $this->storePath()));

        try {
            $session->ask('Hello');
            $this->fail('Expected AiException was not thrown.');
        } catch (AiException $e) {
            $this->assertStringContainsString('budget exhausted', $e->getMessage());
        }
        $this->assertSame([], $provider->lastMessages, 'Provider must not be called once the budget is exhausted.');
    }

    public function testChatSessionRecordsActualUsage(): void
    {
        $budget = new BudgetTracker(100000, $this->storePath());
        $session = new ChatSession(new FakeEchoProvider(), [], $budget);

        $session->ask('Hello');

        // FakeEchoProvider reports total_tokens = 2 per call, below the
        // 9-token estimate for 'Hello', so the reservation stands
        // (audit #2 R1B N1: settle() never refunds below the reservation).
        $this->assertSame(9, $budget->usedToday());
    }

    public function testChatSessionStreamFallbackRecordsActualUsage(): void
    {
        $budget = new BudgetTracker(100000, $this->storePath());
        $session = new ChatSession(new FakeEchoProvider(), [], $budget);
        $tokens = [];

        $session->streamAsk('Hi', static function (string $token) use (&$tokens): void {
            $tokens[] = $token;
        });

        $this->assertSame(['Echo: Hi'], $tokens);
        // Reported total_tokens = 2 is below the 8-token estimate for
        // 'Hi', so the reservation stands (audit #2 R1B N1).
        $this->assertSame(8, $budget->usedToday());
    }

    // --- (3) ProviderFactory wires daily_token_budget from config ---

    public function testFactoryBudgetTrackerReadsConfig(): void
    {
        $path = $this->storePath();
        $this->setAiConfig(123, $path);

        $tracker = ProviderFactory::budgetTracker();

        $this->assertSame(123, $tracker->remaining());
        $tracker->record(['total_tokens' => 23]);
        $this->assertSame(23, $tracker->usedToday());
        $this->assertSame(100, $tracker->remaining());
        // The configured store path is the shared one: a fresh instance
        // built from the same config sees the same counter.
        $this->assertSame(23, ProviderFactory::budgetTracker()->usedToday());
    }

    public function testFactoryBudgetTrackerDefaultsTo100000(): void
    {
        // No daily_token_budget key: the 100000 default applies. A fresh
        // store path keeps the assertion independent of any other test's
        // usage of the shared default store file.
        Config::set('ai', [
            'default' => 'openai',
            'budget_store_path' => $this->storePath(),
            'providers' => [
                'openai' => [
                    'driver' => 'openai',
                    'base_url' => 'https://api.example.com/v1',
                    'key' => self::FAKE_KEY,
                    'model' => 'gpt-4o-mini',
                ],
            ],
        ]);

        $this->assertSame(100000, ProviderFactory::budgetTracker()->remaining());
    }

    public function testProviderBuiltFromConfigWithTinyBudgetEnforcesOnChatSession(): void
    {
        $calls = [];
        $this->setAiConfig(5, $this->storePath());
        $transport = $this->chatTransport($calls, 10);

        $session = ProviderFactory::chatSession(null, [], $transport);

        try {
            $session->ask('Hello');
            $this->fail('Expected AiException was not thrown.');
        } catch (AiException $e) {
            $this->assertStringContainsString('budget exhausted', $e->getMessage());
        }
        $this->assertSame([], $calls, 'Provider must not be called once the budget is exhausted.');
    }

    public function testProviderBuiltFromConfigWithTinyBudgetEnforcesOnAgent(): void
    {
        $calls = [];
        $this->setAiConfig(5, $this->storePath());
        $transport = $this->chatTransport($calls, 10);

        $agent = ProviderFactory::agent(new ToolRegistry(), '', [], null, $transport);

        try {
            $agent->run([['role' => 'user', 'content' => 'Hello, this message is long enough to exceed 5 tokens.']]);
            $this->fail('Expected AiException was not thrown.');
        } catch (AiException $e) {
            $this->assertStringContainsString('budget exhausted', $e->getMessage());
        }
        $this->assertSame([], $calls, 'Provider must not be called once the budget is exhausted.');
    }

    public function testProviderBuiltFromConfigRecordsUsageOnChatSession(): void
    {
        $calls = [];
        $this->setAiConfig(100000, $this->storePath());
        $transport = $this->chatTransport($calls, 10);

        $session = ProviderFactory::chatSession(null, [], $transport);
        $session->ask('Hello');

        $this->assertCount(1, $calls);
        $this->assertSame(10, ProviderFactory::budgetTracker()->usedToday());
    }

    // --- helpers ---

    /** @param array<string, mixed> $ai */
    private function setAiConfig(int $dailyBudget, ?string $storePath): void
    {
        $ai = [
            'default' => 'openai',
            'daily_token_budget' => $dailyBudget,
            'providers' => [
                'openai' => [
                    'driver' => 'openai',
                    'base_url' => 'https://api.example.com/v1',
                    'key' => self::FAKE_KEY,
                    'model' => 'gpt-4o-mini',
                ],
            ],
        ];
        if ($storePath !== null) {
            $ai['budget_store_path'] = $storePath;
        }
        Config::set('ai', $ai);
    }

    /**
     * @param list<array{method: string, url: string, payload: array<string, mixed>,
     *   headers: array<string, string>}> $calls
     * @return callable(string, string, array<string, mixed>, array<string, string>): HttpResponse
     */
    private function chatTransport(array &$calls, int $totalTokens): callable
    {
        $response = new HttpResponse(
            200,
            (string) json_encode([
                'model' => 'gpt-4o-mini',
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => 'ok'],
                    'finish_reason' => 'stop',
                ]],
                'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 5, 'total_tokens' => $totalTokens],
            ]),
            "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n"
        );
        return static function (
            string $method,
            string $url,
            array $payload,
            array $headers
        ) use (
            &$calls,
            $response
        ): HttpResponse {
            $calls[] = ['method' => $method, 'url' => $url, 'payload' => $payload, 'headers' => $headers];
            return $response;
        };
    }

    /**
     * Scripted LlmProvider: returns queued responses, repeats the last
     * one when the queue empties. No network, no real keys.
     *
     * @param list<array<string, mixed>> $responses
     */
    private function fakeProvider(array $responses): LlmProvider
    {
        return new class ($responses) implements LlmProvider {
            /** @var list<array{messages: list<array<string, mixed>>, options: array<string, mixed>}> */
            public array $calls = [];

            /** @var list<array<string, mixed>> */
            private array $responses;

            /** @var array<string, mixed>|null */
            private ?array $last = null;

            /** @param list<array<string, mixed>> $responses */
            public function __construct(array $responses)
            {
                $this->responses = $responses;
            }

            public function name(): string
            {
                return 'fake';
            }

            /**
             * @param list<array{role: string, content: string}> $messages
             * @param array<string, mixed> $options
             * @return array<string, mixed>
             */
            public function chat(array $messages, array $options = []): array
            {
                $this->calls[] = ['messages' => $messages, 'options' => $options];
                $response = array_shift($this->responses);
                if ($response === null) {
                    $response = $this->last ?? ['content' => 'done', 'finish_reason' => 'stop'];
                } else {
                    $this->last = $response;
                }

                /** @var array<string, mixed> $usage */
                $usage = $response['usage'] ?? [
                    'prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2,
                ];
                return [
                    'content' => (string) ($response['content'] ?? ''),
                    'model' => 'fake-model',
                    'finish_reason' => $response['finish_reason'] ?? 'stop',
                    'usage' => $usage,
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

    /**
     * Path of the two-process reserve worker: a tiny script that
     * reserve()s once against a shared store file and exits 0 on
     * admission, 2 when the budget blocks it.
     */
    private function reserveWorkerPath(): string
    {
        $worker = self::TMP_DIR . '/reserve-worker.php';
        if (!is_file($worker)) {
            $autoload = realpath(__DIR__ . '/../../') . '/vendor/autoload.php';
            $script = <<<'PHP'
                <?php
                declare(strict_types=1);
                require '__AUTOLOAD__';
                use Siro\Core\Ai\AiException;
                use Siro\Core\Ai\Budget\BudgetTracker;
                [$script, $storePath, $limit, $tokens] = $argv;
                $tracker = new BudgetTracker((int) $limit, $storePath);
                try {
                    $tracker->reserve((int) $tokens);
                    echo "OK\n";
                    exit(0);
                } catch (AiException $e) {
                    echo 'BLOCKED: ' . $e->getMessage() . "\n";
                    exit(2);
                }
                PHP;
            file_put_contents($worker, str_replace('__AUTOLOAD__', $autoload, $script));
        }
        return $worker;
    }

    /**
     * Start two reserve workers at once and return their exit codes.
     *
     * @return array{int, int}
     */
    private function runTwoReserves(string $worker, string $storePath, int $limit, int $tokens): array
    {
        // Null device is platform-specific: /dev/null does not exist on
        // Windows, where proc_open returns false outright (3 Dec 2026:
        // testParallelReserveCannotExceedLimit failed on windows-latest).
        $nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $descriptors = [
            ['file', $nul, 'r'],
            ['pipe', 'w'],
            ['pipe', 'w'],
        ];
        $cmd = [PHP_BINARY, $worker, $storePath, (string) $limit, (string) $tokens];
        $pipes1 = [];
        $pipes2 = [];
        $proc1 = proc_open($cmd, $descriptors, $pipes1);
        $proc2 = proc_open($cmd, $descriptors, $pipes2);
        $this->assertIsResource($proc1);
        $this->assertIsResource($proc2);
        // Drain stdout/stderr before waiting, so a full pipe can never
        // wedge a worker mid-write.
        $out1 = stream_get_contents($pipes1[1]);
        $err1 = stream_get_contents($pipes1[2]);
        $out2 = stream_get_contents($pipes2[1]);
        $err2 = stream_get_contents($pipes2[2]);
        $code1 = proc_close($proc1);
        $code2 = proc_close($proc2);
        $this->assertSame('', $err1, 'Worker 1 stderr: ' . $err1);
        $this->assertSame('', $err2, 'Worker 2 stderr: ' . $err2);
        $this->assertContains($out1, ["OK\n", "BLOCKED: AI daily token budget exhausted (100 tokens/day).\n"]);
        $this->assertContains($out2, ["OK\n", "BLOCKED: AI daily token budget exhausted (100 tokens/day).\n"]);
        return [$code1, $code2];
    }
}
