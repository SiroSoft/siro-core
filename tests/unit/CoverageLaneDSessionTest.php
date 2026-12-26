<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Siro\Core\Session;

/**
 * Coverage for Session: the Redis driver (load/save/delete/regenerate),
 * the Redis connection handling (cached instance, dead server, password),
 * flash edge cases, and garbage collection.
 */
final class CoverageLaneDSessionTest extends TestCase
{
    private const REDIS_DB = 15;

    /** @var array<string, string|false|null> */
    private array $savedEnv = [];

    /** @var array<string, string|false|null> */
    private array $savedServerEnv = [];

    private \Redis $raw;

    private string $sessionId = '';

    /** @var array<int, string> */
    private array $sessionIds = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedEnv = [];
        $this->savedServerEnv = [];
        foreach (
            ['SESSION_DRIVER', 'SESSION_IDLE_TIMEOUT', 'REDIS_HOST', 'REDIS_PORT', 'REDIS_DB',
            'REDIS_PASSWORD', 'REDIS_TIMEOUT'] as $key
        ) {
            $this->savedEnv[$key] = $_ENV[$key] ?? null;
            $this->savedServerEnv[$key] = getenv($key);
        }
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
        $this->setEnv([
            'REDIS_HOST' => '127.0.0.1',
            'REDIS_PORT' => '6379',
            'REDIS_DB' => (string) self::REDIS_DB,
        ]);
        unset($_ENV['REDIS_PASSWORD']);
        putenv('REDIS_PASSWORD');
        self::resetSessionRedis();
        Session::setInstance(null);
    }

    protected function tearDown(): void
    {
        try {
            $this->raw->select(self::REDIS_DB);
            foreach ($this->sessionIds as $id) {
                $this->raw->del('session:' . $id);
            }
            if ($this->sessionId !== '') {
                $this->raw->del('session:' . $this->sessionId);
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
        self::resetSessionRedis();
        Session::setInstance(null);
        parent::tearDown();
    }

    private static function resetSessionRedis(): void
    {
        $ref = new \ReflectionClass(Session::class);
        $prop = $ref->getProperty('redisInstance');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
    }

    /** @param array<string, string> $vars */
    private function setEnv(array $vars): void
    {
        foreach ($vars as $key => $value) {
            $_ENV[$key] = $value;
            putenv($key . '=' . $value);
        }
    }

    public function testRedisSessionPersistsAcrossInstances(): void
    {
        $session = new Session('redis');
        $session->start();
        $this->sessionId = $session->getId();
        $session->set('user_id', 42);
        $session->set('name', 'Alice');
        $session->save();
        $this->assertTrue($session->isStarted());

        $stored = $this->raw->get('session:' . $this->sessionId);
        $this->assertIsString($stored);
        $decoded = json_decode($stored, true);
        $this->assertIsArray($decoded);
        $this->assertSame(42, $decoded['user_id']);
        $this->assertSame('Alice', $decoded['name']);

        $reloaded = new Session('redis');
        $reloaded->start($this->sessionId);
        $this->assertSame(42, $reloaded->get('user_id'));
        $this->assertSame('Alice', $reloaded->get('name'));
        $this->assertSame($this->sessionId, $reloaded->getId());
    }

    public function testRedisSessionDestroyDeletesKey(): void
    {
        $session = new Session('redis');
        $session->start();
        $this->sessionId = $session->getId();
        $session->set('k', 'v');
        $session->save();
        $this->assertSame(1, $this->raw->exists('session:' . $this->sessionId));
        $session->destroy();
        $this->assertFalse($session->isStarted());
        $this->assertSame(0, $this->raw->exists('session:' . $this->sessionId));
    }

    public function testRedisSessionRegenerateRotatesIdAndDeletesOldKey(): void
    {
        $session = new Session('redis');
        $session->start();
        $oldId = $session->getId();
        $this->sessionId = $oldId;
        $session->set('k', 'v');
        $session->save();
        $session->regenerate();
        $newId = $session->getId();
        $this->assertNotSame($oldId, $newId);
        $this->assertSame(0, $this->raw->exists('session:' . $oldId));
        $this->assertSame(1, $this->raw->exists('session:' . $newId));
        $this->sessionId = $newId;

        $reloaded = new Session('redis');
        $reloaded->start($newId);
        $this->assertSame('v', $reloaded->get('k'));
    }

    public function testRedisSessionLoadIgnoresInvalidStoredJson(): void
    {
        $id = bin2hex(random_bytes(32));
        $this->sessionId = $id;
        $this->raw->set('session:' . $id, 'this is not json {{{');
        $session = new Session('redis');
        $session->start($id);
        $this->assertNull($session->get('anything'));
        $this->assertTrue($session->isStarted());
    }

    public function testRedisSessionSecondInstanceReusesCachedConnection(): void
    {
        $first = new Session('redis');
        $first->start();
        $this->sessionId = $first->getId();
        $first->set('a', 1);
        $first->save();

        $second = new Session('redis');
        $second->start($this->sessionId);
        $this->assertSame(1, $second->get('a'));
        // The shared Redis instance is cached on the class after the first use.
        $ref = new \ReflectionClass(Session::class);
        $prop = $ref->getProperty('redisInstance');
        $prop->setAccessible(true);
        $this->assertInstanceOf(\Redis::class, $prop->getValue(null));
    }

    public function testRedisSessionWithDeadServerStillStartsEmpty(): void
    {
        $this->setEnv(['REDIS_PORT' => '6399', 'REDIS_TIMEOUT' => '0.2']);
        self::resetSessionRedis();
        $session = new Session('redis');
        $session->start();
        $this->assertTrue($session->isStarted());
        $this->assertNull($session->get('anything'));
        // Save/destroy must not throw without a server.
        $session->set('k', 'v');
        $session->save();
        $session->destroy();
        $this->assertFalse($session->isStarted());
    }

    public function testRedisSessionAuthenticatesWithPassword(): void
    {
        $this->raw->select(self::REDIS_DB);
        $this->raw->config('SET', 'requirepass', 'cov-lane-d-secret');
        try {
            $this->setEnv(['REDIS_PASSWORD' => 'cov-lane-d-secret']);
            self::resetSessionRedis();
            $session = new Session('redis');
            $session->start();
            $this->sessionId = $session->getId();
            $session->set('authed', true);
            $session->save();
            $this->assertSame(1, $this->raw->exists('session:' . $this->sessionId));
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

    public function testRedisSessionUsesConfiguredRedisDb(): void
    {
        // Session::getRedis() must honour REDIS_DB (the same key the Redis
        // cache driver reads): with REDIS_DB=14 the session key must land
        // in DB 14 and NOT in DB 0. Uses DB 14, deliberately different
        // from the class-wide REDIS_DB=15, to prove the env value drives it.
        $this->setEnv(['REDIS_DB' => '14']);
        self::resetSessionRedis();
        $id = '';
        try {
            $session = new Session('redis');
            $session->start();
            // start() regenerates the id for a fresh session, so the
            // asserted id must come from getId(), not a pre-chosen one.
            $id = $session->getId();
            $this->sessionId = $id;
            $session->set('db_probe', 'yes');
            $session->save();
            $this->raw->select(14);
            $this->assertSame(1, $this->raw->exists('session:' . $id));
            $this->raw->select(0);
            $this->assertSame(0, $this->raw->exists('session:' . $id));
        } finally {
            // Delete only this test's own key, from both DBs.
            try {
                $this->raw->select(14);
                $this->raw->del('session:' . $id);
                $this->raw->select(0);
                $this->raw->del('session:' . $id);
            } catch (\Throwable) {
            }
            $this->raw->select(self::REDIS_DB);
        }
    }

    public function testFlashOnFreshSessionInitializesFlashNext(): void
    {
        $session = new Session('file');
        $session->flash('notice', 'hello');
        // flash() on a session whose _flash_next was never set must create it.
        $all = $session->all();
        $this->assertArrayNotHasKey('_flash_next', $all);
        $session->start();
        $session->save();
        $id = $session->getId();
        $reloaded = new Session('file');
        $reloaded->start($id);
        $this->assertSame('hello', $reloaded->getFlash('notice'));
        $this->assertTrue($reloaded->hasFlash('notice'));
        $reloaded->destroy();
    }

    public function testKeepWithNonArrayFlashNextResetsToEmpty(): void
    {
        $session = new Session('file');
        $session->start();
        $session->set('_flash_next', 'not-an-array');
        $session->set('marker', 'x');
        $session->keep('missing-key');
        // keep() replaces the malformed _flash_next with an empty array and
        // only re-queues keys that actually exist in the current flash.
        $session->save();
        $id = $session->getId();
        $reloaded = new Session('file');
        $reloaded->start($id);
        $this->assertFalse($reloaded->hasFlash('missing-key'));
        $this->assertSame('x', $reloaded->get('marker'));
        $reloaded->destroy();
    }

    public function testReflashAndAgeFlashData(): void
    {
        $session = new Session('file');
        $session->start();
        $session->flash('a', '1');
        $session->save();
        $id = $session->getId();
        $next = new Session('file');
        $next->start($id);
        $this->assertSame('1', $next->getFlash('a'));
        $next->reflash();
        $next->save();
        $third = new Session('file');
        $third->start($id);
        $this->assertSame('1', $third->getFlash('a'));
        $third->ageFlashData();
        $third->save();
        $fourth = new Session('file');
        $fourth->start($id);
        $this->assertNull($fourth->getFlash('a'));
        $fourth->destroy();
    }

    public function testGcDeletesOnlyExpiredSessionFiles(): void
    {
        $base = dirname(__DIR__, 2);
        $dir = $base . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'sessions';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $oldFile = $dir . DIRECTORY_SEPARATOR . 'cov-lane-d-old-' . uniqid('', true) . '.json';
        $freshFile = $dir . DIRECTORY_SEPARATOR . 'cov-lane-d-fresh-' . uniqid('', true) . '.json';
        file_put_contents($oldFile, '{}');
        file_put_contents($freshFile, '{}');
        touch($oldFile, time() - 7200);
        touch($freshFile, time());
        try {
            $deleted = Session::gc(3600);
            $this->assertSame(1, $deleted);
            $this->assertFileDoesNotExist($oldFile);
            $this->assertFileExists($freshFile);
        } finally {
            @unlink($oldFile);
            @unlink($freshFile);
        }
    }

    public function testIsSecureRequestDetection(): void
    {
        $saved = $_SERVER;
        try {
            unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT'], $_SERVER['HTTP_X_FORWARDED_PROTO']);
            $this->assertFalse(Session::isSecureRequest());
            $_SERVER['HTTPS'] = 'on';
            $this->assertTrue(Session::isSecureRequest());
            unset($_SERVER['HTTPS']);
            $_SERVER['SERVER_PORT'] = 443;
            $this->assertTrue(Session::isSecureRequest());
            unset($_SERVER['SERVER_PORT']);
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'http, https';
            $this->assertFalse(Session::isSecureRequest());
            $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https, http';
            $this->assertTrue(Session::isSecureRequest());
        } finally {
            $_SERVER = $saved;
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSiroBasePathConstructorAndGcWithoutSessionDir(): void
    {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_cov_lane_d_sess_' . uniqid('', true);
        mkdir($tmp, 0777, true);
        define('SIRO_BASE_PATH', $tmp);

        // No storage/sessions dir exists under SIRO_BASE_PATH: gc returns 0.
        $this->assertSame(0, Session::gc(3600));

        // A file session under SIRO_BASE_PATH creates its sessions dir.
        $session = new Session('file');
        $session->start();
        $session->set('via', 'siro-base-path');
        $session->save();
        $id = $session->getId();
        $file = $tmp . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'sessions'
            . DIRECTORY_SEPARATOR . $id . '.json';
        $this->assertFileExists($file);
        $reloaded = new Session('file');
        $reloaded->start($id);
        $this->assertSame('siro-base-path', $reloaded->get('via'));
        $reloaded->destroy();
        $this->assertFileDoesNotExist($file);
    }
}
