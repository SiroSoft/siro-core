<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Ai\AiException;
use Siro\Core\Ai\AnthropicProvider;
use Siro\Core\Ai\GeminiProvider;
use Siro\Core\Ai\OpenAiCompatibleProvider;
use Siro\Core\Ai\ProviderFactory;
use Siro\Core\Commands\AiTestConnectionCommand;
use Siro\Core\Config;
use Siro\Core\Encrypter;
use Siro\Core\Http;
use Siro\Core\HttpResponse;
use Siro\Core\Tests\TestCase;

/**
 * G9 A1 — provider abstraction.
 *
 * Providers are tested through an injected fake transport (no network,
 * no real API keys). The fake records every call (method, URL, payload,
 * headers) and returns canned HttpResponse objects.
 */
final class AiProviderTest extends TestCase
{
    private const FAKE_KEY = 'sk-test-fake-key-not-real';

    protected function setUp(): void
    {
        parent::setUp();
        Config::reset();
        AiTestConnectionCommand::$providerFactory = null;
    }

    protected function tearDown(): void
    {
        AiTestConnectionCommand::$providerFactory = null;
        Config::reset();
        parent::tearDown();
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

    // --- OpenAI-compatible: chat ---

    public function testOpenAiChatRequestShapeAndResponseParse(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'id' => 'chatcmpl-1',
            'model' => 'gpt-4o-mini',
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => 'Hello there.'],
                'finish_reason' => 'stop',
            ]],
            'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 3, 'total_tokens' => 13],
        ]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );

        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']]);

        $this->assertCount(1, $calls);
        $this->assertSame('POST', $calls[0]['method']);
        $this->assertSame('https://api.example.com/v1/chat/completions', $calls[0]['url']);
        $this->assertSame('gpt-4o-mini', $calls[0]['payload']['model']);
        $this->assertSame([['role' => 'user', 'content' => 'Hi']], $calls[0]['payload']['messages']);
        $this->assertSame('Bearer ' . self::FAKE_KEY, $calls[0]['headers']['Authorization']);
        $this->assertSame('Hello there.', $result['content']);
        $this->assertSame('gpt-4o-mini', $result['model']);
        $this->assertSame('stop', $result['finish_reason']);
        $this->assertSame(['prompt_tokens' => 10, 'completion_tokens' => 3, 'total_tokens' => 13], $result['usage']);
    }

    public function testOpenAiChatPassesOptionsThrough(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'model' => 'gpt-4o-mini',
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']],
            'usage' => [],
        ]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );

        $provider->chat([['role' => 'user', 'content' => 'Hi']], ['temperature' => 0.2, 'max_tokens' => 50]);

        $this->assertSame(0.2, $calls[0]['payload']['temperature']);
        $this->assertSame(50, $calls[0]['payload']['max_tokens']);
    }

    public function testOpenAiChatErrorResponseThrowsClearException(): void
    {
        $calls = [];
        $response = $this->jsonResponse(401, ['error' => [
            'message' => 'Incorrect API key provided.',
            'type' => 'invalid_request_error',
        ]]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );

        try {
            $provider->chat([['role' => 'user', 'content' => 'Hi']]);
            $this->fail('Expected AiException was not thrown.');
        } catch (AiException $e) {
            $this->assertStringContainsString('401', $e->getMessage());
            $this->assertStringContainsString('Incorrect API key provided.', $e->getMessage());
            $this->assertStringNotContainsString(self::FAKE_KEY, $e->getMessage());
        }
    }

    public function testOpenAiChatNonJsonErrorBodyStillReportsHttpStatus(): void
    {
        $calls = [];
        $response = new HttpResponse(
            500,
            '<html><body>Internal Server Error</body></html>',
            "HTTP/1.1 500 Internal Server Error\r\nContent-Type: text/html\r\n\r\n"
        );
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );

        try {
            $provider->chat([['role' => 'user', 'content' => 'Hi']]);
            $this->fail('Expected AiException was not thrown.');
        } catch (AiException $e) {
            $this->assertStringContainsString('500', $e->getMessage());
            $this->assertStringContainsString('not valid JSON', $e->getMessage());
        }
    }

    public function testOpenAiChatMalformedResponseThrows(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, ['model' => 'gpt-4o-mini', 'choices' => []]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/no choices/');
        $provider->chat([['role' => 'user', 'content' => 'Hi']]);
    }

    public function testOpenAiChatEmptyMessagesThrows(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, []);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/at least one message/');
        try {
            $provider->chat([]);
        } finally {
            $this->assertSame([], $calls);
        }
    }

    public function testOpenAiEmptyApiKeyThrowsBeforeAnyCall(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, []);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            '',
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/API key is not configured/');
        try {
            $provider->chat([['role' => 'user', 'content' => 'Hi']]);
        } finally {
            $this->assertSame([], $calls);
        }
    }

    // --- OpenAI-compatible: embeddings + test-connection ---

    public function testOpenAiEmbeddingsRequestShapeAndParse(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'model' => 'text-embedding-3-small',
            'data' => [['embedding' => [0.1, 0.2]], ['embedding' => [0.3, 0.4]]],
            'usage' => ['prompt_tokens' => 5, 'total_tokens' => 5],
        ]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'text-embedding-3-small',
            30,
            $this->fakeTransport($calls, $response)
        );

        $result = $provider->embeddings(['hello', 'world']);

        $this->assertSame('https://api.example.com/v1/embeddings', $calls[0]['url']);
        $this->assertSame(['hello', 'world'], $calls[0]['payload']['input']);
        $this->assertSame([[0.1, 0.2], [0.3, 0.4]], $result['embeddings']);
        $this->assertSame('text-embedding-3-small', $result['model']);
    }

    public function testOpenAiTestConnectionSuccess(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, ['data' => [['id' => 'gpt-4o-mini']]]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->assertTrue($provider->testConnection());
        $this->assertSame('GET', $calls[0]['method']);
        $this->assertSame('https://api.example.com/v1/models', $calls[0]['url']);
        $this->assertNull($provider->lastError());
    }

    public function testOpenAiTestConnectionFailureReturnsFalseWithReason(): void
    {
        $calls = [];
        $response = $this->jsonResponse(401, ['error' => ['message' => 'Incorrect API key provided.']]);
        $provider = new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->assertFalse($provider->testConnection());
        $this->assertNotNull($provider->lastError());
        $this->assertStringContainsString('Incorrect API key', (string) $provider->lastError());
    }

    public function testProviderSsrfProtectionStaysOnForPrivateIpBaseUrl(): void
    {
        // Real Http path (no fake transport): a loopback base URL must be
        // blocked by Http's SSRF guard, never fetched.
        $provider = new OpenAiCompatibleProvider(
            'http://127.0.0.1:9/v1',
            self::FAKE_KEY,
            'gpt-4o-mini'
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        $provider->chat([['role' => 'user', 'content' => 'Hi']]);
    }

    public function testRealHttpPathRestoresGlobalTimeout(): void
    {
        // Http::timeout() is a setter-only global with no getter; read it
        // back via reflection to prove request() restores the default
        // (30s) after a provider call, even when the call throws.
        $property = new \ReflectionProperty(Http::class, 'timeout');
        $property->setAccessible(true);
        Http::timeout(30);
        $provider = new OpenAiCompatibleProvider(
            'http://127.0.0.1:9/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            10
        );

        try {
            $provider->chat([['role' => 'user', 'content' => 'Hi']]);
            $this->fail('Expected RuntimeException was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('SSRF blocked', $e->getMessage());
        } finally {
            $this->assertSame(30, $property->getValue());
            Http::timeout(30);
        }
    }

    // --- Anthropic ---

    public function testAnthropicChatRequestShapeAndParse(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'model' => 'claude-sonnet-4-5',
            'content' => [['type' => 'text', 'text' => 'Hello from Claude.']],
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 12, 'output_tokens' => 4],
        ]);
        $provider = new AnthropicProvider(
            'https://api.anthropic.com',
            self::FAKE_KEY,
            'claude-sonnet-4-5',
            30,
            $this->fakeTransport($calls, $response)
        );

        $result = $provider->chat([
            ['role' => 'system', 'content' => 'Be brief.'],
            ['role' => 'user', 'content' => 'Hi'],
        ]);

        $this->assertSame('https://api.anthropic.com/v1/messages', $calls[0]['url']);
        $this->assertSame(self::FAKE_KEY, $calls[0]['headers']['x-api-key']);
        $this->assertSame('2023-06-01', $calls[0]['headers']['anthropic-version']);
        $this->assertSame('Be brief.', $calls[0]['payload']['system']);
        $this->assertSame([['role' => 'user', 'content' => 'Hi']], $calls[0]['payload']['messages']);
        $this->assertSame(1024, $calls[0]['payload']['max_tokens']);
        $this->assertSame('Hello from Claude.', $result['content']);
        $this->assertSame(['prompt_tokens' => 12, 'completion_tokens' => 4, 'total_tokens' => 16], $result['usage']);
        $this->assertSame('end_turn', $result['finish_reason']);
    }

    public function testAnthropicEmbeddingsThrowsClearException(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, []);
        $provider = new AnthropicProvider(
            'https://api.anthropic.com',
            self::FAKE_KEY,
            'claude-sonnet-4-5',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/no embeddings API/');
        try {
            $provider->embeddings(['hello']);
        } finally {
            $this->assertSame([], $calls);
        }
    }

    public function testAnthropicErrorResponseThrows(): void
    {
        $calls = [];
        $response = $this->jsonResponse(400, ['error' => [
            'type' => 'invalid_request_error',
            'message' => 'messages: at least one message is required',
        ]]);
        $provider = new AnthropicProvider(
            'https://api.anthropic.com',
            self::FAKE_KEY,
            'claude-sonnet-4-5',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/at least one message is required/');
        $provider->chat([['role' => 'user', 'content' => 'Hi']]);
    }

    // --- Gemini ---

    public function testGeminiChatRequestShapeAndParse(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'candidates' => [[
                'content' => ['parts' => [['text' => 'Hello from Gemini.']], 'role' => 'model'],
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

        $result = $provider->chat([
            ['role' => 'system', 'content' => 'Be brief.'],
            ['role' => 'user', 'content' => 'Hi'],
            ['role' => 'assistant', 'content' => 'Hello!'],
            ['role' => 'user', 'content' => 'Again'],
        ]);

        $this->assertSame(
            'https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent',
            $calls[0]['url']
        );
        $this->assertSame(self::FAKE_KEY, $calls[0]['headers']['x-goog-api-key']);
        $this->assertStringNotContainsString(self::FAKE_KEY, $calls[0]['url']);
        $this->assertSame(['parts' => [['text' => 'Be brief.']]], $calls[0]['payload']['systemInstruction']);
        $this->assertSame('model', $calls[0]['payload']['contents'][1]['role']);
        $this->assertSame('Hello from Gemini.', $result['content']);
        $this->assertSame(['prompt_tokens' => 8, 'completion_tokens' => 4, 'total_tokens' => 12], $result['usage']);
        $this->assertSame('STOP', $result['finish_reason']);
    }

    public function testGeminiEmbeddingsRequestShapeAndParse(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'embeddings' => [['values' => [0.5, 0.6]], ['values' => [0.7, 0.8]]],
        ]);
        $provider = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::FAKE_KEY,
            'gemini-2.5-flash',
            30,
            $this->fakeTransport($calls, $response)
        );

        $result = $provider->embeddings(['hello', 'world']);

        $this->assertStringEndsWith(':batchEmbedContents', $calls[0]['url']);
        $this->assertCount(2, $calls[0]['payload']['requests']);
        $this->assertSame('models/gemini-2.5-flash', $calls[0]['payload']['requests'][0]['model']);
        $this->assertSame([[0.5, 0.6], [0.7, 0.8]], $result['embeddings']);
    }

    public function testGeminiTestConnectionFailureReturnsFalse(): void
    {
        $calls = [];
        $response = $this->jsonResponse(400, ['error' => [
            'message' => 'API key not valid. Please pass a valid API key.',
        ]]);
        $provider = new GeminiProvider(
            'https://generativelanguage.googleapis.com',
            self::FAKE_KEY,
            'gemini-2.5-flash',
            30,
            $this->fakeTransport($calls, $response)
        );

        $this->assertFalse($provider->testConnection());
        $this->assertStringContainsString('API key not valid', (string) $provider->lastError());
    }

    // --- Factory + encrypted keys ---

    public function testFactoryBuildsOpenAiProviderFromConfig(): void
    {
        $calls = [];
        Config::set('ai', [
            'default' => 'openai',
            'providers' => [
                'openai' => [
                    'driver' => 'openai',
                    'base_url' => 'https://api.example.com/v1',
                    'key' => self::FAKE_KEY,
                    'model' => 'gpt-4o-mini',
                ],
            ],
        ]);
        $response = $this->jsonResponse(200, ['data' => [['id' => 'gpt-4o-mini']]]);

        $provider = ProviderFactory::fromConfig(null, $this->fakeTransport($calls, $response));

        $this->assertInstanceOf(OpenAiCompatibleProvider::class, $provider);
        $this->assertSame('openai', $provider->name());
        $this->assertTrue($provider->testConnection());
    }

    public function testFactoryDecryptsEncPrefixedKey(): void
    {
        $calls = [];
        $encrypted = 'enc:' . Encrypter::encrypt(self::FAKE_KEY);
        Config::set('ai', [
            'default' => 'openai',
            'providers' => [
                'openai' => [
                    'driver' => 'openai',
                    'base_url' => 'https://api.example.com/v1',
                    'key' => $encrypted,
                    'model' => 'gpt-4o-mini',
                ],
            ],
        ]);
        $response = $this->jsonResponse(200, [
            'model' => 'gpt-4o-mini',
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'ok'], 'finish_reason' => 'stop']],
            'usage' => [],
        ]);

        $provider = ProviderFactory::fromConfig(null, $this->fakeTransport($calls, $response));
        $provider->chat([['role' => 'user', 'content' => 'Hi']]);

        // The decrypted (real) key reaches the provider; the stored
        // ciphertext never does.
        $this->assertSame('Bearer ' . self::FAKE_KEY, $calls[0]['headers']['Authorization']);
        $this->assertStringNotContainsString($encrypted, (string) json_encode($calls[0]['headers']));
    }

    public function testFactoryMissingKeyThrows(): void
    {
        Config::set('ai', [
            'default' => 'openai',
            'providers' => [
                'openai' => [
                    'driver' => 'openai',
                    'base_url' => 'https://api.example.com/v1',
                    'key' => '',
                    'model' => 'gpt-4o-mini',
                ],
            ],
        ]);

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/no API key/');
        ProviderFactory::fromConfig();
    }

    public function testFactoryUnknownDriverThrows(): void
    {
        Config::set('ai', [
            'default' => 'weird',
            'providers' => [
                'weird' => [
                    'driver' => 'weird',
                    'base_url' => 'https://example.com',
                    'key' => self::FAKE_KEY,
                    'model' => 'm',
                ],
            ],
        ]);

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/Unknown AI provider driver/');
        ProviderFactory::fromConfig();
    }

    public function testEncrypterRoundTripForProviderKey(): void
    {
        $encrypted = Encrypter::encrypt(self::FAKE_KEY);
        $this->assertNotSame(self::FAKE_KEY, $encrypted);
        $this->assertSame(self::FAKE_KEY, Encrypter::decrypt($encrypted));
    }

    // --- ai:test-connection command ---

    public function testTestConnectionCommandSuccessPath(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, ['data' => [['id' => 'gpt-4o-mini']]]);
        $factory = static function (string $name) use (&$calls, $response): OpenAiCompatibleProvider {
            $transport = static function (
                string $m,
                string $u,
                array $p,
                array $h
            ) use (
                &$calls,
                $response
): HttpResponse {
                $calls[] = ['method' => $m, 'url' => $u, 'payload' => $p, 'headers' => $h];
                return $response;
            };
            return new OpenAiCompatibleProvider(
                'https://api.example.com/v1',
                self::FAKE_KEY,
                'gpt-4o-mini',
                30,
                $transport
            );
        };

        AiTestConnectionCommand::$providerFactory = $factory;
        $command = new AiTestConnectionCommand(sys_get_temp_dir());
        ob_start();
        $exit = $command->run([]);
        $output = (string) ob_get_clean();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Connected', $output);
        $this->assertStringNotContainsString(self::FAKE_KEY, $output);
        $this->assertCount(1, $calls);
    }

    public function testTestConnectionCommandFailurePath(): void
    {
        $response = $this->jsonResponse(401, ['error' => ['message' => 'Incorrect API key provided.']]);
        AiTestConnectionCommand::$providerFactory = static fn (string $name): OpenAiCompatibleProvider
            => new OpenAiCompatibleProvider(
                'https://api.example.com/v1',
                self::FAKE_KEY,
                'gpt-4o-mini',
                30,
                static fn (): HttpResponse => $response
            );

        $command = new AiTestConnectionCommand(sys_get_temp_dir());
        ob_start();
        $exit = $command->run([]);
        $output = (string) ob_get_clean();

        $this->assertSame(1, $exit);
        $this->assertStringContainsString('failed', $output);
        $this->assertStringContainsString('Incorrect API key', $output);
        $this->assertStringNotContainsString(self::FAKE_KEY, $output);
    }

    public function testTestConnectionCommandMissingKeyConfig(): void
    {
        // Real config file on disk with no key: the command loads it from
        // <basePath>/config and must fail with exit 1, not crash.
        $projectDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_ai_test_' . uniqid();
        mkdir($projectDir . DIRECTORY_SEPARATOR . 'config', 0777, true);
        file_put_contents(
            $projectDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'ai.php',
            "<?php\nreturn ['default' => 'openai', 'providers' => ['openai' => "
            . "['driver' => 'openai', 'base_url' => 'https://api.example.com/v1', "
            . "'key' => '', 'model' => 'gpt-4o-mini']]];\n",
        );

        try {
            $command = new AiTestConnectionCommand($projectDir);
            ob_start();
            $exit = $command->run([]);
            $output = (string) ob_get_clean();

            $this->assertSame(1, $exit);
            $this->assertStringContainsString('no api key', strtolower($output));
            $this->assertStringNotContainsString(self::FAKE_KEY, $output);
        } finally {
            unlink($projectDir . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'ai.php');
            rmdir($projectDir . DIRECTORY_SEPARATOR . 'config');
            rmdir($projectDir);
        }
    }
}
