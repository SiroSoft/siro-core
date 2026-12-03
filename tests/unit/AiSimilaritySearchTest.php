<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Ai\AiException;
use Siro\Core\Ai\LlmProvider;
use Siro\Core\Ai\OpenAiFileSearchStore;
use Siro\Core\Ai\SimilaritySearch;
use Siro\Core\Ai\VectorStore;
use Siro\Core\Http;

/**
 * SimilaritySearch + OpenAiFileSearchStore tests.
 *
 * In-memory search uses a fake provider with fixed vectors (no network,
 * no real keys). The provider-hosted store is tested against a local
 * `php -S 127.0.0.1:18904` mock server (A5's reserved port) that records
 * each request and returns file-search-shaped JSON.
 */
final class AiSimilaritySearchTest extends TestCase
{
    private const MOCK_PORT = 18904;

    private const MOCK_BASE_URL = 'http://127.0.0.1:18904/v1';

    private const FAKE_KEY = 'sk-test-fake-key-a5';

    private static $serverProcess = null;

    private static bool $serverOwned = false;

    private static string $routerPath = '';

    private static string $requestLogPath = '';

    private int $embeddingsCalls = 0;

    /** @var list<string>|null */
    private ?array $lastTexts = null;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $tmp = sys_get_temp_dir() . '/g9-a5';
        if (!is_dir($tmp)) {
            mkdir($tmp, 0777, true);
        }
        self::$routerPath = $tmp . '/mock-server.php';
        self::$requestLogPath = $tmp . '/mock-request.json';

        file_put_contents(self::$routerPath, self::routerSource());
        @unlink(self::$requestLogPath);

        if (self::portOpen()) {
            // A stale mock server from an earlier run is already listening;
            // reuse it and do not kill it in tearDownAfterClass.
            return;
        }

