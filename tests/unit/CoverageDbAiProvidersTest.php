<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Ai\AiException;
use Siro\Core\Ai\AnthropicProvider;
use Siro\Core\Ai\Embeddings;
use Siro\Core\Ai\GeminiProvider;
use Siro\Core\Ai\LlmProvider;
use Siro\Core\Ai\OpenAiCompatibleProvider;
use Siro\Core\Ai\OpenAiFileSearchStore;
use Siro\Core\Ai\ProviderFactory;
use Siro\Core\Ai\SimilaritySearch;
use Siro\Core\Ai\ToolRegistry;
use Siro\Core\Config;
use Siro\Core\Env;
use Siro\Core\HttpResponse;
use Siro\Core\Tests\TestCase;

/**
 * Coverage for Ai/ProviderFactory.php, Ai/AbstractProvider.php,
 * Ai/OpenAiCompatibleProvider.php, Ai/AnthropicProvider.php,
 * Ai/GeminiProvider.php, Ai/Embeddings.php, Ai/SimilaritySearch.php and
 * Ai/OpenAiFileSearchStore.php.
 *
 * @covers \Siro\Core\Ai\ProviderFactory
 * @covers \Siro\Core\Ai\AbstractProvider
 * @covers \Siro\Core\Ai\OpenAiCompatibleProvider
 * @covers \Siro\Core\Ai\AnthropicProvider
 * @covers \Siro\Core\Ai\GeminiProvider
 * @covers \Siro\Core\Ai\Embeddings
 * @covers \Siro\Core\Ai\SimilaritySearch
 * @covers \Siro\Core\Ai\OpenAiFileSearchStore
 */
final class CoverageDbAiProvidersTest extends TestCase
{
    private const FAKE_KEY = '<redacted>';

    /** @var list<string> */
    private array $envKeys = [];

