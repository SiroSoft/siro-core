<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Ai\Agent;
use Siro\Core\Ai\AiException;
use Siro\Core\Ai\AnthropicProvider;
use Siro\Core\Ai\ChatSession;
use Siro\Core\Ai\GeminiProvider;
use Siro\Core\Ai\LlmProvider;
use Siro\Core\Ai\Mcp\McpClient;
use Siro\Core\Ai\OpenAiCompatibleProvider;
use Siro\Core\Ai\ProviderFactory;
use Siro\Core\Ai\SseResponse;
use Siro\Core\Ai\StructuredOutput;
use Siro\Core\Ai\Tool;
use Siro\Core\Ai\ToolRegistry;
use Siro\Core\Audit;
use Siro\Core\Config;
use Siro\Core\Http;
use Siro\Core\HttpResponse;
use Siro\Core\Tests\TestCase;

/**
 * Post-v1.6.1 AI lane (fix/post161-ai): M4, M5, M9, M10, L2, L3, L4,
 * R1B-N9, R3B-N11, R3B-N12, M26, M27, M28.
 *
 * Every test here FAILS on base af26606f and PASSES after the fix.
 * Providers are exercised through injected fake transports; the agent
 * through scripted fake providers; streaming through the shared local
 * SSE mock server (tests/fixtures/sse-mock-server.php). No network,
 * no real keys.
 */
final class Post161AiTest extends TestCase
{
    private const PORT = 18911;

    private $serverProcess = null;

    private string $auditDir = '';

