<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Logger\LoggerInstance;

/**
 * Retention cleanup must not scan every trace file on every request.
 * Measured 2026-12-31: with 2.3k trace files, TRACE_ENABLED on dropped
 * a mixed workload from ~155 to ~23 req/s because cleanOldTraces()
 * globbed + stat'ed the whole trace tree per request (the logger
 * instance is fresh per request under php -S / FPM). A marker file now
 * throttles cleanup to LOG_CLEAN_INTERVAL_SECONDS (default 3600).
 */
final class LoggerCleanupThrottleTest extends TestCase
{
    private string $baseDir = '';

    private string $traceDir = '';

    protected function setUp(): void
    {
        parent::setUp();
        unset($_ENV['LOG_CLEAN_INTERVAL_SECONDS']);
        putenv('LOG_CLEAN_INTERVAL_SECONDS');
        $this->baseDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_logger_throttle_' . uniqid('', true);
        mkdir($this->baseDir, 0777, true);
        $this->traceDir = $this->baseDir . '/storage/logs/traces';
    }

    protected function tearDown(): void
    {
        unset($_ENV['LOG_CLEAN_INTERVAL_SECONDS']);
        putenv('LOG_CLEAN_INTERVAL_SECONDS');
        $this->removeDir($this->baseDir);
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

    private function seedOldTrace(): string
    {
        $dir = $this->traceDir . '/2020/01/01/ab';
        mkdir($dir, 0777, true);
        $file = $dir . '/siro_oldtrace.json';
        file_put_contents($file, '{}');
        touch($file, time() - 40 * 86400);
        return $file;
    }

    public function testFirstTraceWriteCleansOldTracesAndWritesMarker(): void
    {
        $logger = new LoggerInstance();
        $logger->boot($this->baseDir);
        $old = $this->seedOldTrace();

        $logger->trace('siro_newtrace', ['path' => '/']);

        self::assertFileDoesNotExist($old);
        self::assertFileExists($this->traceDir . '/.last-trace-clean');
    }

    public function testFreshMarkerSkipsCleanupOnNextRequest(): void
    {
        $logger = new LoggerInstance();
        $logger->boot($this->baseDir);
        $logger->trace('siro_first', ['path' => '/']);
        $old = $this->seedOldTrace();

        // A fresh instance simulates the next HTTP request.
        $next = new LoggerInstance();
        $next->boot($this->baseDir);
        $next->trace('siro_second', ['path' => '/']);

        self::assertFileExists($old, 'cleanup must be throttled by the marker, not run per request');
    }

    public function testStaleMarkerAllowsCleanupAgain(): void
    {
        $logger = new LoggerInstance();
        $logger->boot($this->baseDir);
        $logger->trace('siro_first', ['path' => '/']);
        touch($this->traceDir . '/.last-trace-clean', time() - 7200);
        $old = $this->seedOldTrace();

        $next = new LoggerInstance();
        $next->boot($this->baseDir);
        $next->trace('siro_second', ['path' => '/']);

        self::assertFileDoesNotExist($old);
    }

    public function testZeroIntervalRestoresPerRequestCleanup(): void
    {
        $_ENV['LOG_CLEAN_INTERVAL_SECONDS'] = '0';
        $logger = new LoggerInstance();
        $logger->boot($this->baseDir);
        $logger->trace('siro_first', ['path' => '/']);
        $old = $this->seedOldTrace();

        $next = new LoggerInstance();
        $next->boot($this->baseDir);
        $next->trace('siro_second', ['path' => '/']);

        self::assertFileDoesNotExist($old);
    }
}