        $log = $tmp . '/mock-server.log';
        // proc_open with PHP_BINARY, not a hardcoded `php8.4`: the
        // versioned binary exists on Ubuntu CI runners but not on
        // macOS/Windows, where the mock server never started and the
        // whole class failed in setUpBeforeClass. Array form: no shell,
        // so this also works under cmd.exe, where `& echo $!`
        // backgrounding does not exist. The null device is
        // platform-specific too: /dev/null does not exist on Windows,
        // where proc_open fails outright (3 Dec 2026: every mock-server
        // test failed on windows-latest until stdin used NUL).
        $nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . self::MOCK_PORT, self::$routerPath],
            [0 => ['file', $nul, 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'w']],
            $pipes
        );
        self::$serverProcess = is_resource($process) ? $process : null;
        self::$serverOwned = is_resource($process);

        $deadline = microtime(true) + 10.0;
        while (microtime(true) < $deadline) {
            if (self::portOpen()) {
                return;
            }
            usleep(100000);
        }

        self::fail('Mock server did not start on 127.0.0.1:' . self::MOCK_PORT . ' (see ' . $log . ')');
    }

    public static function tearDownAfterClass(): void
    {
        if (self::$serverOwned && self::$serverProcess !== null) {
            $process = self::$serverProcess;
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
        }
        self::$serverProcess = null;
        self::$serverOwned = false;
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        // Local mock receiver only; SSRF protection itself stays ON
        // (metadata hosts remain blocked) — this lifts just the
        // private-range check for the developer-configured test target.
        Http::allowPrivateIp(true);
    }

    protected function tearDown(): void
    {
        Http::allowPrivateIp(false);
        Http::timeout(30);
        parent::tearDown();
    }

    // --- Fake provider with fixed vectors ---------------------------------

    private function provider(): LlmProvider
    {
        $test = $this;

        return new class ($test) implements LlmProvider {
            public function __construct(private AiSimilaritySearchTest $test)
            {
            }

            public function name(): string
            {
                return 'fake';
            }

            public function chat(array $messages, array $options = []): array
            {
                return [
                    'content' => '',
                    'model' => 'fake',
                    'finish_reason' => 'stop',
                    'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
                ];
            }

            public function embeddings(array $texts, array $options = []): array
            {
                $this->test->recordEmbeddingsCall($texts);

                $vectors = [];
                foreach ($texts as $text) {
                    $vectors[] = $this->test->vectorFor($text);
                }

                return [
                    'embeddings' => $vectors,
                    'model' => 'fake-embed',
                    'usage' => [
                        'prompt_tokens' => count($texts),
                        'completion_tokens' => 0,
                        'total_tokens' => count($texts),
                    ],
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

    /** @param list<string> $texts */
    public function recordEmbeddingsCall(array $texts): void
    {
        $this->embeddingsCalls++;
        $this->lastTexts = $texts;
    }

    /** @return list<float> */
    public function vectorFor(string $text): array
    {
        return match ($text) {
            'cats' => [1.0, 0.0, 0.0],
            'dogs' => [0.0, 1.0, 0.0],
            'cats and dogs' => [0.7, 0.7, 0.0],
            default => [0.0, 0.0, 1.0],
        };
    }

    // --- In-memory search --------------------------------------------------

    public function testSearchRanksByCosineSimilarity(): void
    {
        $search = new SimilaritySearch($this->provider());
        $search->index([
            ['text' => 'dogs', 'metadata' => ['id' => 'd']],
            ['text' => 'cats and dogs', 'metadata' => ['id' => 'cd']],
            ['text' => 'cats', 'metadata' => ['id' => 'c']],
        ]);

        $results = $search->search('cats');

        $this->assertSame(['cats', 'cats and dogs', 'dogs'], array_column($results, 'text'));
        $this->assertEqualsWithDelta(1.0, $results[0]['score'], 0.0001);
        $this->assertEqualsWithDelta(0.7071, $results[1]['score'], 0.0001);
        $this->assertEqualsWithDelta(0.0, $results[2]['score'], 0.0001);
        $this->assertSame(['id' => 'c'], $results[0]['metadata']);
    }

    public function testSearchRespectsLimit(): void
    {
        $search = new SimilaritySearch($this->provider());
        $search->index([
            ['text' => 'cats'],
            ['text' => 'cats and dogs'],
            ['text' => 'dogs'],
        ]);

        $results = $search->search('cats', 1);

        $this->assertCount(1, $results);
        $this->assertSame('cats', $results[0]['text']);
    }

    public function testSearchEmptyIndexReturnsEmptyWithoutCallingProvider(): void
    {
        $search = new SimilaritySearch($this->provider());

        $this->assertSame([], $search->search('cats'));
        $this->assertSame(0, $this->embeddingsCalls);
    }

    public function testSearchDelegatesToStoreWhenSet(): void
    {
        $store = new class implements VectorStore {
            public string $lastQuery = '';

            public int $lastLimit = 0;

            public function search(string $query, int $limit = 5): array
            {
                $this->lastQuery = $query;
                $this->lastLimit = $limit;

                return [['score' => 0.9, 'text' => 'stored chunk', 'metadata' => ['file_id' => 'file-x']]];
            }
        };

        $search = new SimilaritySearch($this->provider(), $store);

        $results = $search->search('cats', 3);

        $this->assertSame('cats', $store->lastQuery);
        $this->assertSame(3, $store->lastLimit);
        $this->assertSame(
            [['score' => 0.9, 'text' => 'stored chunk', 'metadata' => ['file_id' => 'file-x']]],
            $results,
        );
        $this->assertSame(0, $this->embeddingsCalls);
    }

    public function testIndexEmptyListDoesNotCallProvider(): void
    {
        $search = new SimilaritySearch($this->provider());

        $search->index([]);

        $this->assertSame(0, $this->embeddingsCalls);
        $this->assertSame([], $search->search('cats'));
    }

    public function testIndexRequiresTextField(): void
    {
        $search = new SimilaritySearch($this->provider());

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('text');

        /** @phpstan-ignore argument.type */
        $search->index([['metadata' => []]]);
    }

    // --- cosine() ----------------------------------------------------------

    public function testCosineKnownValues(): void
    {
        $this->assertEqualsWithDelta(1.0, SimilaritySearch::cosine([1.0, 2.0, 3.0], [1.0, 2.0, 3.0]), 0.0001);
        $this->assertEqualsWithDelta(0.0, SimilaritySearch::cosine([1.0, 0.0], [0.0, 1.0]), 0.0001);
        $this->assertEqualsWithDelta(-1.0, SimilaritySearch::cosine([1.0, 0.0], [-1.0, 0.0]), 0.0001);
        $this->assertSame(0.0, SimilaritySearch::cosine([0.0, 0.0], [1.0, 0.0]));
        $this->assertEqualsWithDelta(0.7071, SimilaritySearch::cosine([1.0, 1.0], [1.0, 0.0]), 0.0001);
    }

    public function testCosineMismatchedLengthsThrows(): void
    {
        $this->expectException(AiException::class);

        SimilaritySearch::cosine([1.0, 0.0], [1.0]);
    }

    // --- OpenAiFileSearchStore (mock server) -------------------------------

    public function testFileSearchStoreSuccessAndRequestShape(): void
    {
        @unlink(self::$requestLogPath);

        $store = new OpenAiFileSearchStore(self::MOCK_BASE_URL, self::FAKE_KEY, 'vs_test123');

        $results = $store->search('cats', 2);

        $this->assertCount(2, $results);
        $this->assertEqualsWithDelta(0.92, $results[0]['score'], 0.0001);
        $this->assertSame('Cats sleep a lot.', $results[0]['text']);
        $this->assertSame(['file_id' => 'file-abc', 'filename' => 'cats.md'], $results[0]['metadata']);
        $this->assertSame('Dogs bark.', $results[1]['text']);

        $request = $this->lastMockRequest();
        $this->assertSame('POST', $request['method']);
        $this->assertSame('/v1/vector_stores/vs_test123/search', $request['uri']);
        $headers = array_change_key_case($request['headers'], CASE_LOWER);
        $this->assertSame('Bearer ' . self::FAKE_KEY, $headers['authorization'] ?? null);
        $this->assertSame('application/json', $headers['content-type'] ?? null);
        /** @var array{query: string, max_num_results: int} $body */
        $body = json_decode($request['body'], true);
        $this->assertSame('cats', $body['query']);
        $this->assertSame(2, $body['max_num_results']);
    }

    public function testFileSearchStoreErrorThrowsAiExceptionWithoutKey(): void
    {
        $store = new OpenAiFileSearchStore(self::MOCK_BASE_URL, self::FAKE_KEY, 'vs_test123');

        try {
            $store->search('boom');
            $this->fail('Expected AiException for a 401 response.');
        } catch (AiException $e) {
            $this->assertStringContainsString('401', $e->getMessage());
            $this->assertStringContainsString('Incorrect API key provided.', $e->getMessage());
            $this->assertStringNotContainsString(self::FAKE_KEY, $e->getMessage());
        }
    }

    public function testFileSearchStoreEmptyKeyThrowsBeforeAnyCall(): void
    {
        @unlink(self::$requestLogPath);

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('API key');

        try {
            new OpenAiFileSearchStore(self::MOCK_BASE_URL, '', 'vs_test123');
        } finally {
            $this->assertFileDoesNotExist(self::$requestLogPath);
        }
    }

    public function testFileSearchStoreZeroLimitMakesNoRequest(): void
    {
        @unlink(self::$requestLogPath);

        $store = new OpenAiFileSearchStore(self::MOCK_BASE_URL, self::FAKE_KEY, 'vs_test123');

        $this->assertSame([], $store->search('cats', 0));
        $this->assertFileDoesNotExist(self::$requestLogPath);
    }

    // --- Mock server helpers -----------------------------------------------

    private static function portOpen(): bool
    {
        $socket = @fsockopen('127.0.0.1', self::MOCK_PORT, $errno, $errstr, 0.2);
        if ($socket === false) {
            return false;
        }
        fclose($socket);

        return true;
    }

    /** @return array{method: string, uri: string, headers: array<string, string>, body: string} */
    private function lastMockRequest(): array
    {
        $this->assertFileExists(self::$requestLogPath, 'Mock server did not record a request.');
        /** @var array{method: string, uri: string, headers: array<string, string>, body: string} $decoded */
        $decoded = json_decode((string) file_get_contents(self::$requestLogPath), true);

        return $decoded;
    }

    private static function routerSource(): string
    {
        return <<<'PHP'
<?php
$logFile = sys_get_temp_dir() . '/g9-a5/mock-request.json';
$body = file_get_contents('php://input');
$headers = function_exists('getallheaders') ? (getallheaders() ?: []) : [];
file_put_contents($logFile, json_encode([
    'method' => $_SERVER['REQUEST_METHOD'] ?? '',
    'uri' => $_SERVER['REQUEST_URI'] ?? '',
    'headers' => $headers,
    'body' => $body === false ? '' : $body,
]));
$data = json_decode($body === false ? '' : $body, true);
if (($data['query'] ?? '') === 'boom') {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['error' => ['message' => 'Incorrect API key provided.', 'type' => 'invalid_request_error']]);
    return;
}
header('Content-Type: application/json');
echo json_encode([
    'object' => 'vector_store.search_results.page',
    'search_results' => [
        ['file_id' => 'file-abc', 'filename' => 'cats.md', 'score' => 0.92,
            'content' => [['type' => 'text', 'text' => 'Cats sleep a lot.']]],
        ['file_id' => 'file-def', 'filename' => 'dogs.md', 'score' => 0.41,
            'content' => [['type' => 'text', 'text' => 'Dogs bark.']]],
    ],
    'has_more' => false,
    'next_page' => null,
]);
PHP;
    }
}
