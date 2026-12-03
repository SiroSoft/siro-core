<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use RuntimeException;
use Siro\Core\Ai\SseResponse;
use Siro\Core\Http;
use Siro\Core\Tests\TestCase;

final class AiStreamingTest extends TestCase
{
    private const PORT = 18901;

    private $serverProcess = null;

    protected function setUp(): void
    {
        parent::setUp();
        Http::allowPrivateIp(true);
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        Http::allowPrivateIp(false);
        parent::tearDown();
    }

    // --- SseResponse::parse ---

    public function testParseBasicEvents(): void
    {
        $body = "data: {\"a\":1}\n\ndata: {\"b\":2}\n\n";
        $events = SseResponse::parse($body);
        $this->assertCount(2, $events);
        $this->assertSame(null, $events[0]['event']);
        $this->assertSame('{"a":1}', $events[0]['data']);
        $this->assertSame('{"b":2}', $events[1]['data']);
    }

    public function testParseNamedEventAndCommentsAndDone(): void
    {
        $body = ": a comment line\n\nevent: message\ndata: hello\n\ndata: [DONE]\n\n";
        $events = SseResponse::parse($body);
        $this->assertCount(1, $events);
        $this->assertSame('message', $events[0]['event']);
        $this->assertSame('hello', $events[0]['data']);
    }

    public function testParseMultiLineDataJoinedWithNewline(): void
    {
        $body = "data: line one\ndata: line two\n\n";
        $events = SseResponse::parse($body);
        $this->assertCount(1, $events);
        $this->assertSame("line one\nline two", $events[0]['data']);
    }

    public function testParseCrlfAndMissingTrailingBlankLine(): void
    {
        $body = "data: one\r\n\r\ndata: two";
        $events = SseResponse::parse($body);
        $this->assertCount(2, $events);
        $this->assertSame('two', $events[1]['data']);
    }

    public function testParseIgnoresUnknownFieldsAndEmptyBody(): void
    {
        $this->assertSame([], SseResponse::parse(''));
        $events = SseResponse::parse("id: 42\nretry: 1000\ndata: ok\n\n");
        $this->assertCount(1, $events);
        $this->assertSame('ok', $events[0]['data']);
    }

    // --- SseResponse::extractText ---

    public function testExtractTextOpenAiDeltaAndPlainContent(): void
    {
        $events = SseResponse::parse(
            "data: {\"choices\":[{\"delta\":{\"content\":\"Hello \"}}]}\n\n"
            . "data: {\"content\":\"world\"}\n\n"
        );
        $this->assertSame('Hello world', SseResponse::extractText($events));
    }

    public function testExtractTextSkipsNonJsonAndEmptyDeltas(): void
    {
        $events = SseResponse::parse(
            "data: not-json\n\n"
            . "data: {\"choices\":[{\"delta\":{}}]}\n\n"
            . "data: {\"choices\":[{\"delta\":{\"content\":\"!\"}}]}\n\n"
        );
        $this->assertSame('!', SseResponse::extractText($events));
    }

    // --- Http::stream end-to-end against a local mock server ---

    public function testStreamReturnsFullBodyAndInvokesOnChunk(): void
    {
        $this->startServer();
        $chunks = [];
        $response = Http::stream(
            'POST',
            'http://127.0.0.1:' . self::PORT . '/stream',
            ['messages' => [['role' => 'user', 'content' => 'hi']], 'stream' => true],
            ['Content-Type' => 'application/json'],
            static function (string $chunk) use (&$chunks): void {
                $chunks[] = $chunk;
            }
        );

        $this->assertSame(200, $response->status());
        $this->assertStringContainsString('Hello', $response->body());
        $this->assertStringContainsString('[DONE]', $response->body());
        $this->assertNotSame([], $chunks);
        $this->assertSame($response->body(), implode('', $chunks));
        $this->assertSame('Hello world', SseResponse::extractText(SseResponse::parse($response->body())));
    }

    public function testStreamSurfacesHttpErrorStatus(): void
    {
        $this->startServer();
        $response = Http::stream('GET', 'http://127.0.0.1:' . self::PORT . '/error');
        $this->assertSame(500, $response->status());
        $this->assertSame('boom', $response->body());
    }

    public function testStreamSsrfProtectionStillBlocksPrivateIp(): void
    {
        Http::allowPrivateIp(false);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::stream('GET', 'http://127.0.0.1:' . self::PORT . '/stream');
    }

    // --- Mock server helpers ---

    private function startServer(): void
    {
        if ($this->serverProcess !== null) {
            return;
        }
        $log = sys_get_temp_dir() . '/g9-a2-server.log';
        $router = __DIR__ . '/../fixtures/sse-mock-server.php';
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
        // Wait until the port is actually free: php -S dies asynchronously
        // and a stale listener makes the next startServer() bind fail while
        // fsockopen still succeeds against the dying process.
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
