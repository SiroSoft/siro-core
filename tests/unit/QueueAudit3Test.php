<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use Siro\Core\Cache;
use Siro\Core\Cache\CacheInstance;
use Siro\Core\Database;
use Siro\Core\Env;
use Siro\Core\Logger;
use Siro\Core\Queue;
use Siro\Core\ScheduleTask;
use Throwable;

/**
 * Regression tests for audit #3 round-3 queue findings (R1C-C3…C6, R3C §3.3–3.4)
 * plus the R3C §5 SQLite-lock lead.
 *
 * - C3: Queue::push('') rejected at push time; retryFailed() skips empty-job rows.
 * - C4: the 30 s timeout floor is documented (docblock + CLI docs); stored value stays 30.
 * - C5: Redis work() dead-letters malformed payloads (log + failed_jobs + dead-letter key).
 * - C6: the Redis connection is fork-safe (forked pairs: exactly one mutex winner, no errors);
 *   exec-spawned pairs still hold 20/20.
 * - SQLite-lock lead: Database::first() / Queue::work() must not leave the SQLite file
 *   locked for a second connection.
 *
 * Redis tests use lane-unique key prefixes (audit3-queue:*) and delete only their own keys.
 * SQLite tests use a temp-file DB per test (never :memory:, the lock only shows on files).
 */
final class QueueAudit3Test extends TestCase
{
    private string $tmp = '';
    private string $dbFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/audit3-queue/' . uniqid('', true);
        mkdir($this->tmp . '/storage/cache', 0775, true);
        $this->dbFile = $this->tmp . '/queue.sqlite';
        Env::reset();
        Database::purgeAll();
        Queue::reset();
        Cache::setInstance(null);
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

    // ---------------------------------------------------------------- C3 ---

    public function testPushEmptyJobNameThrows(): void
    {
        Queue::fake();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/must not be empty/i');
        Queue::push('');
    }

    public function testPushWhitespaceJobNameThrows(): void
    {
        Queue::fake();
        $this->expectException(\InvalidArgumentException::class);
        Queue::push('   ');
    }

    public function testPushInvalidJobNameThrows(): void
    {
        Queue::fake();
        $this->expectException(\InvalidArgumentException::class);
        Queue::push('not a class name');
    }

    public function testPushValidJobNameStillAccepted(): void
    {
        Queue::fake();
        Queue::push('SendEmail', ['to' => 'a@example.com']);
        Queue::push('App\\Jobs\\WelcomeJob', []);
        $this->assertCount(2, Queue::getFakedJobs());
    }

    public function testPushNonEncodableDataThrows(): void
    {
        Queue::fake();
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/JSON-encodable/i');
        Queue::push('SendEmail', ['bad' => "\xFF\xFE invalid utf-8"]);
    }

    public function testRetryFailedSkipsEmptyJobRow(): void
    {
        $this->configureDb();
        Database::execute(
            "INSERT INTO failed_jobs (job, data, error, failed_at) VALUES ('', '[]', 'Unknown error', :t)",
            ['t' => date('Y-m-d H:i:s')]
        );
        $id = (int) Database::first('SELECT id FROM failed_jobs LIMIT 1')['id'];

        // Single-id retry: refused, row stays (no poison cycle).
        $this->assertFalse(Queue::retryFailed($id));
        $this->assertSame(1, Queue::failedCount(), 'empty-job failed row must be kept, not deleted');

        // retryFailed('all'): the empty row is skipped, a valid row is still requeued.
        Database::execute(
            "INSERT INTO failed_jobs (job, data, error, failed_at) VALUES ('JobA', '{}', 'boom', :t)",
            ['t' => date('Y-m-d H:i:s')]
        );
        $this->assertTrue(Queue::retryFailed('all'));
        $this->assertSame(1, Queue::failedCount(), 'only the empty-job row must remain');
        $this->assertSame(1, Queue::pendingCount(), 'the valid job must be requeued');
        $row = Database::first('SELECT job FROM jobs LIMIT 1');
        $this->assertSame('JobA', $row['job'] ?? null);
    }

    // ---------------------------------------------------------------- C4 ---

    public function testPushTimeoutFloorIsDocumented(): void
    {
        $ref = new \ReflectionMethod(Queue::class, 'push');
        $doc = (string) $ref->getDocComment();
        $this->assertStringContainsStringIgnoringCase('minimum', $doc, 'push() docblock must state the floor');
        $this->assertStringContainsString('30', $doc, 'push() docblock must state the 30 second floor');
    }

    public function testPushTimeoutBelowFloorStoresThirty(): void
    {
        $this->configureDb();
        Queue::push('JobA', [], 0, 0, 3, 5);
        Queue::push('JobB', [], 0, 0, 3, 120);
        $rows = Database::select('SELECT job, timeout FROM jobs ORDER BY id ASC');
        $this->assertSame(30, (int) $rows[0]['timeout'], 'timeout:5 must be raised to the 30 s floor');
        $this->assertSame(120, (int) $rows[1]['timeout']);
    }

