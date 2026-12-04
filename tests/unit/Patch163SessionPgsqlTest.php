<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Siro\Core\Database;
use Siro\Core\Session;

/**
 * Backport proof for #130 (cherry-picked onto release/1.6.3): the two new
 * tests the fix added lived in coverage-round files that do not exist on
 * the v1.6.2 base, so they are ported here verbatim instead of pulling
 * those files (and their unrelated coverage tests) onto the branch.
 * The Redis connection is set up lazily inside the session test so the
 * pgsql test still runs when Redis is unavailable.
 */
final class Patch163SessionPgsqlTest extends TestCase
{
    private const REDIS_DB = 15;

    /** @var array<string, string|false|null> */
    private array $savedEnv = [];

    /** @var array<string, string|false|null> */
    private array $savedServerEnv = [];

    private ?\Redis $raw = null;

    private string $sessionId = '';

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
    }

    protected function tearDown(): void
    {
        if ($this->raw !== null) {
            try {
                $this->raw->select(self::REDIS_DB);
                if ($this->sessionId !== '') {
                    $this->raw->del('session:' . $this->sessionId);
                }
            } catch (\Throwable) {
            }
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

    public function testRedisSessionUsesConfiguredRedisDb(): void
    {
        // Session::getRedis() must honour REDIS_DB (the same key the Redis
        // cache driver reads): with REDIS_DB=14 the session key must land
        // in DB 14 and NOT in DB 0. Uses DB 14, deliberately different
        // from the class-wide REDIS_DB=15, to prove the env value drives it.
        $raw = new \Redis();
        $connected = $raw->connect('127.0.0.1', 6379, 1.0);
        if (!$connected) {
            $this->markTestSkipped('Redis not available');
        }
        $this->raw = $raw;
        $raw->select(self::REDIS_DB);
        $this->setEnv([
            'REDIS_HOST' => '127.0.0.1',
            'REDIS_PORT' => '6379',
            'REDIS_DB' => (string) self::REDIS_DB,
        ]);
        unset($_ENV['REDIS_PASSWORD']);
        putenv('REDIS_PASSWORD');
        self::resetSessionRedis();
        Session::setInstance(null);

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
            $raw->select(14);
            $this->assertSame(1, $raw->exists('session:' . $id));
            $raw->select(0);
            $this->assertSame(0, $raw->exists('session:' . $id));
        } finally {
            // Delete only this test's own key, from both DBs.
            try {
                $raw->select(14);
                $raw->del('session:' . $id);
                $raw->select(0);
                $raw->del('session:' . $id);
            } catch (\Throwable) {
            }
            $raw->select(self::REDIS_DB);
        }
    }

    public function testPgsqlConnectionWithDefaultCharset(): void
    {
        // Regression: the pgsql DSN passed the MySQL default charset
        // utf8mb4 as --client_encoding, which PostgreSQL rejects
        // (FATAL: invalid value for parameter "client_encoding").
        // A pgsql connection with NO charset configured must connect,
        // with client_encoding UTF8. Skipped when no local cluster.
        if (!extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('pdo_pgsql not available');
        }
        try {
            $this->runPsql('DROP DATABASE IF EXISTS siro_163_pg');
            $this->runPsql('DROP ROLE IF EXISTS cov163_pg');
            $this->runPsql('CREATE DATABASE siro_163_pg');
            $this->runPsql("CREATE ROLE cov163_pg LOGIN PASSWORD 'cov163-pg-test'");
            $this->runPsql('ALTER DATABASE siro_163_pg OWNER TO cov163_pg');
        } catch (RuntimeException $e) {
            $this->markTestSkipped('PostgreSQL not available: ' . $e->getMessage());
        }
        $pdo = null;
        try {
            Database::configure([
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => 5432,
                'database' => 'siro_163_pg',
                'username' => 'cov163_pg',
                'password' => 'cov163-pg-test',
                // NOTE: no 'charset' — the default must work.
            ], 'pgdefault');
            $pdo = Database::connection('pgdefault');
            $this->assertInstanceOf(PDO::class, $pdo);
            $this->assertSame('1', (string) $pdo->query('SELECT 1')->fetchColumn());
            $this->assertSame('UTF8', (string) $pdo->query('SHOW client_encoding')->fetchColumn());
        } finally {
            // Drop the local PDO reference first: DROP DATABASE fails
            // while any session is still connected to it.
            $pdo = null;
            Database::purgeAll();
            try {
                $this->runPsql('DROP DATABASE IF EXISTS siro_163_pg');
                $this->runPsql('DROP ROLE IF EXISTS cov163_pg');
            } catch (RuntimeException) {
            }
        }
    }

    private function runPsql(string $sql): void
    {
        $cmd = 'su postgres -c '
            . escapeshellarg('psql -v ON_ERROR_STOP=1 -c ' . escapeshellarg($sql));
        exec($cmd, $output, $code);
        if ($code !== 0) {
            throw new RuntimeException('psql failed (' . $sql . '): ' . implode("\n", $output));
        }
    }
}
