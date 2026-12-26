<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Cache\CacheInstance;
use Siro\Core\Cache\Drivers\RedisDriver;

/**
 * Coverage for Cache/Drivers/RedisDriver and Cache/CacheInstance (Redis
 * driver selection, remember() stampede paths, shared-connection handling)
 * against a real local Redis server.
 */
final class CoverageLaneDCacheTest extends TestCase
{
    private const REDIS_DB = 15;

    /** @var array<string, string|false|null> */
    private array $savedEnv = [];

    /** @var array<string, string|false|null> */
    private array $savedServerEnv = [];

    private \Redis $raw;

    private string $keyPrefix = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedEnv = [];
        $this->savedServerEnv = [];
        foreach (
            ['CACHE_DRIVER', 'CACHE_PREFIX', 'CACHE_TTL', 'REDIS_HOST', 'REDIS_PORT', 'REDIS_DB',
            'REDIS_PASSWORD', 'REDIS_TIMEOUT'] as $key
        ) {
            $this->savedEnv[$key] = $_ENV[$key] ?? null;
            $this->savedServerEnv[$key] = getenv($key);
        }
        $this->keyPrefix = 'cov-lane-d:' . uniqid('', true) . ':';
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
    }

    protected function tearDown(): void
    {
        try {
            $this->raw->select(self::REDIS_DB);
            $this->raw->flushDB();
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

    private function driver(): RedisDriver
    {
        return new RedisDriver($this->raw);
    }

    private function bootedInstance(): CacheInstance
    {
        $this->setEnv([
            'CACHE_DRIVER' => 'redis',
            'CACHE_PREFIX' => $this->keyPrefix,
            'REDIS_HOST' => '127.0.0.1',
            'REDIS_PORT' => '6379',
            'REDIS_DB' => (string) self::REDIS_DB,
        ]);
        $instance = new CacheInstance();
        $instance->boot(sys_get_temp_dir());
        return $instance;
    }

    public function testRedisDriverSetGetRoundTrip(): void
    {
        $driver = $this->driver();
        $this->assertTrue($driver->set('k1', 'hello', 60));
        $this->assertSame('hello', $driver->get('k1'));
        $this->assertTrue($driver->set('k2', ['a' => 1, 'b' => [2, 3]], 60));
        $this->assertSame(['a' => 1, 'b' => [2, 3]], $driver->get('k2'));
        $this->assertTrue($driver->set('k3', 42, 60));
        $this->assertSame(42, $driver->get('k3'));
        $this->assertTrue($driver->set('k4', true, 60));
        $this->assertTrue($driver->get('k4'));
        $this->assertNull($driver->get('missing-key'));
    }

    public function testRedisDriverGetReturnsNullForNonJsonAndNonArrayPayloads(): void
    {
        $driver = $this->driver();
        $this->raw->set('plain', 'not-json');
        $this->assertNull($driver->get('plain'));
        $this->raw->set('scalar-json', '123');
        $this->assertNull($driver->get('scalar-json'));
        $this->raw->set('no-value-key', (string) json_encode(['other' => 1]));
        $this->assertNull($driver->get('no-value-key'));
    }

    public function testRedisDriverForgetAndHas(): void
    {
        $driver = $this->driver();
        $this->assertFalse($driver->has('gone'));
        $this->assertFalse($driver->forget('gone'));
        $driver->set('gone', 'x', 60);
        $this->assertTrue($driver->has('gone'));
        $this->assertTrue($driver->forget('gone'));
        $this->assertFalse($driver->has('gone'));
    }

    public function testRedisDriverFlushWithPrefix(): void
    {
        $driver = $this->driver();
        $driver->set('pfx:a', '1', 60);
        $driver->set('pfx:b', '2', 60);
        $driver->set('other:c', '3', 60);
        $deleted = $driver->flush('pfx:');
        $this->assertSame(2, $deleted);
        $this->assertNull($driver->get('pfx:a'));
        $this->assertSame('3', $driver->get('other:c'));
    }

    public function testRedisDriverFlushAllReturnsDbSize(): void
    {
        $driver = $this->driver();
        $driver->set('x1', '1', 60);
        $driver->set('x2', '2', 60);
        $size = $driver->flush('');
        $this->assertSame(2, $size);
        $this->assertNull($driver->get('x1'));
        $this->assertNull($driver->get('x2'));
    }

    public function testRedisDriverLockUnlock(): void
    {
        $driver = $this->driver();
        $this->assertTrue($driver->lock('res-1', 5000));
        // A second lock on the same key cannot be acquired while held.
        $this->assertFalse($driver->lock('res-1', 100));
        // Unlocking a different key is a no-op: the lock stays held.
        $driver->unlock('other-res');
        $this->assertFalse($driver->lock('res-1', 100));
        $driver->unlock('res-1');
        $this->assertTrue($driver->lock('res-1', 5000));
        $driver->unlock('res-1');
    }

    public function testRedisDriverLockTimeoutReturnsFalse(): void
    {
        $driver = $this->driver();
        $this->assertTrue($driver->lock('res-2', 5000));
        $started = microtime(true);
        $this->assertFalse($driver->lock('res-2', 200));
        $this->assertGreaterThanOrEqual(0.15, microtime(true) - $started);
        $driver->unlock('res-2');
    }

    public function testRedisDriverForkDropsInheritedLockState(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl not available');
        }
        $driver = $this->driver();
        $driver->set('fork-key', 'parent-value', 60);
        $this->assertTrue($driver->lock('fork-lock', 5000));

        $statusFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_cov_lane_d_fork_' . uniqid('', true) . '.txt';
        $pid = pcntl_fork();
        if ($pid === 0) {
            // Child: the inherited driver must reconnect its view of the
            // world (PID change) and must NOT release the parent's lock.
            $value = $driver->get('fork-key');
            $driver->unlock('fork-lock');
            file_put_contents($statusFile, $value === 'parent-value' ? 'ok' : 'bad:' . var_export($value, true));
            exit(0);
        }
        $status = 0;
        pcntl_waitpid($pid, $status);
        $this->assertSame(0, pcntl_wexitstatus($status));
        $this->assertSame('ok', file_get_contents($statusFile));
        @unlink($statusFile);
        // The parent's lock survived the child's unlock attempt.
        $this->assertFalse($driver->lock('fork-lock', 100));
        $driver->unlock('fork-lock');
    }

    public function testCacheInstanceBootRedisAndBasicOps(): void
    {
        $cache = $this->bootedInstance();
        $this->assertSame('MISS', $cache->requestStatus()['status']);
        $this->assertTrue($cache->set('user:1', ['name' => 'Alice'], 60));
        $this->assertSame(['name' => 'Alice'], $cache->get('user:1'));
        $this->assertSame('HIT', $cache->requestStatus()['status']);
        $this->assertTrue($cache->has('user:1'));
        $this->assertFalse($cache->has('user:missing'));
        $cache->resetRequestState();
        $this->assertSame('MISS', $cache->requestStatus()['status']);
        $this->assertTrue($cache->forget('user:1'));
        $this->assertNull($cache->get('user:1'));
    }

    public function testCacheInstanceRememberCachesAndHits(): void
    {
        $cache = $this->bootedInstance();
        $calls = 0;
        $value = $cache->remember('calc', 60, function () use (&$calls) {
            $calls++;
            return 'computed';
        });
        $this->assertSame('computed', $value);
        $this->assertSame(1, $calls);
        $again = $cache->remember('calc', 60, function () use (&$calls) {
            $calls++;
            return 'recomputed';
        });
        $this->assertSame('computed', $again);
        $this->assertSame(1, $calls);
    }

    public function testCacheInstanceRememberLockHeldWithValueReturnsWithoutComputing(): void
    {
        $cache = $this->bootedInstance();
        $normalized = $this->keyPrefix . 'held-key';
        $holder = $this->driver();
        $this->assertTrue($holder->lock($normalized, 30000));
        $holder->set($normalized, 'ready-value', 60);

        $calls = 0;
        $value = $cache->remember('held-key', 60, function () use (&$calls) {
            $calls++;
            return 'should-not-compute';
        });
        $this->assertSame('ready-value', $value);
        $this->assertSame(0, $calls);
        $holder->unlock($normalized);
    }

    public function testCacheInstanceRememberLockHeldWithoutValueComputesDegraded(): void
    {
        $cache = $this->bootedInstance();
        $normalized = $this->keyPrefix . 'held-key-2';
        $holder = $this->driver();
        $this->assertTrue($holder->lock($normalized, 30000));

        $calls = 0;
        $value = $cache->remember('held-key-2', 60, function () use (&$calls) {
            $calls++;
            return 'degraded-value';
        });
        $this->assertSame('degraded-value', $value);
        $this->assertSame(1, $calls);
        $this->assertSame('degraded-value', $cache->get('held-key-2'));
        $holder->unlock($normalized);
    }

    public function testCacheInstanceFlushPrefixAndQueryBuilderTable(): void
    {
        $cache = $this->bootedInstance();
        $cache->set('qb:users:1', 'a', 60);
        $cache->set('qb:users:2', 'b', 60);
        $cache->set('other', 'c', 60);
        $this->assertSame(0, $cache->flushQueryBuilderTable(''));
        $this->assertSame(0, $cache->flushQueryBuilderTable('  '));
        $deleted = $cache->flushQueryBuilderTable('users');
        $this->assertSame(2, $deleted);
        $this->assertNull($cache->get('qb:users:1'));
        $this->assertSame('c', $cache->get('other'));
        $this->assertSame(1, $cache->flush(''));
        $this->assertNull($cache->get('other'));
    }

    public function testCacheInstanceBootFallsBackToFileWhenRedisDown(): void
    {
        $this->setEnv([
            'CACHE_DRIVER' => 'redis',
            'CACHE_PREFIX' => $this->keyPrefix,
            'REDIS_HOST' => '127.0.0.1',
            'REDIS_PORT' => '1',
            'REDIS_DB' => (string) self::REDIS_DB,
        ]);
        $cache = new CacheInstance();
        $cache->boot(sys_get_temp_dir());
        $this->assertTrue($cache->set('fallback-key', 'file-backed', 60));
        $this->assertSame('file-backed', $cache->get('fallback-key'));
        $cache->forget('fallback-key');
    }

    public function testCacheInstanceLazyFileDriverWithoutBoot(): void
    {
        $cache = new CacheInstance();
        $key = 'lazy-' . uniqid('', true);
        $this->assertTrue($cache->set($key, 'lazy-value', 60));
        $this->assertSame('lazy-value', $cache->get($key));
        $cache->forget($key);
    }

    public function testGetRedisConnectionReturnsSharedInstance(): void
    {
        $first = CacheInstance::getRedisConnection();
        $this->assertInstanceOf(\Redis::class, $first);
        $second = CacheInstance::getRedisConnection();
        $this->assertSame($first, $second);
        $this->assertSame($first, CacheInstance::sharedRedis());
    }

    public function testGetRedisConnectionReturnsNullWhenDown(): void
    {
        $this->setEnv(['REDIS_HOST' => '127.0.0.1', 'REDIS_PORT' => '6399', 'REDIS_TIMEOUT' => '0.2']);
        self::resetSharedRedis();
        $this->assertNull(CacheInstance::getRedisConnection());
    }

    public function testGetRedisConnectionSelectsConfiguredDatabase(): void
    {
        $this->setEnv(['REDIS_HOST' => '127.0.0.1', 'REDIS_PORT' => '6379', 'REDIS_DB' => '14']);
        self::resetSharedRedis();
        $conn = CacheInstance::getRedisConnection();
        $this->assertInstanceOf(\Redis::class, $conn);
        $conn->set('db14-key', 'v14');
        $this->assertSame('v14', $conn->get('db14-key'));
        $this->raw->select(14);
        $this->assertSame('v14', $this->raw->get('db14-key'));
        $this->raw->select(0);
        $this->assertSame(0, $this->raw->exists('db14-key'));
        $this->raw->select(14);
        $this->raw->flushDB();
        $this->raw->select(self::REDIS_DB);
    }

    public function testGetRedisConnectionAuthenticatesWithPassword(): void
    {
        $this->raw->select(0);
        $this->raw->config('SET', 'requirepass', 'cov-lane-d-secret');
        try {
            $this->setEnv([
                'REDIS_HOST' => '127.0.0.1',
                'REDIS_PORT' => '6379',
                'REDIS_PASSWORD' => 'cov-lane-d-secret',
            ]);
            self::resetSharedRedis();
            $conn = CacheInstance::getRedisConnection();
            $this->assertInstanceOf(\Redis::class, $conn);
            $this->assertTrue($conn->ping());
        } finally {
            $admin = new \Redis();
            $admin->connect('127.0.0.1', 6379, 1.0);
            $admin->auth('cov-lane-d-secret');
            $admin->config('SET', 'requirepass', '');
            $admin->close();
            $this->raw->close();
            $this->raw = new \Redis();
            $this->raw->connect('127.0.0.1', 6379, 1.0);
            $this->raw->select(self::REDIS_DB);
        }
    }

    public function testGetRedisConnectionReconnectsAfterFork(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl not available');
        }
        $parent = CacheInstance::getRedisConnection();
        $this->assertInstanceOf(\Redis::class, $parent);
        $parent->set('fork-conn-key', 'from-parent');

        $statusFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_cov_lane_d_conn_' . uniqid('', true) . '.txt';
        $pid = pcntl_fork();
        if ($pid === 0) {
            $child = CacheInstance::getRedisConnection();
            $ok = $child instanceof \Redis && $child !== $parent && $child->get('fork-conn-key') === 'from-parent';
            file_put_contents($statusFile, $ok ? 'ok' : 'bad');
            exit(0);
        }
        $status = 0;
        pcntl_waitpid($pid, $status);
        $this->assertSame(0, pcntl_wexitstatus($status));
        $this->assertSame('ok', file_get_contents($statusFile));
        @unlink($statusFile);
    }
}
