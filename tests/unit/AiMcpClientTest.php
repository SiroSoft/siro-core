<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Ai\AiException;
use Siro\Core\Ai\Mcp\IntrospectionContract;
use Siro\Core\Ai\Mcp\McpClient;
use Siro\Core\Http;
use Siro\Core\HttpResponse;
use Siro\Core\Router;
use Siro\Core\Tests\TestCase;

/**
 * G9 A4 — MCP client + introspection contracts (unit).
 *
 * The client is tested through an injected fake transport (no network,
 * no real tokens). The fake records every call (method, URL, payload,
 * headers) and returns canned HttpResponse objects. The SSRF test uses
 * the real Http path with a loopback base URL, mirroring A1.
 *
 * The introspection contract is tested against a temp app root under
 * /tmp/g9-a4 (never the real repo): injected Router for routes, fixture
 * model files for models, fixture trace JSON files for traces.
 */
final class AiMcpClientTest extends TestCase
{
    private string $tmpDir = '';

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        // Fixture model/helper classes live in their own files (one class
        // per file); the PSR-4 path `tests/Unit/...` does not match the
        // lowercase `tests/unit/` directory, so load them explicitly.
        require_once __DIR__ . '/AiMcpFixtureOrder.php';
        require_once __DIR__ . '/AiMcpFixtureHelper.php';
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::allowPrivateIp(false);
        $this->tmpDir = sys_get_temp_dir() . '/g9-a4/introspection-' . uniqid('', true);
        mkdir($this->tmpDir, 0777, true);
        IntrospectionContract::configure($this->tmpDir);
    }

    protected function tearDown(): void
    {
        IntrospectionContract::reset();
        $this->removeDir($this->tmpDir);
        Http::allowPrivateIp(false);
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
                rmdir($item->getPathname());
            } else {
                unlink($item->getPathname());
            }
        }
        rmdir($dir);
    }

    private function putFile(string $relative, string $content): string
    {
        $path = $this->tmpDir . DIRECTORY_SEPARATOR . $relative;
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        file_put_contents($path, $content);
        return $path;
    }

    /**
     * @param list<array{method: string, url: string, payload: array<string, mixed>,
     *     headers: array<string, string>}> $calls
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
     * A scripted transport: returns the next queued response per call, so
     * the initialize handshake (request + notification) can be staged.
     *
     * @param list<HttpResponse> $responses
     * @param list<array{method: string, url: string, payload: array<string, mixed>,
     *     headers: array<string, string>}> $calls
     * @return callable(string, string, array<string, mixed>, array<string, string>): HttpResponse
     */
    private function scriptedTransport(array $responses, array &$calls): callable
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

    private function jsonResponse(int $status, array $data): HttpResponse
    {
        return new HttpResponse(
            $status,
            (string) json_encode($data),
            "HTTP/1.1 {$status} OK\r\nContent-Type: application/json\r\n\r\n"
        );
    }

    // --- initialize ---

    public function testInitializeSendsHandshakeThenNotification(): void
    {
        $calls = [];
        $transport = $this->scriptedTransport([
            $this->jsonResponse(200, [
                'jsonrpc' => '2.0',
                'id' => 1,
                'result' => [
                    'protocolVersion' => '2024-11-05',
                    'capabilities' => ['tools' => []],
                    'serverInfo' => ['name' => 'siro-mcp-server', 'version' => '0.3.0'],
                ],
            ]),
            $this->jsonResponse(200, []),
        ], $calls);
        $client = new McpClient('http://mcp.example.com', [], 30, $transport);

        $result = $client->initialize();

        $this->assertSame('2024-11-05', $result['protocolVersion']);
        $this->assertSame('siro-mcp-server', $result['serverInfo']['name']);
        $this->assertCount(2, $calls);

        $handshake = $calls[0];
        $this->assertSame('POST', $handshake['method']);
        $this->assertSame('http://mcp.example.com', $handshake['url']);
        $this->assertSame('2.0', $handshake['payload']['jsonrpc']);
        $this->assertSame('initialize', $handshake['payload']['method']);
        $this->assertSame('2024-11-05', $handshake['payload']['params']['protocolVersion']);
        $this->assertSame('siro-core-mcp-client', $handshake['payload']['params']['clientInfo']['name']);
        $this->assertArrayHasKey('id', $handshake['payload']);
        $this->assertSame('application/json', $handshake['headers']['Content-Type']);

        $notification = $calls[1];
        $this->assertSame('notifications/initialized', $notification['payload']['method']);
        $this->assertArrayNotHasKey('id', $notification['payload']);
    }

    // --- listTools / callTool ---

    public function testListToolsParsesTools(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => ['tools' => [
                ['name' => 'analyze_project', 'description' => 'Analyze the project.'],
                ['name' => 'list_routes', 'description' => 'List routes.'],
            ]],
        ]);
        $client = new McpClient('http://mcp.example.com', [], 30, $this->fakeTransport($calls, $response));

        $tools = $client->listTools();

        $this->assertSame('tools/list', $calls[0]['payload']['method']);
        $this->assertCount(2, $tools);
        $this->assertSame('analyze_project', $tools[0]['name']);
        $this->assertSame('list_routes', $tools[1]['name']);
    }

    public function testCallToolSendsNameAndArgumentsAndReturnsResult(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'result' => ['content' => [['type' => 'text', 'text' => 'pong']], 'isError' => false],
        ]);
        $client = new McpClient('http://mcp.example.com', [], 30, $this->fakeTransport($calls, $response));

        $result = $client->callTool('ping', ['message' => 'hello']);

        $this->assertSame('tools/call', $calls[0]['payload']['method']);
        $this->assertSame('ping', $calls[0]['payload']['params']['name']);
        $this->assertSame(['message' => 'hello'], $calls[0]['payload']['params']['arguments']);
        $this->assertFalse($result['isError']);
        $this->assertSame('pong', $result['content'][0]['text']);
    }

    public function testCallToolEmptyNameThrowsWithoutCallingTransport(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, ['jsonrpc' => '2.0', 'id' => 1, 'result' => []]);
        $client = new McpClient('http://mcp.example.com', [], 30, $this->fakeTransport($calls, $response));

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/tool name must not be empty/');
        try {
            $client->callTool('  ');
        } finally {
            $this->assertSame([], $calls);
        }
    }

    // --- errors ---

    public function testJsonRpcErrorObjectThrowsAiException(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, [
            'jsonrpc' => '2.0',
            'id' => 1,
            'error' => ['code' => -32601, 'message' => 'Method not found'],
        ]);
        $client = new McpClient('http://mcp.example.com', [], 30, $this->fakeTransport($calls, $response));

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/Method not found/');
        $this->expectExceptionMessageMatches('/-32601/');
        $client->listTools();
    }

    public function testNon2xxThrowsAiExceptionWithStatusAndMessage(): void
    {
        $calls = [];
        $response = $this->jsonResponse(500, ['message' => 'upstream boom']);
        $client = new McpClient('http://mcp.example.com', [], 30, $this->fakeTransport($calls, $response));

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/HTTP 500/');
        $this->expectExceptionMessageMatches('/upstream boom/');
        $client->listTools();
    }

    public function testInvalidJsonBodyThrowsAiException(): void
    {
        $calls = [];
        $response = new HttpResponse(200, 'this is not json', "HTTP/1.1 200 OK\r\n\r\n");
        $client = new McpClient('http://mcp.example.com', [], 30, $this->fakeTransport($calls, $response));

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/not valid JSON/');
        $client->listTools();
    }

    public function testNonJsonErrorBodyStillReportsHttpStatus(): void
    {
        $calls = [];
        $response = new HttpResponse(500, '<html>Server Error</html>', "HTTP/1.1 500 Internal Server Error\r\n\r\n");
        $client = new McpClient('http://mcp.example.com', [], 30, $this->fakeTransport($calls, $response));

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/HTTP 500/');
        $this->expectExceptionMessageMatches('/not valid JSON/');
        $client->listTools();
    }

    public function testMissingResultThrowsAiException(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, ['jsonrpc' => '2.0', 'id' => 1]);
        $client = new McpClient('http://mcp.example.com', [], 30, $this->fakeTransport($calls, $response));

        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/no result object/');
        $client->listTools();
    }

    // --- auth ---

    public function testBearerAuthHeaderSentWhenConfigured(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['tools' => []]]);
        $client = new McpClient('http://mcp.example.com', [], 30, $this->fakeTransport($calls, $response));
        $client->setAuth(['type' => 'bearer', 'token' => 'tok-123']);

        $client->listTools();

        $this->assertSame('Bearer tok-123', $calls[0]['headers']['Authorization']);
    }

    public function testOAuth2AuthSendsBearerTooAndWithAuthLeavesOriginalUntouched(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['tools' => []]]);
        $plain = new McpClient('http://mcp.example.com', [], 30, $this->fakeTransport($calls, $response));
        $authed = $plain->withAuth(['type' => 'oauth2', 'token' => 'tok-oauth2']);

        $authed->listTools();
        $this->assertSame('Bearer tok-oauth2', $calls[0]['headers']['Authorization']);

        $calls = [];
        $plain->listTools();
        $this->assertArrayNotHasKey('Authorization', $calls[0]['headers']);
    }

    public function testConstructorAuthorizationHeaderIsSent(): void
    {
        $calls = [];
        $response = $this->jsonResponse(200, ['jsonrpc' => '2.0', 'id' => 1, 'result' => ['tools' => []]]);
        $client = new McpClient(
            'http://mcp.example.com',
            ['Authorization' => 'Bearer tok-ctor', 'X-Trace' => 'a4-test'],
            30,
            $this->fakeTransport($calls, $response)
        );

        $client->listTools();

        $this->assertSame('Bearer tok-ctor', $calls[0]['headers']['Authorization']);
        $this->assertSame('a4-test', $calls[0]['headers']['X-Trace']);
    }

    public function testInvalidAuthTypeThrows(): void
    {
        $client = new McpClient('http://mcp.example.com');
        $this->expectException(AiException::class);
        $client->setAuth(['type' => 'basic', 'token' => 'x']);
    }

    public function testEmptyAuthTokenThrows(): void
    {
        $client = new McpClient('http://mcp.example.com');
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/token is not configured/');
        $client->setAuth(['type' => 'bearer', 'token' => '']);
    }

    // --- SSRF ---

    public function testSsrfProtectionStaysOnForPrivateIpBaseUrl(): void
    {
        // Real Http path (no fake transport): a loopback base URL must be
        // blocked by Http's SSRF guard, never fetched.
        $client = new McpClient('http://127.0.0.1:9');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        $client->initialize();
    }

    // --- SSE parsing (pure function; end-to-end deferred to integration) ---

    public function testParseSseHandlesEventsMultilineDataCommentsAndDone(): void
    {
        $body = ": keep-alive comment\n"
            . "event: message\n"
            . "data: {\"delta\": \"Hello\"}\n"
            . "data: {\"delta\": \" world\"}\n"
            . "\n"
            . "data: plain line\n"
            . "\n"
            . "data: [DONE]\n"
            . "\n";

        $events = McpClient::parseSse($body);

        $this->assertCount(2, $events);
        $this->assertSame('message', $events[0]['event']);
        $this->assertSame("{\"delta\": \"Hello\"}\n{\"delta\": \" world\"}", $events[0]['data']);
        $this->assertNull($events[1]['event']);
        $this->assertSame('plain line', $events[1]['data']);
    }

    public function testParseSseHandlesCrlfAndTrailingEventWithoutBlankLine(): void
    {
        $events = McpClient::parseSse("event: tool\r\ndata: chunk-one\r\n\r\ndata: chunk-two");

        $this->assertCount(2, $events);
        $this->assertSame('tool', $events[0]['event']);
        $this->assertSame('chunk-one', $events[0]['data']);
        $this->assertSame('chunk-two', $events[1]['data']);
    }

    // --- IntrospectionContract: routes ---

    public function testRoutesReturnsInjectedRouterRoutes(): void
    {
        $router = new Router();
        $router->get('/api/users', 'UserController@index', ['auth']);
        $router->post('/api/orders', 'OrderController@store');
        IntrospectionContract::configure($this->tmpDir, $router);

        $snapshot = IntrospectionContract::routes();

        $this->assertSame('1.0', $snapshot['version']);
        $this->assertSame(2, $snapshot['count']);
        $byPath = [];
        foreach ($snapshot['routes'] as $route) {
            $byPath[$route['path']] = $route;
        }
        $this->assertSame('GET', $byPath['/api/users']['method']);
        $this->assertSame('UserController@index', $byPath['/api/users']['handler']);
        $this->assertSame('auth', $byPath['/api/users']['middleware']);
        $this->assertSame('POST', $byPath['/api/orders']['method']);
        $this->assertSame(0, $byPath['/api/orders']['cache_ttl']);
    }

    public function testRoutesEmptyWhenNoRouterAndNoRoutesFile(): void
    {
        $snapshot = IntrospectionContract::routes();

        $this->assertSame('1.0', $snapshot['version']);
        $this->assertSame(0, $snapshot['count']);
        $this->assertSame([], $snapshot['routes']);
    }

    // --- IntrospectionContract: models ---

    public function testModelsFindsModelFilesAndReflectsTableAndFillable(): void
    {
        $this->putFile('app/Models/Order.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Siro\Core\Tests\Unit;

            use Siro\Core\Model;

            final class AiMcpFixtureOrder extends Model
            {
                protected string $table = 'orders';

                /** @var list<string> */
                protected array $fillable = ['total', 'status'];
            }
            PHP);
        $this->putFile('app/Models/Helper.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Siro\Core\Tests\Unit;

            final class AiMcpFixtureHelper
            {
            }
            PHP);
        $this->putFile('app/Models/Missing.php', <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace App\Models;

            final class Ghost extends \Siro\Core\Model
            {
            }
            PHP);
        $this->putFile('app/Models/Empty.php', "<?php\n\n// No class declared here.\n");

        $snapshot = IntrospectionContract::models();

        $this->assertSame('1.0', $snapshot['version']);
        $this->assertSame(3, $snapshot['count']);
        $byClass = [];
        foreach ($snapshot['models'] as $model) {
            $byClass[$model['class']] = $model;
        }
        $this->assertSame('orders', $byClass['Siro\Core\Tests\Unit\AiMcpFixtureOrder']['table']);
        $this->assertSame(['total', 'status'], $byClass['Siro\Core\Tests\Unit\AiMcpFixtureOrder']['fillable']);
        $this->assertNull($byClass['Siro\Core\Tests\Unit\AiMcpFixtureHelper']['table']);
        $this->assertSame([], $byClass['Siro\Core\Tests\Unit\AiMcpFixtureHelper']['fillable']);
        $this->assertNull($byClass['App\Models\Ghost']['table']);
    }

    public function testModelsEmptyWhenNoModelsDir(): void
    {
        $snapshot = IntrospectionContract::models();

        $this->assertSame(0, $snapshot['count']);
        $this->assertSame([], $snapshot['models']);
    }

    // --- IntrospectionContract: traces ---

    public function testTracesReadsNewestFirstSkipsInvalidAndNeverLeaksBodies(): void
    {
        $old = $this->putFile('storage/logs/traces/2026/11/29/aaa.json', (string) json_encode([
            'method' => 'GET',
            'path' => '/api/users',
            'status' => 200,
            'time_ms' => 12.5,
            'timestamp' => '2026-11-29T10:00:00+07:00',
            'request_body' => '{"api_key":"sk-secret-should-never-appear"}',
        ]));
        $new = $this->putFile('storage/logs/traces/bbb.json', (string) json_encode([
            'method' => 'POST',
            'path' => '/api/orders',
            'status' => 201,
            'time_ms' => 45.0,
            'timestamp' => '2026-11-29T11:00:00+07:00',
        ]));
        $this->putFile('storage/logs/traces/bad.json', '{not json');
        touch($old, time() - 3600);
        touch($new, time());

        $snapshot = IntrospectionContract::traces();

        $this->assertSame('1.0', $snapshot['version']);
        $this->assertSame(2, $snapshot['count']);
        $this->assertSame('bbb', $snapshot['traces'][0]['id']);
        $this->assertSame('POST', $snapshot['traces'][0]['method']);
        $this->assertSame('/api/orders', $snapshot['traces'][0]['path']);
        $this->assertSame(201, $snapshot['traces'][0]['status']);
        $this->assertSame(45.0, $snapshot['traces'][0]['time_ms']);
        $this->assertSame('2026-11-29T11:00:00+07:00', $snapshot['traces'][0]['timestamp']);
        $this->assertSame('aaa', $snapshot['traces'][1]['id']);
        $this->assertStringNotContainsString('sk-secret-should-never-appear', (string) json_encode($snapshot));
        $this->assertArrayNotHasKey('request_body', $snapshot['traces'][1]);
    }

    public function testTracesEmptyWhenNoTracesDir(): void
    {
        $snapshot = IntrospectionContract::traces();

        $this->assertSame(0, $snapshot['count']);
        $this->assertSame([], $snapshot['traces']);
    }

    public function testVersionConstantIsFrozen(): void
    {
        $this->assertSame('1.0', IntrospectionContract::VERSION);
    }
}
