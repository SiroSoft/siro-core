<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Ai\Agent;
use Siro\Core\Ai\AnthropicProvider;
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
 * H2 — the agent tool loop must translate tool-round history per provider.
 *
 * The agent keeps its working history in the canonical OpenAI shape
 * (assistant `tool_calls` + `role: "tool"` result messages). Before each
 * provider call it must translate that history into the provider's native
 * wire shape, verified here end-to-end (real provider + fake transport
 * capturing the round-2 request payload):
 *
 * - Anthropic: assistant `tool_use` blocks + user `tool_result` blocks;
 *   never a `role: "tool"` message.
 * - Gemini: `functionCall` in a `model` message + `functionResponse`
 *   parts in a single `user`-role content (Content.role is only
 *   "user"/"model"; the legacy `role: "function"` must never be sent, and
 *   parallel calls return ALL `functionResponse` parts in ONE content in
 *   matching order). The result is never plain user text.
 * - Anthropic: assistant `tool_use` blocks + user `tool_result` blocks;
 *   never a `role: "tool"` message, and all `tool_result` blocks of one
 *   round merge into ONE `user` message so roles strictly alternate.
 * - OpenAI: the OpenAI wire shape from the #114 fix is unchanged.
 *
 * These tests FAIL on the base commit (role:"tool" sent to Anthropic,
 * plain-text user result sent to Gemini) and PASS after the fix.
 */