    // ---------------------------------------------------------------- C5 ---

    public function testRedisMalformedPayloadIsDeadLetteredNotDropped(): void
    {
        $redis = $this->requireRedis();
        $this->configureDb();
        $this->useRedisQueueDriver();
        Logger::boot($this->tmp);

        $raw = 'this is not json {{{ garbage-' . uniqid();
        $redis->lPush('siro:queue:default', $raw);
        $this->assertSame(1, (int) $redis->lLen('siro:queue:default'));

        $this->assertTrue(Queue::work(), 'work() consumed a payload, so it must not report an empty queue');
        $this->assertSame(0, (int) $redis->lLen('siro:queue:default'), 'garbage must not stay queued');

        // Dead-letter list keeps the raw payload for inspection.
        $this->assertSame(1, (int) $redis->lLen('siro:queue:default:dead'));
        $this->assertSame($raw, $redis->lRange('siro:queue:default:dead', 0, 0)[0] ?? null);

        // failed_jobs record for the same payload.
        $failed = Database::select('SELECT * FROM failed_jobs');
        $this->assertCount(1, $failed, 'malformed payload must leave a failed_jobs record');
        $this->assertSame('', $failed[0]['job'] ?? null);
        $this->assertSame($raw, $failed[0]['data'] ?? null);
        $this->assertStringContainsStringIgnoringCase('malformed', (string) ($failed[0]['error'] ?? ''));

        // The error was logged (Logger booted to the temp dir).
        $logFile = $this->tmp . '/storage/logs/daily/' . date('Y-m') . '/error-' . date('Y-m-d') . '.log';
        $this->assertFileExists($logFile, 'Logger::error must write the malformed-payload line');
        $this->assertStringContainsStringIgnoringCase('malformed', (string) file_get_contents($logFile));
    }

    public function testRedisValidJsonNonArrayPayloadIsDeadLettered(): void
    {
        $redis = $this->requireRedis();
        $this->configureDb();
        $this->useRedisQueueDriver();

        $redis->lPush('siro:queue:default', '"just a string, not an object"');
        $this->assertTrue(Queue::work());
        $this->assertSame(0, (int) $redis->lLen('siro:queue:default'));
        $this->assertSame(1, (int) $redis->lLen('siro:queue:default:dead'));
        $this->assertSame(1, Queue::failedCount());
    }

    // ---------------------------------------------------------------- C6 ---

    public function testForkedChildrenDoNotShareRedisConnection(): void
    {
        if (!extension_loaded('pcntl') || !function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl not available');
        }
        $this->requireRedis();
        $this->bootRedisCache();

        $pairs = 10;
        $badPairs = [];
        for ($p = 0; $p < $pairs; $p++) {
            $children = [];
            for ($c = 0; $c < 2; $c++) {
                $pid = pcntl_fork();
                if ($pid === -1) {
                    $this->fail('pcntl_fork failed');
                }
                if ($pid === 0) {
                    $out = $this->tmp . "/fork-p{$p}-c{$c}.txt";
                    try {
                        $task = new ScheduleTask('call', static function (): void {
                        });
                        $task->everyMinute()->name('audit3-queue-c6-' . $p)->withoutOverlapping();
                        $key = $task->mutexKey();
                        $won = $task->acquireMutex();
                        file_put_contents(
                            $out,
                            ($won ? 'WON' : 'LOST') . ' key=' . $key .
                            ' after=' . substr((string) Cache::get($key), 0, 8)
                        );
                    } catch (Throwable $e) {
                        file_put_contents($out, 'ERROR:' . $e->getMessage());
                    }
                    exit(0);
                }
                $children[] = $pid;
            }
            foreach ($children as $pid) {
                pcntl_waitpid($pid, $status);
            }
            $results = [];
            for ($c = 0; $c < 2; $c++) {
                $file = $this->tmp . "/fork-p{$p}-c{$c}.txt";
                $results[] = is_file($file) ? trim((string) file_get_contents($file)) : 'ERROR:no result file';
            }
            $winners = count(array_filter($results, static fn (string $r): bool => str_starts_with($r, 'WON')));
            if (
                $winners !== 1 || $results === [] || str_starts_with($results[0], 'ERROR') ||
                str_starts_with($results[1], 'ERROR')
            ) {
                $badPairs[] = "pair {$p}: [" . implode(', ', $results) . '] winners=' . $winners;
            }
        }

        $this->assertSame([], $badPairs, 'every forked pair must have exactly one mutex winner and no errors');
    }

