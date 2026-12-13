<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Commands\ApiWhyCommand;
use Siro\Core\Commands\DebugLastCommand;

/**
 * UAT 2026-12-13: api:why alone answered 11/24 diagnostic facts — no
 * request/response body, N+1 read from an in-process counter that is
 * always empty in the CLI, and no cause/fix for 403/429 traces without
 * an exception.
 */
final class WhyTraceDisplayTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->basePath = sys_get_temp_dir() . '/siro_why_' . uniqid();
        mkdir($this->basePath . '/storage/logs/traces', 0777, true);
    }

    protected function tearDown(): void
    {
        $dir = $this->basePath . '/storage/logs/traces';
        foreach (glob($dir . '/*.json') ?: [] as $f) {
            unlink($f);
        }
        @rmdir($dir);
        @rmdir($this->basePath . '/storage/logs');
        @rmdir($this->basePath . '/storage');
        @rmdir($this->basePath);
        parent::tearDown();
    }

    /** @param array<string, mixed> $data */
    private function writeTrace(string $id, array $data): void
    {
        file_put_contents(
            $this->basePath . '/storage/logs/traces/' . $id . '.json',
            (string) json_encode($data)
        );
    }

    private function runApiWhy(string $method, string $path): string
    {
        ob_start();
        try {
            (new ApiWhyCommand($this->basePath))->run([$method, $path]);
            return (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
    }

    public function testWhyShowsBodiesAndValidationCause(): void
    {
        $this->writeTrace('siro_why422', [
            'method' => 'POST', 'path' => '/api/orders', 'status' => 422, 'time_ms' => 3.0,
            'request_body' => '{"name":"x","qty":0,"password":"[REDACTED]"}',
            'response_body' => '{"success":false,"message":"Validation failed",'
                . '"meta":{"errors":{"qty":["Qty must be at least 1"]}}}',
        ]);
        $out = $this->runApiWhy('POST', '/api/orders');
        self::assertStringContainsString('Request Body', $out);
        self::assertStringContainsString('"qty": 0', $out);
        self::assertStringContainsString('Response Body', $out);
        self::assertStringContainsString('Qty must be at least 1', $out);
        self::assertStringContainsString('Possible Cause', $out);
        self::assertStringContainsString('Suggested Fix', $out);
    }

    public function testWhyDetectsNPlusOneFromTraceQueries(): void
    {
        $queries = [];
        for ($i = 1; $i <= 12; $i++) {
            $queries[] = [
                'sql' => 'SELECT id, name FROM items WHERE id = ?',
                'bindings' => [$i],
                'time_ms' => 0.5,
                'rows' => 1,
            ];
        }
        $this->writeTrace('siro_whyn1', [
            'method' => 'GET', 'path' => '/api/nplus1', 'status' => 200, 'time_ms' => 9.0,
            'queries' => $queries,
        ]);
        $out = $this->runApiWhy('GET', '/api/nplus1');
        self::assertStringContainsString('12 queries', $out);
        self::assertStringContainsString('N+1', $out);
        self::assertStringContainsString('12x same query shape', $out);
        self::assertStringContainsString('bindings: [1]', $out);
    }

    public function testWhyCauseFor403And429WithoutException(): void
    {
        $this->writeTrace('siro_why403', [
            'method' => 'GET', 'path' => '/api/admin-only', 'status' => 403, 'time_ms' => 2.0,
            'timestamp_us' => 2000000,
        ]);
        $out = $this->runApiWhy('GET', '/api/admin-only');
        self::assertStringContainsString('Possible Cause', $out);
        self::assertStringContainsString('role or permission', $out);

        $this->writeTrace('siro_why429', [
            'method' => 'GET', 'path' => '/api/throttled', 'status' => 429, 'time_ms' => 1.0,
            'timestamp_us' => 3000000,
        ]);
        $out = $this->runApiWhy('GET', '/api/throttled');
        self::assertStringContainsString('Possible Cause', $out);
        self::assertStringContainsString('Rate limit exceeded', $out);
        self::assertStringContainsString('Suggested Fix', $out);
    }

    public function testWhyShowsSideEffects(): void
    {
        $this->writeTrace('siro_whyfx', [
            'method' => 'POST', 'path' => '/api/side-effect', 'status' => 201, 'time_ms' => 20.0,
            'outbound_http' => [[
                'method' => 'POST', 'url' => 'http://127.0.0.1:18099/api/webhook-sink',
                'status' => 200, 'duration_ms' => 5.0, 'error' => '',
            ]],
            'queue_jobs' => [['job' => 'App\\Jobs\\PingJob', 'source_trace_id' => 'x', 'dispatched_at' => 'now']],
            'mail_sent' => [['to' => 'u***@example.com', 'subject' => 'UAT side effect', 'sent_at' => 'now']],
        ]);
        ob_start();
        try {
            (new DebugLastCommand($this->basePath))->run([]);
            $out = (string) ob_get_clean();
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        self::assertStringContainsString('Outbound HTTP', $out);
        self::assertStringContainsString('webhook-sink', $out);
        self::assertStringContainsString('Queue Jobs', $out);
        self::assertStringContainsString('PingJob', $out);
        self::assertStringContainsString('Mail Sent', $out);
        self::assertStringContainsString('u***@example.com', $out);
    }
}