    /** @var array<string, string|null> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        require_once __DIR__ . '/FakeEchoProvider.php';
        Config::reset();
        $this->auditDir = sys_get_temp_dir() . '/post161-ai-audit-' . uniqid('', true);
        mkdir($this->auditDir, 0777, true);
        Audit::setBasePath($this->auditDir);
    }

    protected function tearDown(): void
    {
        Audit::resetBasePath();
        $this->removeDir($this->auditDir);
        $this->restoreEnv();
        Config::reset();
        $this->stopServer();
        Http::allowPrivateIp(false);
        parent::tearDown();
    }

    // ---------------------------------------------------------------- M4

    public function testM4AgentGeneratesIdWhenProviderOmitsIt(): void
    {
        $registry = new ToolRegistry();
        $registry->register($this->readTool());
        $provider = $this->scriptedProvider([
            [
                'content' => '',
                'tool_calls' => [['name' => 'read_time', 'arguments' => []]],
            ],
            ['content' => 'done'],
        ]);
        $agent = new Agent($provider, $registry, '', ['budget' => null]);

        $result = $agent->run([['role' => 'user', 'content' => 'time?']]);

        $assistant = $result['messages'][1];
        $id = $assistant['tool_calls'][0]['id'] ?? '';
        $this->assertIsString($id);
        $this->assertNotSame('', $id);
        $this->assertStringStartsWith('call_', $id);
        // The tool result carries the same generated id.
        $this->assertSame($id, $result['messages'][2]['tool_call_id']);
    }

    public function testM4AgentGeneratesDistinctIdsForTwoCallsInOneRound(): void
    {
        $registry = new ToolRegistry();
        $registry->register($this->readTool());
        $provider = $this->scriptedProvider([
            [
                'content' => '',
                'tool_calls' => [
                    ['id' => '', 'name' => 'read_time', 'arguments' => []],
                    ['id' => '', 'name' => 'read_time', 'arguments' => []],
                ],
            ],
            ['content' => 'done'],
        ]);
        $agent = new Agent($provider, $registry, '', ['budget' => null]);

        $result = $agent->run([['role' => 'user', 'content' => 'time?']]);

        $ids = [
            $result['messages'][1]['tool_calls'][0]['id'],
            $result['messages'][1]['tool_calls'][1]['id'],
        ];
        $this->assertNotSame('', $ids[0]);
        $this->assertNotSame('', $ids[1]);
        $this->assertNotSame($ids[0], $ids[1]);
    }

    // ---------------------------------------------------------------- M5

    public function testM5AgentRejectsDecodedListArguments(): void
    {
        $registry = new ToolRegistry();
        $registry->register($this->readTool());
        $provider = $this->scriptedProvider([
            [
                'content' => '',
                'tool_calls' => [['name' => 'read_time', 'arguments' => [1, 2, 3]]],
            ],
        ]);
        $agent = new Agent($provider, $registry, '', ['budget' => null]);

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/object/');
        $agent->run([['role' => 'user', 'content' => 'time?']]);
    }

    public function testM5OpenAiProviderRejectsDecodedListArguments(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'model' => 'gpt-4o-mini',
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_1',
                        'type' => 'function',
                        'function' => ['name' => 'read_time', 'arguments' => [1, 2, 3]],
                    ]],
                ],
                'finish_reason' => 'tool_calls',
            ]],
            'usage' => [],
        ]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::fakeKey(),
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->expectException(AiException::class);
        $provider->chat([['role' => 'user', 'content' => 'time?']]);
    }

    public function testM5AnthropicProviderRejectsListToolInput(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'model' => 'claude-sonnet-4-5',
            'content' => [[
                'type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'read_time', 'input' => [1, 2, 3],
            ]],
            'stop_reason' => 'tool_use',
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]);
        $provider = new AnthropicProvider(
            'https://api.anthropic.com',
            self::fakeKey(),
            'claude-sonnet-4-5',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->expectException(AiException::class);
        $provider->chat([['role' => 'user', 'content' => 'time?']]);
    }

    public function testM5GeminiProviderRejectsListFunctionArgs(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'candidates' => [[
                'content' => ['parts' => [[
                    'functionCall' => ['name' => 'read_time', 'args' => [1, 2, 3]],
                ]]],
                'finishReason' => 'STOP',
            ]],
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2],
        ]);
        $provider = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::fakeKey(),
            'gemini-2.5-flash',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->expectException(AiException::class);
        $provider->chat([['role' => 'user', 'content' => 'time?']]);
    }

    // ---------------------------------------------------------------- M9

    public function testM9McpRejectsWrongJsonrpcVersion(): void
    {
        $client = $this->mcpClient(['jsonrpc' => '1.0', 'id' => 1, 'result' => ['tools' => []]]);
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/jsonrpc/');
        $client->listTools();
    }

    public function testM9McpRejectsMissingJsonrpc(): void
    {
        $client = $this->mcpClient(['id' => 1, 'result' => ['tools' => []]]);
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/jsonrpc/');
        $client->listTools();
    }

    public function testM9McpRejectsMismatchedId(): void
    {
        $client = $this->mcpClient(['jsonrpc' => '2.0', 'id' => 99, 'result' => ['tools' => []]]);
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/id/');
        $client->listTools();
    }

    public function testM9McpTreatsIsErrorResultAsError(): void
    {
        $client = $this->mcpClient([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => [
                'content' => [['type' => 'text', 'text' => 'tool exploded']],
                'isError' => true,
            ],
        ]);
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/tool exploded/');
        $client->callTool('broken');
    }

    public function testM9McpAcceptsValidResponse(): void
    {
        $client = $this->mcpClient([
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => ['content' => [['type' => 'text', 'text' => 'ok']], 'isError' => false],
        ]);
        $result = $client->callTool('works');
        $this->assertSame('ok', $result['content'][0]['text']);
    }

    // --------------------------------------------------------------- M10

    public function testM10SseErrorEventIsSurfaced(): void
    {
        $body = "event: error\ndata: {\"error\":{\"message\":\"upstream exploded\"}}\n\n"
            . "data: {\"choices\":[{\"delta\":{\"content\":\"Hello \"}}]}\n\n";
        $events = SseResponse::parse($body);

        $this->assertSame('upstream exploded', SseResponse::extractError($events));
        // Error events contribute no text.
        $this->assertSame('Hello ', SseResponse::extractText($events));
    }

    public function testM10SseUsageIsExtracted(): void
    {
        $body = "data: {\"choices\":[{\"delta\":{\"content\":\"Hi\"}}],"
            . "\"usage\":{\"prompt_tokens\":7,\"completion_tokens\":3,\"total_tokens\":10}}\n\n";
        $events = SseResponse::parse($body);

        $this->assertSame(
            ['prompt_tokens' => 7, 'completion_tokens' => 3, 'total_tokens' => 10],
            SseResponse::extractUsage($events)
        );
    }

    public function testM10StreamAskReturnsRealUsage(): void
    {
        $this->startServer();
        Http::allowPrivateIp(true);

        $session = new ChatSession(new FakeEchoProvider());
        $tokens = [];
        $result = $session->streamAsk('Hi', static function (string $token) use (&$tokens): void {
            $tokens[] = $token;
        }, ['stream_url' => 'http://127.0.0.1:' . self::PORT . '/stream-usage']);

        $this->assertSame(['Hello ', 'world'], $tokens);
        $this->assertSame('Hello world', $result['content']);
        $this->assertSame(
            ['prompt_tokens' => 7, 'completion_tokens' => 3, 'total_tokens' => 10],
            $result['usage']
        );
    }

    public function testM10StreamAskThrowsOnErrorEvent(): void
    {
        $this->startServer();
        Http::allowPrivateIp(true);

        $session = new ChatSession(new FakeEchoProvider());
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/upstream exploded/');
        $session->streamAsk('Hi', static function (string $token): void {
        }, ['stream_url' => 'http://127.0.0.1:' . self::PORT . '/stream-error']);
    }

    // ---------------------------------------------------------------- L2

    public function testL2RequiredEnforcedWithoutTypeObjectGate(): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/missing required field/');
        StructuredOutput::validate(['other' => 1], ['required' => ['name']]);
    }

    public function testL2AdditionalPropertiesFalseRejectsExtras(): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/additional property/');
        StructuredOutput::validate(
            ['name' => 'x', 'surprise' => 1],
            [
                'type' => 'object',
                'properties' => ['name' => ['type' => 'string']],
                'additionalProperties' => false,
            ]
        );
    }

    public function testL2AdditionalPropertiesFalseStillAllowsDeclaredKeys(): void
    {
        $out = StructuredOutput::validate(
            ['name' => 'x'],
            [
                'type' => 'object',
                'properties' => ['name' => ['type' => 'string']],
                'additionalProperties' => false,
            ]
        );
        $this->assertSame(['name' => 'x'], $out);
    }

    public function testL2ErrorMessageTruncatesHugeOffendingValue(): void
    {
        $huge = str_repeat('A', 5000);
        try {
            StructuredOutput::validate(
                ['x' => $huge],
                ['type' => 'object', 'properties' => ['x' => ['type' => 'integer']]]
            );
            $this->fail('Expected AiException.');
        } catch (AiException $e) {
            $this->assertStringNotContainsString($huge, $e->getMessage());
            $this->assertLessThan(1000, strlen($e->getMessage()));
            $this->assertStringContainsString('truncated', $e->getMessage());
        }
    }

    // ---------------------------------------------------------------- L3

    public function testL3MaxRoundsCapIsSignalled(): void
    {
        $registry = new ToolRegistry();
        $registry->register($this->readTool());
        $provider = $this->scriptedProvider([
            [
                'content' => '',
                'tool_calls' => [['name' => 'read_time', 'arguments' => []]],
            ],
        ]);
        $agent = new Agent($provider, $registry, '', ['maxRounds' => 1, 'budget' => null]);

        $result = $agent->run([['role' => 'user', 'content' => 'time?']]);

        $this->assertSame('', $result['content']);
        $this->assertTrue($result['truncated']);
        $this->assertSame(1, $result['rounds']);
    }

    public function testL3PlainAnswerIsNotTruncated(): void
    {
        $registry = new ToolRegistry();
        $provider = $this->scriptedProvider([['content' => 'hello']]);
        $agent = new Agent($provider, $registry, '', ['budget' => null]);

        $result = $agent->run([['role' => 'user', 'content' => 'hi']]);

        $this->assertFalse($result['truncated']);
        $this->assertSame('hello', $result['content']);
    }

    public function testL3ThrowingToolBecomesErrorResultNotAbort(): void
    {
        $registry = new ToolRegistry();
        $registry->register($this->throwingTool());
        $provider = $this->scriptedProvider([
            [
                'content' => '',
                'tool_calls' => [['name' => 'boom', 'arguments' => []]],
            ],
            ['content' => 'recovered'],
        ]);
        $agent = new Agent($provider, $registry, '', ['budget' => null]);

        $result = $agent->run([['role' => 'user', 'content' => 'go']]);

        $this->assertSame('recovered', $result['content']);
        $this->assertSame(2, $result['rounds']);
        $toolMessage = $result['messages'][2];
        $this->assertSame('tool', $toolMessage['role']);
        $this->assertStringContainsString('failed', (string) $toolMessage['content']);
        $this->assertStringContainsString('kaboom', (string) $toolMessage['content']);
    }

    public function testL3ThrowingApproverBecomesErrorResultNotAbort(): void
    {
        $registry = new ToolRegistry();
        $registry->register($this->writeTool(), true);
        $provider = $this->scriptedProvider([
            [
                'content' => '',
                'tool_calls' => [['name' => 'write_note', 'arguments' => ['text' => 'x']]],
            ],
            ['content' => 'recovered'],
        ]);
        $agent = new Agent($provider, $registry, '', [
            'budget' => null,
            'approver' => static function (string $name, array $args): bool {
                throw new \RuntimeException('approver down');
            },
        ]);

        $result = $agent->run([['role' => 'user', 'content' => 'go']]);

        $this->assertSame('recovered', $result['content']);
        $toolMessage = $result['messages'][2];
        $this->assertStringContainsString('failed', (string) $toolMessage['content']);
    }

    // ---------------------------------------------------------------- L4

    public function testL4AnthropicMergesMultipleSystemMessages(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'model' => 'claude-sonnet-4-5',
            'content' => [['type' => 'text', 'text' => 'ok']],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]);
        $provider = new AnthropicProvider(
            'https://api.anthropic.com',
            self::fakeKey(),
            'claude-sonnet-4-5',
            30,
            $this->fakeTransport($calls, $response)
        );

        $provider->chat([
            ['role' => 'system', 'content' => 'Be brief.'],
            ['role' => 'system', 'content' => 'Be kind.'],
            ['role' => 'user', 'content' => 'Hi'],
        ]);

        $system = $calls[0]['payload']['system'] ?? '';
        $this->assertStringContainsString('Be brief.', (string) $system);
        $this->assertStringContainsString('Be kind.', (string) $system);
    }

    public function testL4GeminiModelIsUrlEncoded(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'candidates' => [[
                'content' => ['parts' => [['text' => 'ok']]],
                'finishReason' => 'STOP',
            ]],
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2],
        ]);
        $provider = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::fakeKey(),
            'gemini 2.5/flash',
            30,
            $this->fakeTransport($calls, $response)
        );

        $provider->chat([['role' => 'user', 'content' => 'Hi']]);

        $this->assertStringContainsString('gemini%202.5%2Fflash', $calls[0]['url']);
        $this->assertStringNotContainsString('gemini 2.5/flash', $calls[0]['url']);
    }

    public function testL4OpenAiEmbeddingsRejectNonNumericValue(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'data' => [['embedding' => ['not-a-number', 0.5]]],
            'usage' => ['prompt_tokens' => 1, 'total_tokens' => 1],
            'model' => 'text-embedding-3-small',
        ]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::fakeKey(),
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/non-numeric/');
        $provider->embeddings(['hello']);
    }

    public function testL4GeminiEmbeddingsRejectNonNumericValue(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'embeddings' => [['values' => [0.1, 'oops']]],
        ]);
        $provider = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::fakeKey(),
            'gemini-2.5-flash',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/non-numeric/');
        $provider->embeddings(['hello']);
    }

    public function testL4GeminiEmbeddingsUseReturnedUsage(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'embeddings' => [['values' => [0.1, 0.2]]],
            'usageMetadata' => ['promptTokenCount' => 42],
        ]);
        $provider = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::fakeKey(),
            'gemini-2.5-flash',
            30,
            $this->fakeTransport($calls, $response)
        );

        $result = $provider->embeddings(['hello']);

        $this->assertSame(42, $result['usage']['prompt_tokens']);
        $this->assertSame(0, $result['usage']['completion_tokens']);
        $this->assertSame(42, $result['usage']['total_tokens']);
    }

    // ---------------------------------------------------------- R1B-N9 / R3B-N11

    public function testN9FailedAskDoesNotDuplicateUserMessage(): void
    {
        $session = new ChatSession($this->flakyProvider());
        try {
            $session->ask('Hello');
            $this->fail('Expected AiException.');
        } catch (AiException $e) {
            $this->assertSame('provider down', $e->getMessage());
        }
        $this->assertSame([], $session->messages());

        $result = $session->ask('Hello');
        $this->assertSame('Echo: Hello', $result['content']);
        $this->assertCount(2, $session->messages());
        $this->assertSame('Hello', $session->messages()[0]['content']);
    }

    public function testN11FailedStreamAskFallbackDoesNotDuplicateUserMessage(): void
    {
        $session = new ChatSession($this->flakyProvider());
        try {
            $session->streamAsk('Hello', static function (string $token): void {
            });
            $this->fail('Expected AiException.');
        } catch (AiException $e) {
            $this->assertSame('provider down', $e->getMessage());
        }
        $this->assertSame([], $session->messages());
    }

    public function testN11FailedSseStreamAskDoesNotAppendMessages(): void
    {
        $this->startServer();
        Http::allowPrivateIp(true);

        $session = new ChatSession(new FakeEchoProvider());
        try {
            $session->streamAsk('Hi', static function (string $token): void {
            }, ['stream_url' => 'http://127.0.0.1:' . self::PORT . '/error']);
            $this->fail('Expected AiException.');
        } catch (AiException $e) {
            $this->assertStringContainsString('500', $e->getMessage());
        }
        $this->assertSame([], $session->messages());
    }

    // -------------------------------------------------------------- R3B-N12

    public function testN12OpenAiEmptyIdsBecomeUniqueIds(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'model' => 'gpt-4o-mini',
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [
                        ['id' => '', 'type' => 'function', 'function' => ['name' => 'a', 'arguments' => '{}']],
                        ['type' => 'function', 'function' => ['name' => 'b', 'arguments' => '{}']],
                    ],
                ],
                'finish_reason' => 'tool_calls',
            ]],
            'usage' => [],
        ]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::fakeKey(),
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );

        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']]);

        $ids = [$result['tool_calls'][0]['id'], $result['tool_calls'][1]['id']];
        $this->assertNotSame('', $ids[0]);
        $this->assertNotSame('', $ids[1]);
        $this->assertNotSame($ids[0], $ids[1]);
    }

    public function testN12GeminiSameToolTwiceGetsUniqueIds(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'candidates' => [[
                'content' => ['parts' => [
                    ['functionCall' => ['name' => 'read_time', 'args' => []]],
                    ['functionCall' => ['name' => 'read_time', 'args' => []]],
                ]],
                'finishReason' => 'STOP',
            ]],
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2],
        ]);
        $provider = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::fakeKey(),
            'gemini-2.5-flash',
            30,
            $this->fakeTransport($calls, $response)
        );

        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']]);

        $ids = [$result['tool_calls'][0]['id'], $result['tool_calls'][1]['id']];
        $this->assertNotSame('read_time', $ids[0]);
        $this->assertNotSame('', $ids[0]);
        $this->assertNotSame($ids[0], $ids[1]);
    }

    public function testN12AnthropicEmptyIdBecomesGeneratedId(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'model' => 'claude-sonnet-4-5',
            'content' => [[
                'type' => 'tool_use', 'id' => '', 'name' => 'read_time', 'input' => [],
            ]],
            'stop_reason' => 'tool_use',
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]);
        $provider = new AnthropicProvider(
            'https://api.anthropic.com',
            self::fakeKey(),
            'claude-sonnet-4-5',
            30,
            $this->fakeTransport($calls, $response)
        );

        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']]);

        $this->assertNotSame('', $result['tool_calls'][0]['id']);
        $this->assertStringStartsWith('call_', $result['tool_calls'][0]['id']);
    }

    // ---------------------------------------------------------------- M26

    public function testM26AgentToolEventsReachAuditLog(): void
    {
        $registry = new ToolRegistry();
        $registry->register($this->readTool());
        $provider = $this->scriptedProvider([
            [
                'content' => '',
                'tool_calls' => [[
                    'name' => 'read_time',
                    'arguments' => ['api_key' => 'secret-value', 'city' => 'Saigon'],
                ]],
            ],
            ['content' => 'done'],
        ]);
        $agent = new Agent($provider, $registry, '', ['budget' => null]);

        $agent->run([['role' => 'user', 'content' => 'time?']]);

        $entries = $this->auditEntries();
        $actions = array_column($entries, 'action');
        $this->assertContains('ai.tool.executed', $actions);
        $executed = $entries[array_search('ai.tool.executed', $actions, true)];
        $this->assertSame('read_time', $executed['context']['tool']);
        // Secret-like argument values are redacted in the audit trail.
        $this->assertSame('[REDACTED]', $executed['context']['arguments']['api_key']);
        $this->assertStringNotContainsString('secret-value', (string) json_encode($entries));
    }

    public function testM26BlockedToolIsAuditLogged(): void
    {
        $registry = new ToolRegistry();
        $registry->register($this->writeTool(), true);
        $provider = $this->scriptedProvider([
            [
                'content' => '',
                'tool_calls' => [['name' => 'write_note', 'arguments' => ['text' => 'x']]],
            ],
            ['content' => 'done'],
        ]);
        $agent = new Agent($provider, $registry, '', ['budget' => null]);

        $agent->run([['role' => 'user', 'content' => 'go']]);

        $actions = array_column($this->auditEntries(), 'action');
        $this->assertContains('ai.tool.blocked', $actions);
    }

    // ---------------------------------------------------------------- M27

    public function testM27EnvOnlyConfigBuildsProvider(): void
    {
        $this->setEnv('AI_BASE_URL', 'https://api.example.com/v1');
        $this->setEnv('AI_API_KEY', self::fakeKey());
        $this->setEnv('AI_MODEL', 'test-model');

        $calls = [];
        $response = $this->jsonResponse(200, ['data' => [['id' => 'test-model']]]);
        $provider = ProviderFactory::fromConfig(null, $this->fakeTransport($calls, $response));

        $this->assertInstanceOf(OpenAiCompatibleProvider::class, $provider);
        $this->assertTrue($provider->testConnection());
        $this->assertStringStartsWith('https://api.example.com/v1/models', $calls[0]['url']);
    }

    public function testM27EnvOnlyDefaultProviderName(): void
    {
        $this->setEnv('AI_PROVIDER', 'gemini');
        $this->assertSame('gemini', ProviderFactory::defaultProviderName());
    }

    public function testM27EnvOnlyWithoutKeyStillThrows(): void
    {
        $this->setEnv('AI_BASE_URL', 'https://api.example.com/v1');
        $this->setEnv('AI_API_KEY', '');
        $this->setEnv('AI_MODEL', 'test-model');

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/no API key/');
        ProviderFactory::fromConfig();
    }

    public function testM27ConfigStillWinsOverEnv(): void
    {
        $this->setEnv('AI_BASE_URL', 'https://env.example.com/v1');
        $this->setEnv('AI_API_KEY', 'env-key');
        Config::set('ai', [
            'default' => 'openai',
            'providers' => [
                'openai' => [
                    'driver' => 'openai',
                    'base_url' => 'https://config.example.com/v1',
                    'key' => self::fakeKey(),
                    'model' => 'gpt-4o-mini',
                ],
            ],
        ]);

        $calls = [];
        $response = $this->jsonResponse(200, ['data' => [['id' => 'gpt-4o-mini']]]);
        $provider = ProviderFactory::fromConfig(null, $this->fakeTransport($calls, $response));
        $provider->testConnection();

        $this->assertStringStartsWith('https://config.example.com/v1/models', $calls[0]['url']);
    }

    // ---------------------------------------------------------------- M28

    public function testM28EmbeddingsUseConfiguredEmbeddingModel(): void
    {
        Config::set('ai', [
            'default' => 'openai',
            'embedding_model' => 'text-embedding-3-small',
            'providers' => [
                'openai' => [
                    'driver' => 'openai',
                    'base_url' => 'https://api.example.com/v1',
                    'key' => self::fakeKey(),
                    'model' => 'gpt-4o-mini',
                ],
            ],
        ]);
        $calls = [];
        $response = $this->jsonResponse(200, [
            'data' => [['embedding' => [0.1, 0.2]]],
            'usage' => ['prompt_tokens' => 2, 'total_tokens' => 2],
            'model' => 'text-embedding-3-small',
        ]);
        $provider = ProviderFactory::fromConfig(null, $this->fakeTransport($calls, $response));

        $result = $provider->embeddings(['hello']);

        $this->assertSame('text-embedding-3-small', $calls[0]['payload']['model']);
        $this->assertSame('text-embedding-3-small', $result['model']);
    }

    public function testM28ChatStillUsesChatModelWhenEmbeddingModelSet(): void
    {
        Config::set('ai', [
            'default' => 'openai',
            'embedding_model' => 'text-embedding-3-small',
            'providers' => [
                'openai' => [
                    'driver' => 'openai',
                    'base_url' => 'https://api.example.com/v1',
                    'key' => self::fakeKey(),
                    'model' => 'gpt-4o-mini',
                ],
            ],
        ]);
        $calls = [];
        $response = $this->jsonResponse(200, [
            'model' => 'gpt-4o-mini',
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => 'ok'],
                'finish_reason' => 'stop',
            ]],
            'usage' => [],
        ]);
        $provider = ProviderFactory::fromConfig(null, $this->fakeTransport($calls, $response));

        $provider->chat([['role' => 'user', 'content' => 'Hi']]);

        $this->assertSame('gpt-4o-mini', $calls[0]['payload']['model']);
    }

    public function testM28EmbeddingsFallBackToChatModelWhenUnset(): void
    {
        Config::set('ai', [
            'default' => 'openai',
            'providers' => [
                'openai' => [
                    'driver' => 'openai',
                    'base_url' => 'https://api.example.com/v1',
                    'key' => self::fakeKey(),
                    'model' => 'gpt-4o-mini',
                ],
            ],
        ]);
        $calls = [];
        $response = $this->jsonResponse(200, [
            'data' => [['embedding' => [0.1, 0.2]]],
            'usage' => ['prompt_tokens' => 2, 'total_tokens' => 2],
            'model' => 'gpt-4o-mini',
        ]);
        $provider = ProviderFactory::fromConfig(null, $this->fakeTransport($calls, $response));

        $provider->embeddings(['hello']);

        $this->assertSame('gpt-4o-mini', $calls[0]['payload']['model']);
    }

    // ------------------------------------------------------------- helpers

    private static function fakeKey(): string
    {
        return '<redacted>';
    }

    /**
     * @param list<array{method: string, url: string, payload: array<string, mixed>,
     *   headers: array<string, string>}> $calls
     * @return callable(string, string, array<string, mixed>, array<string, string>): HttpResponse
     */
    private function fakeTransport(array &$calls, HttpResponse $response): callable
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

