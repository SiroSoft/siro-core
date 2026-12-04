<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionClass;
use Siro\Core\Ai\Agent;
use Siro\Core\Ai\AiException;
use Siro\Core\Ai\Budget\BudgetTracker;
use Siro\Core\Ai\ChatSession;
use Siro\Core\Ai\LlmProvider;
use Siro\Core\Ai\Mcp\IntrospectionContract;
use Siro\Core\Ai\Mcp\McpClient;
use Siro\Core\Ai\SseResponse;
use Siro\Core\Ai\StructuredOutput;
use Siro\Core\Ai\Tool;
use Siro\Core\Ai\ToolRegistry;
use Siro\Core\Ai\Jobs\ProcessConversationJob;
use Siro\Core\Config;
use Siro\Core\Model;
use Siro\Core\Http;
use Siro\Core\HttpResponse;
use Siro\Core\Logger;
use Siro\Core\Logger\LoggerInterface;
use Siro\Core\Tests\TestCase;
use Throwable;

/**
 * Lane C (DB/Ai) coverage round — file D2.
 *
 * Ai/Agent.php, Ai/ChatSession.php, Ai/SseResponse.php,
 * Ai/StructuredOutput.php, Ai/Budget/BudgetTracker.php,
 * Ai/Mcp/McpClient.php, Ai/Mcp/IntrospectionContract.php,
 * Ai/Jobs/ProcessConversationJob.php.
 */
final class CoverageDbAiAgentSessionTest extends TestCase
{
    private const SSE_PORT = 18902;

    /** @var resource|null */
    private $sseServer = null;

    private string $tmpDir = '';

