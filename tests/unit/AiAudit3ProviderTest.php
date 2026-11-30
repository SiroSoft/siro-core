<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Ai\Agent;
use Siro\Core\Ai\AiException;
use Siro\Core\Ai\AnthropicProvider;
use Siro\Core\Ai\Embeddings;
use Siro\Core\Ai\GeminiProvider;
use Siro\Core\Ai\OpenAiCompatibleProvider;
use Siro\Core\Ai\Tool;
use Siro\Core\Ai\ToolRegistry;
use Siro\Core\HttpResponse;
use Siro\Core\Logger;
use Siro\Core\Logger\LoggerInterface;
use Siro\Core\Tests\TestCase;
use Throwable;

/**
 * Audit #3 provider lane — regression tests for R1A-NEW-1, R1A-NEW-2,
 * R1B-C7 and R1B-N8.
 *
 * All provider behaviour is verified through injected fake transports
 * (no network, no real API keys). These tests FAIL on base 6c9cb12 and
 * PASS after the fix:
 *
 * - NEW-1: direct GeminiProvider::chat() must never emit the legacy
 *   `role: "function"` — Google's generateContent Content.role allows
 *   only `user`/`model`. A legacy `function` message is translated to a
 *   `functionResponse` part in a `user` content, like the Agent path.
 * - NEW-2: embeddings() must error loudly when the provider returns a
 *   different vector count than the input count (both providers), so
 *   direct callers and Embeddings::embedOne() get the check too.
 * - C7: empty tool arguments must re-encode as "{}" (not "[]") on the
 *   OpenAI round-2 wire.
 * - N8: negative provider-reported usage must clamp to zero at the
 *   provider layer (direct chat on all three providers + embeddings).
 */
final class AiAudit3ProviderTest extends TestCase
{
    private const FAKE_KEY = 'sk-test-fake-key-not-real';

    protected function setUp(): void
    {
        parent::setUp();
        Logger::setInstance(new class implements LoggerInterface {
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
        Logger::setInstance(null);
        parent::tearDown();
    }

    // --- fakes ----------------------------------------------------------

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

    /**
     * Fake transport returning queued JSON responses, recording every
     * request payload. Repeats the last response when the queue empties.
     *
     * @param list<array{method: string, url: string, payload: array<string, mixed>,
     *   headers: array<string, string>}> $calls
     * @param list<array<string, mixed>> $responses
     * @return callable(string, string, array<string, mixed>, array<string, string>): HttpResponse
     */
    private function queuedTransport(array &$calls, array $responses): callable
    {
        $last = null;
        return static function (
            string $method,
            string $url,
            array $payload,
            array $headers
        ) use (
            &$calls,
            &$responses,
            &$last
        ): HttpResponse {
            $calls[] = ['method' => $method, 'url' => $url, 'payload' => $payload, 'headers' => $headers];
            $data = array_shift($responses);
            if ($data === null) {
                $data = $last ?? [];
            } else {
                $last = $data;
            }
            return new HttpResponse(
                200,
                (string) json_encode($data),
                "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n"
            );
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

    private function geminiTextResponse(string $text, array $usageMetadata = []): array
    {
        return [
            'candidates' => [[
                'content' => ['parts' => [['text' => $text]], 'role' => 'model'],
                'finishReason' => 'STOP',
            ]],
            'usageMetadata' => $usageMetadata,
        ];
    }

    /** Read-only test tool taking no arguments. */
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

            public function isMutating(): bool
            {
                return false;
            }
        };
    }

    /** Second read-only test tool, for multi-tool rounds. */
    private function readDateTool(): Tool
    {
        return new class implements Tool {
            public function name(): string
            {
                return 'read_date';
            }

            public function description(): string
            {
                return 'Returns the current date (read-only).';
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
                return '2026-11-30';
            }

            public function isMutating(): bool
            {
                return false;
            }
        };
    }

    private function registryWith(Tool ...$tools): ToolRegistry
    {
        $registry = new ToolRegistry();
        foreach ($tools as $tool) {
            $registry->register($tool);
        }
        return $registry;
    }

    // --- NEW-1: Gemini legacy role:"function" ---------------------------

    public function testGeminiDirectChatTranslatesLegacyFunctionRoleToUser(): void
    {
        $calls = [];
        $provider = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::FAKE_KEY,
            'gemini-2.5-flash',
            30,
            $this->fakeTransport($calls, $this->jsonResponse(200, $this->geminiTextResponse('It is 12:00.')))
        );

        $result = $provider->chat([
            ['role' => 'user', 'content' => 'What time is it?'],
            ['role' => 'model', 'content' => [
                ['functionCall' => ['name' => 'read_time', 'args' => ['zone' => 'UTC']]],
            ]],
            ['role' => 'function', 'name' => 'read_time', 'content' => '12:00'],
        ]);

        $this->assertSame('It is 12:00.', $result['content']);
        $this->assertCount(1, $calls);

        /** @var list<array<string, mixed>> $contents */
        $contents = $calls[0]['payload']['contents'];
        // Content.role supports only user/model — no legacy "function".
        $this->assertSame(['user', 'model', 'user'], array_column($contents, 'role'));
        $functionResponse = null;
        foreach ($contents[2]['parts'] as $part) {
            if (isset($part['functionResponse'])) {
                $functionResponse = $part['functionResponse'];
            }
        }
        $this->assertNotNull($functionResponse, 'Function result must arrive as a functionResponse part.');
        $this->assertSame('read_time', $functionResponse['name']);
        $this->assertSame('12:00', $functionResponse['response']['content']);
    }

    public function testGeminiDirectChatMergesConsecutiveFunctionMessages(): void
    {
        $calls = [];
        $provider = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::FAKE_KEY,
            'gemini-2.5-flash',
            30,
            $this->fakeTransport(
                $calls,
                $this->jsonResponse(200, $this->geminiTextResponse('It is 12:00 on 2026-11-30.'))
            )
        );

        $provider->chat([
            ['role' => 'user', 'content' => 'What time and date is it?'],
            ['role' => 'model', 'content' => [
                ['functionCall' => ['name' => 'read_time', 'args' => ['zone' => 'UTC']]],
                ['functionCall' => ['name' => 'read_date', 'args' => []]],
            ]],
            ['role' => 'function', 'name' => 'read_time', 'content' => '12:00'],
            ['role' => 'function', 'name' => 'read_date', 'content' => '2026-11-30'],
        ]);

        /** @var list<array<string, mixed>> $contents */
        $contents = $calls[0]['payload']['contents'];
        // Strict user/model alternation: exactly [user, model, user].
        $this->assertSame(['user', 'model', 'user'], array_column($contents, 'role'));
        $merged = $contents[2];
        $this->assertCount(2, $merged['parts']);
        $this->assertSame('read_time', $merged['parts'][0]['functionResponse']['name']);
        $this->assertSame('12:00', $merged['parts'][0]['functionResponse']['response']['content']);
        $this->assertSame('read_date', $merged['parts'][1]['functionResponse']['name']);
        $this->assertSame('2026-11-30', $merged['parts'][1]['functionResponse']['response']['content']);
    }

