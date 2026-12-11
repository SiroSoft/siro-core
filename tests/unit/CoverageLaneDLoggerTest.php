<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Logger\LoggerInstance;

/**
 * Coverage for Logger/LoggerInstance: sanitize-config overrides, slow
 * request gating, disabled debug, trace sanitization, singular/plural
 * sensitive-key matching, main-log rotation, and the old-log / old-trace
 * cleanup sweeps.
 */
final class CoverageLaneDLoggerTest extends TestCase
{
    private string $baseDir = '';

    private string $logDir = '';

    /** @var array<string, string|false|null> */
    private array $savedEnv = [];

    /** @var array<string, string|false|null> */
    private array $savedServerEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedEnv = [];
        $this->savedServerEnv = [];
        foreach (['LOG_RETENTION_DAYS', 'DB_SLOW_QUERY_THRESHOLD', 'LOG_LEVEL', 'LOG_MAX_SIZE_MB'] as $key) {
            $this->savedEnv[$key] = $_ENV[$key] ?? null;
            $this->savedServerEnv[$key] = getenv($key);
        }
        $this->baseDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_cov_lane_d_logger_' . uniqid('', true);
        mkdir($this->baseDir, 0777, true);
        $this->logDir = $this->baseDir . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }
        foreach ($this->savedServerEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
        $this->removeDir($this->baseDir);
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $entry) {
            if (is_dir($entry)) {
                $this->removeDir($entry);
            } else {
                @unlink($entry);
            }
        }
        @rmdir($dir);
    }

    /** @param array<string, string> $vars */
    private function setEnv(array $vars): void
    {
        foreach ($vars as $key => $value) {
            $_ENV[$key] = $value;
            putenv($key . '=' . $value);
        }
    }

    private function bootedLogger(): LoggerInstance
    {
        $this->setEnv([
            'LOG_RETENTION_DAYS' => '1',
            'DB_SLOW_QUERY_THRESHOLD' => '100',
            'LOG_LEVEL' => 'debug',
            'LOG_MAX_SIZE_MB' => '100',
        ]);
        $logger = new LoggerInstance();
        $logger->boot($this->baseDir);
        return $logger;
    }

    public function testSetSanitizeConfigOverridesLists(): void
    {
        $logger = $this->bootedLogger();
        // Default config treats X-Custom-Secret as sensitive (token-based
        // header matching, canary gate 2026-12-11).
        $plain = $logger->sanitizeHeaders(['X-Custom-Secret' => 'abc123']);
        $this->assertSame('[REDACTED]', $plain['X-Custom-Secret']);
        // A custom config makes it sensitive.
        $logger->setSanitizeConfig([
            'headers' => ['x-custom-secret'],
            'body' => ['my-field'],
            'query' => ['my-code'],
        ]);
        $redacted = $logger->sanitizeHeaders(['X-Custom-Secret' => 'abc123', 'X-Ok' => 'fine']);
        $this->assertSame('[REDACTED]', $redacted['X-Custom-Secret']);
        $this->assertSame('fine', $redacted['X-Ok']);
        $body = $logger->sanitizeJsonBody((string) json_encode(['my-field' => 's3cr3t', 'other' => 'x']));
        $this->assertStringContainsString('[REDACTED]', $body);
        $this->assertStringNotContainsString('s3cr3t', $body);
    }

    public function testSlowRequestBelowThresholdWritesNothing(): void
    {
        $logger = $this->bootedLogger();
        $logger->slowRequest('GET', '/api/fast', 200, 50.0);
        $slowFile = $this->logDir . DIRECTORY_SEPARATOR . 'daily' . DIRECTORY_SEPARATOR . date('Y-m')
            . DIRECTORY_SEPARATOR . 'slow-' . date('Y-m-d') . '.log';
        $this->assertFileDoesNotExist($slowFile);
    }

    public function testSlowRequestAboveThresholdWrites(): void
    {
        $logger = $this->bootedLogger();
        $logger->slowRequest('GET', '/api/slow', 200, 250.0);
        $slowFile = $this->logDir . DIRECTORY_SEPARATOR . 'daily' . DIRECTORY_SEPARATOR . date('Y-m')
            . DIRECTORY_SEPARATOR . 'slow-' . date('Y-m-d') . '.log';
        $this->assertFileExists($slowFile);
        $this->assertStringContainsString('/api/slow', (string) file_get_contents($slowFile));
    }

    public function testDebugDisabledWritesNothing(): void
    {
        $this->setEnv([
            'LOG_RETENTION_DAYS' => '1',
            'DB_SLOW_QUERY_THRESHOLD' => '100',
            'LOG_LEVEL' => 'error',
            'LOG_MAX_SIZE_MB' => '100',
        ]);
        $logger = new LoggerInstance();
        $logger->boot($this->baseDir);
        $logger->debug('should not appear', ['k' => 'v']);
        $debugFile = $this->logDir . DIRECTORY_SEPARATOR . 'daily' . DIRECTORY_SEPARATOR . date('Y-m')
            . DIRECTORY_SEPARATOR . 'debug-' . date('Y-m-d') . '.log';
        $this->assertFileDoesNotExist($debugFile);
    }

    public function testDebugWithContextSanitizesSecrets(): void
    {
        $logger = $this->bootedLogger();
        $logger->debug('login attempt', ['password' => 'hunter2', 'user' => 'alice']);
        $debugFile = $this->logDir . DIRECTORY_SEPARATOR . 'daily' . DIRECTORY_SEPARATOR . date('Y-m')
            . DIRECTORY_SEPARATOR . 'debug-' . date('Y-m-d') . '.log';
        $content = (string) file_get_contents($debugFile);
        $this->assertStringContainsString('[REDACTED]', $content);
        $this->assertStringNotContainsString('hunter2', $content);
        $this->assertStringContainsString('alice', $content);
    }

    public function testTraceWithRequestHeadersSanitizes(): void
    {
        $logger = $this->bootedLogger();
        $logger->trace('trace-abc', [
            'request_headers' => ['Authorization' => 'Bearer xyz', 'X-Ok' => '1'],
            'request_body' => (string) json_encode(['token' => 't0k3n', 'ok' => 1]),
            'query_params' => ['api_key' => 'k', 'page' => '2'],
        ]);
        $traceFile = $this->logDir . DIRECTORY_SEPARATOR . 'traces' . DIRECTORY_SEPARATOR . date('Y')
            . DIRECTORY_SEPARATOR . date('m') . DIRECTORY_SEPARATOR . date('d')
            . DIRECTORY_SEPARATOR . substr(hash('xxh3', 'trace-abc'), 0, 2)
            . DIRECTORY_SEPARATOR . 'trace-abc.json';
        $this->assertFileExists($traceFile);
        $content = (string) file_get_contents($traceFile);
        $this->assertStringNotContainsString('Bearer xyz', $content);
        $this->assertStringNotContainsString('t0k3n', $content);
        $this->assertStringContainsString('[REDACTED]', $content);
        $this->assertStringContainsString('"page": "2"', $content);
    }

    public function testRequestRedactsSensitiveQueryButKeepsOthers(): void
    {
        $logger = $this->bootedLogger();
        $logger->request('GET', '/api/x?token=abc&foo=bar', 200, 12.5, '1.2.3.4', 'trace-9', 'TestAgent');
        $requestFile = $this->logDir . DIRECTORY_SEPARATOR . 'daily' . DIRECTORY_SEPARATOR . date('Y-m')
            . DIRECTORY_SEPARATOR . 'request-' . date('Y-m-d') . '.log';
        $content = (string) file_get_contents($requestFile);
        $this->assertStringContainsString('foo=bar', $content);
        $this->assertStringContainsString('token=[REDACTED]', $content);
        $this->assertStringNotContainsString('token=abc', $content);
        $this->assertStringContainsString('trace:trace-9', $content);
        $this->assertStringContainsString('ip:1.2.3.4', $content);
    }

    public function testSingularizePluralKeysAndEmptyFieldTokens(): void
    {
        $logger = $this->bootedLogger();
        $logger->setSanitizeConfig([
            'body' => ['category', 'pass'],
            'query' => ['---'],
        ]);
        // 'categories' singularizes to 'category'; 'passes' to 'pass'.
        $logger->debug('plural check', ['categories' => 'cat-secret', 'passes' => 'pass-secret']);
        $debugFile = $this->logDir . DIRECTORY_SEPARATOR . 'daily' . DIRECTORY_SEPARATOR . date('Y-m')
            . DIRECTORY_SEPARATOR . 'debug-' . date('Y-m-d') . '.log';
        $content = (string) file_get_contents($debugFile);
        $this->assertStringNotContainsString('cat-secret', $content);
        $this->assertStringNotContainsString('pass-secret', $content);
        // A field that tokenizes to nothing ('---') never matches: x stays.
        $logger->request('GET', '/api/y?x=1', 200, 1.0);
        $requestFile = $this->logDir . DIRECTORY_SEPARATOR . 'daily' . DIRECTORY_SEPARATOR . date('Y-m')
            . DIRECTORY_SEPARATOR . 'request-' . date('Y-m-d') . '.log';
        $this->assertStringContainsString('x=1', (string) file_get_contents($requestFile));
    }

    public function testSecurityWarningAndErrorWrite(): void
    {
        $logger = $this->bootedLogger();
        $logger->security('auth.failed', ['user' => 'mallory']);
        $logger->warning('watch out');
        $logger->error('boom happened');
        $monthDir = $this->logDir . DIRECTORY_SEPARATOR . 'daily' . DIRECTORY_SEPARATOR . date('Y-m');
        $this->assertStringContainsString(
            'auth.failed',
            (string) file_get_contents($monthDir . DIRECTORY_SEPARATOR . 'security-' . date('Y-m-d') . '.log')
        );
        $this->assertStringContainsString(
            'watch out',
            (string) file_get_contents($monthDir . DIRECTORY_SEPARATOR . 'warning-' . date('Y-m-d') . '.log')
        );
        $mainError = $this->logDir . DIRECTORY_SEPARATOR . 'main' . DIRECTORY_SEPARATOR . 'error.log';
        $this->assertFileExists($mainError);
        $this->assertStringContainsString('boom happened', (string) file_get_contents($mainError));
        $this->assertSame($this->logDir, $logger->getLogDir());
        $this->assertSame('a\\nb', $logger->escapeLog("a\nb"));
    }

    public function testMainLogRotatesWhenOverMaxFileSize(): void
    {
        $logger = $this->bootedLogger();
        $mainDir = $this->logDir . DIRECTORY_SEPARATOR . 'main';
        $mainFile = $mainDir . DIRECTORY_SEPARATOR . 'error.log';
        // Sparse 51MB file: logical size exceeds the 50MB rotation limit
        // without using 51MB of disk.
        $handle = fopen($mainFile, 'wb');
        $this->assertIsResource($handle);
        ftruncate($handle, 51 * 1024 * 1024);
        fclose($handle);
        $logger->error('rotation trigger');
        $rotated = glob($mainDir . DIRECTORY_SEPARATOR . 'error.log.*');
        $this->assertNotEmpty($rotated);
        $this->assertIsString($rotated[0]);
        // The oversized file was renamed away (the trigger line went with it);
        // a fresh error.log only appears on the next write.
        $this->assertFileDoesNotExist($mainFile);
        $this->assertStringContainsString('rotation trigger', (string) file_get_contents($rotated[0]));
        $this->assertGreaterThan(50 * 1024 * 1024, (int) filesize($rotated[0]));
    }

    public function testCleanOldLogsDeletesExpiredAndEnforcesTotalSize(): void
    {
        $logger = $this->bootedLogger();
        $monthDir = $this->logDir . DIRECTORY_SEPARATOR . 'daily' . DIRECTORY_SEPARATOR . date('Y-m');
        $mainDir = $this->logDir . DIRECTORY_SEPARATOR . 'main';
        if (!is_dir($monthDir)) {
            mkdir($monthDir, 0777, true);
        }
        // Expired daily + main logs (retention is 1 day).
        $oldDaily = $monthDir . DIRECTORY_SEPARATOR . 'warning-2026-01-01.log';
        file_put_contents($oldDaily, 'old daily');
        touch($oldDaily, time() - 2 * 86400);
        $oldMain = $mainDir . DIRECTORY_SEPARATOR . 'old-error.log';
        file_put_contents($oldMain, 'old main');
        touch($oldMain, time() - 2 * 86400);
        // Recent daily log (kept, counted toward the total).
        $recentDaily = $monthDir . DIRECTORY_SEPARATOR . 'warning-' . date('Y-m-d') . '.log';
        file_put_contents($recentDaily, 'recent');
        // Three recent 40MB sparse main logs (120MB total > 100MB cap):
        // the oldest must be evicted first.
        $big = [];
        foreach (['big1.log', 'big2.log', 'big3.log'] as $i => $name) {
            $path = $mainDir . DIRECTORY_SEPARATOR . $name;
            $handle = fopen($path, 'wb');
            $this->assertIsResource($handle);
            ftruncate($handle, 40 * 1024 * 1024);
            fclose($handle);
            touch($path, time() - (300 - $i * 100));
            $big[$name] = $path;
        }
        // An empty month dir is pruned too.
        $emptyMonth = $this->logDir . DIRECTORY_SEPARATOR . 'daily' . DIRECTORY_SEPARATOR . '1999-01';
        mkdir($emptyMonth, 0777, true);

        // First write on this instance runs the cleanup sweep.
        $logger->warning('cleanup trigger');

        $this->assertFileDoesNotExist($oldDaily);
        $this->assertFileDoesNotExist($oldMain);
        $this->assertFileExists($recentDaily);
        $this->assertFileDoesNotExist($big['big1.log']);
        $this->assertFileExists($big['big2.log']);
        $this->assertFileExists($big['big3.log']);
        $this->assertDirectoryDoesNotExist($emptyMonth);
    }

    public function testCleanOldTracesDeletesExpiredAndPrunesEmptyDirs(): void
    {
        $logger = $this->bootedLogger();
        $traceDir = $this->logDir . DIRECTORY_SEPARATOR . 'traces';
        // Expired trace hierarchy from 2020: file under a prefix dir and a
        // file directly under the day dir.
        $oldPrefixDir = $traceDir . DIRECTORY_SEPARATOR . '2020' . DIRECTORY_SEPARATOR . '01'
            . DIRECTORY_SEPARATOR . '01' . DIRECTORY_SEPARATOR . 'ab';
        mkdir($oldPrefixDir, 0777, true);
        $oldFile = $oldPrefixDir . DIRECTORY_SEPARATOR . 'old-trace.json';
        file_put_contents($oldFile, '{}');
        touch($oldFile, time() - 2 * 86400);
        $oldDayFile = $traceDir . DIRECTORY_SEPARATOR . '2020' . DIRECTORY_SEPARATOR . '01'
            . DIRECTORY_SEPARATOR . '01' . DIRECTORY_SEPARATOR . 'loose.json';
        file_put_contents($oldDayFile, '{}');
        touch($oldDayFile, time() - 2 * 86400);

        // First trace() on this instance runs the cleanup sweep.
        $logger->trace('fresh-trace', ['ok' => true]);

        $this->assertFileDoesNotExist($oldFile);
        $this->assertFileDoesNotExist($oldDayFile);
        $this->assertDirectoryDoesNotExist($oldPrefixDir);
        $this->assertDirectoryDoesNotExist(
            $traceDir . DIRECTORY_SEPARATOR . '2020' . DIRECTORY_SEPARATOR . '01' . DIRECTORY_SEPARATOR . '01'
        );
        $this->assertDirectoryDoesNotExist($traceDir . DIRECTORY_SEPARATOR . '2020' . DIRECTORY_SEPARATOR . '01');
        $this->assertDirectoryDoesNotExist($traceDir . DIRECTORY_SEPARATOR . '2020');
        // Today's trace was still written.
        $freshFile = $traceDir . DIRECTORY_SEPARATOR . date('Y') . DIRECTORY_SEPARATOR . date('m')
            . DIRECTORY_SEPARATOR . date('d') . DIRECTORY_SEPARATOR . substr(hash('xxh3', 'fresh-trace'), 0, 2)
            . DIRECTORY_SEPARATOR . 'fresh-trace.json';
        $this->assertFileExists($freshFile);
    }

    public function testCleanOldTracesReturnsEarlyWithoutTraceDir(): void
    {
        $logger = new LoggerInstance();
        $blocked = $this->baseDir . DIRECTORY_SEPARATOR . 'blocker';
        file_put_contents($blocked, 'not a directory');
        $ref = new \ReflectionClass($logger);
        $prop = $ref->getProperty('traceDir');
        $prop->setAccessible(true);
        $prop->setValue($logger, $blocked . DIRECTORY_SEPARATOR . 'traces');
        // trace() cannot write (no usable dir) and the sweep must bail out
        // instead of crashing.
        $logger->trace('no-dir-trace', ['ok' => true]);
        $this->assertDirectoryDoesNotExist($blocked . DIRECTORY_SEPARATOR . 'traces');
    }
}
