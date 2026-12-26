<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Cache\CacheInstance;
use Siro\Core\Queue\RedisQueueDriver;

/**
 * Coverage for Queue/RedisQueueDriver against a real local Redis server:
 * push/pop FIFO order, delete, dead-letter, count, delayed migration, the
 * unavailable-backend no-ops, and the fork reconnect path.
 */
final class CoverageLaneDQueueRedisTest extends TestCase
{
    private const REDIS_DB = 15;

    /** @var array<string, string|false|null> */
    private array $savedEnv = [];

    /** @var array<string, string|false|null> */
    private array $savedServerEnv = [];

    private \Redis $raw;

    private string $queue = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedEnv = [];
        $this->savedServerEnv = [];
        foreach (['REDIS_HOST', 'REDIS_PORT', 'REDIS_DB', 'REDIS_PASSWORD', 'REDIS_TIMEOUT'] as $key) {
            $this->savedEnv[$key] = $_ENV[$key] ?? null;
            $this->savedServerEnv[$key] = getenv($key);
        }
        $this->queue = 'cov-lane-d-q-' . uniqid('', true);
        if (!extension_loaded('redis')) {
            $this->markTestSkipped('Redis extension not available');
        }
        $this->raw = new \Redis();
        try {
            $connected = $this->raw->connect('127.0.0.1', 6379, 1.0);
        } catch (\RedisException) {
            // phpredis throws on a refused connection instead of
            // returning false; CI jobs without a Redis service
            // (macOS/Windows matrix) must skip, not error. Jobs with
            // the service (Coverage, Release Gate) run these live.
            $connected = false;
        }
        if (!$connected) {
            $this->markTestSkipped('Redis not available');
        }
        $this->raw->select(self::REDIS_DB);
        self::resetSharedRedis();
        unset($_ENV['REDIS_PORT']);
        putenv('REDIS_PORT');
        $this->setEnv(['REDIS_HOST' => '127.0.0.1', 'REDIS_DB' => (string) self::REDIS_DB]);
    }

    protected function tearDown(): void
    {
        try {
            $this->raw->select(self::REDIS_DB);
            foreach (['', ':delayed', ':dead'] as $suffix) {
                $this->raw->del('siro:queue:' . $this->queue . $suffix);
            }
        } catch (\Throwable) {
        }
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
        self::resetSharedRedis();
        parent::tearDown();
    }

    private static function resetSharedRedis(): void
    {
        $ref = new \ReflectionClass(CacheInstance::class);
        $prop = $ref->getProperty('sharedRedis');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        $pidProp = $ref->getProperty('sharedRedisPid');
        $pidProp->setAccessible(true);
        $pidProp->setValue(null, null);
    }

    /** @param array<string, string> $vars */
    private function setEnv(array $vars): void
    {
        foreach ($vars as $key => $value) {
            $_ENV[$key] = $value;
            putenv($key . '=' . $value);
        }
    }

    public function testIsAvailableWithLiveRedis(): void
    {
        $driver = new RedisQueueDriver();
        $this->assertTrue($driver->isAvailable());
    }

    public function testPushPopPreservesFifoOrder(): void
    {
        $driver = new RedisQueueDriver();
        $driver->push($this->queue, 'job-1');
        $driver->push($this->queue, 'job-2');
        $driver->push($this->queue, 'job-3');
        $this->assertSame(3, $driver->count($this->queue));
        $this->assertSame('job-1', $driver->pop($this->queue, 1));
        $this->assertSame('job-2', $driver->pop($this->queue, 1));
        $this->assertSame('job-3', $driver->pop($this->queue, 1));
        $this->assertSame(0, $driver->count($this->queue));
    }

    public function testPopOnEmptyQueueReturnsNull(): void
    {
        $driver = new RedisQueueDriver();
        $started = microtime(true);
        $this->assertNull($driver->pop($this->queue, 1));
        $this->assertGreaterThanOrEqual(0.9, microtime(true) - $started);
    }

    public function testDeleteRemovesPayload(): void
    {
        $driver = new RedisQueueDriver();
        $driver->push($this->queue, 'keep-me');
        $driver->push($this->queue, 'drop-me');
        $driver->push($this->queue, 'keep-me-too');
        $driver->delete($this->queue, 'drop-me');
        $this->assertSame(2, $driver->count($this->queue));
        $this->assertSame('keep-me', $driver->pop($this->queue, 1));
        $this->assertSame('keep-me-too', $driver->pop($this->queue, 1));
    }

    public function testDeadLetterMovesPayloadToDeadList(): void
    {
        $driver = new RedisQueueDriver();
        $driver->deadLetter($this->queue, 'poison-job');
        $dead = $this->raw->lRange('siro:queue:' . $this->queue . ':dead', 0, -1);
        $this->assertSame(['poison-job'], $dead);
        $this->assertSame(0, $driver->count($this->queue));
    }

    public function testReleaseAndMigrateDelayed(): void
    {
        $driver = new RedisQueueDriver();
        $driver->release($this->queue, 'due-job', 0);
        $driver->release($this->queue, 'future-job', 3600);
        $this->assertSame(0, $driver->count($this->queue));
        $migrated = $driver->migrateDelayed($this->queue);
        $this->assertSame(1, $migrated);
        $this->assertSame(1, $driver->count($this->queue));
        $this->assertSame('due-job', $driver->pop($this->queue, 1));
        // The future job is not due yet.
        $this->assertSame(0, $driver->migrateDelayed($this->queue));
        $remaining = $this->raw->zRange('siro:queue:' . $this->queue . ':delayed', 0, -1);
        $this->assertSame(['future-job'], $remaining);
    }

    public function testMigrateDelayedWithNoJobsReturnsZero(): void
    {
        $driver = new RedisQueueDriver();
        $this->assertSame(0, $driver->migrateDelayed($this->queue));
    }

    public function testUnavailableBackendIsNoop(): void
    {
        $this->setEnv(['REDIS_PORT' => '1']);
        self::resetSharedRedis();
        $driver = new RedisQueueDriver();
        $this->assertFalse($driver->isAvailable());
        $driver->push($this->queue, 'x');
        $this->assertNull($driver->pop($this->queue, 1));
        $driver->release($this->queue, 'x', 0);
        $driver->delete($this->queue, 'x');
        $driver->deadLetter($this->queue, 'x');
        $this->assertSame(0, $driver->count($this->queue));
        $this->assertSame(0, $driver->migrateDelayed($this->queue));
    }

    public function testConnectionRefetchesWhenRedisPropertyIsNull(): void
    {
        // connection() only re-fetches from CacheInstance when the stored
        // socket is null (the fork path exercises the same lines in the
        // child, but pcov only records the parent's coverage).
        $driver = new RedisQueueDriver();
        $this->assertTrue($driver->isAvailable());
        $ref = new \ReflectionClass($driver);
        $redisProp = $ref->getProperty('redis');
        $redisProp->setAccessible(true);
        $redisProp->setValue($driver, null);
        $this->assertTrue($driver->isAvailable());
        $this->assertNotNull($redisProp->getValue($driver));
    }

    public function testForkRefreshesConnection(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl not available');
        }
        $driver = new RedisQueueDriver();
        $driver->push($this->queue, 'fork-job');

        $statusFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_cov_lane_d_qfork_' . uniqid('', true) . '.txt';
        $pid = pcntl_fork();
        if ($pid === 0) {
            // Child: ownerPid differs, so connection() re-fetches a fresh
            // connection instead of using the inherited socket.
            $count = $driver->count($this->queue);
            $job = $driver->pop($this->queue, 1);
            file_put_contents($statusFile, $count === 1 && $job === 'fork-job' ? 'ok' : 'bad');
            exit(0);
        }
        $status = 0;
        pcntl_waitpid($pid, $status);
        $this->assertSame(0, pcntl_wexitstatus($status));
        $this->assertSame('ok', file_get_contents($statusFile));
        @unlink($statusFile);
    }
}
