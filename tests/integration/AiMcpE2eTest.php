<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Integration;

use Siro\Core\Ai\AiException;
use Siro\Core\Ai\Mcp\McpClient;
use Siro\Core\Http;
use Siro\Core\Tests\TestCase;

/**
 * G9 A4 — MCP client end-to-end against a local mock MCP server.
 *
 * The mock is `tests/fixtures/mcp-mock-server.php`, served by
 * `php -S 127.0.0.1:18903` (A4's reserved port, loopback only). The server
 * is started in setUpBeforeClass and killed in tearDownAfterClass by PID;
 * its output goes to a FILE (/tmp/g9-a4/mock-server.log), never through a
 * pipe (an orphan `php -S` holding a pipe write-end hangs the run).
 *
 * No real network, no real MCP server, no real tokens. The loopback
 * target is reachable only because this test file explicitly opts in with
 * `Http::allowPrivateIp(true)` for the duration of the run; the client
 * itself never disables SSRF protection.
 */
final class AiMcpE2eTest extends TestCase
{
    private const HOST = '127.0.0.1';

    private const PORT = 18903;

    /** @var resource|null */
    private static $server = null;

    private static string $logFile = '';

    /** @var array<int, string> */
    private static array $startedPids = [];

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();
        self::$logFile = sys_get_temp_dir() . '/g9-a4/mock-server.log';
        $logDir = dirname(self::$logFile);
        if (!is_dir($logDir)) {
            mkdir($logDir, 0777, true);
        }

        $fixture = dirname(__DIR__) . '/fixtures/mcp-mock-server.php';
        // stderr is redirected onto the stdout handle (not a second 'w'
        // open of the same file — two truncating handles would clobber
        // each other's offsets).
        // Null device is platform-specific: /dev/null does not exist on
        // Windows, where proc_open fails outright (3 Dec 2026: the mock
        // MCP server never started on windows-latest).
        $nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['file', $nul, 'r'],
            1 => ['file', self::$logFile, 'w'],
            2 => ['redirect', 1],
        ];
        // Array form: no `/bin/sh -c` wrapper, so the proc resource PID
        // IS the php server process and proc_terminate() kills it directly.
        // (String form spawns a shell whose child survives the terminate
        // and leaks the port.)
        $command = [PHP_BINARY, '-S', self::HOST . ':' . (string) self::PORT, $fixture];
        $process = proc_open($command, $descriptors, $pipes, dirname(__DIR__, 2));
        if (!is_resource($process)) {
            self::fail('Could not start the mock MCP server.');
        }
        self::$server = $process;
        $status = proc_get_status($process);
        if (isset($status['pid'])) {
            self::$startedPids[] = (string) $status['pid'];
        }

        // Wait for the socket to accept connections (max ~5s).
        $ready = false;
        for ($i = 0; $i < 50; $i++) {
            $socket = @fsockopen(self::HOST, self::PORT, $errno, $errstr, 0.1);
            if (is_resource($socket)) {
                fclose($socket);
                $ready = true;
                break;
            }
            usleep(100000);
        }
        if (!$ready) {
            self::tearDownAfterClass();
            self::fail('Mock MCP server did not become ready on ' . self::HOST . ':' . self::PORT . '.');
        }
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$server)) {
            proc_terminate(self::$server);
            proc_close(self::$server);
            self::$server = null;
        }
        parent::tearDownAfterClass();
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::allowPrivateIp(true);
    }

    protected function tearDown(): void
    {
        Http::allowPrivateIp(false);
        parent::tearDown();
    }

    private function client(): McpClient
    {
        return new McpClient('http://' . self::HOST . ':' . self::PORT);
    }

    public function testInitializeHandshakeE2e(): void
    {
        $result = $this->client()->initialize();

        $this->assertSame('2024-11-05', $result['protocolVersion']);
        $this->assertSame('siro-mcp-mock', $result['serverInfo']['name']);
    }

    public function testListToolsE2e(): void
    {
        $tools = $this->client()->listTools();

        $names = array_column($tools, 'name');
        $this->assertContains('echo', $names);
        $this->assertContains('list_routes', $names);
    }

    public function testCallToolEchoE2e(): void
    {
        $result = $this->client()->callTool('echo', ['message' => 'hello']);

        $this->assertFalse($result['isError']);
        $this->assertSame('{"message":"hello"}', $result['content'][0]['text']);
    }

    public function testAuthHeaderSentE2e(): void
    {
        $authed = $this->client()->withAuth(['type' => 'bearer', 'token' => 'e2e-token']);
        $result = $authed->callTool('echo', []);

        $this->assertTrue($result['auth_header_present']);

        $plain = $this->client()->callTool('echo', []);
        $this->assertFalse($plain['auth_header_present']);
    }

    public function testUnknownToolErrorE2e(): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/Unknown tool: nope/');
        $this->client()->callTool('nope');
    }
}