    public function testExecSpawnedPairsStillHoldExactlyOnce(): void
    {
        $this->requireRedis();
        $fixture = $this->writeExecFixture();

        $pairs = 20;
        $badPairs = [];
        for ($p = 0; $p < $pairs; $p++) {
            $outputs = [];
            $procs = [];
            for ($c = 0; $c < 2; $c++) {
                $proc = proc_open(
                    ['php', $fixture, $this->tmp, (string) $p],
                    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                    null,
                    null,
                    ['bypass_shell' => true]
                );
                if (!is_resource($proc)) {
                    $this->fail('proc_open failed');
                }
                $procs[] = [$proc, $pipes];
            }
            foreach ($procs as [$proc, $pipes]) {
                $out = stream_get_contents($pipes[1]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                proc_close($proc);
                $outputs[] = trim((string) $out);
            }
            $winners = count(array_filter($outputs, static fn (string $r): bool => $r === 'WON'));
            if ($winners !== 1) {
                $badPairs[] = "pair {$p}: [" . implode(', ', $outputs) . '] winners=' . $winners;
            }
        }

        $this->assertSame([], $badPairs, 'exec-spawned pairs must hold exactly-once 20/20');
    }

    // ------------------------------------------------- SQLite-lock lead ---

    public function testFirstDoesNotLockDatabaseForOtherConnections(): void
    {
        $this->configureDb();
        Database::execute(
            "INSERT INTO jobs (job, data, attempts, max_attempts, priority, timeout, available_at, created_at) " .
            "VALUES ('JobA', '[]', 0, 3, 0, 60, :now, :c)",
            ['now' => time(), 'c' => date('Y-m-d H:i:s')]
        );
        $row = Database::first('SELECT * FROM jobs WHERE job = :j', ['j' => 'JobA']);
        $this->assertSame('JobA', $row['job'] ?? null);

        // A second connection must be able to write immediately after first().
        $this->assertSecondConnectionCanDelete('after Database::first()');
    }

    public function testQueueWorkDoesNotLockDatabaseForOtherConnections(): void
    {
        $this->configureDb();
        Queue::registerJob(QWTestJob::class);
        Queue::push(QWTestJob::class, ['x' => 1]);

        $this->assertTrue(Queue::work(), 'work() must process the pushed job');
        $this->assertSame(0, Queue::pendingCount());

        $this->assertSecondConnectionCanDelete('after Queue::work()');
    }

    // ------------------------------------------------------------ helpers ---

    private function configureDb(): void
    {
        putenv('QUEUE_DRIVER=db');
        $_ENV['QUEUE_DRIVER'] = 'db';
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

    private function bootRedisCache(): void
    {
        $_ENV['CACHE_DRIVER'] = 'redis';
        $_ENV['CACHE_PREFIX'] = 'audit3-queue:';
        putenv('CACHE_DRIVER=redis');
        putenv('CACHE_PREFIX=audit3-queue:');
        Env::reset();
        Cache::setInstance(new CacheInstance());
        Cache::boot($this->tmp);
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
            $keys = $redis->keys('audit3-queue:*');
            if (is_array($keys) && $keys !== []) {
                $redis->del($keys);
            }
        } catch (Throwable) {
        }
    }

    private function writeExecFixture(): string
    {
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        $fixture = $this->tmp . '/exec-race.php';
        $code = <<<'PHP'
<?php
declare(strict_types=1);
require '__AUTOLOAD__';
use Siro\Core\Cache;
use Siro\Core\Cache\CacheInstance;
use Siro\Core\ScheduleTask;

$tmp = $argv[1];
$pair = $argv[2];
$_ENV['CACHE_DRIVER'] = 'redis';
$_ENV['CACHE_PREFIX'] = 'audit3-queue:';
putenv('CACHE_DRIVER=redis');
putenv('CACHE_PREFIX=audit3-queue:');
Cache::setInstance(new CacheInstance());
Cache::boot($tmp);
$task = new ScheduleTask('call', static function (): void {});
$task->everyMinute()->name('audit3-queue-exec-' . $pair)->withoutOverlapping();
try {
    echo $task->acquireMutex() ? "WON\n" : "LOST\n";
} catch (Throwable $e) {
    echo 'ERROR:' . $e->getMessage() . "\n";
}
PHP;
        file_put_contents($fixture, str_replace('__AUTOLOAD__', $autoload, $code));
        return $fixture;
    }

    /**
     * A second PDO connection must be able to DELETE immediately. On the bug,
     * the framework PDO holds a SQLite SHARED lock via an un-closed statement
     * cursor, so this waits out the (short, bounded) busy timeout and then
     * throws "database is locked" — the assertion failure proves the bug.
     */
    private function assertSecondConnectionCanDelete(string $label): void
    {
        try {
            $pdo2 = new PDO(
                'sqlite:' . $this->dbFile,
                null,
                null,
                [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 2]
            );
            $pdo2->exec('DELETE FROM jobs');
        } catch (Throwable $e) {
            $this->fail($label . ': second connection could not write: ' . $e->getMessage());
        }
        $this->assertTrue(true);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (
            new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            ) as $item
        ) {
            /** @var \SplFileInfo $item */
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