    private function jsonResponse(int $status, array $data): HttpResponse
    {
        return new HttpResponse(
            $status,
            (string) json_encode($data),
            "HTTP/1.1 {$status} OK\r\nContent-Type: application/json\r\n\r\n"
        );
    }

    /** @param array<string, mixed> $body */
    private function mcpClient(array $body): McpClient
    {
        $transport = static function (
            string $method,
            string $url,
            array $payload,
            array $headers
        ) use ($body): HttpResponse {
            return new HttpResponse(
                200,
                (string) json_encode($body),
                "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n"
            );
        };
        return new McpClient('https://mcp.example.com', [], 30, $transport);
    }

    /**
     * Scripted LlmProvider: returns queued responses, repeats the last
     * one when the queue empties.
     *
     * @param list<array<string, mixed>> $responses
     */
    private function scriptedProvider(array $responses): LlmProvider
    {
        return new class ($responses) implements LlmProvider {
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
                $response = array_shift($this->responses);
                if ($response === null) {
                    $response = $this->last ?? ['content' => 'done', 'finish_reason' => 'stop'];
                } else {
                    $this->last = $response;
                }
                $result = [
                    'content' => (string) ($response['content'] ?? ''),
                    'model' => 'fake-model',
                    'finish_reason' => $response['finish_reason'] ?? 'stop',
                    'usage' => $response['usage'] ?? [
                        'prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2,
                    ],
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

    /** Provider that throws on the first chat() call, then echoes. */
    private function flakyProvider(): LlmProvider
    {
        return new class implements LlmProvider {
            private bool $failed = false;

            public function name(): string
            {
                return 'flaky';
            }

            /**
             * @param list<array{role: string, content: string}> $messages
             * @param array<string, mixed> $options
             * @return array<string, mixed>
             */
            public function chat(array $messages, array $options = []): array
            {
                if (!$this->failed) {
                    $this->failed = true;
                    throw new AiException('provider down');
                }
                $lastUser = '';
                foreach (array_reverse($messages) as $message) {
                    if ($message['role'] === 'user') {
                        $lastUser = (string) $message['content'];
                        break;
                    }
                }
                return [
                    'content' => 'Echo: ' . $lastUser,
                    'model' => 'flaky',
                    'finish_reason' => 'stop',
                    'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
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
                    'embeddings' => [],
                    'model' => 'flaky',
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

    private function readTool(): Tool
    {
        return new class implements Tool {
            public function name(): string
            {
                return 'read_time';
            }

            public function description(): string
            {
                return 'Returns the current time (read-only).';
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
                return '12:00';
            }
        };
    }

    private function throwingTool(): Tool
    {
        return new class implements Tool {
            public function name(): string
            {
                return 'boom';
            }

            public function description(): string
            {
                return 'Always throws.';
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
                throw new \RuntimeException('kaboom');
            }
        };
    }

    private function writeTool(): Tool
    {
        return new class implements Tool {
            public function name(): string
            {
                return 'write_note';
            }

            public function description(): string
            {
                return 'Writes a note (mutating).';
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
                return 'written';
            }
        };
    }

    /** @return list<array<string, mixed>> */
    private function auditEntries(): array
    {
        $entries = [];
        $files = glob($this->auditDir . '/storage/logs/audit/audit-*.jsonl');
        if ($files === false) {
            return [];
        }
        foreach ($files as $file) {
            $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if ($lines === false) {
                continue;
            }
            foreach ($lines as $line) {
                $decoded = json_decode($line, true);
                if (is_array($decoded)) {
                    /** @var array<string, mixed> $decoded */
                    $entries[] = $decoded;
                }
            }
        }
        return $entries;
    }

    private function setEnv(string $key, string $value): void
    {
        if (!array_key_exists($key, $this->savedEnv)) {
            $this->savedEnv[$key] = $_ENV[$key] ?? null;
            $envValue = getenv($key);
            $this->savedEnv[$key . "\0getenv"] = $envValue === false ? null : $envValue;
        }
        $_ENV[$key] = $value;
        putenv($key . '=' . $value);
    }

    private function restoreEnv(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            if (str_ends_with($key, "\0getenv")) {
                continue;
            }
            if ($value === null) {
                unset($_ENV[$key]);
                putenv($key);
            } else {
                $_ENV[$key] = $value;
                putenv($key . '=' . $value);
            }
            $getenvKey = $key . "\0getenv";
            $getenvValue = $this->savedEnv[$getenvKey] ?? null;
            if ($getenvValue === null) {
                putenv($key);
            } else {
                putenv($key . '=' . $getenvValue);
            }
        }
        $this->savedEnv = [];
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    // --- Local SSE mock server (same router as AiChatSessionTest) ---

    private function startServer(): void
    {
        if ($this->serverProcess !== null) {
            return;
        }
        $router = __DIR__ . '/../fixtures/sse-mock-server.php';
        $log = sys_get_temp_dir() . '/post161-ai-server.log';
        $attempts = 0;
        while ($attempts < 3) {
            $attempts++;
            // proc_open with PHP_BINARY, not a hardcoded `php8.4`: the
            // versioned binary exists on Ubuntu CI runners but not on
            // macOS/Windows, where the mock server never started and
            // every live-HTTP test failed. Array form: no shell, so this
            // also works under cmd.exe, where `& echo $!` backgrounding
            // does not exist. The null device is platform-specific too:
            // /dev/null does not exist on Windows, where proc_open fails
            // outright (3 Dec 2026: every mock-server test failed on
            // windows-latest until stdin used NUL).
            $nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
            $process = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . self::PORT, $router],
                [0 => ['file', $nul, 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'w']],
                $pipes
            );
            if (!is_resource($process)) {
                $this->stopServer();
                continue;
            }
            $this->serverProcess = $process;
            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                $socket = @fsockopen('127.0.0.1', self::PORT, $errno, $errstr, 0.2);
                if ($socket !== false) {
                    fclose($socket);
                    return;
                }
                usleep(100000);
            }
            $this->stopServer();
        }
        $this->fail('Mock SSE server did not start on port ' . self::PORT);
    }

    private function stopServer(): void
    {
        if ($this->serverProcess === null) {
            return;
        }
        $process = $this->serverProcess;
        $this->serverProcess = null;
        proc_terminate($process);
        $deadline = microtime(true) + 2.0;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(50000);
        }
        $status = proc_get_status($process);
        if ($status['running']) {
            proc_terminate($process, 9);
        }
        proc_close($process);
        $deadline = microtime(true) + 3.0;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', self::PORT, $errno, $errstr, 0.2);
            if ($socket === false) {
                return;
            }
            fclose($socket);
            usleep(100000);
        }
    }
}
