<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Ai\ChatSession;
use Siro\Core\Ai\SseResponse;
use Siro\Core\Http;
use Siro\Core\Tests\TestCase;

final class AiChatSessionTest extends TestCase
{
    private const PORT = 18901;

    private $serverProcess = null;

    protected function setUp(): void
    {
        parent::setUp();
        // FakeEchoProvider lives in tests/unit/ (lowercase), which the
        // PSR-4 autoloader (Siro\Core\Tests\ -> tests/) cannot resolve —
        // load it here, as AiMcpClientTest does for its fixtures, so the
        // file stays side-effect-free at the top level (PSR1).
        require_once __DIR__ . '/FakeEchoProvider.php';
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        Http::allowPrivateIp(false);
        parent::tearDown();
    }

    public function testAskAppendsUserAndAssistantMessages(): void
    {
        $session = new ChatSession(new FakeEchoProvider());
        $result = $session->ask('Hello');

        $this->assertSame('Echo: Hello', $result['content']);
        $this->assertSame('fake', $result['model']);
        $this->assertSame([
            ['role' => 'user', 'content' => 'Hello'],
            ['role' => 'assistant', 'content' => 'Echo: Hello'],
        ], $session->messages());
    }

    public function testAskAccumulatesAcrossTurns(): void
    {
        $session = new ChatSession(new FakeEchoProvider(), [
            ['role' => 'system', 'content' => 'Be brief.'],
        ]);
        $session->ask('One');
        $session->ask('Two');

        $messages = $session->messages();
        $this->assertCount(5, $messages);
        $this->assertSame('system', $messages[0]['role']);
        $this->assertSame('Echo: Two', $messages[4]['content']);
    }

    public function testAskPassesFullHistoryToProvider(): void
    {
        $provider = new FakeEchoProvider();
        $session = new ChatSession($provider);
        $session->ask('First');
        $session->ask('Second');

        $this->assertCount(3, $provider->lastMessages);
        $this->assertSame('First', $provider->lastMessages[0]['content']);
        $this->assertSame('Echo: First', $provider->lastMessages[1]['content']);
        $this->assertSame('Second', $provider->lastMessages[2]['content']);
    }

    public function testStreamAskWithoutUrlFallsBackToChatAndEmitsOneToken(): void
    {
        $session = new ChatSession(new FakeEchoProvider());
        $tokens = [];
        $result = $session->streamAsk('Hi', static function (string $token) use (&$tokens): void {
            $tokens[] = $token;
        });

        $this->assertSame(['Echo: Hi'], $tokens);
        $this->assertSame('Echo: Hi', $result['content']);
        $this->assertSame('assistant', $session->messages()[1]['role']);
    }

    public function testStreamAskViaSseEndpointStreamsDeltas(): void
    {
        $this->startServer();
        Http::allowPrivateIp(true);

        $session = new ChatSession(new FakeEchoProvider());
        $tokens = [];
        $result = $session->streamAsk('Hi', static function (string $token) use (&$tokens): void {
            $tokens[] = $token;
        }, ['stream_url' => 'http://127.0.0.1:' . self::PORT . '/stream']);

        $this->assertSame(['Hello ', 'world'], $tokens);
        $this->assertSame('Hello world', $result['content']);
        $this->assertSame('stop', $result['finish_reason']);
        $this->assertSame([
            ['role' => 'user', 'content' => 'Hi'],
            ['role' => 'assistant', 'content' => 'Hello world'],
        ], $session->messages());
        // The streamed body is itself valid SSE.
        $sse = "data: {\"choices\":[{\"delta\":{\"content\":\"Hello \"}}]}\n\n"
            . "data: {\"choices\":[{\"delta\":{\"content\":\"world\"}}]}\n\n";
        $this->assertSame('Hello world', SseResponse::extractText(SseResponse::parse($sse)));
    }

    public function testStreamAskReturnsModelFromOptions(): void
    {
        $this->startServer();
        Http::allowPrivateIp(true);

        $session = new ChatSession(new FakeEchoProvider());
        $tokens = [];
        $result = $session->streamAsk('Hi', static function (string $token) use (&$tokens): void {
            $tokens[] = $token;
        }, ['stream_url' => 'http://127.0.0.1:' . self::PORT . '/stream', 'model' => 'gpt-4o-mini']);

        $this->assertSame('Hello world', $result['content']);
        $this->assertSame('gpt-4o-mini', $result['model']);
        // SSE deltas carry no usage metadata, so usage stays zeroed.
        $this->assertSame(
            ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
            $result['usage']
        );
    }

    public function testStreamAskReturnsModelFromPayloadWhenNoOption(): void
    {
        $this->startServer();
        Http::allowPrivateIp(true);

        $session = new ChatSession(new FakeEchoProvider());
        $tokens = [];
        $result = $session->streamAsk('Hi', static function (string $token) use (&$tokens): void {
            $tokens[] = $token;
        }, [
            'stream_url' => 'http://127.0.0.1:' . self::PORT . '/stream',
            'payload' => ['model' => 'gpt-4o-mini', 'messages' => [], 'stream' => true],
        ]);

        $this->assertSame('gpt-4o-mini', $result['model']);
    }

    // --- Mock server helpers (same mock as AiStreamingTest) ---

    private function startServer(): void
    {
        if ($this->serverProcess !== null) {
            return;
        }
        $router = __DIR__ . '/../fixtures/sse-mock-server.php';
        $log = sys_get_temp_dir() . '/g9-a2-server.log';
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