final class AiAgentProviderTranslationTest extends TestCase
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
     * Fake transport returning queued JSON responses, recording every
     * request payload. Repeats the last response when the queue empties.
     *
     * @param list<array{method: string, url: string, payload: array<string, mixed>,
     *   headers: array<string, string>}> $calls
     * @param list<array<string, mixed>> $responses
     * @return callable(string, string, array<string, mixed>, array<string, string>): HttpResponse
     */
    private function fakeTransport(array &$calls, array $responses): callable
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

    /** Read-only test tool. */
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

    // --- Anthropic ------------------------------------------------------

    public function testAnthropicRoundTwoUsesToolUseAndToolResultBlocks(): void
    {
        $calls = [];
        $provider = new AnthropicProvider(
            'https://api.anthropic.com',
            self::FAKE_KEY,
            'claude-sonnet-4-5',
            30,
            $this->fakeTransport($calls, [
                [
                    'model' => 'claude-sonnet-4-5',
                    'content' => [[
                        'type' => 'tool_use',
                        'id' => 'toolu_1',
                        'name' => 'read_time',
                        'input' => ['zone' => 'UTC'],
                    ]],
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 12, 'output_tokens' => 4],
                ],
                [
                    'model' => 'claude-sonnet-4-5',
                    'content' => [['type' => 'text', 'text' => 'It is 12:00.']],
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 20, 'output_tokens' => 6],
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
        // No role:"tool" message may ever reach Anthropic.
        foreach ($messages as $message) {
            $this->assertNotSame('tool', $message['role']);
        }
        // Assistant message: text block (empty here, so none) + tool_use block.
        $assistant = $messages[1];
        $this->assertSame('assistant', $assistant['role']);
        $this->assertIsArray($assistant['content']);
        $toolUse = null;
        foreach ($assistant['content'] as $block) {
            if (($block['type'] ?? '') === 'tool_use') {
                $toolUse = $block;
            }
        }
        $this->assertNotNull($toolUse, 'Round-2 assistant message must carry a tool_use block.');
        $this->assertSame('toolu_1', $toolUse['id']);
        $this->assertSame('read_time', $toolUse['name']);
        $this->assertSame(['zone' => 'UTC'], $toolUse['input']);
        // Tool result: a user message carrying a tool_result block.
        $toolResult = $messages[2];
        $this->assertSame('user', $toolResult['role']);
        $this->assertIsArray($toolResult['content']);
        $resultBlock = null;
        foreach ($toolResult['content'] as $block) {
            if (($block['type'] ?? '') === 'tool_result') {
                $resultBlock = $block;
            }
        }
        $this->assertNotNull($resultBlock, 'Round-2 must carry a tool_result block.');
        $this->assertSame('toolu_1', $resultBlock['tool_use_id']);
        $this->assertSame('12:00', $resultBlock['content']);
        // The agent's returned history stays canonical (OpenAI-shaped).
        $returnedTool = array_values(array_filter(
            $result['messages'],
            static fn (array $m): bool => ($m['role'] ?? '') === 'tool'
        ));
        $this->assertCount(1, $returnedTool);
        $this->assertSame('toolu_1', $returnedTool[0]['tool_call_id']);
    }

    public function testAnthropicEmptyArgumentsEncodeAsObject(): void
    {
        $calls = [];
        $provider = new AnthropicProvider(
            'https://api.anthropic.com',
            self::FAKE_KEY,
            'claude-sonnet-4-5',
            30,
            $this->fakeTransport($calls, [
                [
                    'model' => 'claude-sonnet-4-5',
                    'content' => [[
                        'type' => 'tool_use',
                        'id' => 'toolu_2',
                        'name' => 'read_time',
                        'input' => [],
                    ]],
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 12, 'output_tokens' => 4],
                ],
                [
                    'model' => 'claude-sonnet-4-5',
                    'content' => [['type' => 'text', 'text' => 'It is 12:00.']],
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 20, 'output_tokens' => 6],
                ],
            ])
        );
        $agent = new Agent($provider, $this->registryWith($this->readTool()));

        $agent->run([['role' => 'user', 'content' => 'What time is it?']]);

        // `input` is an object on the wire, never a JSON array.
        $wire = (string) json_encode($calls[1]['payload']);
        $this->assertStringContainsString('"input":{}', $wire);
    }

    /**
     * H2/N2: two tool calls in one round must NOT produce two consecutive
     * `user` messages — Anthropic requires strict user/assistant
     * alternation (400 otherwise). All `tool_result` blocks of the round
     * merge into ONE `user` message, in call order.
     */
    public function testAnthropicTwoToolCallsMergeIntoOneUserMessage(): void
    {
        $calls = [];
        $provider = new AnthropicProvider(
            'https://api.anthropic.com',
            self::FAKE_KEY,
            'claude-sonnet-4-5',
            30,
            $this->fakeTransport($calls, [
                [
                    'model' => 'claude-sonnet-4-5',
                    'content' => [
                        ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'read_time', 'input' => ['zone' => 'UTC']],
                        ['type' => 'tool_use', 'id' => 'toolu_2', 'name' => 'read_date', 'input' => []],
                    ],
                    'stop_reason' => 'tool_use',
                    'usage' => ['input_tokens' => 12, 'output_tokens' => 4],
                ],
                [
                    'model' => 'claude-sonnet-4-5',
                    'content' => [['type' => 'text', 'text' => 'It is 12:00 on 2026-11-30.']],
                    'stop_reason' => 'end_turn',
                    'usage' => ['input_tokens' => 20, 'output_tokens' => 6],
                ],
            ])
        );
        $agent = new Agent($provider, $this->registryWith($this->readTool(), $this->readDateTool()));

        $result = $agent->run([['role' => 'user', 'content' => 'What time and date is it?']]);

        $this->assertSame('It is 12:00 on 2026-11-30.', $result['content']);
        $this->assertSame(2, $result['rounds']);
        $this->assertCount(2, $calls);

        /** @var list<array<string, mixed>> $messages */
        $messages = $calls[1]['payload']['messages'];
        // Strict alternation: exactly [user, assistant, user].
        $this->assertSame(['user', 'assistant', 'user'], array_column($messages, 'role'));
        // The single merged user message carries both tool_result blocks, in order.
        $merged = $messages[2];
        $this->assertIsArray($merged['content']);
        $this->assertCount(2, $merged['content']);
        $this->assertSame('tool_result', $merged['content'][0]['type']);
        $this->assertSame('toolu_1', $merged['content'][0]['tool_use_id']);
        $this->assertSame('12:00', $merged['content'][0]['content']);
        $this->assertSame('tool_result', $merged['content'][1]['type']);
        $this->assertSame('toolu_2', $merged['content'][1]['tool_use_id']);
        $this->assertSame('2026-11-30', $merged['content'][1]['content']);
    }

    // --- Gemini ---------------------------------------------------------

    public function testGeminiRoundTwoUsesFunctionCallAndFunctionResponse(): void
    {
        $calls = [];
        $provider = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::FAKE_KEY,
            'gemini-2.5-flash',
            30,
            $this->fakeTransport($calls, [
                [
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'functionCall' => ['name' => 'read_time', 'args' => ['zone' => 'UTC']],
                            ]],
                            'role' => 'model',
                        ],
                        'finishReason' => 'STOP',
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 8, 'candidatesTokenCount' => 4, 'totalTokenCount' => 12],
                ],
                [
                    'candidates' => [[
                        'content' => [
                            'parts' => [['text' => 'It is 12:00.']],
                            'role' => 'model',
                        ],
                        'finishReason' => 'STOP',
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 14, 'candidatesTokenCount' => 5, 'totalTokenCount' => 19],
                ],
            ])
        );
        $agent = new Agent($provider, $this->registryWith($this->readTool()));

        $result = $agent->run([['role' => 'user', 'content' => 'What time is it?']]);

        $this->assertSame('It is 12:00.', $result['content']);
        $this->assertSame(2, $result['rounds']);
        $this->assertCount(2, $calls);

        /** @var list<array<string, mixed>> $contents */
        $contents = $calls[1]['payload']['contents'];
        // Model message: the functionCall must survive into round 2.
        $model = $contents[1];
        $this->assertSame('model', $model['role']);
        $functionCall = null;
        foreach ($model['parts'] as $part) {
            if (isset($part['functionCall'])) {
                $functionCall = $part['functionCall'];
            }
        }
        $this->assertNotNull($functionCall, 'Round-2 model message must carry the functionCall part.');
        $this->assertSame('read_time', $functionCall['name']);
        $this->assertSame(['zone' => 'UTC'], $functionCall['args']);
        // Tool result: a user-role message carrying a functionResponse part
        // (Content.role is only "user"/"model"; the legacy "function" role
        // must never be sent).
        $function = $contents[2];
        $this->assertSame('user', $function['role']);
        $functionResponse = null;
        foreach ($function['parts'] as $part) {
            if (isset($part['functionResponse'])) {
                $functionResponse = $part['functionResponse'];
            }
        }
        $this->assertNotNull($functionResponse, 'Round-2 must carry a functionResponse part.');
        $this->assertSame('read_time', $functionResponse['name']);
        $this->assertSame('12:00', $functionResponse['response']['content']);
        // The tool result must NOT also appear as plain user text.
        foreach ($contents as $content) {
            if ($content['role'] !== 'user') {
                continue;
            }
            foreach ($content['parts'] as $part) {
                $this->assertNotSame('12:00', $part['text'] ?? null);
            }
        }
    }

    public function testGeminiEmptyArgumentsEncodeAsObject(): void
    {
        $calls = [];
        $provider = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::FAKE_KEY,
            'gemini-2.5-flash',
            30,
            $this->fakeTransport($calls, [
                [
                    'candidates' => [[
                        'content' => [
                            'parts' => [[
                                'functionCall' => ['name' => 'read_time', 'args' => []],
                            ]],
                            'role' => 'model',
                        ],
                        'finishReason' => 'STOP',
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 8, 'candidatesTokenCount' => 4, 'totalTokenCount' => 12],
                ],
                [
                    'candidates' => [[
                        'content' => [
                            'parts' => [['text' => 'It is 12:00.']],
                            'role' => 'model',
                        ],
                        'finishReason' => 'STOP',
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 14, 'candidatesTokenCount' => 5, 'totalTokenCount' => 19],
                ],
            ])
        );
        $agent = new Agent($provider, $this->registryWith($this->readTool()));

        $agent->run([['role' => 'user', 'content' => 'What time is it?']]);

        // `args` is an object on the wire, never a JSON array.
        $wire = (string) json_encode($calls[1]['payload']);
        $this->assertStringContainsString('"args":{}', $wire);
    }

    /**
     * H2/N3: two tool calls in one round must return ALL `functionResponse`
     * parts in ONE `user`-role content, in matching order — never one
     * `role: "function"` content per call (legacy role + broken
     * user/model alternation).
     */
    public function testGeminiTwoToolCallsMergeIntoOneUserContent(): void
    {
        $calls = [];
        $provider = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::FAKE_KEY,
            'gemini-2.5-flash',
            30,
            $this->fakeTransport($calls, [
                [
                    'candidates' => [[
                        'content' => [
                            'parts' => [
                                ['functionCall' => ['name' => 'read_time', 'args' => ['zone' => 'UTC']]],
                                ['functionCall' => ['name' => 'read_date', 'args' => []]],
                            ],
                            'role' => 'model',
                        ],
                        'finishReason' => 'STOP',
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 8, 'candidatesTokenCount' => 4, 'totalTokenCount' => 12],
                ],
                [
                    'candidates' => [[
                        'content' => [
                            'parts' => [['text' => 'It is 12:00 on 2026-11-30.']],
                            'role' => 'model',
                        ],
                        'finishReason' => 'STOP',
                    ]],
                    'usageMetadata' => ['promptTokenCount' => 14, 'candidatesTokenCount' => 5, 'totalTokenCount' => 19],
                ],
            ])
        );
        $agent = new Agent($provider, $this->registryWith($this->readTool(), $this->readDateTool()));

        $result = $agent->run([['role' => 'user', 'content' => 'What time and date is it?']]);

        $this->assertSame('It is 12:00 on 2026-11-30.', $result['content']);
        $this->assertSame(2, $result['rounds']);
        $this->assertCount(2, $calls);

        /** @var list<array<string, mixed>> $contents */
        $contents = $calls[1]['payload']['contents'];
        // Strict user/model alternation: exactly [user, model, user].
        $this->assertSame(['user', 'model', 'user'], array_column($contents, 'role'));
        // The single merged user content carries both functionResponse parts, in order.
        $merged = $contents[2];
        $this->assertCount(2, $merged['parts']);
        $this->assertSame('read_time', $merged['parts'][0]['functionResponse']['name']);
        $this->assertSame('12:00', $merged['parts'][0]['functionResponse']['response']['content']);
        $this->assertSame('read_date', $merged['parts'][1]['functionResponse']['name']);
        $this->assertSame('2026-11-30', $merged['parts'][1]['functionResponse']['response']['content']);
    }

    // --- OpenAI (must stay exactly as-is) -------------------------------

    public function testOpenAiRoundTwoKeepsWireShape(): void
    {
        $calls = [];
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, [
                [
                    'model' => 'gpt-4o-mini',
                    'choices' => [[
                        'message' => [
                            'role' => 'assistant',
                            'content' => null,
                            'tool_calls' => [[
                                'id' => 'call_1',
                                'type' => 'function',
                                'function' => ['name' => 'read_time', 'arguments' => '{"zone":"UTC"}'],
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
        $this->assertSame('call_1', $wire['id']);
        $this->assertSame('function', $wire['type']);
        $this->assertSame('read_time', $wire['function']['name']);
        $this->assertSame('{"zone":"UTC"}', $wire['function']['arguments']);
        $toolMessage = $messages[2];
        $this->assertSame('tool', $toolMessage['role']);
        $this->assertSame('call_1', $toolMessage['tool_call_id']);
        $this->assertSame('12:00', $toolMessage['content']);
    }
}
