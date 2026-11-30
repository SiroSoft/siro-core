<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Logger;

/**
 * Regression tests for audit finding H4 (HIGH): logger redaction was broken
 * in four places — the sanitize() gate never fired on api_key/secret_key
 * ('_' is a word character, so \b never matches), sanitizeJsonBody() only
 * redacted `token` among the api-key variants, sanitizeHeaders() missed
 * `Api-Key`, debug()/security() contexts were json_encoded raw, trace()
 * leaked form-encoded bodies verbatim, and security() never sanitized.
 *
 * These tests FAIL on the base commit (verified by stashing the fix) and
 * PASS after it.
 */
final class LoggerRedactionTest extends TestCase
{
    private string $basePath;
    private string $logDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->basePath = sys_get_temp_dir() . '/siro_log_redact_' . uniqid();
        $this->logDir = $this->basePath . '/storage/logs';
        mkdir($this->logDir, 0777, true);
        putenv('LOG_RETENTION_DAYS=30');
        putenv('LOG_LEVEL=debug');
        Logger::boot($this->basePath);
    }

    protected function tearDown(): void
    {
        Logger::reset();
        $this->removeDir($this->basePath);
        putenv('LOG_RETENTION_DAYS');
        putenv('LOG_LEVEL');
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

    private function dailyLog(string $type): string
    {
        return $this->logDir . '/daily/' . date('Y-m') . '/' . $type . '-' . date('Y-m-d') . '.log';
    }

    private function readDailyLog(string $type): string
    {
        $file = $this->dailyLog($type);
        $this->assertFileExists($file);
        return (string) file_get_contents($file);
    }

    private function readTrace(string $traceId): string
    {
        $files = glob($this->logDir . '/traces/*/*/*/*/' . $traceId . '.json') ?: [];
        $this->assertNotEmpty($files, 'trace file for ' . $traceId . ' was not written');
        return (string) file_get_contents($files[0]);
    }

    public function testSanitizeRedactsApiKeyVariants(): void
    {
        foreach (['api_key=MARKER', 'apikey=MARKER', 'api-key=MARKER', 'secret_key=MARKER', 'key=MARKER'] as $input) {
            $clean = Logger::sanitize($input);
            $this->assertStringNotContainsString('MARKER', $clean, 'sanitize() leaked: ' . $input);
            $this->assertStringContainsString('[REDACTED]', $clean, 'sanitize() did not redact: ' . $input);
        }
    }

    public function testSanitizeJsonBodyRedactsApiKeyVariantsNested(): void
    {
        $clean = Logger::sanitizeJsonBody(
            '{"user":{"api_key":"MARKER","nested":{"apikey":"MARKER","apiKey":"MARKER",'
            . '"key":"MARKER","email":"a@b.com"}}}'
        );
        $this->assertStringNotContainsString('MARKER', $clean);
        $this->assertStringContainsString('a@b.com', $clean);
        $this->assertStringContainsString('[REDACTED]', $clean);
    }

    public function testSanitizeJsonBodyRedactsNonStringValuesUnderSensitiveKeys(): void
    {
        $clean = Logger::sanitizeJsonBody('{"otp":123456,"count":3}');
        $this->assertStringNotContainsString('123456', $clean);
        $this->assertStringContainsString('"count":3', $clean);
    }

    public function testSanitizeJsonBodyDoesNotRedactLookalikeKeys(): void
    {
        // Token-based matching: 'key' must not match 'monkey'/'keyboard',
        // 'pin' must not match 'shipping'.
        $clean = Logger::sanitizeJsonBody('{"monkey":"MARKER","keyboard":"MARKER","shipping":"MARKER"}');
        $this->assertStringContainsString('MARKER', $clean);
    }

    public function testSanitizeHeadersRedactsApiKey(): void
    {
        $headers = Logger::sanitizeHeaders(['Api-Key' => 'MARKER', 'X-Api-Key' => 'MARKER', 'X-Ok' => 'visible']);
        $this->assertSame('[REDACTED]', $headers['Api-Key']);
        $this->assertSame('[REDACTED]', $headers['X-Api-Key']);
        $this->assertSame('visible', $headers['X-Ok']);
    }

    public function testDebugContextIsRedactedOnDisk(): void
    {
        Logger::debug('login attempt', ['api_key' => 'MARKER', 'user' => 'bob']);
        $content = $this->readDailyLog('debug');
        $this->assertStringNotContainsString('MARKER', $content);
        $this->assertStringContainsString('bob', $content);
        $this->assertStringContainsString('[REDACTED]', $content);
    }

    public function testSecurityContextIsRedactedOnDisk(): void
    {
        Logger::security('auth.failed', ['token' => 'MARKER', 'ip' => '1.2.3.4']);
        $content = $this->readDailyLog('security');
        $this->assertStringNotContainsString('MARKER', $content);
        $this->assertStringContainsString('1.2.3.4', $content);
    }

    public function testSecurityEventIsSanitized(): void
    {
        Logger::security('auth.failed password=MARKER', []);
        $content = $this->readDailyLog('security');
        $this->assertStringNotContainsString('MARKER', $content);
        $this->assertStringContainsString('[REDACTED]', $content);
    }

    public function testTraceFormEncodedBodyIsRedactedOnDisk(): void
    {
        Logger::trace('trace-h4-form', [
            'request_body' => 'user=bob&api_key=MARKER&plan=free',
        ]);
        $content = $this->readTrace('trace-h4-form');
        $this->assertStringNotContainsString('MARKER', $content);
        $this->assertStringContainsString('user=bob', $content);
        $this->assertStringContainsString('plan=free', $content);
    }

    public function testTraceJsonBodyStillRedactedOnDisk(): void
    {
        Logger::trace('trace-h4-json', [
            'request_body' => '{"password":"MARKER","email":"a@b.com"}',
            'query_params' => ['apikey' => 'MARKER', 'page' => 1],
        ]);
        $content = $this->readTrace('trace-h4-json');
        $this->assertStringNotContainsString('MARKER', $content);
        $this->assertStringContainsString('a@b.com', $content);
    }

    public function testRequestLogRedactsPasswordQueryParams(): void
    {
        Logger::request('GET', '/login?password=MARKER&passwd=MARKER2&page=1', 200, 12.3);
        $content = $this->readDailyLog('request');
        $this->assertStringNotContainsString('MARKER', $content);
        $this->assertStringNotContainsString('MARKER2', $content);
        $this->assertStringContainsString('page=1', $content);
    }

    public function testSanitizeFormBodyPreservesNonSensitivePairs(): void
    {
        $clean = Logger::sanitizeJsonBody('user=bob&api_key=MARKER&plan=free');
        $this->assertStringNotContainsString('MARKER', $clean);
        $this->assertStringContainsString('user=bob', $clean);
        $this->assertStringContainsString('plan=free', $clean);
    }
}
