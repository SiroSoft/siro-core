<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Ai\AiException;
use Siro\Core\Ai\AnthropicProvider;
use Siro\Core\Ai\GeminiProvider;
use Siro\Core\Ai\OpenAiCompatibleProvider;
use Siro\Core\HttpResponse;
use Siro\Core\Tests\TestCase;

/**
 * G9 fix1 — provider tool-call round trips (CONTRACT.md amendment).
 *
 * Each provider must send `$options['tools']` in native wire form and map
 * the native tool-call response back to the normalized `tool_calls` shape
 * `[{id, name, arguments}]`. A tool-call-only response (no text) must not
 * throw. Tested through injected fake transports (no network, no real key).
 */
final class AiProviderToolCallsTest extends TestCase
{
    private const FAKE_KEY = 'sk-test-fake-key-not-real';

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

    /** @return list<array<string, mixed>> One OpenAI function-tool shape. */
    private function readTimeTool(): array
    {
        return [[
            'type' => 'function',
            'function' => [
                'name' => 'read_time',
                'description' => 'Returns the current time.',
                'parameters' => ['type' => 'object', 'properties' => []],
            ],
        ]];
    }

    public function testOpenAiChatSendsToolsAndParsesToolCalls(): void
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
                        'function' => ['name' => 'read_time', 'arguments' => '{"zone":"UTC"}'],
                    ]],
                ],
                'finish_reason' => 'tool_calls',
            ]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2, 'total_tokens' => 12],
        ]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );
        $tools = $this->readTimeTool();

        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']], ['tools' => $tools]);

        $this->assertSame($tools, $calls[0]['payload']['tools']);
        // content: null is tolerated when tool_calls are present.
        $this->assertSame('', $result['content']);
        $this->assertSame(
            [['id' => 'call_1', 'name' => 'read_time', 'arguments' => ['zone' => 'UTC']]],
            $result['tool_calls']
        );
    }

    public function testOpenAiChatMalformedToolCallArgumentsThrows(): void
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
                        'function' => ['name' => 'read_time', 'arguments' => '{oops'],
                    ]],
                ],
                'finish_reason' => 'tool_calls',
            ]],
            'usage' => [],
        ]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/not valid JSON/');
        $provider->chat([['role' => 'user', 'content' => 'Hi']]);
    }

    public function testAnthropicChatSendsToolsAndParsesToolUseOnly(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'model' => 'claude-sonnet-4-5',
            'content' => [[
                'type' => 'tool_use',
                'id' => 'toolu_1',
                'name' => 'read_time',
                'input' => ['zone' => 'UTC'],
            ]],
            'stop_reason' => 'tool_use',
            'usage' => ['input_tokens' => 12, 'output_tokens' => 4],
        ]);
        $provider = new AnthropicProvider(
            'https://api.anthropic.com',
            self::FAKE_KEY,
            'claude-sonnet-4-5',
            30,
            $this->fakeTransport($calls, $response)
        );
        $tools = $this->readTimeTool();

        // No text blocks at all: must not throw "has no text content".
        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']], ['tools' => $tools]);

        $this->assertSame(
            [[
                'name' => 'read_time',
                'description' => 'Returns the current time.',
                'input_schema' => ['type' => 'object', 'properties' => []],
            ]],
            $calls[0]['payload']['tools']
        );
        $this->assertSame('', $result['content']);
        $this->assertSame(
            [['id' => 'toolu_1', 'name' => 'read_time', 'arguments' => ['zone' => 'UTC']]],
            $result['tool_calls']
        );
    }

    public function testGeminiChatSendsToolsAndParsesFunctionCallOnly(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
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
        ]);
        $provider = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::FAKE_KEY,
            'gemini-2.5-flash',
            30,
            $this->fakeTransport($calls, $response)
        );
        $tools = $this->readTimeTool();

        // No text parts at all: must not throw "has no text content".
        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']], ['tools' => $tools]);

        $this->assertSame(
            [[
                'functionDeclarations' => [[
                    'name' => 'read_time',
                    'description' => 'Returns the current time.',
                    'parameters' => ['type' => 'object', 'properties' => []],
                ]],
            ]],
            $calls[0]['payload']['tools']
        );
        $this->assertSame('', $result['content']);
        // Post-v1.6.1 (R3B-N12): Gemini carries no per-call id, so the
        // provider generates a unique one — the id is no longer the
        // tool name (two calls to the same tool in one round used to
        // collide on it).
        $this->assertCount(1, $result['tool_calls']);
        $this->assertNotSame('', $result['tool_calls'][0]['id']);
        $this->assertNotSame('read_time', $result['tool_calls'][0]['id']);
        $this->assertSame('read_time', $result['tool_calls'][0]['name']);
        $this->assertSame(['zone' => 'UTC'], $result['tool_calls'][0]['arguments']);
    }
}
