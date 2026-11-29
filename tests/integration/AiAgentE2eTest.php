<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Integration;

use Siro\Core\Ai\Agent;
use Siro\Core\Ai\OpenAiCompatibleProvider;
use Siro\Core\Ai\Tool;
use Siro\Core\Ai\ToolRegistry;
use Siro\Core\HttpResponse;
use Siro\Core\Logger;
use Siro\Core\Logger\LoggerInterface;
use Siro\Core\Tests\TestCase;
use Throwable;

/**
 * G9 fix1 — Agent tool loop end-to-end against the REAL
 * OpenAiCompatibleProvider with a fake transport (no network, no real key).
 *
 * The transport returns a realistic OpenAI tool-call payload
 * (`content: null`, `tool_calls: [{id, type: function, function: {name,
 * arguments: JSON}}]`) on the first call and a plain text answer on the
 * second. This is the regression test for the QC NO-GO: before the fix
 * the provider dropped `$options['tools']` and threw "has no message
 * content" on a tool-call-only response, so the tool never ran.
 */
final class AiAgentE2eTest extends TestCase
{
    private const FAKE_KEY = 'sk-test-fake-key-not-real';

    /** @var list<array{event: string, context: array<string, mixed>}> */
    private array $securityEvents = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->securityEvents = [];
        $events = &$this->securityEvents;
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
        Logger::setInstance(null);
        parent::tearDown();
    }

    /**
     * Queue transport: returns the canned responses in order, records
     * every call (method, URL, payload, headers).
     *
     * @param list<HttpResponse> $responses
     * @param list<array{method: string, url: string, payload: array<string, mixed>,
     *   headers: array<string, string>}> $calls
     * @return callable(string, string, array<string, mixed>, array<string, string>): HttpResponse
     */
    private function queueTransport(array $responses, array &$calls): callable
    {
        $queue = $responses;
        return static function (
            string $method,
            string $url,
            array $payload,
            array $headers
        ) use (
            &$calls,
            &$queue
        ): HttpResponse {
            $calls[] = ['method' => $method, 'url' => $url, 'payload' => $payload, 'headers' => $headers];
            $response = array_shift($queue);
            if ($response === null) {
                throw new \RuntimeException('AiAgentE2eTest: transport queue exhausted.');
            }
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

    /** @return array<string, mixed> Realistic OpenAI tool-call turn. */
    private function toolCallResponse(): array
    {
        return [
            'id' => 'chatcmpl-tool-1',
            'model' => 'gpt-4o-mini',
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_abc123',
                        'type' => 'function',
                        'function' => [
                            'name' => 'write_file',
                            'arguments' => (string) json_encode(['path' => 'x.txt', 'content' => 'hi']),
                        ],
                    ]],
                ],
                'finish_reason' => 'tool_calls',
            ]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 2, 'total_tokens' => 12],
        ];
    }

    /** @return array<string, mixed> Plain text turn. */
    private function textResponse(string $content): array
    {
        return [
            'id' => 'chatcmpl-text-1',
            'model' => 'gpt-4o-mini',
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => $content],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 5, 'completion_tokens' => 3, 'total_tokens' => 8],
        ];
    }

    /** Mutating test tool. */
    private function writeTool(): Tool
    {
        return new class implements Tool {
            public int $calls = 0;

            /** @var array<string, mixed> */
            public array $lastArgs = [];

            public function name(): string
            {
                return 'write_file';
            }

            public function description(): string
            {
                return 'Writes a file (mutating).';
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
                $this->calls++;
                $this->lastArgs = $arguments;
                return 'written';
            }

            public function isMutating(): bool
            {
                return true;
            }
        };
    }

    /** @param list<array{event: string, context: array<string, mixed>}> $events */
    private function eventsOf(string $event, ?array $events = null): array
    {
        $events ??= $this->securityEvents;
        return array_values(array_filter(
            $events,
            static fn (array $e): bool => $e['event'] === $event
        ));
    }

    public function testAgentRunsToolViaRealOpenAiProviderWithApprover(): void
    {
        $calls = [];
        $transport = $this->queueTransport([
            $this->jsonResponse(200, $this->toolCallResponse()),
            $this->jsonResponse(200, $this->textResponse('Done.')),
        ], $calls);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $transport
        );

        $tool = $this->writeTool();
        $registry = new ToolRegistry();
        $registry->register($tool);
        $agent = new Agent($provider, $registry, '', [
            'approver' => static fn (string $name, array $args): bool => $name === 'write_file',
        ]);

        $result = $agent->run([['role' => 'user', 'content' => 'Write x.txt']]);

        // The provider received the tool schemas in the request payload.
        $this->assertCount(2, $calls);
        $this->assertSame('https://api.example.com/v1/chat/completions', $calls[0]['url']);
        $tools = $calls[0]['payload']['tools'] ?? null;
        $this->assertIsArray($tools);
        $this->assertSame('write_file', $tools[0]['function']['name']);
        // The tool ran with the JSON-decoded arguments, then the loop
        // continued to the text answer.
        $this->assertSame(1, $tool->calls);
        $this->assertSame(['path' => 'x.txt', 'content' => 'hi'], $tool->lastArgs);
        $this->assertSame('Done.', $result['content']);
        $this->assertSame([], $result['blocked']);
        $this->assertSame(2, $result['rounds']);
        $this->assertCount(1, $this->eventsOf('ai.tool.executed'));
        $this->assertCount(0, $this->eventsOf('ai.tool.blocked'));
    }

    public function testAgentBlocksMutatingToolWithoutApproverViaRealProvider(): void
    {
        $calls = [];
        $transport = $this->queueTransport([
            $this->jsonResponse(200, $this->toolCallResponse()),
            $this->jsonResponse(200, $this->textResponse('I could not write the file.')),
        ], $calls);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $transport
        );

        $tool = $this->writeTool();
        $registry = new ToolRegistry();
        $registry->register($tool);
        $agent = new Agent($provider, $registry);

        $result = $agent->run([['role' => 'user', 'content' => 'Write x.txt']]);

        $this->assertSame(0, $tool->calls, 'Mutating tool handle() must never run without approval.');
        $this->assertSame(['write_file'], $result['blocked']);
        $this->assertSame('I could not write the file.', $result['content']);
        $this->assertCount(0, $this->eventsOf('ai.tool.executed'));
        $blocked = $this->eventsOf('ai.tool.blocked');
        $this->assertCount(1, $blocked);
        $this->assertSame('write_file', $blocked[0]['context']['tool']);
    }
}