    protected function setUp(): void
    {
        parent::setUp();
        Config::reset();
        Env::reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->envKeys as $key) {
            putenv($key);
            unset($_ENV[$key]);
        }
        $this->envKeys = [];
        Config::reset();
        Env::reset();
        parent::tearDown();
    }

    private function setEnv(string $key, string $value): void
    {
        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
        $this->envKeys[] = $key;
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

    private function jsonResponse(int $status, mixed $data): HttpResponse
    {
        $body = is_string($data) ? $data : (string) json_encode($data);
        return new HttpResponse(
            $status,
            $body,
            "HTTP/1.1 {$status} OK\r\nContent-Type: application/json\r\n\r\n"
        );
    }

    /** @param array<string, mixed> $overrides */
    private function setAiConfig(array $overrides = []): void
    {
        $config = [
            'default' => 'openai',
            'providers' => [
                'openai' => [
                    'driver' => 'openai',
                    'base_url' => 'https://api.example.com/v1',
                    'key' => self::FAKE_KEY,
                    'model' => 'gpt-4o-mini',
                ],
                'anthropic' => [
                    'driver' => 'anthropic',
                    'base_url' => 'https://api.anthropic.example.com',
                    'key' => self::FAKE_KEY,
                    'model' => 'claude-sonnet-4-5',
                ],
                'gemini' => [
                    'driver' => 'gemini',
                    'base_url' => 'https://generativelanguage.example.com',
                    'key' => self::FAKE_KEY,
                    'model' => 'gemini-2.5-flash',
                ],
            ],
        ];
        foreach ($overrides as $key => $value) {
            $config[$key] = $value;
        }
        Config::set('ai', $config);
    }

    /** @return array{content: string, model: string, finish_reason: string|null, usage: array<string, int>} */
    private function openAiChatResponse(string $content = 'hi', ?string $finishReason = 'stop'): array
    {
        $response = [
            'model' => 'gpt-4o-mini',
            'choices' => [['message' => ['role' => 'assistant', 'content' => $content]]],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ];
        if ($finishReason !== null) {
            $response['choices'][0]['finish_reason'] = $finishReason;
        }
        return $response;
    }

    // ------------------------------------------------------------------
    // ProviderFactory
    // ------------------------------------------------------------------

    public function testFactoryBuildsAnthropicAndGeminiFromConfig(): void
    {
        $this->setAiConfig();
        $calls = [];
        $response = $this->jsonResponse(200, [
            'content' => [['type' => 'text', 'text' => 'ok']],
            'model' => 'claude-sonnet-4-5',
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]);
        $provider = ProviderFactory::fromConfig('anthropic', $this->fakeTransport($calls, $response));
        $this->assertInstanceOf(AnthropicProvider::class, $provider);
        $this->assertSame('anthropic', $provider->name());
        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']]);
        $this->assertSame('ok', $result['content']);
        $this->assertSame('https://api.anthropic.example.com/v1/messages', $calls[0]['url']);

        $calls = [];
        $response = $this->jsonResponse(200, [
            'candidates' => [['content' => ['parts' => [['text' => 'ok']]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2],
        ]);
        $provider = ProviderFactory::fromConfig('gemini', $this->fakeTransport($calls, $response));
        $this->assertInstanceOf(GeminiProvider::class, $provider);
        $this->assertSame('gemini', $provider->name());
        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']]);
        $this->assertSame('ok', $result['content']);
        $this->assertStringContainsString(':generateContent', $calls[0]['url']);
    }

    public function testFactoryEnvFallbackOpenAiWithDefaultModel(): void
    {
        $this->setEnv('AI_API_KEY', self::FAKE_KEY);
        $calls = [];
        $provider = ProviderFactory::fromConfig(null, $this->fakeTransport(
            $calls,
            $this->jsonResponse(200, $this->openAiChatResponse())
        ));
        $this->assertInstanceOf(OpenAiCompatibleProvider::class, $provider);
        $provider->chat([['role' => 'user', 'content' => 'Hi']]);
        // No AI_MODEL set: the env fallback uses the default model.
        $this->assertSame('gpt-4o-mini', $calls[0]['payload']['model']);
    }

    public function testFactoryEnvFallbackAnthropic(): void
    {
        $this->setEnv('AI_ANTHROPIC_API_KEY', self::FAKE_KEY);
        $this->setEnv('AI_ANTHROPIC_MODEL', 'claude-test');
        $calls = [];
        $provider = ProviderFactory::fromConfig('anthropic', $this->fakeTransport(
            $calls,
            $this->jsonResponse(200, [
                'content' => [['type' => 'text', 'text' => 'ok']],
                'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            ])
        ));
        $this->assertInstanceOf(AnthropicProvider::class, $provider);
        $provider->chat([['role' => 'user', 'content' => 'Hi']]);
        $this->assertSame('claude-test', $calls[0]['payload']['model']);
    }

    public function testFactoryEnvFallbackGeminiWithEmbeddingModel(): void
    {
        $this->setEnv('AI_GEMINI_API_KEY', self::FAKE_KEY);
        $this->setEnv('AI_GEMINI_EMBEDDING_MODEL', 'text-embedding-004');
        $calls = [];
        $provider = ProviderFactory::fromConfig('gemini', $this->fakeTransport(
            $calls,
            $this->jsonResponse(200, ['embeddings' => [['values' => [0.1, 0.2]]]])
        ));
        $this->assertInstanceOf(GeminiProvider::class, $provider);
        $result = $provider->embeddings(['hello']);
        $this->assertSame([0.1, 0.2], $result['embeddings'][0]);
        // The Gemini embedding-model env var reaches the request body.
        $this->assertSame('models/text-embedding-004', $calls[0]['payload']['requests'][0]['model']);
    }

    public function testFactoryTopLevelEmbeddingModelUsed(): void
    {
        $this->setAiConfig(['embedding_model' => 'text-embedding-3-small']);
        $calls = [];
        $provider = ProviderFactory::fromConfig('openai', $this->fakeTransport(
            $calls,
            $this->jsonResponse(200, [
                'data' => [['embedding' => [0.5, 0.6]]],
                'model' => 'text-embedding-3-small',
                'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 0, 'total_tokens' => 1],
            ])
        ));
        $provider->embeddings(['hello']);
        $this->assertSame('text-embedding-3-small', $calls[0]['payload']['model']);
    }

    public function testFactoryEnvEmbeddingModelFromEnvVar(): void
    {
        // Env-only fallback path: AI_EMBEDDING_MODEL wins over the
        // top-level config value.
        $this->setEnv('AI_API_KEY', self::FAKE_KEY);
        $this->setEnv('AI_EMBEDDING_MODEL', 'env-embedding-model');
        Config::set('ai', ['embedding_model' => 'top-level-model']);
        $calls = [];
        $provider = ProviderFactory::fromConfig('openai', $this->fakeTransport(
            $calls,
            $this->jsonResponse(200, ['data' => [['embedding' => [0.1]]]])
        ));
        $provider->embeddings(['hello']);
        $this->assertSame('env-embedding-model', $calls[0]['payload']['model']);
    }

    public function testFactoryEnvEmbeddingModelFromTopLevel(): void
    {
        // Env-only fallback path with no AI_EMBEDDING_MODEL set: the
        // top-level config embedding_model is the fallback.
        $this->setEnv('AI_API_KEY', self::FAKE_KEY);
        Config::set('ai', ['embedding_model' => 'top-level-model']);
        $calls = [];
        $provider = ProviderFactory::fromConfig('openai', $this->fakeTransport(
            $calls,
            $this->jsonResponse(200, ['data' => [['embedding' => [0.1]]]])
        ));
        $provider->embeddings(['hello']);
        $this->assertSame('top-level-model', $calls[0]['payload']['model']);
    }

    public function testFactoryDefaultProviderNameFromEnv(): void
    {
        $this->setEnv('AI_PROVIDER', 'anthropic');
        $this->setEnv('AI_ANTHROPIC_API_KEY', self::FAKE_KEY);
        $this->assertSame('anthropic', ProviderFactory::defaultProviderName());
        $provider = ProviderFactory::fromConfig();
        $this->assertInstanceOf(AnthropicProvider::class, $provider);
    }

    public function testFactoryBudgetTrackerCustomStorePath(): void
    {
        $storePath = sys_get_temp_dir() . '/covc-ai-budget-' . uniqid('', true) . '.json';
        $this->setAiConfig(['daily_token_budget' => 500, 'budget_store_path' => $storePath]);
        try {
            $tracker = ProviderFactory::budgetTracker();
            $tracker->reserve(10);
            $this->assertSame(10, $tracker->usedToday());
            $this->assertSame(490, $tracker->remaining());
            $this->assertFileExists($storePath);
        } finally {
            if (is_file($storePath)) {
                unlink($storePath);
            }
        }
    }

    public function testFactoryAgentAttachesBudget(): void
    {
        $this->setAiConfig(['daily_token_budget' => 1000, 'budget_store_path' => sys_get_temp_dir() . '/covc-ai-budget-' . uniqid('', true) . '.json']);
        $calls = [];
        $transport = $this->fakeTransport($calls, $this->jsonResponse(200, $this->openAiChatResponse('done')));
        $agent = ProviderFactory::agent(new ToolRegistry(), 'Be helpful.', [], 'openai', $transport);
        $result = $agent->run([['role' => 'user', 'content' => 'Hi']]);
        $this->assertSame('done', $result['content']);
        $this->assertSame(1, $result['rounds']);
    }

    public function testFactoryChatSessionAttachesBudget(): void
    {
        $this->setAiConfig();
        $calls = [];
        $transport = $this->fakeTransport($calls, $this->jsonResponse(200, $this->openAiChatResponse('hello back')));
        $session = ProviderFactory::chatSession('openai', [], $transport);
        $result = $session->ask('Hi');
        $this->assertSame('hello back', $result['content']);
    }

    // ------------------------------------------------------------------
    // AbstractProvider error paths (driven through the OpenAI provider)
    // ------------------------------------------------------------------

    public function testRequireOkThrowsOnErrorStatusWithArrayError(): void
    {
        $calls = [];
        $provider = new OpenAiCompatibleProvider('https://api.example.com/v1', self::FAKE_KEY, 'gpt-4o-mini', 30, $this->fakeTransport(
            $calls,
            $this->jsonResponse(400, ['error' => ['message' => 'bad request']])
        ));
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('openai chat failed (HTTP 400): bad request');
        $provider->chat([['role' => 'user', 'content' => 'Hi']]);
    }

    public function testDecodeJsonEmptyBodyThrows(): void
    {
        $calls = [];
        $provider = new OpenAiCompatibleProvider('https://api.example.com/v1', self::FAKE_KEY, 'gpt-4o-mini', 30, $this->fakeTransport(
            $calls,
            new HttpResponse(200, '', "HTTP/1.1 200 OK\r\n\r\n")
        ));
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('empty response body');
        $provider->chat([['role' => 'user', 'content' => 'Hi']]);
    }

    public function testDecodeJsonInvalidJsonThrows(): void
    {
        $calls = [];
        $provider = new OpenAiCompatibleProvider('https://api.example.com/v1', self::FAKE_KEY, 'gpt-4o-mini', 30, $this->fakeTransport(
            $calls,
            $this->jsonResponse(200, 'not json{{{')
        ));
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('not valid JSON');
        $provider->chat([['role' => 'user', 'content' => 'Hi']]);
    }

    public function testExtractErrorMessageStringAndMessageField(): void
    {
        $cases = [
            [['error' => 'oops'], 'oops'],
            [['message' => 'nope'], 'nope'],
            [['foo' => 1], '{"foo":1}'],
        ];
        foreach ($cases as [$body, $expected]) {
            $calls = [];
            $provider = new OpenAiCompatibleProvider('https://api.example.com/v1', self::FAKE_KEY, 'gpt-4o-mini', 30, $this->fakeTransport(
                $calls,
                $this->jsonResponse(400, $body)
            ));
            try {
                $provider->chat([['role' => 'user', 'content' => 'Hi']]);
                $this->fail('Expected AiException for ' . json_encode($body));
            } catch (AiException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
        $this->assertTrue(true);
    }

    // ------------------------------------------------------------------
    // OpenAiCompatibleProvider response-shape edges
    // ------------------------------------------------------------------

    private function openAiProvider(HttpResponse $response, array &$calls = []): OpenAiCompatibleProvider
    {
        return new OpenAiCompatibleProvider(
            'https://api.example.com/v1',
            self::FAKE_KEY,
            'gpt-4o-mini',
            30,
            $this->fakeTransport($calls, $response)
        );
    }

    public function testOpenAiChatMalformedResponsesThrow(): void
    {
        $cases = [
            'no choices' => [['model' => 'gpt-4o-mini'], 'no choices'],
            'choice malformed' => [['choices' => ['junk']], 'choice is malformed'],
            'no message' => [['choices' => [['finish_reason' => 'stop']]], 'has no message'],
            'no content' => [['choices' => [['message' => ['role' => 'assistant']]]], 'has no message content'],
        ];
        foreach ($cases as [$body, $expected]) {
            $provider = $this->openAiProvider($this->jsonResponse(200, $body));
            try {
                $provider->chat([['role' => 'user', 'content' => 'Hi']]);
                $this->fail('Expected AiException: ' . $expected);
            } catch (AiException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
        $this->assertTrue(true);
    }

    public function testOpenAiChatWithoutFinishReason(): void
    {
        $provider = $this->openAiProvider($this->jsonResponse(200, $this->openAiChatResponse('hi', null)));
        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']]);
        $this->assertNull($result['finish_reason']);
        $this->assertSame('hi', $result['content']);
    }

    public function testOpenAiChatToolCallsOnlyHasEmptyContent(): void
    {
        $response = $this->jsonResponse(200, [
            'model' => 'gpt-4o-mini',
            'choices' => [[
                'message' => [
                    'role' => 'assistant',
                    'content' => null,
                    'tool_calls' => [[
                        'id' => 'call_1',
                        'type' => 'function',
                        'function' => ['name' => 'get_time', 'arguments' => '{}'],
                    ]],
                ],
                'finish_reason' => 'tool_calls',
            ]],
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ]);
        $provider = $this->openAiProvider($response);
        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']]);
        $this->assertSame('', $result['content']);
        $this->assertSame('get_time', $result['tool_calls'][0]['name']);
    }

    public function testOpenAiParseToolCallsMalformedShapesThrow(): void
    {
        $cases = [
            ['junk', 'tool_calls is malformed'],
            [['junk'], 'tool_call is malformed'],
            [[['id' => 'c1']], 'has no function'],
            [[['function' => ['arguments' => '{}']]], 'has no function name'],
        ];
        foreach ($cases as [$toolCalls, $expected]) {
            $response = $this->jsonResponse(200, [
                'model' => 'gpt-4o-mini',
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => $toolCalls],
                    'finish_reason' => 'tool_calls',
                ]],
            ]);
            $provider = $this->openAiProvider($response);
            try {
                $provider->chat([['role' => 'user', 'content' => 'Hi']]);
                $this->fail('Expected AiException: ' . $expected);
            } catch (AiException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
        $this->assertTrue(true);
    }

    public function testOpenAiParseToolCallsArgumentForms(): void
    {
        // null arguments -> []; array form passes through; missing id is generated.
        $response = $this->jsonResponse(200, [
            'model' => 'gpt-4o-mini',
            'choices' => [[
                'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [
                    ['function' => ['name' => 'a', 'arguments' => null]],
                    ['function' => ['name' => 'b', 'arguments' => ['x' => 1]]],
                    ['id' => '', 'function' => ['name' => 'c', 'arguments' => '{}']],
                ]],
                'finish_reason' => 'tool_calls',
            ]],
        ]);
        $provider = $this->openAiProvider($response);
        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']]);
        $this->assertSame([], $result['tool_calls'][0]['arguments']);
        $this->assertSame(['x' => 1], $result['tool_calls'][1]['arguments']);
        $this->assertNotSame('', $result['tool_calls'][2]['id']);
        $this->assertSame('c', $result['tool_calls'][2]['name']);
    }

    public function testOpenAiParseToolCallsInvalidArgumentFormsThrow(): void
    {
        $cases = [
            [['function' => ['name' => 'a', 'arguments' => '[1,2]']], 'string list'],
            [['function' => ['name' => 'a', 'arguments' => '{oops']], 'string invalid json'],
            [['function' => ['name' => 'a', 'arguments' => 42]], 'non-string non-array'],
            [['function' => ['name' => 'a', 'arguments' => [1, 2]]], 'array list'],
        ];
        foreach ($cases as [$toolCall, $label]) {
            $response = $this->jsonResponse(200, [
                'model' => 'gpt-4o-mini',
                'choices' => [[
                    'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [$toolCall]],
                    'finish_reason' => 'tool_calls',
                ]],
            ]);
            $provider = $this->openAiProvider($response);
            try {
                $provider->chat([['role' => 'user', 'content' => 'Hi']]);
                $this->fail('Expected AiException: ' . $label);
            } catch (AiException $e) {
                $this->assertStringContainsString('a', $e->getMessage());
            }
        }
        $this->assertTrue(true);
    }

    public function testOpenAiEmbeddingsEdges(): void
    {
        $provider = $this->openAiProvider($this->jsonResponse(200, ['data' => []]));
        $this->expectException(AiException::class);
        try {
            $provider->embeddings([]);
        } catch (AiException $e) {
            $this->assertStringContainsString('at least one text', $e->getMessage());
            throw $e;
        }
    }

    public function testOpenAiEmbeddingsNoDataThrows(): void
    {
        $provider = $this->openAiProvider($this->jsonResponse(200, ['data' => []]));
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('has no data');
        $provider->embeddings(['hello']);
    }

    public function testOpenAiEmbeddingsRowMalformedThrows(): void
    {
        $provider = $this->openAiProvider($this->jsonResponse(200, ['data' => [['foo' => 1]]]));
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('row is malformed');
        $provider->embeddings(['hello']);
    }

    public function testOpenAiTestConnectionRuntimeExceptionReturnsFalse(): void
    {
        $transport = static function (): HttpResponse {
            throw new \RuntimeException('connection refused');
        };
        $provider = new OpenAiCompatibleProvider('https://api.example.com/v1', self::FAKE_KEY, 'gpt-4o-mini', 30, $transport);
        $this->assertFalse($provider->testConnection());
        $this->assertSame('connection refused', $provider->lastError());
    }

    public function testOpenAiTestConnectionErrorStatusReturnsFalse(): void
    {
        $provider = $this->openAiProvider($this->jsonResponse(401, ['error' => ['message' => 'bad key']]));
        $this->assertFalse($provider->testConnection());
        $this->assertStringContainsString('bad key', (string) $provider->lastError());
    }

    public function testDefaultTransportGetBranchViaLiveTestConnection(): void
    {
        // The default transport's GET branch (Http::get) only runs without
        // an injected transport. Against api.openai.com with a fake key
        // the call fails (401) and testConnection() returns false; if the
        // network is down it also returns false via the RuntimeException
        // catch, so the assertion holds either way. Bounded by a 5s
        // provider timeout.
        $provider = new OpenAiCompatibleProvider('https://api.openai.com/v1', self::FAKE_KEY, 'gpt-4o-mini', 5);
        $this->assertFalse($provider->testConnection());
        $this->assertNotNull($provider->lastError());
    }

    // ------------------------------------------------------------------
    // AnthropicProvider
    // ------------------------------------------------------------------

    private function anthropicProvider(HttpResponse $response, array &$calls = []): AnthropicProvider
    {
        return new AnthropicProvider(
            'https://api.anthropic.example.com',
            self::FAKE_KEY,
            'claude-sonnet-4-5',
            30,
            $this->fakeTransport($calls, $response)
        );
    }

    /** @return array<string, mixed> */
    private function anthropicTextResponse(string $text): array
    {
        return [
            'content' => [['type' => 'text', 'text' => $text]],
            'model' => 'claude-sonnet-4-5',
            'stop_reason' => 'end_turn',
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ];
    }

    public function testAnthropicSystemListContentMerged(): void
    {
        $calls = [];
        $provider = $this->anthropicProvider($this->jsonResponse(200, $this->anthropicTextResponse('ok')), $calls);
        $provider->chat([
            ['role' => 'system', 'content' => [['text' => 'You are '], ['text' => 'helpful.'], ['other' => 1]]],
            ['role' => 'system', 'content' => 'Second'],
            ['role' => 'system', 'content' => ''],
            ['role' => 'user', 'content' => 'Hi'],
        ]);
        $this->assertSame("You are helpful.\n\nSecond", $calls[0]['payload']['system']);
        $this->assertCount(1, $calls[0]['payload']['messages']);
    }

    public function testAnthropicOnlySystemThrows(): void
    {
        $provider = $this->anthropicProvider($this->jsonResponse(200, $this->anthropicTextResponse('ok')));
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('at least one non-system message');
        $provider->chat([['role' => 'system', 'content' => 'Be nice.']]);
    }

    public function testAnthropicTemperatureAndToolsTranslated(): void
    {
        $calls = [];
        $provider = $this->anthropicProvider($this->jsonResponse(200, $this->anthropicTextResponse('ok')), $calls);
        $provider->chat([['role' => 'user', 'content' => 'Hi']], [
            'temperature' => 0.7,
            'tools' => [
                ['type' => 'function', 'function' => ['name' => 'get_time', 'description' => 'clock', 'parameters' => ['type' => 'object']]],
                ['name' => 'native_tool', 'description' => 'n', 'input_schema' => ['type' => 'object', 'properties' => []]],
                'junk',
                ['name' => 'bare_tool'],
            ],
        ]);
        $this->assertSame(0.7, $calls[0]['payload']['temperature']);
        $tools = $calls[0]['payload']['tools'];
        $this->assertCount(3, $tools);
        $this->assertSame('get_time', $tools[0]['name']);
        $this->assertSame(['type' => 'object'], $tools[0]['input_schema']);
        $this->assertSame('native_tool', $tools[1]['name']);
        $this->assertSame(['type' => 'object'], $tools[2]['input_schema']);
    }

    public function testAnthropicResponseErrors(): void
    {
        $cases = [
            [['content' => []], 'no content blocks'],
            [['content' => [['type' => 'other']]], 'no text content'],
            [['content' => [['type' => 'tool_use']]], 'has no name'],
            [['content' => [['type' => 'tool_use', 'name' => 't', 'input' => 'junk']]], 'must be an object'],
        ];
        foreach ($cases as [$body, $expected]) {
            $provider = $this->anthropicProvider($this->jsonResponse(200, $body));
            try {
                $provider->chat([['role' => 'user', 'content' => 'Hi']]);
                $this->fail('Expected AiException: ' . $expected);
            } catch (AiException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
        $this->assertTrue(true);
    }

    public function testAnthropicNonArrayBlockSkippedAndToolUseOnly(): void
    {
        $provider = $this->anthropicProvider($this->jsonResponse(200, [
            'content' => ['junk', ['type' => 'text', 'text' => 'hi']],
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]));
        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']]);
        $this->assertSame('hi', $result['content']);

        $provider = $this->anthropicProvider($this->jsonResponse(200, [
            'content' => [['type' => 'tool_use', 'id' => 'tu_1', 'name' => 'get_time', 'input' => []]],
            'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
        ]));
        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']]);
        $this->assertSame('', $result['content']);
        $this->assertSame('get_time', $result['tool_calls'][0]['name']);
        $this->assertSame('tu_1', $result['tool_calls'][0]['id']);
    }

    public function testAnthropicEmbeddingsThrows(): void
    {
        $provider = $this->anthropicProvider($this->jsonResponse(200, []));
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('no embeddings API');
        $provider->embeddings(['hello']);
    }

    public function testAnthropicTestConnection(): void
    {
        $provider = $this->anthropicProvider($this->jsonResponse(200, ['data' => [['id' => 'claude-sonnet-4-5']]]));
        $this->assertTrue($provider->testConnection());

        $provider = $this->anthropicProvider($this->jsonResponse(401, ['error' => ['message' => 'bad key']]));
        $this->assertFalse($provider->testConnection());
        $this->assertStringContainsString('bad key', (string) $provider->lastError());

        $transport = static function (): HttpResponse {
            throw new \RuntimeException('down');
        };
        $provider = new AnthropicProvider('https://api.anthropic.example.com', self::FAKE_KEY, 'claude-sonnet-4-5', 30, $transport);
        $this->assertFalse($provider->testConnection());
        $this->assertSame('down', $provider->lastError());
    }

    // ------------------------------------------------------------------
    // GeminiProvider
    // ------------------------------------------------------------------

    private function geminiProvider(HttpResponse $response, array &$calls = []): GeminiProvider
    {
        return new GeminiProvider(
            'https://generativelanguage.example.com',
            self::FAKE_KEY,
            'gemini-2.5-flash',
            30,
            $this->fakeTransport($calls, $response)
        );
    }

    /** @return array<string, mixed> */
    private function geminiTextResponse(string $text): array
    {
        return [
            'candidates' => [['content' => ['parts' => [['text' => $text]]], 'finishReason' => 'STOP']],
            'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1, 'totalTokenCount' => 2],
        ];
    }

    public function testGeminiSystemOnlyThrows(): void
    {
        $provider = $this->geminiProvider($this->jsonResponse(200, $this->geminiTextResponse('ok')));
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('at least one non-system message');
        $provider->chat([['role' => 'system', 'content' => 'Be nice.']]);
    }

    public function testGeminiFunctionRoleMessagesMerged(): void
    {
        $calls = [];
        $provider = $this->geminiProvider($this->jsonResponse(200, $this->geminiTextResponse('ok')), $calls);
        $provider->chat([
            ['role' => 'system', 'content' => 'Sys'],
            ['role' => 'user', 'content' => 'What time?'],
            ['role' => 'function', 'name' => 'get_time', 'content' => '12:00'],
            ['role' => 'function', 'name' => 'get_date', 'content' => '2026-01-01'],
            ['role' => 'user', 'content' => 'Thanks'],
        ]);
        $contents = $calls[0]['payload']['contents'];
        $this->assertCount(3, $contents);
        $this->assertSame('user', $contents[1]['role']);
        $this->assertCount(2, $contents[1]['parts']);
        $this->assertSame('get_time', $contents[1]['parts'][0]['functionResponse']['name']);
        $this->assertSame('12:00', $contents[1]['parts'][0]['functionResponse']['response']['content']);
        $this->assertSame('get_date', $contents[1]['parts'][1]['functionResponse']['name']);
        $this->assertSame(['parts' => [['text' => 'Sys']]], $calls[0]['payload']['systemInstruction']);
    }

    public function testGeminiFunctionMessageLastFlushesAtEnd(): void
    {
        $calls = [];
        $provider = $this->geminiProvider($this->jsonResponse(200, $this->geminiTextResponse('ok')), $calls);
        $provider->chat([
            ['role' => 'user', 'content' => 'What time?'],
            ['role' => 'function', 'name' => 'get_time', 'content' => '12:00'],
        ]);
        $contents = $calls[0]['payload']['contents'];
        $this->assertCount(2, $contents);
        $this->assertSame('get_time', $contents[1]['parts'][0]['functionResponse']['name']);
    }

    public function testGeminiFunctionListContentPassesThrough(): void
    {
        $calls = [];
        $provider = $this->geminiProvider($this->jsonResponse(200, $this->geminiTextResponse('ok')), $calls);
        $provider->chat([
            ['role' => 'user', 'content' => 'Hi'],
            ['role' => 'function', 'content' => [['functionResponse' => ['name' => 'get_time', 'response' => ['content' => '12:00']]]]],
            ['role' => 'user', 'content' => 'Thanks'],
        ]);
        $contents = $calls[0]['payload']['contents'];
        $this->assertSame('get_time', $contents[1]['parts'][0]['functionResponse']['name']);

        $calls = [];
        $provider = $this->geminiProvider($this->jsonResponse(200, $this->geminiTextResponse('ok')), $calls);
        $provider->chat([
            ['role' => 'user', 'content' => 'Hi'],
            ['role' => 'function', 'content' => [['text' => 'a'], ['text' => 'b']]],
            ['role' => 'user', 'content' => 'Thanks'],
        ]);
        $contents = $calls[0]['payload']['contents'];
        $this->assertCount(2, $contents[1]['parts']);
        $this->assertSame('a', $contents[1]['parts'][0]['text']);
    }

    public function testGeminiGenerationConfigAndTools(): void
    {
        $calls = [];
        $provider = $this->geminiProvider($this->jsonResponse(200, $this->geminiTextResponse('ok')), $calls);
        $provider->chat([['role' => 'user', 'content' => 'Hi']], [
            'temperature' => 0.3,
            'max_tokens' => 50,
            'tools' => [
                ['type' => 'function', 'function' => ['name' => 'get_time', 'description' => 'clock', 'parameters' => ['type' => 'object']]],
                ['name' => 'native_tool', 'description' => 'n', 'parameters' => ['type' => 'object', 'properties' => []]],
                'junk',
            ],
        ]);
        $this->assertSame(0.3, $calls[0]['payload']['generationConfig']['temperature']);
        $this->assertSame(50, $calls[0]['payload']['generationConfig']['maxOutputTokens']);
        $decls = $calls[0]['payload']['tools'][0]['functionDeclarations'];
        $this->assertCount(2, $decls);
        $this->assertSame('get_time', $decls[0]['name']);
        $this->assertSame('native_tool', $decls[1]['name']);
    }

    public function testGeminiResponseErrors(): void
    {
        $cases = [
            [['other' => 1], 'no candidates'],
            [['candidates' => ['junk']], 'candidate is malformed'],
            [['candidates' => [['content' => ['parts' => []]]]], 'has no content parts'],
            [['candidates' => [['content' => ['parts' => [['other' => 1]]]]]], 'has no text content'],
            [['candidates' => [['content' => ['parts' => [['functionCall' => []]]]]]], 'has no name'],
            [['candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 't', 'args' => 'junk']]]]]]], 'must be an object'],
            [['candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 't', 'args' => [1, 2]]]]]]]], 'got a list'],
        ];
        foreach ($cases as [$body, $expected]) {
            $provider = $this->geminiProvider($this->jsonResponse(200, $body));
            try {
                $provider->chat([['role' => 'user', 'content' => 'Hi']]);
                $this->fail('Expected AiException: ' . $expected);
            } catch (AiException $e) {
                $this->assertStringContainsString($expected, $e->getMessage());
            }
        }
        $this->assertTrue(true);
    }

    public function testGeminiNonArrayPartSkippedAndFunctionCallOnly(): void
    {
        $provider = $this->geminiProvider($this->jsonResponse(200, [
            'candidates' => [['content' => ['parts' => ['junk', ['text' => 'hi']]]]],
        ]));
        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']]);
        $this->assertSame('hi', $result['content']);
        $this->assertNull($result['finish_reason']);

        $provider = $this->geminiProvider($this->jsonResponse(200, [
            'candidates' => [['content' => ['parts' => [['functionCall' => ['name' => 'get_time', 'args' => []]]]], 'finishReason' => 'STOP']],
        ]));
        $result = $provider->chat([['role' => 'user', 'content' => 'Hi']]);
        $this->assertSame('', $result['content']);
        $this->assertSame('get_time', $result['tool_calls'][0]['name']);
        $this->assertNotSame('', $result['tool_calls'][0]['id']);
    }

    public function testGeminiEmbeddingsEdges(): void
    {
        $provider = $this->geminiProvider($this->jsonResponse(200, ['embeddings' => []]));
        try {
            $provider->embeddings([]);
            $this->fail('Expected AiException for empty texts');
        } catch (AiException $e) {
            $this->assertStringContainsString('at least one text', $e->getMessage());
        }

        $provider = $this->geminiProvider($this->jsonResponse(200, ['embeddings' => []]));
        try {
            $provider->embeddings(['hello']);
            $this->fail('Expected AiException for no embeddings');
        } catch (AiException $e) {
            $this->assertStringContainsString('has no embeddings', $e->getMessage());
        }

        $provider = $this->geminiProvider($this->jsonResponse(200, ['embeddings' => [['foo' => 1]]]));
        try {
            $provider->embeddings(['hello']);
            $this->fail('Expected AiException for malformed row');
        } catch (AiException $e) {
            $this->assertStringContainsString('row is malformed', $e->getMessage());
        }

        $provider = $this->geminiProvider($this->jsonResponse(200, ['embeddings' => [['values' => [0.1, 'x']]]]));
        try {
            $provider->embeddings(['hello']);
            $this->fail('Expected AiException for non-numeric value');
        } catch (AiException $e) {
            $this->assertStringContainsString('non-numeric value', $e->getMessage());
        }

        $provider = $this->geminiProvider($this->jsonResponse(200, [
            'embeddings' => [['values' => [0.1, 0.2]]],
            'usageMetadata' => ['promptTokenCount' => 4, 'totalTokenCount' => 4],
        ]));
        $result = $provider->embeddings(['hello']);
        $this->assertSame(4, $result['usage']['prompt_tokens']);
        $this->assertSame(4, $result['usage']['total_tokens']);
        $this->assertSame(0, $result['usage']['completion_tokens']);
    }

    public function testGeminiTestConnection(): void
    {
        $provider = $this->geminiProvider($this->jsonResponse(200, ['models' => [['name' => 'models/gemini-2.5-flash']]]));
        $this->assertTrue($provider->testConnection());

        $provider = $this->geminiProvider($this->jsonResponse(400, ['error' => ['message' => 'bad key']]));
        $this->assertFalse($provider->testConnection());
        $this->assertStringContainsString('bad key', (string) $provider->lastError());

        $transport = static function (): HttpResponse {
            throw new \RuntimeException('down');
        };
        $provider = new GeminiProvider('https://generativelanguage.example.com', self::FAKE_KEY, 'gemini-2.5-flash', 30, $transport);
        $this->assertFalse($provider->testConnection());
        $this->assertSame('down', $provider->lastError());
    }

    // ------------------------------------------------------------------
    // Embeddings / SimilaritySearch
    // ------------------------------------------------------------------

    /** @param list<mixed>|null $vectors */
    private function scriptedEmbeddingProvider(?array $vectors): LlmProvider
    {
        return new class ($vectors) implements LlmProvider {
            /** @var list<mixed>|null */
            private ?array $vectors;

            private int $calls = 0;

            /** @param list<mixed>|null $vectors */
            public function __construct(?array $vectors)
            {
                $this->vectors = $vectors;
            }

            public function name(): string
            {
                return 'scripted';
            }

            /** @param list<array{role: string, content: string}> $messages @param array<string, mixed> $options */
            public function chat(array $messages, array $options = []): array
            {
                return [
                    'content' => '', 'model' => 'scripted', 'finish_reason' => 'stop',
                    'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
                ];
            }

            /**
             * @param list<string> $texts
             * @param array<string, mixed> $options
             */
            public function embeddings(array $texts, array $options = []): array
            {
                $this->calls++;
                // The scripted vectors apply to the first call only (the
                // index call); later calls (query embedding) get a valid
                // default vector so embedOne() succeeds.
                $vectors = $this->calls === 1 && $this->vectors !== null
                    ? $this->vectors
                    : array_map(static fn (): array => [0.1, 0.2], $texts);
                return ['embeddings' => $vectors, 'model' => 'scripted', 'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0]];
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

    public function testEmbedOneNonArrayFirstEmbeddingThrows(): void
    {
        $provider = new class implements LlmProvider {
            public function name(): string
            {
                return 'scripted';
            }

            /** @param list<array{role: string, content: string}> $messages @param array<string, mixed> $options */
            public function chat(array $messages, array $options = []): array
            {
                return [
                    'content' => '', 'model' => 'scripted', 'finish_reason' => 'stop',
                    'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
                ];
            }

            /**
             * @param list<string> $texts
             * @param array<string, mixed> $options
             */
            public function embeddings(array $texts, array $options = []): array
            {
                return ['embeddings' => [null], 'model' => 'scripted', 'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0]];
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
        $embeddings = new Embeddings($provider);
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('no embedding for the given text');
        $embeddings->embedOne('hello');
    }

    public function testSimilaritySearchEmptyReturnsEmpty(): void
    {
        $search = new SimilaritySearch($this->scriptedEmbeddingProvider(null));
        $this->assertSame([], $search->search('anything'));
        $this->assertSame([], $search->search('anything', 0));
    }

    public function testSimilaritySearchIndexMismatchThrows(): void
    {
        $provider = $this->scriptedEmbeddingProvider([[0.1, 0.2]]);
        $search = new SimilaritySearch($provider);
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('different number of embeddings');
        $search->index([['text' => 'one'], ['text' => 'two']]);
    }

    public function testSimilaritySearchDelegatesToStore(): void
    {
        $store = new class implements \Siro\Core\Ai\VectorStore {
            /** @return list<array{score: float, text: string, metadata: array<string, mixed>}> */
            public function search(string $query, int $limit = 5): array
            {
                return [['score' => 0.9, 'text' => 'stored doc', 'metadata' => ['file_id' => 'f1']]];
            }
        };
        $search = new SimilaritySearch($this->scriptedEmbeddingProvider(null), $store);
        $results = $search->search('q', 3);
        $this->assertCount(1, $results);
        $this->assertSame('stored doc', $results[0]['text']);
        $this->assertSame(0.9, $results[0]['score']);
    }

    // ------------------------------------------------------------------
    // OpenAiFileSearchStore (local mock server)
    // ------------------------------------------------------------------

    private const FILE_SEARCH_PORT = 18903;

    /** @var resource|null */
    private $fileSearchServer = null;

    private function startFileSearchServer(): void
    {
        if ($this->fileSearchServer !== null) {
            return;
        }
        $router = sys_get_temp_dir() . '/covc-file-search-router.php';
        file_put_contents($router, <<<'PHP'
<?php
declare(strict_types=1);
$path = parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
if (preg_match('#^/vector_stores/([^/]+)/search$#', $path, $m)) {
    $id = $m[1];
    if ($id === 'vs_ok') {
        header('Content-Type: application/json');
        echo json_encode(['search_results' => [
            'junk',
            ['score' => 0.9, 'file_id' => 'f1', 'filename' => 'doc.txt',
                'content' => [['type' => 'text', 'text' => 'hello '], ['type' => 'text', 'text' => 'world']]],
            ['score' => 'bad', 'text' => 'inline text'],
            ['score' => 0.5, 'content' => [['type' => 'other', 'text' => 'ignored']], 'filename' => ''],
        ]]);
        return;
    }
    if ($id === 'vs_empty') {
        header('Content-Type: application/json');
        echo json_encode(['other' => []]);
        return;
    }
    if ($id === 'vs_err_msg') {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['error' => ['message' => 'bad key']]);
        return;
    }
    if ($id === 'vs_msg') {
        http_response_code(500);
        header('Content-Type: application/json');
        echo json_encode(['message' => 'nope']);
        return;
    }
    if ($id === 'vs_plain') {
        http_response_code(500);
        echo 'boom';
        return;
    }
}
http_response_code(404);
echo 'not found';
PHP);
        \Siro\Core\Http::allowPrivateIp(true);
        $log = sys_get_temp_dir() . '/covc-file-search-server.log';
        $nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::FILE_SEARCH_PORT, $router],
            [0 => ['file', $nul, 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            $this->fail('Mock file-search server did not start.');
        }
        $this->fileSearchServer = $process;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', self::FILE_SEARCH_PORT, $errno, $errstr, 0.2);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            usleep(100000);
        }
        $this->fail('Mock file-search server did not start on port ' . self::FILE_SEARCH_PORT);
    }

    private function stopFileSearchServer(): void
    {
        if ($this->fileSearchServer === null) {
            return;
        }
        $process = $this->fileSearchServer;
        $this->fileSearchServer = null;
        proc_terminate($process);
        $deadline = microtime(true) + 2.0;
        while (microtime(true) < $deadline) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                break;
            }
            usleep(50000);
        }
        \Siro\Core\Http::allowPrivateIp(false);
    }

    public function testFileSearchLimitZeroReturnsEmpty(): void
    {
        $store = new OpenAiFileSearchStore('https://api.example.com/v1', self::FAKE_KEY, 'vs_ok');
        $this->assertSame([], $store->search('q', 0));
    }

    public function testFileSearchSsrfBlockedIsWrapped(): void
    {
        \Siro\Core\Http::allowPrivateIp(false);
        $store = new OpenAiFileSearchStore('http://127.0.0.1:1', self::FAKE_KEY, 'vs_1');
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('request failed');
        $store->search('q');
    }

    public function testFileSearchParsesResults(): void
    {
        $this->startFileSearchServer();
        try {
            $store = new OpenAiFileSearchStore('http://127.0.0.1:' . self::FILE_SEARCH_PORT, self::FAKE_KEY, 'vs_ok');
            $results = $store->search('hello', 5);
            $this->assertCount(3, $results);
            $this->assertSame('hello world', $results[0]['text']);
            $this->assertSame(0.9, $results[0]['score']);
            $this->assertSame(['file_id' => 'f1', 'filename' => 'doc.txt'], $results[0]['metadata']);
            $this->assertSame('inline text', $results[1]['text']);
            $this->assertSame(0.0, $results[1]['score']);
            $this->assertSame('', $results[2]['text']);
            $this->assertSame([], $results[2]['metadata']);
        } finally {
            $this->stopFileSearchServer();
        }
    }

    public function testFileSearchErrorShapes(): void
    {
        $this->startFileSearchServer();
        try {
            foreach (
                [
                ['vs_empty', 'no search results'],
                ['vs_err_msg', 'bad key'],
                ['vs_msg', 'nope'],
                ['vs_plain', 'unexpected response from provider'],
                ] as [$storeId, $expected]
            ) {
                $store = new OpenAiFileSearchStore('http://127.0.0.1:' . self::FILE_SEARCH_PORT, self::FAKE_KEY, $storeId);
                try {
                    $store->search('q');
                    $this->fail('Expected AiException for ' . $storeId);
                } catch (AiException $e) {
                    $this->assertStringContainsString($expected, $e->getMessage(), $storeId);
                }
            }
        } finally {
            $this->stopFileSearchServer();
        }
    }

    public function testFileSearchEmptyVectorStoreIdThrows(): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('non-empty vector store id');
        new OpenAiFileSearchStore('https://api.example.com/v1', self::FAKE_KEY, '');
    }

    // ------------------------------------------------------------------
    // Follow-ups for the remaining factory/provider edges
    // ------------------------------------------------------------------

    public function testFactoryConfigEntryWithoutModelUsesDefault(): void
    {
        Config::set('ai', [
            'default' => 'openai',
            'providers' => [
                'openai' => [
                    'driver' => 'openai',
                    'base_url' => 'https://api.example.com/v1',
                    'key' => self::FAKE_KEY,
                ],
            ],
        ]);
        $calls = [];
        $provider = ProviderFactory::fromConfig('openai', $this->fakeTransport(
            $calls,
            $this->jsonResponse(200, $this->openAiChatResponse())
        ));
        $provider->chat([['role' => 'user', 'content' => 'Hi']]);
        $this->assertSame('gpt-4o-mini', $calls[0]['payload']['model']);
    }

    public function testFactoryConfigEntryTimeoutAndEmbeddingModel(): void
    {
        Config::set('ai', [
            'default' => 'openai',
            'providers' => [
                'openai' => [
                    'driver' => 'openai',
                    'base_url' => 'https://api.example.com/v1',
                    'key' => self::FAKE_KEY,
                    'model' => 'gpt-4o-mini',
                    'timeout' => 5,
                    'embedding_model' => 'entry-embedding-model',
                ],
            ],
        ]);
        $calls = [];
        $provider = ProviderFactory::fromConfig('openai', $this->fakeTransport(
            $calls,
            $this->jsonResponse(200, ['data' => [['embedding' => [0.1]]]])
        ));
        $provider->embeddings(['hello']);
        $this->assertSame('entry-embedding-model', $calls[0]['payload']['model']);
    }

    public function testFactoryBudgetTrackerNonArrayConfigUsesDefaults(): void
    {
        // The default store file is shared (sys temp dir); clear it so the
        // assertion reads a fresh day.
        $defaultStore = sys_get_temp_dir() . '/siro-ai-budget.json';
        if (is_file($defaultStore)) {
            unlink($defaultStore);
        }
        try {
            Config::set('ai', 'not-an-array');
            $tracker = ProviderFactory::budgetTracker();
            $this->assertSame(0, $tracker->usedToday());
            $this->assertSame(100000, $tracker->remaining());
        } finally {
            if (is_file($defaultStore)) {
                unlink($defaultStore);
            }
        }
    }

    public function testFactoryNonStringKeyThrows(): void
    {
        Config::set('ai', [
            'default' => 'openai',
            'providers' => [
                'openai' => [
                    'driver' => 'openai',
                    'base_url' => 'https://api.example.com/v1',
                    'key' => 123,
                    'model' => 'gpt-4o-mini',
                ],
            ],
        ]);
        $this->expectException(AiException::class);
        $this->expectExceptionMessage('no API key');
        ProviderFactory::fromConfig('openai');
    }

    public function testFactoryEnvFallbackAnthropicDefaultModel(): void
    {
        $this->setEnv('AI_ANTHROPIC_API_KEY', self::FAKE_KEY);
        $calls = [];
        $provider = ProviderFactory::fromConfig('anthropic', $this->fakeTransport(
            $calls,
            $this->jsonResponse(200, [
                'content' => [['type' => 'text', 'text' => 'ok']],
                'usage' => ['input_tokens' => 1, 'output_tokens' => 1],
            ])
        ));
        $provider->chat([['role' => 'user', 'content' => 'Hi']]);
        $this->assertSame('claude-sonnet-4-5', $calls[0]['payload']['model']);
    }

    public function testRequireMessagesRejectsMalformedMessages(): void
    {
        $provider = $this->openAiProvider($this->jsonResponse(200, $this->openAiChatResponse()));
        foreach (
            [
            [['role' => 'user']],
            [['role' => 'user', 'content' => 42]],
            [['role' => 7, 'content' => 'Hi']],
            ] as $messages
        ) {
            try {
                $provider->chat($messages);
                $this->fail('Expected AiException for ' . json_encode($messages));
            } catch (AiException $e) {
                $this->assertStringContainsString('each message needs', $e->getMessage());
            }
        }
        $this->assertTrue(true);
    }

    public function testGeminiFunctionSingleAssocPartPassesThrough(): void
    {
        $calls = [];
        $provider = $this->geminiProvider($this->jsonResponse(200, $this->geminiTextResponse('ok')), $calls);
        $provider->chat([
            ['role' => 'user', 'content' => 'Hi'],
            ['role' => 'function', 'content' => ['functionResponse' => ['name' => 'get_time', 'response' => ['content' => '12:00']]]],
            ['role' => 'user', 'content' => 'Thanks'],
        ]);
        $contents = $calls[0]['payload']['contents'];
        $this->assertSame('get_time', $contents[1]['parts'][0]['functionResponse']['name']);
    }

    public function testSimilaritySearchNonArrayVectorStoredEmpty(): void
    {
        $provider = $this->scriptedEmbeddingProvider([null]);
        $search = new SimilaritySearch($provider);
        $search->index([['text' => 'doc one']]);
        // The non-array vector element is stored as an empty embedding.
        $ref = new \ReflectionClass($search);
        $prop = $ref->getProperty('documents');
        $prop->setAccessible(true);
        /** @var list<array{text: string, metadata: array<string, mixed>, embedding: list<float>}> $documents */
        $documents = $prop->getValue($search);
        $this->assertCount(1, $documents);
        $this->assertSame('doc one', $documents[0]['text']);
        $this->assertSame([], $documents[0]['embedding']);
    }
}
