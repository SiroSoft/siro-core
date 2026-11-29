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

    private ?int $serverPid = null;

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
        if ($this->serverPid !== null) {
            return;
        }
        $router = __DIR__ . '/../fixtures/sse-mock-server.php';
        $log = sys_get_temp_dir() . '/g9-a2-server.log';
        $attempts = 0;
        while ($attempts < 3) {
            $attempts++;
            $cmd = 'php8.4 -S 127.0.0.1:' . self::PORT
                . ' ' . escapeshellarg($router) . ' > ' . escapeshellarg($log) . ' 2>&1 & echo $!';
            $pid = (int) trim((string) shell_exec($cmd));
            $this->serverPid = $pid > 0 ? $pid : null;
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
        if ($this->serverPid === null) {
            return;
        }
        $pid = $this->serverPid;
        $this->serverPid = null;
        @shell_exec('kill ' . $pid . ' 2>/dev/null');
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