    public function testGeminiDirectChatPassesThroughFunctionResponsePartsAsUser(): void
    {
        // Already-translated shape (as the Agent emits): a function message
        // whose content is a list of functionResponse parts.
        $calls = [];
        $provider = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::FAKE_KEY,
            'gemini-2.5-flash',
            30,
            $this->fakeTransport($calls, $this->jsonResponse(200, $this->geminiTextResponse('Done.')))
        );

        $provider->chat([
            ['role' => 'user', 'content' => 'What time is it?'],
            ['role' => 'model', 'content' => [
                ['functionCall' => ['name' => 'read_time', 'args' => []]],
            ]],
            ['role' => 'function', 'content' => [
                ['functionResponse' => ['name' => 'read_time', 'response' => ['content' => '12:00']]],
            ]],
        ]);

        /** @var list<array<string, mixed>> $contents */
        $contents = $calls[0]['payload']['contents'];
        $this->assertSame(['user', 'model', 'user'], array_column($contents, 'role'));
        $this->assertSame(
            ['functionResponse' => ['name' => 'read_time', 'response' => ['content' => '12:00']]],
            $contents[2]['parts'][0]
        );
    }

    // --- NEW-2: embeddings count mismatch -------------------------------

    public function testOpenAiEmbeddingsCountMismatchThrows(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'model' => 'text-embedding-3-small',
            'data' => [['embedding' => [0.1, 0.2]]],
            'usage' => ['prompt_tokens' => 3, 'total_tokens' => 3],
        ]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'text-embedding-3-small',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/1 embedding.*3 text|different number of embeddings/');
        $provider->embeddings(['a', 'b', 'c']);
    }

    public function testGeminiEmbeddingsCountMismatchThrows(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'embeddings' => [['values' => [0.1, 0.2]]],
        ]);
        $provider = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::FAKE_KEY,
            'gemini-2.5-flash',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/1 embedding.*3 text|different number of embeddings/');
        $provider->embeddings(['a', 'b', 'c']);
    }

    public function testEmbeddingsCountMismatchAlsoThrowsThroughEmbedOne(): void
    {
        // embedOne() takes [0] silently on base; with the provider-level
        // check a 1-text call returning 2 vectors must fail loudly.
        $calls = [];
        $response = $this->jsonResponse(200, [
            'model' => 'text-embedding-3-small',
            'data' => [['embedding' => [0.1, 0.2]], ['embedding' => [0.3, 0.4]]],
            'usage' => ['prompt_tokens' => 1, 'total_tokens' => 1],
        ]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'text-embedding-3-small',
            30,
            $this->fakeTransport($calls, $response)
        );
        $embeddings = new Embeddings($provider);

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/2 embedding.*1 text|different number of embeddings/');
        $embeddings->embedOne('hello');
    }

    public function testEmbeddingsMatchingCountStillPasses(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'model' => 'text-embedding-3-small',
            'data' => [
                ['embedding' => [0.1, 0.2]],
                ['embedding' => [0.3, 0.4]],
                ['embedding' => [0.5, 0.6]],
            ],
            'usage' => ['prompt_tokens' => 3, 'total_tokens' => 3],
        ]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'text-embedding-3-small',
            30,
            $this->fakeTransport($calls, $response)
        );

        $result = $provider->embeddings(['a', 'b', 'c']);

        $this->assertSame([[0.1, 0.2], [0.3, 0.4], [0.5, 0.6]], $result['embeddings']);
    }

    // --- C7: empty tool arguments on the OpenAI wire --------------------

    public function testAgentEmptyToolArgumentsEncodeAsObjectOnOpenAiWire(): void
    {
        $calls = [];
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $this->queuedTransport($calls, [
                [
                    'model' => 'gpt-4o-mini',
                    'choices' => [[
                        'message' => [
                            'role' => 'assistant',
                            'content' => null,
                            'tool_calls' => [[
                                'id' => 'call_1',
                                'type' => 'function',
                                'function' => ['name' => 'read_time', 'arguments' => '{}'],
                            ]],
                        ],
                        'finish_reason' => 'tool_calls',
                    ]],
                    'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2, 'total_tokens' => 12],
                ],
                [
                    'model' => 'gpt-4o-mini',
                    'choices' => [[
                        'message' => ['role' => 'assistant', 'content' => 'It is 12:00.'],
                        'finish_reason' => 'stop',
                    ]],
                    'usage' => ['prompt_tokens' => 15, 'completion_tokens' => 3, 'total_tokens' => 18],
                ],
            ])
        );
        $agent = new Agent($provider, $this->registryWith($this->readTool()));

        $result = $agent->run([['role' => 'user', 'content' => 'What time is it?']]);

        $this->assertSame('It is 12:00.', $result['content']);
        $this->assertSame(2, $result['rounds']);
        $this->assertCount(2, $calls);

        /** @var list<array<string, mixed>> $messages */
        $messages = $calls[1]['payload']['messages'];
        $assistant = $messages[1];
        $this->assertSame('assistant', $assistant['role']);
        $wire = $assistant['tool_calls'][0];
        // Empty arguments must be a JSON object on the wire, never "[]".
        $this->assertSame('{}', $wire['function']['arguments']);
    }

    // --- N8: negative usage clamps to zero at the provider layer -------

    public function testDirectChatNegativeUsageClampedToZeroOnAllProviders(): void
    {
        $zero = ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0];

        // OpenAI: native usage keys.
        $calls = [];
        $openAi = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $this->jsonResponse(200, [
                'model' => 'gpt-4o-mini',
                'choices' => [['message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => -5, 'completion_tokens' => -3, 'total_tokens' => -8],
            ]))
        );
        $this->assertSame($zero, $openAi->chat([['role' => 'user', 'content' => 'Hi']])['usage']);

        // Anthropic: input_tokens / output_tokens keys.
        $calls = [];
        $anthropic = new AnthropicProvider(
            'https://api.anthropic.com',
            self::FAKE_KEY,
            'claude-sonnet-4-5',
            30,
            $this->fakeTransport($calls, $this->jsonResponse(200, [
                'model' => 'claude-sonnet-4-5',
                'content' => [['type' => 'text', 'text' => 'ok']],
                'stop_reason' => 'end_turn',
                'usage' => ['input_tokens' => -5, 'output_tokens' => -3, 'total_tokens' => -8],
            ]))
        );
        $this->assertSame($zero, $anthropic->chat([['role' => 'user', 'content' => 'Hi']])['usage']);

        // Gemini: usageMetadata keys.
        $calls = [];
        $gemini = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::FAKE_KEY,
            'gemini-2.5-flash',
            30,
            $this->fakeTransport($calls, $this->jsonResponse(200, $this->geminiTextResponse('ok', [
                'promptTokenCount' => -5,
                'candidatesTokenCount' => -3,
                'totalTokenCount' => -8,
            ])))
        );
        $this->assertSame($zero, $gemini->chat([['role' => 'user', 'content' => 'Hi']])['usage']);
    }

    public function testOpenAiEmbeddingsNegativeUsageClampedToZero(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'model' => 'text-embedding-3-small',
            'data' => [['embedding' => [0.1, 0.2]]],
            'usage' => ['prompt_tokens' => -4, 'total_tokens' => -4],
        ]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'text-embedding-3-small',
            30,
            $this->fakeTransport($calls, $response)
        );

        $result = $provider->embeddings(['hello']);

        $this->assertSame(
            ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
            $result['usage']
        );
    }

    public function testNegativeUsageWithoutTotalDerivesFromClampedParts(): void
    {
        // Total absent: it must derive from the clamped parts (0 + 2),
        // never from the raw negative prompt count.
        $calls = [];
        $response = $this->jsonResponse(200, [
            'model' => 'gpt-4o-mini',
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']],
            'usage' => ['prompt_tokens' => -5, 'completion_tokens' => 2],
        ]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );

        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']]);

        $this->assertSame(
            ['prompt_tokens' => 0, 'completion_tokens' => 2, 'total_tokens' => 2],
            $result['usage']
        );
    }
}
