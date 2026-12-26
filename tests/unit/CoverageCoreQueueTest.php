<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Cache\CacheInstance;
use Siro\Core\Database;
use Siro\Core\Env;
use Siro\Core\Queue;
use Siro\Core\QueueInterface;
use Siro\Core\Queue\RedisQueueDriver;
use Siro\Core\Tests\CoverageCore\CovLaneBDbUnregJob;
use Siro\Core\Tests\CoverageCore\CovLaneBFailJob;
use Siro\Core\Tests\CoverageCore\CovLaneBPlainJob;
use Siro\Core\Tests\CoverageCore\CovLaneBRedisFailJob;
use Siro\Core\Tests\CoverageCore\CovLaneBRedisJob;
use Siro\Core\Tests\CoverageCore\CovLaneBRedisSuccessJob;
use Siro\Core\Tests\CoverageCore\CovLaneBRedisUnregJob;
use Siro\Core\Tests\CoverageCore\CovLaneBSuccessJob;

/**
 * Lane B coverage: Queue DB driver paths, Redis driver paths,
 * work/retry/dead-letter logic, dashboard and timeout helpers.
 */
final class CoverageCoreQueueTest extends TestCase
{
    private string|false $origQueueDriverEnv;
    private mixed $origQueueDriverServer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->origQueueDriverEnv = getenv('QUEUE_DRIVER');
        $this->origQueueDriverServer = $_ENV['QUEUE_DRIVER'] ?? null;
        $_ENV['QUEUE_DRIVER'] = 'db';
        putenv('QUEUE_DRIVER=db');
        Env::reset();
        Database::purgeAll();
        Database::setInstance(null);
        Database::configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'charset' => 'utf8mb4',
            'slow_query_threshold' => 500,
        ]);
        Database::execute('CREATE TABLE jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            job TEXT NOT NULL,
            data TEXT,
            attempts INTEGER DEFAULT 0,
            max_attempts INTEGER DEFAULT 3,
            priority INTEGER DEFAULT 0,
            timeout INTEGER DEFAULT 60,
            available_at INTEGER NOT NULL,
            locked_until INTEGER,
            created_at TEXT
        )');
        Database::execute('CREATE TABLE failed_jobs (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            job TEXT NOT NULL,
            data TEXT,
            error TEXT,
            failed_at TEXT
        )');
        Queue::reset();
        CovLaneBSuccessJob::$handled = [];
        CovLaneBRedisSuccessJob::$handled = [];
    }

    protected function tearDown(): void
    {
        $this->cleanupRedisMarker('CovLaneB');
        if ($this->origQueueDriverEnv === false) {
            putenv('QUEUE_DRIVER');
        } else {
            putenv('QUEUE_DRIVER=' . $this->origQueueDriverEnv);
        }
        if ($this->origQueueDriverServer === null) {
            unset($_ENV['QUEUE_DRIVER']);
        } else {
            $_ENV['QUEUE_DRIVER'] = $this->origQueueDriverServer;
        }
        Database::purgeAll();
        Database::setInstance(null);
        Queue::reset();
        CovLaneBSuccessJob::$handled = [];
        CovLaneBRedisSuccessJob::$handled = [];
        parent::tearDown();
    }

    private function setQueueDriver(string $driver): void
    {
        $_ENV['QUEUE_DRIVER'] = $driver;
        putenv('QUEUE_DRIVER=' . $driver);
    }

    /** @param array<string, mixed> $overrides */
    private function insertJobRow(array $overrides = []): int
    {
        $row = array_merge([
            'job' => CovLaneBSuccessJob::class,
            'data' => '{}',
            'attempts' => 0,
            'max_attempts' => 3,
            'priority' => 0,
            'timeout' => 60,
            'available_at' => time(),
            'locked_until' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ], $overrides);
        Database::table('jobs')->insert($row);
        $id = Database::connection()->lastInsertId();
        return (int) $id;
    }

    /** @param array<string, mixed> $overrides */
    private function insertFailedRow(array $overrides = []): int
    {
        $row = array_merge([
            'job' => CovLaneBSuccessJob::class,
            'data' => '{"a":1}',
            'error' => 'boom',
            'failed_at' => date('Y-m-d H:i:s'),
        ], $overrides);
        Database::table('failed_jobs')->insert($row);
        return (int) Database::connection()->lastInsertId();
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function str(array $row, string $key): string
    {
        $value = $row[$key] ?? '';
        \PHPUnit\Framework\Assert::assertIsString($value);
        return $value;
    }

    private static function invokeStatic(string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod(Queue::class, $method);
        $m->setAccessible(true);
        return $m->invoke(null, ...$args);
    }

    private function redis(): ?\Redis
    {
        return CacheInstance::getRedisConnection();
    }

    private function cleanupRedisMarker(string $marker): void
    {
        $r = $this->redis();
        if ($r === null) {
            return;
        }
        foreach ((array) $r->lRange('siro:queue:default', 0, -1) as $item) {
            if (is_string($item) && str_contains($item, $marker)) {
                $r->lRem('siro:queue:default', $item, 0);
            }
        }
        foreach ((array) $r->zRange('siro:queue:default:delayed', 0, -1) as $item) {
            if (is_string($item) && str_contains($item, $marker)) {
                $r->zRem('siro:queue:default:delayed', $item);
            }
        }
        foreach ((array) $r->lRange('siro:queue:default:dead', 0, -1) as $item) {
            if (is_string($item) && str_contains($item, $marker)) {
                $r->lRem('siro:queue:default:dead', $item, 0);
            }
        }
    }

    private function requireEmptyRedisQueue(): void
    {
        $r = $this->redis();
        if ($r === null) {
            $this->markTestSkipped('Redis unavailable.');
        }
        if (
            (int) $r->lLen('siro:queue:default') !== 0
            || (int) $r->zCard('siro:queue:default:delayed') !== 0
        ) {
            $this->markTestSkipped('Redis default queue busy (parallel lane?).');
        }
    }

    private function redisDelayedContains(string $needle): bool
    {
        $r = $this->redis();
        if ($r === null) {
            return false;
        }
        foreach ((array) $r->zRange('siro:queue:default:delayed', 0, -1) as $item) {
            if (is_string($item) && str_contains($item, $needle)) {
                return true;
            }
        }
        return false;
    }

    private function redisDeadContains(string $needle): bool
    {
        $r = $this->redis();
        if ($r === null) {
            return false;
        }
        foreach ((array) $r->lRange('siro:queue:default:dead', 0, -1) as $item) {
            if (is_string($item) && str_contains($item, $needle)) {
                return true;
            }
        }
        return false;
    }

    // ── push validation / driver selection ──────────────────────────

    public function testPushRejectsEmptyAndMalformedJobNames(): void
    {
        foreach (['', '   ', '9lives', 'Foo Bar', 'Foo-Bar', 'Foo::Bar'] as $bad) {
            try {
                Queue::push($bad, []);
                $this->fail("Expected InvalidArgumentException for job name '{$bad}'.");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Queue job name', $e->getMessage());
            }
        }
    }

    public function testPushAcceptsLeadingBackslashName(): void
    {
        Queue::fake();
        Queue::push('\\' . CovLaneBSuccessJob::class, ['x' => 1]);
        $jobs = Queue::getFakedJobs();
        $this->assertCount(1, $jobs);
        $this->assertSame('\\' . CovLaneBSuccessJob::class, $jobs[0]['job']);
    }

    public function testPushRejectsNonEncodableData(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('JSON-encodable');
        Queue::push(CovLaneBSuccessJob::class, ['x' => INF]);
    }

    public function testValidateAndRetryableJobName(): void
    {
        $caught = 0;
        foreach (['', '   ', '9bad', 'Bad Name'] as $bad) {
            try {
                self::invokeStatic('validateJobName', $bad);
                $this->fail("Expected InvalidArgumentException for '{$bad}'.");
            } catch (\InvalidArgumentException) {
                $caught++;
            }
            $this->assertFalse(self::invokeStatic('isRetryableJobName', $bad));
        }
        $this->assertSame(4, $caught);
        self::invokeStatic('validateJobName', 'Foo\\Bar_Baz1');
        $this->assertTrue(self::invokeStatic('isRetryableJobName', 'Foo\\Bar_Baz1'));
    }

    public function testDriverNameDbAndRedis(): void
    {
        $this->assertSame('db', Queue::driverName());
        $this->setQueueDriver('redis');
        // driverName() falls back to 'db' when Redis is unreachable
        // (by design); only assert 'redis' with a live server.
        $expected = $this->redis() !== null ? 'redis' : 'db';
        $this->assertSame($expected, Queue::driverName());
    }

    public function testGetRedisDriverAvailable(): void
    {
        if ($this->redis() === null) {
            $this->markTestSkipped('Redis unavailable.');
        }
        $driver = self::invokeStatic('getRedisDriver');
        $this->assertInstanceOf(RedisQueueDriver::class, $driver);
        $this->assertTrue($driver->isAvailable());
    }

    public function testEffectiveMaxAttempts(): void
    {
        $this->assertSame(5, self::invokeStatic('effectiveMaxAttempts', 5));
        $this->assertSame(3, self::invokeStatic('effectiveMaxAttempts', 'abc'));
        $this->assertSame(3, self::invokeStatic('effectiveMaxAttempts', null));
        Queue::setMaxAttemptsOverride(2);
        $this->assertSame(2, self::invokeStatic('effectiveMaxAttempts', 5));
        Queue::setMaxAttemptsOverride(0);
        $this->assertSame(1, self::invokeStatic('effectiveMaxAttempts', 5));
        Queue::setMaxAttemptsOverride(null);
        $this->assertSame(5, self::invokeStatic('effectiveMaxAttempts', 5));
    }

    public function testCalculateBackoff(): void
    {
        $this->assertSame(5, self::invokeStatic('calculateBackoff', 1));
        $this->assertSame(10, self::invokeStatic('calculateBackoff', 2));
        $this->assertSame(20, self::invokeStatic('calculateBackoff', 3));
        $this->assertSame(40, self::invokeStatic('calculateBackoff', 4));
        $this->assertSame(300, self::invokeStatic('calculateBackoff', 10));
    }

    public function testRegisterAndIsJobAllowed(): void
    {
        $this->assertFalse(Queue::isJobAllowed(CovLaneBPlainJob::class));
        Queue::registerJob(CovLaneBPlainJob::class);
        $this->assertTrue(Queue::isJobAllowed(CovLaneBPlainJob::class));
    }

    // ── DB work() paths ─────────────────────────────────────────────

    public function testWorkEmptyQueueReturnsFalse(): void
    {
        $this->assertFalse(Queue::work());
    }

    public function testWorkSuccessDeletesJob(): void
    {
        Queue::registerJob(CovLaneBSuccessJob::class);
        Queue::push(CovLaneBSuccessJob::class, ['k' => 'v']);
        $this->assertTrue(Queue::work());
        $this->assertSame([['k' => 'v']], CovLaneBSuccessJob::$handled);
        $this->assertSame(0, Queue::pendingCount());
    }

    public function testWorkMalformedListPayloadDeadLetters(): void
    {
        Queue::registerJob(CovLaneBSuccessJob::class);
        $this->insertJobRow(['data' => '[1,2,3]']);
        $this->assertTrue(Queue::work());
        $this->assertSame([], CovLaneBSuccessJob::$handled);
        $this->assertSame(0, Queue::pendingCount());
        $this->assertSame(1, Queue::failedCount());
        $failed = Queue::getFailedJobs();
        $this->assertStringContainsString('Malformed queue payload', self::str($failed[0], 'error'));
        $this->assertSame('[1,2,3]', $failed[0]['data']);
    }

    public function testWorkUnregisteredJobBacksOff(): void
    {
        Queue::push(CovLaneBDbUnregJob::class, ['x' => 1], 0, 0, 3);
        $this->assertTrue(Queue::work());
        // The row is re-queued with a 5s backoff, so it is not *pending*
        // yet — but it must still exist with attempts=1 and a future slot.
        $this->assertSame(1, Database::table('jobs')->count());
        $this->assertSame(0, Queue::pendingCount());
        $row = Database::first('SELECT * FROM jobs');
        $this->assertIsArray($row);
        $this->assertIsInt($row['attempts']);
        $this->assertSame(1, $row['attempts']);
        $this->assertNull($row['locked_until']);
        $this->assertIsInt($row['available_at']);
        $this->assertGreaterThan(time(), $row['available_at']);
    }

    public function testWorkUnregisteredJobDeadLettersAtMaxAttempts(): void
    {
        Queue::push(CovLaneBDbUnregJob::class, ['x' => 1], 0, 0, 1);
        $this->assertTrue(Queue::work());
        $this->assertSame(0, Queue::pendingCount());
        $this->assertSame(1, Queue::failedCount());
        $failed = Queue::getFailedJobs();
        $this->assertStringContainsString('not registered', self::str($failed[0], 'error'));
    }

    public function testWorkNonexistentJobClassDeadLetters(): void
    {
        Queue::registerJob('CovLaneBNoSuchJob');
        Queue::push('CovLaneBNoSuchJob', [], 0, 0, 1);
        $this->assertTrue(Queue::work());
        $failed = Queue::getFailedJobs();
        $this->assertCount(1, $failed);
        $this->assertStringContainsString('does not exist', self::str($failed[0], 'error'));
    }

    public function testWorkJobWithoutInterfaceDeadLetters(): void
    {
        Queue::registerJob(CovLaneBPlainJob::class);
        Queue::push(CovLaneBPlainJob::class, [], 0, 0, 1);
        $this->assertTrue(Queue::work());
        $failed = Queue::getFailedJobs();
        $this->assertCount(1, $failed);
        $this->assertStringContainsString('must implement QueueInterface', self::str($failed[0], 'error'));
    }

    public function testWorkFailingJobHonoursMaxAttemptsOverride(): void
    {
        Queue::registerJob(CovLaneBFailJob::class);
        Queue::setMaxAttemptsOverride(1);
        Queue::push(CovLaneBFailJob::class, [], 0, 0, 3);
        $this->assertTrue(Queue::work());
        $failed = Queue::getFailedJobs();
        $this->assertCount(1, $failed);
        $this->assertSame('covb boom', $failed[0]['error']);
    }

    public function testWorkUsesDefaultTimeoutForNonNumericTimeout(): void
    {
        Queue::registerJob(CovLaneBSuccessJob::class);
        $this->insertJobRow(['timeout' => 'abc', 'data' => '{"t":1}']);
        $this->assertTrue(Queue::work());
        $this->assertSame([['t' => 1]], CovLaneBSuccessJob::$handled);
    }

    public function testWorkReturnsFalseWhenClaimQueryFails(): void
    {
        Database::execute('DROP TABLE IF EXISTS jobs');
        $this->assertFalse(Queue::work());
    }

    public function testWorkAllDrainsQueue(): void
    {
        Queue::registerJob(CovLaneBSuccessJob::class);
        Queue::registerJob(CovLaneBFailJob::class);
        Queue::push(CovLaneBSuccessJob::class, ['n' => 1]);
        Queue::push(CovLaneBSuccessJob::class, ['n' => 2]);
        Queue::push(CovLaneBFailJob::class, [], 0, 0, 1);
        $this->assertSame(3, Queue::workAll(1));
        $this->assertSame(0, Queue::workAll(0));
        $this->assertCount(2, CovLaneBSuccessJob::$handled);
        $this->assertSame(1, Queue::failedCount());
    }

    // ── executeWithTimeout ──────────────────────────────────────────

    public function testExecuteWithTimeoutPastDeadlineThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('timed out before execution started');
        self::invokeStatic('executeWithTimeout', function (): void {
            $this->fail('must not run');
        }, time() - 1);
    }

    public function testExecuteWithTimeoutRunsFastJob(): void
    {
        $ran = false;
        self::invokeStatic('executeWithTimeout', static function () use (&$ran): void {
            $ran = true;
        }, time() + 60);
        $this->assertTrue($ran);
    }

    public function testExecuteWithTimeoutInterruptsSlowJob(): void
    {
        if (!extension_loaded('pcntl')) {
            $this->markTestSkipped('pcntl not available (Windows)');
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('timed out after 1s');
        self::invokeStatic('executeWithTimeout', static function (): void {
            sleep(5);
        }, time() + 1);
    }

    public function testExecuteWithTimeoutSetsTimeLimitWhenConfigured(): void
    {
        $old = ini_get('max_execution_time');
        ini_set('max_execution_time', '30');
        try {
            $ran = false;
            self::invokeStatic('executeWithTimeout', static function () use (&$ran): void {
                $ran = true;
            }, time() + 60);
            $this->assertTrue($ran);
        } finally {
            ini_set('max_execution_time', (string) $old);
        }
    }

    public function testIsPcntlTimeoutAvailable(): void
    {
        if (!extension_loaded('pcntl')) {
            $this->markTestSkipped('pcntl not available (Windows)');
        }
        $this->assertTrue(self::invokeStatic('isPcntlTimeoutAvailable'));
    }

    // ── counts / retry / flush / failed list ────────────────────────

    public function testPendingAndFailedCountsWithoutTablesReturnZero(): void
    {
        Database::purgeAll();
        Database::setInstance(null);
        $this->assertSame(0, Queue::pendingCount());
        $this->assertSame(0, Queue::failedCount());
    }

    public function testRetryFailedAllSkipsPoisonRows(): void
    {
        $this->insertFailedRow(['job' => CovLaneBSuccessJob::class, 'data' => '{"r":1}']);
        $this->insertFailedRow(['job' => '', 'data' => '{}']);
        $this->insertFailedRow(['job' => 'Bad Name', 'data' => '{}']);
        $this->assertTrue(Queue::retryFailed('all'));
        $this->assertSame(1, Queue::pendingCount());
        $this->assertSame(2, Queue::failedCount());
        $row = Database::first('SELECT * FROM jobs');
        $this->assertIsArray($row);
        $this->assertSame('{"r":1}', $row['data']);
    }

    public function testRetryFailedAllReturnsFalseWhenNothingRetryable(): void
    {
        $this->insertFailedRow(['job' => '', 'data' => '{}']);
        $this->assertFalse(Queue::retryFailed('all'));
        $this->assertSame(1, Queue::failedCount());
    }

    public function testRetryFailedSingle(): void
    {
        $id = $this->insertFailedRow(['job' => CovLaneBSuccessJob::class, 'data' => '{"s":9}']);
        $this->assertTrue(Queue::retryFailed($id));
        $this->assertSame(1, Queue::pendingCount());
        $this->assertSame(0, Queue::failedCount());
        $this->assertFalse(Queue::retryFailed(999999));
    }

    public function testRetryFailedSingleKeepsPoisonRow(): void
    {
        $id = $this->insertFailedRow(['job' => 'Not A Class!', 'data' => '{}']);
        $this->assertFalse(Queue::retryFailed($id));
        $this->assertSame(1, Queue::failedCount());
    }

    public function testRetryFailedDecodesJobDataVariants(): void
    {
        $idNull = $this->insertFailedRow(['job' => CovLaneBSuccessJob::class, 'data' => null]);
        $idBad = $this->insertFailedRow(['job' => CovLaneBSuccessJob::class, 'data' => 'not-json']);
        $idObj = $this->insertFailedRow(['job' => CovLaneBSuccessJob::class, 'data' => '{"z":3}']);
        $this->assertTrue(Queue::retryFailed($idNull));
        $this->assertTrue(Queue::retryFailed($idBad));
        $this->assertTrue(Queue::retryFailed($idObj));
        $rows = Database::select('SELECT data FROM jobs ORDER BY id ASC');
        $this->assertCount(3, $rows);
        $this->assertSame('[]', $rows[0]['data']);
        $this->assertSame('[]', $rows[1]['data']);
        $this->assertSame('{"z":3}', $rows[2]['data']);
    }

    public function testRetryFailedReturnsFalseWithoutTables(): void
    {
        Database::purgeAll();
        Database::setInstance(null);
        $this->assertFalse(Queue::retryFailed('all'));
    }

    public function testFlushFailedAndGetFailedJobs(): void
    {
        $this->insertFailedRow(['job' => 'JobA']);
        $this->insertFailedRow(['job' => 'JobB']);
        $this->insertFailedRow(['job' => 'JobC']);
        $all = Queue::getFailedJobs();
        $this->assertCount(3, $all);
        $this->assertSame('JobC', $all[0]['job']);
        $this->assertCount(1, Queue::getFailedJobs(1));
        $this->assertCount(1, Queue::getFailedJobs(0));
        $this->assertSame(3, Queue::flushFailed());
        $this->assertSame(0, Queue::failedCount());
    }

    // ── dashboard ───────────────────────────────────────────────────

    public function testDashboardHtmlWithoutTables(): void
    {
        Database::purgeAll();
        Database::setInstance(null);
        $html = Queue::dashboardHtml();
        $this->assertStringContainsString('Queue Dashboard', $html);
        $this->assertStringContainsString('Pending', $html);
        $this->assertStringContainsString('100%', $html);
    }

    public function testDashboardHtmlWithRows(): void
    {
        $this->insertJobRow(['job' => 'CovLaneBPending', 'attempts' => 0]);
        $this->insertJobRow([
            'job' => 'CovLaneBProcessing',
            'attempts' => 2,
            'locked_until' => time() + 3600,
        ]);
        $this->insertFailedRow(['job' => 'CovLaneBFailed']);
        $html = Queue::dashboardHtml();
        $this->assertStringContainsString('CovLaneBPending', $html);
        $this->assertStringContainsString('CovLaneBProcessing', $html);
        $this->assertStringContainsString('PENDING', $html);
        $this->assertStringContainsString('PROCESSING', $html);
        $this->assertStringContainsString('50%', $html);
        $this->assertStringContainsString('Avg Attempts', $html);
    }

    // ── fake mode ───────────────────────────────────────────────────

    public function testFakePushAndAssertions(): void
    {
        Queue::fake();
        Queue::push(CovLaneBSuccessJob::class, ['to' => 'a@x.io']);
        Queue::assertPushed(CovLaneBSuccessJob::class, fn (array $d): bool => $d['to'] === 'a@x.io');
        Queue::assertNotPushed(CovLaneBPlainJob::class);
        $this->assertCount(1, Queue::getFakedJobs());
    }

    // ── Redis driver paths ──────────────────────────────────────────

    public function testPushToRedisListAndDelayed(): void
    {
        $this->requireEmptyRedisQueue();
        $this->setQueueDriver('redis');
        Queue::push(CovLaneBRedisJob::class, ['marker' => 'covb-list'], 0);
        Queue::push(CovLaneBRedisJob::class, ['marker' => 'covb-delayed'], 120);
        $r = $this->redis();
        $this->assertNotNull($r);
        $list = array_values(array_filter(
            (array) $r->lRange('siro:queue:default', 0, -1),
            static fn ($i) => is_string($i) && str_contains($i, 'CovLaneBRedisJob')
        ));
        $this->assertCount(1, $list);
        $this->assertStringContainsString('covb-list', (string) $list[0]);
        $this->assertTrue($this->redisDelayedContains('covb-delayed'));
    }

    public function testWorkRedisEmptyQueueReturnsFalse(): void
    {
        $this->requireEmptyRedisQueue();
        $this->setQueueDriver('redis');
        $this->assertFalse(Queue::work());
    }

    public function testWorkRedisMalformedPayloadsDeadLetter(): void
    {
        $this->requireEmptyRedisQueue();
        $this->setQueueDriver('redis');
        $driver = new RedisQueueDriver();
        $driver->push('default', 'not-json-CovLaneB-payload');
        $this->assertTrue(Queue::work());
        $failed = Queue::getFailedJobs();
        $this->assertCount(1, $failed);
        $this->assertStringContainsString('invalid JSON', self::str($failed[0], 'error'));
        $this->assertTrue($this->redisDeadContains('not-json-CovLaneB-payload'));

        $driver->push('default', '[1,2,"CovLaneB"]');
        $this->assertTrue(Queue::work());
        $failed = Queue::getFailedJobs();
        $this->assertCount(2, $failed);
        $this->assertStringContainsString('JSON array', self::str($failed[0], 'error'));
        $this->assertTrue($this->redisDeadContains('[1,2,"CovLaneB"]'));
    }

    public function testWorkRedisValidJob(): void
    {
        $this->requireEmptyRedisQueue();
        $this->setQueueDriver('redis');
        Queue::registerJob(CovLaneBRedisSuccessJob::class);
        $payload = (string) json_encode([
            'job' => CovLaneBRedisSuccessJob::class,
            'data' => ['k' => 'v'],
            'attempts' => 0,
            'max_attempts' => 3,
            'timeout' => 60,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        (new RedisQueueDriver())->push('default', $payload);
        $this->assertTrue(Queue::work());
        $this->assertSame([['k' => 'v']], CovLaneBRedisSuccessJob::$handled);
    }

    public function testWorkRedisEmptyJobNameReleasesWithBackoff(): void
    {
        $this->requireEmptyRedisQueue();
        $this->setQueueDriver('redis');
        $payload = (string) json_encode([
            'job' => '',
            'data' => ['marker' => 'CovLaneB-empty-job'],
            'attempts' => 0,
            'max_attempts' => 3,
            'timeout' => 60,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        (new RedisQueueDriver())->push('default', $payload);
        $this->assertTrue(Queue::work());
        $this->assertTrue($this->redisDelayedContains('"job":""'));
        $this->assertTrue($this->redisDelayedContains('CovLaneB-empty-job'));
    }

    public function testWorkRedisFailingJobRetriesThenDeadLetters(): void
    {
        $this->requireEmptyRedisQueue();
        $this->setQueueDriver('redis');
        Queue::registerJob(CovLaneBRedisFailJob::class);
        $base = [
            'job' => CovLaneBRedisFailJob::class,
            'data' => [],
            'max_attempts' => 3,
            'timeout' => 60,
            'created_at' => date('Y-m-d H:i:s'),
        ];
        (new RedisQueueDriver())->push('default', (string) json_encode($base + ['attempts' => 0]));
        $this->assertTrue(Queue::work());
        // The payload is JSON-encoded, so backslashes in the FQCN are
        // doubled — search for the escaped form.
        $escapedJob = str_replace('\\', '\\\\', CovLaneBRedisFailJob::class);
        $this->assertTrue($this->redisDelayedContains($escapedJob));
        $this->assertTrue($this->redisDelayedContains('"attempts":1'));

        (new RedisQueueDriver())->push('default', (string) json_encode($base + ['attempts' => 2]));
        $this->assertTrue(Queue::work());
        $failed = Queue::getFailedJobs();
        $this->assertCount(1, $failed);
        $this->assertSame('covb boom', $failed[0]['error']);
    }

    public function testWorkRedisUnregisteredJobRetries(): void
    {
        $this->requireEmptyRedisQueue();
        $this->setQueueDriver('redis');
        $payload = (string) json_encode([
            'job' => CovLaneBRedisUnregJob::class,
            'data' => [],
            'attempts' => 0,
            'max_attempts' => 3,
            'timeout' => 60,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        (new RedisQueueDriver())->push('default', $payload);
        $this->assertTrue(Queue::work());
        $escapedJob = str_replace('\\', '\\\\', CovLaneBRedisUnregJob::class);
        $this->assertTrue($this->redisDelayedContains($escapedJob));
    }

    public function testDeadLetterPayloadDirect(): void
    {
        if ($this->redis() === null) {
            $this->markTestSkipped('Redis unavailable.');
        }
        $driver = new RedisQueueDriver();
        self::invokeStatic('deadLetterPayload', $driver, 'raw-CovLaneB-dead', 'covb test reason');
        $failed = Queue::getFailedJobs();
        $this->assertCount(1, $failed);
        $this->assertSame('', $failed[0]['job']);
        $this->assertSame('raw-CovLaneB-dead', $failed[0]['data']);
        $this->assertSame('covb test reason', $failed[0]['error']);
        $this->assertTrue($this->redisDeadContains('raw-CovLaneB-dead'));
    }
}
