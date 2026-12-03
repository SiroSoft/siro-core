<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Siro\Core\Cache;
use Siro\Core\Cache\CacheInstance;
use Siro\Core\Database;
use Siro\Core\Env;
use Siro\Core\Logger;
use Siro\Core\Queue;
use Siro\Core\QueueInterface;
use Siro\Core\Schedule;
use Siro\Core\ScheduleTask;
use Throwable;

/**
 * Regression tests for the post-v1.6.1 queue lane (branch fix/post161-queue).
 *
 * - M16: Queue job timeout never enforced — executeWithTimeout() must
 *   actually interrupt an over-running job (pcntl_alarm path) and, when
 *   pcntl is unavailable, check the deadline after the job and warn.
 * - R1C-N3: withoutOverlapping() mutex is never released — Schedule::run()
 *   must release it in `finally` after the task runs (true de-overlap),
 *   while still blocking a genuinely concurrent run.
 * - G2: JSON-array queue payloads ([1,2,3]) must be dead-lettered
 *   immediately (Redis envelope, and the database data column), not
 *   retried until max attempts.
 *
 * Each test is written to FAIL on base af26606f and PASS after the fix
 * (see REPORT-queue.md for the fail-before evidence).
 */
final class Post161QueueTest extends TestCase
{
    private string $tmp = '';
    private string $dbFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/post161-queue/' . uniqid('', true);
        mkdir($this->tmp . '/storage/cache', 0775, true);
        $this->dbFile = $this->tmp . '/queue.sqlite';
        Env::reset();
        Database::purgeAll();
        Queue::reset();
        Cache::setInstance(null);
        Logger::boot($this->tmp);
        Post161CountingJob::$handled = 0;
        Post161CountingJob::$lastData = [];
    }

    protected function tearDown(): void
    {
        $this->cleanupRedisKeys();
        Cache::setInstance(null);
        Database::purgeAll();
        Queue::reset();
        Env::reset();
        putenv('QUEUE_DRIVER');
        putenv('CACHE_DRIVER');
        putenv('CACHE_PREFIX');
        unset($_ENV['QUEUE_DRIVER'], $_ENV['CACHE_DRIVER'], $_ENV['CACHE_PREFIX']);
        $this->removeDir($this->tmp);
        parent::tearDown();
    }

    // ---------------------------------------------------------------- M16 ---

    /** @return void */
    private static function executeWithTimeout(callable $fn, int $maxExecTime): void
    {
        $m = new ReflectionMethod(Queue::class, 'executeWithTimeout');
        $m->setAccessible(true);
        $m->invoke(null, $fn, $maxExecTime);
    }

    public function testM16TimeoutInterruptsOverRunningJob(): void
    {
        if (!extension_loaded('pcntl')) {
            $this->markTestSkipped('pcntl not available — the interrupt path cannot be tested');
        }
        $started = microtime(true);
        $thrown = null;
        try {
            self::executeWithTimeout(static function (): void {
                sleep(5);
            }, time() + 1);
        } catch (Throwable $e) {
            $thrown = $e;
        }
        $elapsed = microtime(true) - $started;
        $this->assertInstanceOf(
            \RuntimeException::class,
            $thrown,
            'an over-running job must be interrupted with a timeout exception'
        );
        $this->assertMatchesRegularExpression('/timed out/i', $thrown->getMessage());
        $this->assertLessThan(
            4.0,
            $elapsed,
            'the job must be interrupted near the 1 s deadline, not run the full 5 s'
        );
    }

    public function testM16FastJobCompletesAndLeavesNoAlarmBehind(): void
    {
        $ran = false;
        self::executeWithTimeout(static function () use (&$ran): void {
            $ran = true;
        }, time() + 30);
        $this->assertTrue($ran, 'a fast job must run to completion');
        // If the alarm leaked, this sleep would be cut short by SIGALRM
        // (default disposition: terminate) or throw from a stale handler.
        $started = microtime(true);
        sleep(2);
        $this->assertGreaterThanOrEqual(1.9, microtime(true) - $started, 'no stray alarm may fire after the job');
    }

    public function testM16AlreadyExpiredDeadlineThrowsBeforeRunning(): void
    {
        $ran = false;
        $thrown = null;
        try {
            self::executeWithTimeout(static function () use (&$ran): void {
                $ran = true;
            }, time() - 1);
        } catch (Throwable $e) {
            $thrown = $e;
        }
        $this->assertInstanceOf(\RuntimeException::class, $thrown);
        $this->assertFalse($ran, 'the job must not start once the deadline has passed');
    }

    public function testM16FallbackWithoutPcntlWarnsAfterTheJob(): void
    {
        $fixture = $this->tmp . '/m16-fallback-fixture.php';
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $code = <<<'PHP'
<?php
declare(strict_types=1);
require '__AUTOLOAD__';
use Siro\Core\Logger;
use Siro\Core\Queue;

$tmp = $argv[1];
Logger::boot($tmp);
$m = new ReflectionMethod(Queue::class, 'executeWithTimeout');
$m->setAccessible(true);
$started = microtime(true);
try {
    $m->invoke(null, static function (): void {
        sleep(3);
    }, time() + 1);
    echo "RETURNED\n";
} catch (Throwable $e) {
    echo 'THREW:' . $e->getMessage() . "\n";
}
echo 'ELAPSED:' . round(microtime(true) - $started, 1) . "\n";
$logFile = $tmp . '/storage/logs/daily/' . date('Y-m') . '/warning-' . date('Y-m-d') . '.log';
echo is_file($logFile) && str_contains((string) file_get_contents($logFile), 'timed out')
    ? "WARNING_LOGGED\n"
    : "WARNING_MISSING\n";
PHP;
        file_put_contents($fixture, str_replace('__AUTOLOAD__', $autoload, $code));
        // PHP_BINARY, not a hardcoded `php8.4` (absent on macOS/Windows
        // runners — this test failed there with empty output).
        $cmd = escapeshellarg(PHP_BINARY)
            . ' -d disable_functions=pcntl_alarm,pcntl_signal,pcntl_async_signals,pcntl_signal_get_handler '
            . escapeshellarg($fixture) . ' ' . escapeshellarg($this->tmp) . ' 2>&1';
        $output = (string) shell_exec($cmd);
        $this->assertStringContainsString('RETURNED', $output, 'without pcntl the job runs to completion: ' . $output);
        $this->assertMatchesRegularExpression('/ELAPSED:[23]/', $output, 'the job must run to completion: ' . $output);
        $this->assertStringContainsString(
            'WARNING_LOGGED',
            $output,
            'the missed deadline must be logged as a warning: ' . $output
        );
    }

    // -------------------------------------------------------------- R1C-N3 ---

    private function bootFileCache(): void
    {
        $_ENV['CACHE_DRIVER'] = 'file';
        putenv('CACHE_DRIVER=file');
        Cache::setInstance(new CacheInstance());
        Cache::boot($this->tmp);
    }

    public function testN3TaskRunsAgainAfterFinishing(): void
    {
        $this->bootFileCache();
        $schedule = new Schedule();
        $count = 0;
        $task = $schedule->call(static function () use (&$count): void {
            $count++;
        });
        $task->everyMinute()->name('post161-queue-n3')->withoutOverlapping();
        $schedule->run($this->tmp);
        $schedule->run($this->tmp);
        $this->assertSame(2, $count, 'a finished task must be able to run again — the mutex must be released');
        $this->assertFalse($task->isLocked(), 'no mutex may remain held after the run');
    }

    public function testN3OverlappingRunIsStillBlocked(): void
    {
        $this->bootFileCache();
        $holder = (new ScheduleTask('call', static function (): void {
        }))->everyMinute()->name('post161-queue-n3-block')->withoutOverlapping();
        $this->assertTrue($holder->markRun(time()), 'holder must acquire the mutex');

        $schedule = new Schedule();
        $ran = 0;
        $schedule->call(static function () use (&$ran): void {
            $ran++;
        })->everyMinute()->name('post161-queue-n3-block')->withoutOverlapping();
        $schedule->run($this->tmp);
        $this->assertSame(0, $ran, 'a concurrent run must still be skipped while the mutex is held');

        $holder->unlock();
        $schedule->run($this->tmp);
        $this->assertSame(1, $ran, 'after the mutex is released the task must run again');
    }

    public function testN3MutexReleasedEvenWhenTaskThrows(): void
    {
        $this->bootFileCache();
        $schedule = new Schedule();
        $schedule->call(static function (): void {
            throw new \RuntimeException('boom');
        })->everyMinute()->name('post161-queue-n3-throw')->withoutOverlapping();
        $schedule->run($this->tmp);

        $schedule2 = new Schedule();
        $ran = 0;
        $task2 = $schedule2->call(static function () use (&$ran): void {
            $ran++;
        });
        $task2->everyMinute()->name('post161-queue-n3-throw')->withoutOverlapping();
        $schedule2->run($this->tmp);
        $this->assertSame(1, $ran, 'the mutex must be released even when the task throws');
        $this->assertFalse($task2->isLocked(), 'no mutex may remain held after a throwing run');
    }

    // ------------------------------------------------------------------ G2 ---

    public function testG2RedisJsonArrayPayloadIsDeadLetteredImmediately(): void
    {
        $redis = $this->requireRedis();
        $this->configureDb();
        $this->useRedisQueueDriver();

        $raw = '[1,2,3]';
        $redis->lPush('siro:queue:default', $raw);
        $this->assertSame(1, (int) $redis->lLen('siro:queue:default'));

        $this->assertTrue(Queue::work(), 'work() consumed a payload, so it must not report an empty queue');
        $this->assertSame(0, (int) $redis->lLen('siro:queue:default'), 'array payload must not stay queued');
        $this->assertSame(1, (int) $redis->lLen('siro:queue:default:dead'), 'array payload must be dead-lettered');
        $this->assertSame($raw, $redis->lRange('siro:queue:default:dead', 0, 0)[0] ?? null);

        $failed = Database::select('SELECT * FROM failed_jobs');
        $this->assertCount(1, $failed, 'array payload must leave exactly one failed_jobs record');
        $this->assertSame($raw, $failed[0]['data'] ?? null);
        $this->assertStringContainsStringIgnoringCase('array', (string) ($failed[0]['error'] ?? ''));

        // No retry cycle: a second work() finds an empty queue and adds nothing.
        $this->assertFalse(Queue::work());
        $this->assertSame(1, Queue::failedCount());
    }

    public function testG2RedisEmptyJsonArrayEnvelopeIsDeadLettered(): void
    {
        $redis = $this->requireRedis();
        $this->configureDb();
        $this->useRedisQueueDriver();

        $redis->lPush('siro:queue:default', '[]');
        $this->assertTrue(Queue::work());
        $this->assertSame(1, (int) $redis->lLen('siro:queue:default:dead'), 'an empty array is not a job object');
        $this->assertSame(1, Queue::failedCount());
    }

    public function testG2RedisValidObjectPayloadStillRuns(): void
    {
        $redis = $this->requireRedis();
        $this->configureDb();
        $this->useRedisQueueDriver();
        Queue::registerJob(Post161CountingJob::class);

        $envelope = json_encode([
            'job' => Post161CountingJob::class,
            'data' => ['a' => 1],
            'attempts' => 0,
            'max_attempts' => 3,
            'timeout' => 60,
            'created_at' => date('Y-m-d H:i:s'),
        ]);
        $this->assertIsString($envelope);
        $redis->lPush('siro:queue:default', $envelope);
        $this->assertTrue(Queue::work());
        $this->assertSame(1, Post161CountingJob::$handled, 'a valid object payload must still run');
        $this->assertSame(['a' => 1], Post161CountingJob::$lastData);
        $this->assertSame(0, (int) $redis->lLen('siro:queue:default:dead'));
        $this->assertSame(0, Queue::failedCount());
    }

    public function testG2DbJsonArrayJobDataIsDeadLetteredImmediately(): void
    {
        $this->configureDb();
        Queue::registerJob(Post161CountingJob::class);
        Database::table('jobs')->insert([
            'job' => Post161CountingJob::class,
            'data' => '[1,2,3]',
            'attempts' => 0,
            'max_attempts' => 3,
            'priority' => 0,
            'timeout' => 60,
            'available_at' => time(),
            'locked_until' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->assertTrue(Queue::work());
        $this->assertSame(0, Post161CountingJob::$handled, 'a malformed array payload must never reach the job');
        $this->assertSame(0, Database::table('jobs')->count(), 'the poison row must be removed, not retried');
        $failed = Database::select('SELECT * FROM failed_jobs');
        $this->assertCount(1, $failed, 'array payload must leave exactly one failed_jobs record');
        $this->assertSame(Post161CountingJob::class, $failed[0]['job'] ?? null);
        $this->assertSame('[1,2,3]', $failed[0]['data'] ?? null);
        $this->assertStringContainsStringIgnoringCase('array', (string) ($failed[0]['error'] ?? ''));
    }

    public function testG2DbEmptyArrayJobDataStillRuns(): void
    {
        $this->configureDb();
        Queue::registerJob(Post161CountingJob::class);
        Database::table('jobs')->insert([
            'job' => Post161CountingJob::class,
            'data' => '[]',
            'attempts' => 0,
            'max_attempts' => 3,
            'priority' => 0,
            'timeout' => 60,
            'available_at' => time(),
            'locked_until' => null,
            'created_at' => date('Y-m-d H:i:s'),
        ]);

        $this->assertTrue(Queue::work());
        $this->assertSame(1, Post161CountingJob::$handled, 'empty data ([]) is a normal job, not malformed');
        $this->assertSame(0, Queue::failedCount());
    }

    // --------------------------------------------------------------- helpers ---

    private function configureDb(): void
    {
        Env::reset();
        Database::purgeAll();
        Database::configure([
            'driver' => 'sqlite',
            'database' => $this->dbFile,
            'charset' => 'utf8mb4',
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
    }

    private function useRedisQueueDriver(): void
    {
        putenv('QUEUE_DRIVER=redis');
        $_ENV['QUEUE_DRIVER'] = 'redis';
        Env::reset();
    }

    /** @return \Redis */
    private function requireRedis(): \Redis
    {
        $redis = CacheInstance::getRedisConnection();
        if ($redis === null) {
            $this->markTestSkipped('Redis not available');
        }
        /** @var \Redis $redis */
        return $redis;
    }

    private function cleanupRedisKeys(): void
    {
        try {
            $redis = CacheInstance::getRedisConnection();
            if ($redis === null) {
                return;
            }
            foreach (['siro:queue:default', 'siro:queue:default:delayed', 'siro:queue:default:dead'] as $key) {
                $redis->del($key);
            }
        } catch (Throwable) {
        }
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}

final class Post161CountingJob implements QueueInterface
{
    public static int $handled = 0;

    /** @var array<string, mixed> */
    public static array $lastData = [];

    /** @param array<string, mixed> $data */
    public function handle(array $data = []): void
    {
        self::$handled++;
        self::$lastData = $data;
    }
}
