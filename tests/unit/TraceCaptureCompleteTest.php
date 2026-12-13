<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\App;
use Siro\Core\Commands\DebugLastCommand;
use Siro\Core\Database;
use Siro\Core\Debug\TraceData;
use Siro\Core\Logger;
use Siro\Core\Mail;
use Siro\Core\Mail\MailProvider;
use Siro\Core\Queue;

/**
 * UAT replay/log/debug (2026-12-13) regressions: traces carried no SQL
 * queries at all (boot order), no queue/mail side effects, no binding
 * summary, and "latest trace" was arbitrary within the same second.
 */
final class TraceCaptureCompleteTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->basePath = sys_get_temp_dir() . '/siro_trace_capture_' . uniqid();
        mkdir($this->basePath . '/storage/logs/traces', 0777, true);
        mkdir($this->basePath . '/config', 0777, true);
        TraceData::reset();
    }

    protected function tearDown(): void
    {
        TraceData::reset();
        Mail::reset();
        Queue::reset();
        Logger::reset();
        Database::purgeAll();
        Database::setInstance(null);
        $this->removeDir($this->basePath);
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    public function testConfigureDoesNotDisableExplicitQueryCapture(): void
    {
        Database::configure(['driver' => 'sqlite', 'database' => ':memory:']);
        Database::enableQueryCapture(true);
        // Boot re-configures on every request; without an explicit
        // capture_queries key it must not clobber the enabled state.
        Database::configure(['driver' => 'sqlite', 'database' => ':memory:']);
        Database::select('SELECT 1 AS one');
        self::assertCount(1, Database::getCapturedQueries());
    }

    public function testExplicitCaptureQueriesFalseStillDisables(): void
    {
        Database::configure(['driver' => 'sqlite', 'database' => ':memory:']);
        Database::enableQueryCapture(true);
        Database::configure(['driver' => 'sqlite', 'database' => ':memory:', 'capture_queries' => false]);
        Database::select('SELECT 1 AS one');
        self::assertCount(0, Database::getCapturedQueries());
    }

    public function testSummarizeBindingsKeepsNumbersRedactsStrings(): void
    {
        $summary = App::summarizeBindings([42, 1.5, true, null, 'super-secret-value', ['a', 'b']]);
        self::assertSame(42, $summary[0]);
        self::assertSame(1.5, $summary[1]);
        self::assertTrue($summary[2]);
        self::assertNull($summary[3]);
        self::assertSame('[REDACTED string len=18]', $summary[4]);
        self::assertSame('[array count=2]', $summary[5]);
        self::assertStringNotContainsString('super-secret', (string) json_encode($summary));
    }

    public function testSanitizeTraceReducesRawLegacyBindings(): void
    {
        Logger::boot($this->basePath);
        $clean = Logger::sanitizeTraceData([
            'queries' => [[
                'sql' => 'SELECT * FROM users WHERE id = ? AND token = ?',
                'bindings' => [7, 'raw-secret-token-value'],
                'time_ms' => 1.0,
                'rows' => 1,
            ]],
        ]);
        $queries = $clean['queries'];
        self::assertIsArray($queries);
        $first = $queries[0];
        self::assertIsArray($first);
        self::assertSame([7, '[REDACTED string len=22]'], $first['bindings']);
    }

    public function testQueuePushRecordsTraceJob(): void
    {
        Database::configure(['driver' => 'sqlite', 'database' => ':memory:']);
        Database::execStatement(
            'CREATE TABLE jobs (id INTEGER PRIMARY KEY AUTOINCREMENT, job TEXT, data TEXT, attempts INT,'
            . ' max_attempts INT, priority INT, timeout INT, available_at INT, created_at TEXT)'
        );
        Queue::registerJob(SendMailJobStub::class);
        Queue::push(SendMailJobStub::class, ['n' => 1]);
        $all = TraceData::getAll();
        self::assertArrayHasKey('queue_jobs', $all);
        $jobs = $all['queue_jobs'];
        self::assertIsArray($jobs);
        self::assertCount(1, $jobs);
        $job = $jobs[0];
        self::assertIsArray($job);
        self::assertSame(SendMailJobStub::class, $job['job']);
    }

    public function testMailSendRecordsMaskedRecipient(): void
    {
        Mail::setProvider(new class implements MailProvider {
            /** @param array<string, mixed> $mail */
            public function send(array $mail): bool
            {
                return true;
            }
        });
        $sent = Mail::to('someone@example.com')->subject('Hello')->text('body')->send();
        self::assertTrue($sent);
        $all = TraceData::getAll();
        self::assertArrayHasKey('mail_sent', $all);
        $mails = $all['mail_sent'];
        self::assertIsArray($mails);
        $mail = $mails[0];
        self::assertIsArray($mail);
        self::assertSame('s***@example.com', $mail['to']);
        self::assertSame('Hello', $mail['subject']);
    }

    public function testWhyPicksNewestTraceWithinSameSecond(): void
    {
        $dir = $this->basePath . '/storage/logs/traces';
        $older = [
            'method' => 'GET', 'path' => '/api/old', 'status' => 200, 'time_ms' => 1.0,
            'timestamp' => '2026-12-13 15:00:00', 'timestamp_us' => 1000000,
        ];
        $newer = [
            'method' => 'GET', 'path' => '/api/boom', 'status' => 500, 'time_ms' => 2.0,
            'timestamp' => '2026-12-13 15:00:00', 'timestamp_us' => 1000500,
            'exception' => ['class' => 'RuntimeException', 'message' => 'boom-marker'],
        ];
        // Same mtime second for both; filename order would pick wrong.
        file_put_contents($dir . '/siro_zzz_old.json', (string) json_encode($older));
        file_put_contents($dir . '/siro_aaa_new.json', (string) json_encode($newer));
        $same = time();
        touch($dir . '/siro_zzz_old.json', $same);
        touch($dir . '/siro_aaa_new.json', $same);

        ob_start();
        try {
            $rc = (new DebugLastCommand($this->basePath))->run([]);
            $out = (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        self::assertSame(0, $rc);
        self::assertStringContainsString('/api/boom', $out);
        self::assertStringContainsString('boom-marker', $out);
    }
}

final class SendMailJobStub
{
    public function handle(mixed $data = null): void
    {
    }
}