    /** @var list<string> */
    private array $cleanupFiles = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // The throwing-model fixture lives in its own file (one class
        // per file, per the coding standard); load it explicitly.
        require_once __DIR__ . '/CoverageDbAiCovcThrowingModel.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . '/covc-d2-' . uniqid('', true);
        mkdir($this->tmpDir, 0777, true);
        // Agent runs audit-log through Logger::security; install a
        // capturing fake so no log files are written (AiAgentTest pattern).
        $events = [];
        Logger::setInstance(new class ($events) implements LoggerInterface {
            /** @param list<array{event: string, context: array<string, mixed>}> $events */
            public function __construct(private array &$events)
            {
            }

            public function boot(string $basePath): void
            {
            }

            public function reset(): void
            {
            }

            /** @param array{headers?: array<int, string>, body?: array<int, string>, query?: array<int, string>} $config */
            public function setSanitizeConfig(array $config): void
            {
            }

            public function request(
                string $method,
                string $path,
                int $status,
                float $timeMs,
                string $ip = '',
                string $traceId = '',
                string $userAgent = ''
            ): void {
            }

            public function slowRequest(string $method, string $path, int $status, float $timeMs): void
            {
            }

            public function error(Throwable|string $error): void
            {
            }

            public function warning(string $message): void
            {
            }

            /** @param array<string, mixed> $context */
            public function debug(string $message, array $context = []): void
            {
            }

            /** @param array<string, mixed> $context */
            public function security(string $event, array $context = []): void
            {
                $this->events[] = ['event' => $event, 'context' => $context];
            }

            /** @param array<string, mixed> $data */
            public function trace(string $traceId, array $data): void
            {
            }

            public function sanitize(string $message): string
            {
                return $message;
            }

            /**
             * @param array<string, string> $headers
             * @return array<string, string>
             */
            public function sanitizeHeaders(array $headers): array
            {
                return $headers;
            }

            public function sanitizeJsonBody(string $json): string
            {
                return $json;
            }

            public function escapeLog(string $message): string
            {
                return $message;
            }

            public function getLogDir(): string
            {
                return '';
            }
        });
    }

    protected function tearDown(): void
    {
        $this->stopSseServer();
        Logger::setInstance(null);
        IntrospectionContract::reset();
        Config::reset();
        Http::allowPrivateIp(false);
        foreach ($this->cleanupFiles as $file) {
            if (is_file($file)) {
                @chmod($file, 0644);
                @unlink($file);
            }
        }
        $this->removeDir($this->tmpDir);
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @chmod($item->getPathname(), 0644);
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    // --- fakes ----------------------------------------------------------

    /**
     * Scripted LlmProvider with a configurable name() so the agent's
     * per-provider translators can be driven. No return type is
     * declared: PHPStan infers the anonymous class type (including the
     * public $calls log the tests assert on).
     *
     * @param list<array<string, mixed>> $responses
     */
    private function fakeProvider(array $responses, string $name = 'fake')
    {
        return new class ($responses, $name) implements LlmProvider {
    /** @var list<array{messages: list<array<string, mixed>>, options: array<string, mixed>}> */
            public array $calls = [];

    /** @var list<array<string, mixed>> */
            private array $responses;

    /** @var array<string, mixed>|null */
            private ?array $last = null;

    /** @param list<array<string, mixed>> $responses */
            public function __construct(array $responses, private string $providerName = 'fake')
            {
                $this->responses = $responses;
            }

            public function name(): string
            {
                return $this->providerName;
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
                $result = [
                    'content' => (string) ($response['content'] ?? ''),
                    'model' => 'fake-model',
                    'finish_reason' => $response['finish_reason'] ?? 'stop',
                    'usage' => $usage,
                ];
                if (isset($response['tool_calls'])) {
                    $result['tool_calls'] = $response['tool_calls'];
                }
                return $result;
            }

    /**
     * @param list<string> $texts
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
            public function embeddings(array $texts, array $options = []): array
            {
                return [
                    'embeddings' => [],
                    'model' => 'fake-model',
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

    /** A Tool whose handle() returns a configurable value. */
    private function valueTool(mixed $value): Tool
    {
        return new class ($value) implements Tool {
            public function __construct(private mixed $value)
            {
            }

            public function name(): string
            {
                return 'read_time';
            }

            public function description(): string
            {
                return 'Returns a configurable value.';
            }

    /** @return array<string, mixed> */
            public function schema(): array
            {
                return [
                    'type' => 'function',
                    'function' => [
                'name' => $this->name(),
                'description' => $this->description(),
                'parameters' => ['type' => 'object', 'properties' => []],
                    ],
                ];
            }

    /** @param array<string, mixed> $arguments */
            public function handle(array $arguments): mixed
            {
                return $this->value;
            }
        };
    }

    private function registryWith(Tool $tool): ToolRegistry
    {
        $registry = new ToolRegistry();
        $registry->register($tool);
        return $registry;
    }

    // --- Agent: constructor validation ----------------------------------

    public function testAgentConstructorThrowsOnBadOptions(): void
    {
        $provider = $this->fakeProvider([]);
        $registry = $this->registryWith($this->valueTool('12:00'));
        foreach (
            [
            [['maxRounds' => 'x'], 'must be an integer'],
            [['maxRounds' => 0], 'must be at least 1'],
            [['approver' => 'not-callable'], 'must be a callable'],
            [['budget' => 'not-a-tracker'], 'must be a BudgetTracker'],
            ] as [$options, $expected]
        ) {
            try {
                new Agent($provider, $registry, '', $options);
                $this->fail('Expected AiException for ' . json_encode($options));
            } catch (AiException $e) {
                $this->assertStringContainsString($expected, $e->getMessage(), json_encode($options));
            }
        }
        $this->assertTrue(true);
    }

    // --- Agent: per-provider translation of seeded tool calls ----------

    /**
     * Seeded assistant message carrying three wire tool calls: a
     * non-array entry (skipped), a legacy string-arguments call, and a
     * legacy call with non-array arguments. The non-empty content also
     * drives the text block/part arms of both translators.
     *
     * @return list<array<string, mixed>>
     */
    private function seededHistoryWithLegacyCalls(): array
    {
        return [
            ['role' => 'user', 'content' => 'Hi'],
            [
                'role' => 'assistant',
                'content' => 'Let me check.',
                'tool_calls' => [
                    'junk',
                    [
                        'id' => 'call_1',
                        'type' => 'function',
                        'function' => ['name' => 'read_time', 'arguments' => '{"x":1}'],
                    ],
                    [
                        'id' => 'call_2',
                        'type' => 'function',
                        'function' => ['name' => 'read_time', 'arguments' => 42],
                    ],
                ],
            ],
        ];
    }

    public function testAgentTranslatesSeededCallsForAnthropic(): void
    {
        $provider = $this->fakeProvider([['content' => 'done']], 'anthropic');
        $agent = new Agent($provider, $this->registryWith($this->valueTool('12:00')));
        $result = $agent->run($this->seededHistoryWithLegacyCalls());
        $this->assertSame('done', $result['content']);
        /** @var list<array<string, mixed>> $sent */
        $sent = $provider->calls[0]['messages'];
        $assistant = $sent[1];
        $this->assertSame('assistant', $assistant['role']);
        /** @var list<array<string, mixed>> $blocks */
        $blocks = $assistant['content'];
        // Text block first, then the two legacy calls ('junk' skipped).
        $this->assertCount(3, $blocks);
        $this->assertSame('text', $blocks[0]['type']);
        $this->assertSame('Let me check.', $blocks[0]['text']);
        $this->assertSame('tool_use', $blocks[1]['type']);
        $this->assertSame('read_time', $blocks[1]['name']);
        $this->assertSame(['x' => 1], $blocks[1]['input']);
        $this->assertSame('tool_use', $blocks[2]['type']);
        // Non-array arguments decode to an empty object, never [].
        $this->assertInstanceOf(\stdClass::class, $blocks[2]['input']);
    }

    public function testAgentTranslatesSeededCallsForGemini(): void
    {
        $provider = $this->fakeProvider([['content' => 'done']], 'gemini');
        $agent = new Agent($provider, $this->registryWith($this->valueTool('12:00')));
        $result = $agent->run($this->seededHistoryWithLegacyCalls());
        $this->assertSame('done', $result['content']);
        /** @var list<array<string, mixed>> $sent */
        $sent = $provider->calls[0]['messages'];
        $model = $sent[1];
        $this->assertSame('model', $model['role']);
        /** @var list<array<string, mixed>> $parts */
        $parts = $model['content'];
        $this->assertCount(3, $parts);
        $this->assertSame('Let me check.', $parts[0]['text']);
        $this->assertSame('read_time', $parts[1]['functionCall']['name']);
        $this->assertSame(['x' => 1], $parts[1]['functionCall']['args']);
        $this->assertInstanceOf(\stdClass::class, $parts[2]['functionCall']['args']);
    }

    public function testAgentTranslatesNormalizedShapeForAnthropic(): void
    {
        // Normalized shape ({id, name, arguments}) takes the else branch
        // of wireCallToNormalized (no 'function' wrapper).
        $provider = $this->fakeProvider([['content' => 'done']], 'anthropic');
        $agent = new Agent($provider, $this->registryWith($this->valueTool('12:00')));
        $result = $agent->run([
            ['role' => 'user', 'content' => 'Hi'],
            [
                'role' => 'assistant',
                'content' => '',
                'tool_calls' => [
                    ['id' => 'c9', 'name' => 'read_time', 'arguments' => ['x' => 2]],
                ],
            ],
        ]);
        $this->assertSame('done', $result['content']);
        /** @var list<array<string, mixed>> $sent */
        $sent = $provider->calls[0]['messages'];
        /** @var list<array<string, mixed>> $blocks */
        $blocks = $sent[1]['content'];
        $this->assertCount(1, $blocks);
        $this->assertSame('tool_use', $blocks[0]['type']);
        $this->assertSame('read_time', $blocks[0]['name']);
        $this->assertSame(['x' => 2], $blocks[0]['input']);
    }

    // --- Agent: parseToolCalls validation -------------------------------

    public function testAgentParseToolCallsRejectsMalformedResponses(): void
    {
        $cases = [
            'tool_calls not a list' => [
                ['tool_calls' => 'junk'],
                'expected a list',
            ],
            'non-array entry' => [
                ['tool_calls' => ['junk']],
                'expected an object',
            ],
            'no name and no function' => [
                ['tool_calls' => [['id' => 'c1']]],
                'missing tool name',
            ],
            'legacy function without name' => [
                ['tool_calls' => [['function' => ['arguments' => '{}']]]],
                'missing tool name',
            ],
            'unknown tool' => [
                ['tool_calls' => [['id' => 'c1', 'name' => 'nope', 'arguments' => []]]],
                "Unknown tool 'nope'",
            ],
            'string arguments as list' => [
                ['tool_calls' => [['id' => 'c1', 'name' => 'read_time', 'arguments' => '[1,2]']]],
                'expected a JSON object',
            ],
            'non-array arguments' => [
                ['tool_calls' => [['id' => 'c1', 'name' => 'read_time', 'arguments' => 42]]],
                'expected an object',
            ],
            'array arguments as list' => [
                ['tool_calls' => [['id' => 'c1', 'name' => 'read_time', 'arguments' => [1, 2]]]],
                'expected a JSON object',
            ],
        ];
        foreach ($cases as $label => [$response, $expected]) {
            $provider = $this->fakeProvider([$response, ['content' => 'done']]);
            $agent = new Agent($provider, $this->registryWith($this->valueTool('12:00')));
            try {
                $agent->run([['role' => 'user', 'content' => 'Hi']]);
                $this->fail('Expected AiException for ' . $label);
            } catch (AiException $e) {
                $this->assertStringContainsString($expected, $e->getMessage(), $label);
            }
        }
        $this->assertTrue(true);
    }

    // --- Agent: resultToString forms ------------------------------------

    /**
     * @dataProvider resultToStringCases
     */
    #[DataProvider('resultToStringCases')]
    public function testAgentResultToStringForms(mixed $value, string $expected): void
    {
        $provider = $this->fakeProvider([
            ['content' => '', 'tool_calls' => [['id' => 'c1', 'name' => 'read_time', 'arguments' => []]]],
            ['content' => 'final'],
        ]);
        $agent = new Agent($provider, $this->registryWith($this->valueTool($value)));
        $result = $agent->run([['role' => 'user', 'content' => 'Hi']]);
        $this->assertSame('final', $result['content']);
        /** @var list<array<string, mixed>> $messages */
        $messages = $result['messages'];
        $toolMessage = null;
        foreach ($messages as $message) {
            if (($message['role'] ?? '') === 'tool') {
                $toolMessage = $message;
            }
        }
        $this->assertNotNull($toolMessage);
        $this->assertSame($expected, $toolMessage['content']);
    }

    /** @return list<array{mixed, string}> */
    public static function resultToStringCases(): array
    {
        return [
            'bool true' => [true, 'true'],
            'bool false' => [false, 'false'],
            'null' => [null, ''],
            'int' => [42, '42'],
            'array' => [['a' => 1], '{"a":1}'],
            // json_encode fails on invalid UTF-8 -> empty string.
            'invalid utf-8 array' => [['bad' => "\xFF"], ''],
        ];
    }

    // --- ChatSession: streamAsk (SSE) -----------------------------------

    private function startSseServer(): void
    {
        $router = __DIR__ . '/../fixtures/sse-mock-server.php';
        $this->sseServer = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::SSE_PORT, $router],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($this->sseServer)) {
            $this->markTestSkipped('Could not start the SSE mock server.');
        }
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $sock = @fsockopen('127.0.0.1', self::SSE_PORT, $errno, $errstr, 0.2);
            if ($sock !== false) {
                fclose($sock);
                return;
            }
            usleep(50000);
        }
        $this->markTestSkipped('SSE mock server did not become ready.');
    }

    private function stopSseServer(): void
    {
        if (is_resource($this->sseServer)) {
            proc_terminate($this->sseServer);
            proc_close($this->sseServer);
            $this->sseServer = null;
        }
    }

    private function streamUrl(string $path): string
    {
        return 'http://127.0.0.1:' . self::SSE_PORT . $path;
    }

    public function testChatSessionStreamAskBasic(): void
    {
        $this->startSseServer();
        Http::allowPrivateIp(true);
        try {
            $session = new ChatSession($this->fakeProvider([]));
            $tokens = [];
            $result = $session->streamAsk('Hello', static function (string $token) use (&$tokens): void {
                $tokens[] = $token;
            }, ['stream_url' => $this->streamUrl('/stream')]);
            $this->assertSame('Hello world', $result['content']);
            $this->assertSame(['Hello ', 'world'], $tokens);
            $this->assertSame(['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0], $result['usage']);
        } finally {
            Http::allowPrivateIp(false);
        }
    }

    public function testChatSessionStreamAskUsageSettlesBudget(): void
    {
        $this->startSseServer();
        Http::allowPrivateIp(true);
        $storePath = $this->tmpDir . '/budget.json';
        try {
            $budget = new BudgetTracker(100000, $storePath);
            $session = new ChatSession($this->fakeProvider([]), [], $budget);
            $tokens = [];
            $result = $session->streamAsk('Hello', static function (string $token) use (&$tokens): void {
                $tokens[] = $token;
            }, ['stream_url' => $this->streamUrl('/stream-usage')]);
            $this->assertSame('Hello world', $result['content']);
            $this->assertSame(['prompt_tokens' => 7, 'completion_tokens' => 3, 'total_tokens' => 10], $result['usage']);
            // The usage settle leaves a positive used count (reserve for
            // the ~2-token estimate, settled to the 10-token actual).
            $this->assertGreaterThan(0, $budget->usedToday());
            $this->assertLessThanOrEqual(10, $budget->usedToday());
        } finally {
            Http::allowPrivateIp(false);
        }
    }

    public function testChatSessionStreamAskErrorEventThrows(): void
    {
        $this->startSseServer();
        Http::allowPrivateIp(true);
        try {
            $session = new ChatSession($this->fakeProvider([]));
            $this->expectException(AiException::class);
            $this->expectExceptionMessage('Streaming failed: upstream exploded');
            $session->streamAsk('Hello', static function (string $token): void {
            }, ['stream_url' => $this->streamUrl('/stream-error')]);
        } finally {
            Http::allowPrivateIp(false);
        }
    }

    public function testChatSessionStreamAskHttpErrorThrows(): void
    {
        $this->startSseServer();
        Http::allowPrivateIp(true);
        try {
            $session = new ChatSession($this->fakeProvider([]));
            $this->expectException(AiException::class);
            $this->expectExceptionMessage('Streaming request failed with HTTP status 500');
            $session->streamAsk('Hello', static function (string $token): void {
            }, ['stream_url' => $this->streamUrl('/error')]);
        } finally {
            Http::allowPrivateIp(false);
        }
    }

    /**
     * The trailing-buffer block of streamAsk() only runs when the stream
     * ends mid-block (no final "\n\n"). The shared fixture always ends
     * blocks cleanly, so these tests use a dedicated router that leaves
     * a trailing partial chunk.
     */
    private function startTailSseServer(): void
    {
        $router = $this->tmpDir . '/covc-sse-tail-router.php';
        file_put_contents($router, <<<'PHP'
            <?php

            declare(strict_types=1);

            $path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
            header('Content-Type: text/event-stream');
            if ($path === '/stream-tail-text') {
                echo "data: {\"choices\":[{\"delta\":{\"content\":\"Hello \"}}]}\n\n";
                // No trailing "\n\n": this chunk stays in the buffer.
                echo "data: {\"choices\":[{\"delta\":{\"content\":\"tail\"}}]}";
                flush();
                return;
            }
            if ($path === '/stream-tail-error') {
                echo "event: error\ndata: {\"error\":{\"message\":\"late boom\"}}";
                flush();
                return;
            }
            if ($path === '/stream-tail-usage') {
                echo "data: {\"choices\":[],\"usage\":{\"prompt_tokens\":3,\"completion_tokens\":2,\"total_tokens\":5}}";
                flush();
                return;
            }
            http_response_code(404);
            PHP);
        $this->sseServer = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:18904', $router],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($this->sseServer)) {
            $this->markTestSkipped('Could not start the tail SSE mock server.');
        }
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $sock = @fsockopen('127.0.0.1', 18904, $errno, $errstr, 0.2);
            if ($sock !== false) {
                fclose($sock);
                return;
            }
            usleep(50000);
        }
        $this->markTestSkipped('Tail SSE mock server did not become ready.');
    }

    public function testChatSessionStreamAskTrailingTextChunk(): void
    {
        $this->startTailSseServer();
        Http::allowPrivateIp(true);
        try {
            $session = new ChatSession($this->fakeProvider([]));
            $tokens = [];
            $result = $session->streamAsk('Hello', static function (string $token) use (&$tokens): void {
                $tokens[] = $token;
            }, ['stream_url' => 'http://127.0.0.1:18904/stream-tail-text']);
            $this->assertSame('Hello tail', $result['content']);
            $this->assertSame(['Hello ', 'tail'], $tokens);
        } finally {
            Http::allowPrivateIp(false);
        }
    }

    public function testChatSessionStreamAskTrailingErrorChunk(): void
    {
        $this->startTailSseServer();
        Http::allowPrivateIp(true);
        try {
            $session = new ChatSession($this->fakeProvider([]));
            $this->expectException(AiException::class);
            $this->expectExceptionMessage('Streaming failed: late boom');
            $session->streamAsk('Hello', static function (string $token): void {
            }, ['stream_url' => 'http://127.0.0.1:18904/stream-tail-error']);
        } finally {
            Http::allowPrivateIp(false);
        }
    }

    public function testChatSessionStreamAskTrailingUsageChunk(): void
    {
        $this->startTailSseServer();
        Http::allowPrivateIp(true);
        $storePath = $this->tmpDir . '/budget-tail.json';
        try {
            $budget = new BudgetTracker(100000, $storePath);
            $session = new ChatSession($this->fakeProvider([]), [], $budget);
            $result = $session->streamAsk('Hello', static function (string $token): void {
            }, ['stream_url' => 'http://127.0.0.1:18904/stream-tail-usage']);
            $this->assertSame(['prompt_tokens' => 3, 'completion_tokens' => 2, 'total_tokens' => 5], $result['usage']);
            $this->assertGreaterThan(0, $budget->usedToday());
        } finally {
            Http::allowPrivateIp(false);
        }
    }

    // --- SseResponse: extractError / extractUsage ------------------------

    public function testSseExtractErrorShapes(): void
    {
        $cases = [
            'no error event' => [
                [['event' => 'message', 'data' => '{"choices":[]}']],
                null,
            ],
            'empty error data' => [
                [['event' => 'error', 'data' => '   ']],
                'stream error',
            ],
            'non-JSON error data' => [
                [['event' => 'error', 'data' => 'plain boom']],
                'plain boom',
            ],
            'error.message object' => [
                [['event' => 'error', 'data' => '{"error":{"message":"bad key"}}']],
                'bad key',
            ],
            'error as string' => [
                [['event' => 'error', 'data' => '{"error":"oops"}']],
                'oops',
            ],
            'top-level message' => [
                [['event' => 'error', 'data' => '{"message":"nope"}']],
                'nope',
            ],
            'error object without message' => [
                [['event' => 'error', 'data' => '{"error":{"code":500}}']],
                '{"error":{"code":500}}',
            ],
        ];
        foreach ($cases as $label => [$events, $expected]) {
            $this->assertSame($expected, SseResponse::extractError($events), $label);
        }
    }

    public function testSseExtractUsageShapes(): void
    {
        // Error events are skipped, even when they carry usage.
        $this->assertSame(
            ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
            SseResponse::extractUsage([
                ['event' => 'error', 'data' => '{"usage":{"prompt_tokens":9,"completion_tokens":9,"total_tokens":18}}'],
            ])
        );
        // OpenAI-style usage; last chunk wins.
        $this->assertSame(
            ['prompt_tokens' => 7, 'completion_tokens' => 3, 'total_tokens' => 10],
            SseResponse::extractUsage([
                ['event' => 'message', 'data' => '{"usage":{"prompt_tokens":1,"completion_tokens":1,"total_tokens":2}}'],
                ['event' => 'message', 'data' => '{"usage":{"prompt_tokens":7,"completion_tokens":3,"total_tokens":10}}'],
            ])
        );
        // Gemini-style usageMetadata; total defaults to prompt + completion.
        $this->assertSame(
            ['prompt_tokens' => 5, 'completion_tokens' => 2, 'total_tokens' => 7],
            SseResponse::extractUsage([
                ['event' => 'message', 'data' => '{"usageMetadata":{"promptTokenCount":5,"candidatesTokenCount":2}}'],
            ])
        );
        // Gemini-style with an explicit total.
        $this->assertSame(
            ['prompt_tokens' => 5, 'completion_tokens' => 2, 'total_tokens' => 9],
            SseResponse::extractUsage([
                ['event' => 'message', 'data' => '{"usageMetadata":{"promptTokenCount":5,"candidatesTokenCount":2,"totalTokenCount":9}}'],
            ])
        );
        // Non-JSON data is skipped.
        $this->assertSame(
            ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
            SseResponse::extractUsage([['event' => 'message', 'data' => 'not json']])
        );
    }

    // --- StructuredOutput ------------------------------------------------

    public function testStructuredOutputSchemaErrors(): void
    {
        $cases = [
            'non-string type' => [
                ['x' => 'a'],
                ['type' => 'object', 'properties' => ['x' => ['type' => 42]]],
                "'type' must be a string",
            ],
            'non-array enum' => [
                ['x' => 'a'],
                ['type' => 'object', 'properties' => ['x' => ['enum' => 'a']]],
                "'enum' must be an array",
            ],
            'missing required field' => [
                [],
                ['type' => 'object', 'properties' => ['x' => ['type' => 'string']], 'required' => ['x']],
                "missing required field 'x'",
            ],
            'additional property forbidden' => [
                ['y' => 1],
                ['type' => 'object', 'properties' => ['x' => ['type' => 'string']], 'additionalProperties' => false],
                "additional property 'y' is not allowed",
            ],
        ];
        foreach ($cases as $label => [$data, $schema, $expected]) {
            try {
                StructuredOutput::validate($data, $schema);
                $this->fail('Expected AiException for ' . $label);
            } catch (AiException $e) {
                $this->assertStringContainsString($expected, $e->getMessage(), $label);
            }
        }
        $this->assertTrue(true);
    }

    public function testStructuredOutputDescribeValueForms(): void
    {
        $cases = [
            'float vs integer' => [
                ['x' => 5.5], ['type' => 'object', 'properties' => ['x' => ['type' => 'integer']]],
                'double 5.5',
            ],
            'bool vs string' => [
                ['x' => true], ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]],
                'boolean true',
            ],
            'null vs string' => [
                ['x' => null], ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]],
                'null',
            ],
            'array vs string' => [
                ['x' => [1, 2]], ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]],
                'array',
            ],
            'object vs string' => [
                ['x' => ['a' => 1]], ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]],
                'object',
            ],
            'real object vs string' => [
                ['x' => new \stdClass()], ['type' => 'object', 'properties' => ['x' => ['type' => 'string']]],
                'got object',
            ],
        ];
        foreach ($cases as $label => [$data, $schema, $expected]) {
            try {
                StructuredOutput::validate($data, $schema);
                $this->fail('Expected AiException for ' . $label);
            } catch (AiException $e) {
                $this->assertStringContainsString($expected, $e->getMessage(), $label);
            }
        }
        $this->assertTrue(true);
    }

    public function testStructuredOutputSkippedSchemaEntries(): void
    {
        // A non-string 'required' entry is skipped (continue).
        $data = ['x' => 'a'];
        $this->assertSame($data, StructuredOutput::validate($data, [
            'type' => 'object',
            'properties' => ['x' => ['type' => 'string']],
            'required' => [42],
        ]));
        // A non-array property schema is skipped (continue).
        $this->assertSame($data, StructuredOutput::validate($data, [
            'type' => 'object',
            'properties' => ['x' => 'string'],
        ]));
    }

    // --- BudgetTracker: store failure paths ------------------------------

    public function testBudgetReserveBadDirectoryThrows(): void
    {
        $tracker = new BudgetTracker(100, $this->tmpDir . '/missing-dir/budget.json');
        // updateState() calls fopen() without @ — the expected warning is
        // swallowed here so the suite stays warning-free.
        set_error_handler(static fn (): bool => true);
        try {
            $tracker->reserve(5);
            $this->fail('Expected AiException.');
        } catch (AiException $e) {
            $this->assertStringContainsString('not writable', $e->getMessage());
        } finally {
            restore_error_handler();
        }
    }

    public function testBudgetBadDirectoryReadsAsZero(): void
    {
        $tracker = new BudgetTracker(100, $this->tmpDir . '/missing-dir/budget.json');
        $this->assertSame(0, $tracker->usedToday());
        $this->assertSame(100, $tracker->remaining());
    }

    public function testBudgetGarbageStoreFileReadsAsZero(): void
    {
        $storePath = $this->tmpDir . '/garbage.json';
        file_put_contents($storePath, 'not json at all');
        $tracker = new BudgetTracker(100, $storePath);
        $this->assertSame(0, $tracker->usedToday());
    }

    public function testBudgetNegativeUsedIsClampedToZero(): void
    {
        $storePath = $this->tmpDir . '/negative.json';
        file_put_contents($storePath, json_encode(['date' => date('Y-m-d'), 'used' => -5]));
        $tracker = new BudgetTracker(100, $storePath);
        $this->assertSame(0, $tracker->usedToday());
    }

    public function testBudgetReserveOverGarbageFileStartsFromZero(): void
    {
        $storePath = $this->tmpDir . '/garbage-reserve.json';
        file_put_contents($storePath, 'garbage');
        $tracker = new BudgetTracker(100, $storePath);
        $tracker->reserve(10);
        $this->assertSame(10, $tracker->usedToday());
    }

    public function testBudgetReserveOverNegativeFileStartsFromZero(): void
    {
        $storePath = $this->tmpDir . '/negative-reserve.json';
        file_put_contents($storePath, json_encode(['date' => date('Y-m-d'), 'used' => -5]));
        $tracker = new BudgetTracker(100, $storePath);
        $tracker->reserve(10);
        $this->assertSame(10, $tracker->usedToday());
    }

    // --- McpClient -------------------------------------------------------

    /**
     * @param list<array{method: string, url: string, payload: array<string, mixed>, headers: array<string, string>}> $calls
     * @return callable(string, string, array<string, mixed>, array<string, string>): HttpResponse
     */
    private function mcpTransport(array &$calls, HttpResponse $response): callable
    {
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
     * @param list<HttpResponse> $responses
     * @param list<array{method: string, url: string, payload: array<string, mixed>, headers: array<string, string>}> $calls
     * @return callable(string, string, array<string, mixed>, array<string, string>): HttpResponse
     */
    private function mcpScriptedTransport(array $responses, array &$calls): callable
    {
        $index = 0;
        return static function (
            string $method,
            string $url,
            array $payload,
            array $headers
        ) use (
            &$calls,
            $responses,
            &$index
        ): HttpResponse {
            $calls[] = ['method' => $method, 'url' => $url, 'payload' => $payload, 'headers' => $headers];
            $response = $responses[$index] ?? end($responses);
            $index++;
            return $response;
        };
    }

    private function mcpOkResult(array $result): HttpResponse
    {
        return new HttpResponse(200, json_encode(['jsonrpc' => '2.0', 'id' => 1, 'result' => $result]), '');
    }

    public function testMcpListToolsRejectsNonArrayTools(): void
    {
        $calls = [];
        $client = new McpClient(
            'http://mcp.example.com',
            [],
            30,
            $this->mcpTransport($calls, $this->mcpOkResult(['tools' => 'junk']))
        );
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('no tools list');
        $client->listTools();
    }

    public function testMcpInitializeNotificationFailureThrows(): void
    {
        $calls = [];
        $client = new McpClient(
            'http://mcp.example.com',
            [],
            30,
            $this->mcpScriptedTransport([
                $this->mcpOkResult(['protocolVersion' => '2024-11-05', 'capabilities' => [], 'serverInfo' => []]),
                new HttpResponse(500, 'boom', ''),
            ], $calls)
        );
        try {
            $client->initialize();
            $this->fail('Expected AiException for the failed notification.');
        } catch (AiException $e) {
            $this->assertStringContainsString('notifications/initialized', $e->getMessage());
            $this->assertStringContainsString('500', $e->getMessage());
        }
        $this->assertCount(2, $calls);
    }

    public function testMcpSetAuthReplacesStaleAuthorizationHeader(): void
    {
        $calls = [];
        $client = new McpClient(
            'http://mcp.example.com',
            ['Authorization' => 'Bearer old'],
            30,
            $this->mcpTransport($calls, $this->mcpOkResult(['tools' => [['name' => 't1']]]))
        );
        $client->setAuth(['token' => 'new']);
        $tools = $client->listTools();
        $this->assertSame([['name' => 't1']], $tools);
        $this->assertSame('Bearer new', $calls[0]['headers']['Authorization']);
    }

    public function testMcpRequireOkErrorShapes(): void
    {
        $cases = [
            'empty body' => [
                new HttpResponse(200, '', ''),
                'empty response body',
            ],
            'non-JSON body' => [
                new HttpResponse(200, 'not json', ''),
                'not valid JSON',
            ],
            'error.message object' => [
                new HttpResponse(400, json_encode(['error' => ['message' => 'nope']]), ''),
                'nope',
            ],
            'error as string' => [
                new HttpResponse(400, json_encode(['error' => 'oops']), ''),
                'oops',
            ],
            'top-level message' => [
                new HttpResponse(400, json_encode(['message' => 'denied']), ''),
                'denied',
            ],
            'body fallback' => [
                new HttpResponse(400, json_encode(['foo' => 1]), ''),
                '{"foo":1}',
            ],
        ];
        foreach ($cases as $label => [$response, $expected]) {
            $calls = [];
            $client = new McpClient(
                'http://mcp.example.com',
                [],
                30,
                $this->mcpTransport($calls, $response)
            );
            try {
                $client->listTools();
                $this->fail('Expected AiException for ' . $label);
            } catch (AiException $e) {
                $this->assertStringContainsString($expected, $e->getMessage(), $label);
            }
        }
        $this->assertTrue(true);
    }

    // --- IntrospectionContract -------------------------------------------

    private function putContractFile(string $relative, string $content): string
    {
        $path = $this->tmpDir . DIRECTORY_SEPARATOR . $relative;
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($path, $content);
        return $path;
    }

    public function testIntrospectionRoutesFromAppBoot(): void
    {
        $this->putContractFile('.env', "APP_ENV=testing\nAPP_DEBUG=false\n");
        $this->putContractFile('config/database.php', "<?php return ['driver' => 'sqlite', 'database' => ':memory:'];");
        $this->putContractFile('routes/api.php', "<?php \$router->get('/api/widgets', 'WidgetController@index');");
        IntrospectionContract::configure($this->tmpDir);
        $routes = IntrospectionContract::routes();
        $this->assertSame(1, $routes['count']);
        $this->assertSame('/api/widgets', $routes['routes'][0]['path']);
        $this->assertSame('GET', $routes['routes'][0]['method']);
        $this->assertSame('WidgetController@index', $routes['routes'][0]['handler']);
    }

    public function testIntrospectionModelsThrowingGetTableKeepsEntry(): void
    {
        $this->putContractFile(
            'app/Models/CovcThrowingModel.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Siro\\Core\\Tests\\Unit;\n\nuse Siro\\Core\\Model;\n\nfinal class CovcThrowingModel extends Model\n"
                . "{\n    public function getTable(): string\n    {\n        throw new \\RuntimeException('boom');\n    }\n}\n"
        );
        IntrospectionContract::configure($this->tmpDir);
        $models = IntrospectionContract::models();
        $entry = null;
        foreach ($models['models'] as $model) {
            if ($model['class'] === 'Siro\\Core\\Tests\\Unit\\CovcThrowingModel') {
                $entry = $model;
            }
        }
        $this->assertNotNull($entry);
        $this->assertNull($entry['table']);
        $this->assertSame([], $entry['fillable']);
    }

    public function testIntrospectionModelsSkipsDoubleColonClassReference(): void
    {
        $this->putContractFile(
            'app/Models/CovcDoubleColonModel.php',
            "<?php\n\ndeclare(strict_types=1);\n\nnamespace Siro\\Core\\Tests\\Unit;\n\n\$x = Foo::class;\n"
                . "\nfinal class CovcDoubleColonModel extends \\Siro\\Core\\DB\\Model\n{\n}\n"
        );
        IntrospectionContract::configure($this->tmpDir);
        $models = IntrospectionContract::models();
        $classes = array_column($models['models'], 'class');
        $this->assertContains('Siro\\Core\\Tests\\Unit\\CovcDoubleColonModel', $classes);
    }

    // --- ProcessConversationJob ------------------------------------------

    public function testProcessConversationJobValidationThrows(): void
    {
        $cases = [
            'missing conversation_id' => [
                [],
                'requires a conversation_id',
            ],
            'empty conversation_id' => [
                ['conversation_id' => ''],
                'requires a conversation_id',
            ],
            'missing role' => [
                ['conversation_id' => 1],
                'requires a role',
            ],
            'missing content' => [
                ['conversation_id' => 1, 'role' => 'user'],
                'requires content',
            ],
        ];
        foreach ($cases as $label => [$data, $expected]) {
            try {
                (new ProcessConversationJob())->handle($data);
                $this->fail('Expected InvalidArgumentException for ' . $label);
            } catch (InvalidArgumentException $e) {
                $this->assertStringContainsString($expected, $e->getMessage(), $label);
            }
        }
        $this->assertTrue(true);
    }
}
