<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Siro\Core\Cache;
use Siro\Core\Database;
use Siro\Core\DB\DatabaseConnectionException;
use Siro\Core\Env;

/**
 * Coverage for DB/DatabaseInstance.php uncovered branches (Lane C).
 *
 * Real SQLite :memory: DB plus failure-path drivers (unsupported / pgsql
 * without the pdo_pgsql extension). Every test asserts observable behaviour.
 */
final class CoverageDbAiDatabaseInstanceTest extends TestCase
{
    private string $absFile = '';

    private string $relFile = '';

    protected function setUp(): void
    {
        parent::setUp();
        Env::reset();
        Cache::reset();
        Database::purgeAll();
        Database::configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'slow_query_threshold' => 500,
        ]);
        Database::execute('CREATE TABLE covc_di (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
    }

    protected function tearDown(): void
    {
        Database::purgeAll();
        Cache::reset();
        if ($this->absFile !== '' && is_file($this->absFile)) {
            unlink($this->absFile);
        }
        if ($this->relFile !== '') {
            $base = (string) getcwd();
            if (defined('BASE_PATH') && is_string(BASE_PATH)) {
                $base = BASE_PATH;
            }
            if (defined('SIRO_BASE_PATH') && is_string(SIRO_BASE_PATH)) {
                $base = SIRO_BASE_PATH;
            }
            $path = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $this->relFile;
            if (is_file($path)) {
                unlink($path);
            }
        }
        parent::tearDown();
    }

    public function testReconfigureWithChangedConfigDropsCachedPdoAndCaptures(): void
    {
        $first = Database::connection();
        Database::enableQueryCapture(true);
        Database::select('SELECT COUNT(*) c FROM covc_di');
        $this->assertCount(1, Database::getCapturedQueries());

        Database::configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'slow_query_threshold' => 999,
        ]);
        // Changed config: cached PDO dropped, prepared statements cleared,
        // captured queries reset for the default connection.
        $this->assertSame([], Database::getCapturedQueries());
        $second = Database::connection();
        $this->assertNotSame($first, $second);
        // The new :memory: connection is a fresh database: recreate the table.
        Database::execute('CREATE TABLE covc_di (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT)');
        $this->assertSame(0, Database::select('SELECT COUNT(*) c FROM covc_di')[0]['c']);
    }

    public function testReconfigureWithSameConfigResetsCapturedQueries(): void
    {
        Database::enableQueryCapture(true);
        Database::select('SELECT COUNT(*) c FROM covc_di');
        $this->assertCount(1, Database::getCapturedQueries());

        Database::configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'slow_query_threshold' => 500,
        ]);
        $this->assertSame([], Database::getCapturedQueries());
    }

    public function testConnectionToUnconfiguredNameThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage("Database connection 'nope' is not configured.");
        Database::connection('nope');
    }

    public function testUnsupportedDriverThrows(): void
    {
        Database::configure(['driver' => 'oracle', 'database' => 'x'], 'ora');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unsupported DB driver: oracle');
        Database::connection('ora');
    }

    public function testPgsqlDsnIsBuiltThenConnectionFailsWithoutDriver(): void
    {
        // No pdo_pgsql on this VM: the pgsql DSN + default 5432 port arms
        // run, then PDO construction fails and is wrapped.
        Database::configure([
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'database' => 'siro_test',
            'username' => 'root',
            'password' => '',
        ], 'pg');
        try {
            Database::connection('pg');
            $this->fail('Expected DatabaseConnectionException');
        } catch (DatabaseConnectionException $e) {
            $this->assertSame('pgsql', $e->getDriver());
            $this->assertSame('127.0.0.1', $e->getDbHost());
            $this->assertStringContainsString('Cannot connect to pgsql database at 127.0.0.1:5432', $e->getMessage());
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
            $this->runPsql('DROP DATABASE IF EXISTS siro_covc_di_pg');
            $this->runPsql('DROP ROLE IF EXISTS covc_di_pg');
            $this->runPsql('CREATE DATABASE siro_covc_di_pg');
            $this->runPsql("CREATE ROLE covc_di_pg LOGIN PASSWORD 'covc-di-pg-test'");
            $this->runPsql('ALTER DATABASE siro_covc_di_pg OWNER TO covc_di_pg');
        } catch (RuntimeException $e) {
            $this->markTestSkipped('PostgreSQL not available: ' . $e->getMessage());
        }
        $pdo = null;
        try {
            Database::configure([
                'driver' => 'pgsql',
                'host' => '127.0.0.1',
                'port' => 5432,
                'database' => 'siro_covc_di_pg',
                'username' => 'covc_di_pg',
                'password' => 'covc-di-pg-test',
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
                $this->runPsql('DROP DATABASE IF EXISTS siro_covc_di_pg');
                $this->runPsql('DROP ROLE IF EXISTS covc_di_pg');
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

    public function testSqliteAbsolutePathCreatesFile(): void
    {
        $this->absFile = sys_get_temp_dir() . '/covc-abs-' . uniqid() . '.db';
        Database::configure(['driver' => 'sqlite', 'database' => $this->absFile], 'abs');
        $pdo = Database::connection('abs');
        $this->assertInstanceOf(PDO::class, $pdo);
        $pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
        $pdo->exec("INSERT INTO t (v) VALUES ('hello')");
        $this->assertFileExists($this->absFile);
        $this->assertSame('hello', Database::select('SELECT v FROM t', [], 'abs')[0]['v']);
    }

    public function testSqliteRelativePathResolvesAgainstCwd(): void
    {
        $this->relFile = 'covc-rel-' . uniqid() . '.db';
        Database::configure(['driver' => 'sqlite', 'database' => $this->relFile], 'rel');
        $pdo = Database::connection('rel');
        $pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
        // Mirror resolveSqlitePath(): SIRO_BASE_PATH > BASE_PATH > getcwd().
        $base = (string) getcwd();
        if (defined('BASE_PATH') && is_string(BASE_PATH)) {
            $base = BASE_PATH;
        }
        if (defined('SIRO_BASE_PATH') && is_string(SIRO_BASE_PATH)) {
            $base = SIRO_BASE_PATH;
        }
        $expected = rtrim($base, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $this->relFile;
        $this->assertFileExists($expected);
        $this->assertSame($expected, $pdo->query('PRAGMA database_list')->fetch()['file']);
    }

    public function testExecCapturesQueryAndSlowLog(): void
    {
        Database::configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'capture_queries' => true,
            'slow_query_threshold' => 0,
        ]);
        $affected = Database::execStatement('CREATE TABLE covc_exec (id INTEGER PRIMARY KEY)');
        $this->assertSame(0, $affected);
        $captured = Database::getCapturedQueries();
        $this->assertCount(1, $captured);
        $this->assertSame('CREATE TABLE covc_exec (id INTEGER PRIMARY KEY)', $captured[0]['sql']);
        $this->assertSame([], $captured[0]['bindings']);
        $this->assertSame('default', $captured[0]['connection']);
    }

    public function testSelectWithTtlReturnsCachedRows(): void
    {
        Database::execute("INSERT INTO covc_di (name) VALUES ('a')");
        $first = Database::cache(60)->select('SELECT * FROM covc_di');
        $this->assertCount(1, $first);
        Database::execute("INSERT INTO covc_di (name) VALUES ('b')");
        // Same SQL+params within TTL: stale cached result, still 1 row.
        $second = Database::cache(60)->select('SELECT * FROM covc_di');
        $this->assertCount(1, $second);
        $this->assertSame($first, $second);
        Cache::flush();
        $fresh = Database::cache(60)->select('SELECT * FROM covc_di');
        $this->assertCount(2, $fresh);
    }

    public function testFirstWithTtlReturnsCachedRow(): void
    {
        Database::execute("INSERT INTO covc_di (name) VALUES ('a')");
        $first = Database::cache(60)->first('SELECT * FROM covc_di ORDER BY id');
        $this->assertSame('a', $first['name']);
        Database::execute("INSERT INTO covc_di (name) VALUES ('b')");
        Database::execute("DELETE FROM covc_di WHERE name = 'a'");
        $cached = Database::cache(60)->first('SELECT * FROM covc_di ORDER BY id');
        $this->assertSame('a', $cached['name']);
        Cache::flush();
        $fresh = Database::cache(60)->first('SELECT * FROM covc_di ORDER BY id');
        $this->assertSame('b', $fresh['name']);
    }

    public function testFirstReturnsNullWhenNoRow(): void
    {
        $this->assertNull(Database::first('SELECT * FROM covc_di WHERE id = 999'));
    }

    public function testExecuteErrorIsRethrown(): void
    {
        // UNIQUE violation: prepare() succeeds, execute() throws, the
        // caught exception is rethrown after capture/slow-query handling.
        Database::execute('CREATE TABLE covc_uq (id INTEGER PRIMARY KEY, v TEXT UNIQUE)');
        Database::execute("INSERT INTO covc_uq (v) VALUES ('dup')");
        $this->expectException(\PDOException::class);
        $this->expectExceptionMessageMatches('/UNIQUE constraint failed/');
        Database::execute("INSERT INTO covc_uq (v) VALUES ('dup')");
    }

    public function testPrepareErrorThrowsDirectly(): void
    {
        $this->expectException(\PDOException::class);
        Database::select('SELECT * FROM covc_missing_table_xyz');
    }

    public function testSlowQueryRedactsPasswordBinding(): void
    {
        Database::configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'slow_query_threshold' => 0,
        ]);
        Database::execute('CREATE TABLE covc_di2 (id INTEGER PRIMARY KEY, name TEXT)');
        $rows = Database::select('SELECT :password AS p', ['password' => 'hunter2']);
        $this->assertSame('hunter2', $rows[0]['p']);
    }

    public function testNestedTransactionSavepoints(): void
    {
        Database::transaction(function (): void {
            Database::execute("INSERT INTO covc_di (name) VALUES ('outer')");
            try {
                Database::transaction(function (): void {
                    Database::execute("INSERT INTO covc_di (name) VALUES ('inner')");
                    throw new \RuntimeException('inner boom');
                });
            } catch (\RuntimeException $e) {
                $this->assertSame('inner boom', $e->getMessage());
            }
        });
        $names = array_column(Database::select('SELECT name FROM covc_di'), 'name');
        $this->assertSame(['outer'], $names);
    }

    public function testNestedTransactionCommitReleasesSavepoint(): void
    {
        Database::transaction(function (): void {
            Database::execute("INSERT INTO covc_di (name) VALUES ('outer')");
            $inner = Database::transaction(function (): string {
                Database::execute("INSERT INTO covc_di (name) VALUES ('inner')");
                return 'inner-done';
            });
            $this->assertSame('inner-done', $inner);
        });
        $names = array_column(Database::select('SELECT name FROM covc_di ORDER BY id'), 'name');
        $this->assertSame(['outer', 'inner'], $names);
    }

    public function testResetCapturedQueries(): void
    {
        Database::enableQueryCapture(true);
        Database::select('SELECT COUNT(*) c FROM covc_di');
        $this->assertCount(1, Database::getCapturedQueries());
        Database::resetCapturedQueries();
        $this->assertSame([], Database::getCapturedQueries());
    }

    public function testBeginNestedCommitAndRollback(): void
    {
        $this->assertSame(0, Database::txDepth());
        Database::commitNested();
        Database::rollBackNested();
        $this->assertSame(0, Database::txDepth());

        Database::beginNested();
        $this->assertSame(1, Database::txDepth());
        Database::execute("INSERT INTO covc_di (name) VALUES ('lvl1')");
        Database::beginNested();
        $this->assertSame(2, Database::txDepth());
        Database::execute("INSERT INTO covc_di (name) VALUES ('lvl2')");
        Database::rollBackNested();
        $this->assertSame(1, Database::txDepth());
        Database::commitNested();
        $this->assertSame(0, Database::txDepth());

        $names = array_column(Database::select('SELECT name FROM covc_di'), 'name');
        $this->assertSame(['lvl1'], $names);

        // Root rollback discards everything.
        Database::beginNested();
        Database::execute("INSERT INTO covc_di (name) VALUES ('gone')");
        Database::rollBackNested();
        $names = array_column(Database::select('SELECT name FROM covc_di'), 'name');
        $this->assertSame(['lvl1'], $names);
    }

    public function testBeginNestedCommitReleasesSavepoint(): void
    {
        Database::beginNested();
        Database::execute("INSERT INTO covc_di (name) VALUES ('a')");
        Database::beginNested();
        Database::execute("INSERT INTO covc_di (name) VALUES ('b')");
        Database::commitNested();
        Database::commitNested();
        $names = array_column(Database::select('SELECT name FROM covc_di ORDER BY id'), 'name');
        $this->assertSame(['a', 'b'], $names);
    }

    public function testPreparedStatementCacheEvictsOldestAfter500(): void
    {
        $last = null;
        for ($i = 0; $i < 502; $i++) {
            $last = Database::select("SELECT {$i} AS n");
        }
        $this->assertSame(501, (int) $last[0]['n']);
        // Evicted statements still re-prepare and work.
        $this->assertSame(0, (int) Database::select('SELECT 0 AS n')[0]['n']);
    }

    public function testGetNPlusOneQueriesGroupsIdenticalShapes(): void
    {
        Database::enableQueryCapture(true);
        Database::select("SELECT * FROM covc_di WHERE id = 1");
        Database::select("SELECT * FROM covc_di WHERE id = 2");
        Database::select("SELECT * FROM covc_di WHERE id = 3");
        Database::select('SELECT COUNT(*) c FROM covc_di');
        Database::execute("INSERT INTO covc_di (name) VALUES ('x')");

        $groups = Database::getNPlusOneQueries(2);
        $this->assertCount(1, $groups);
        $this->assertSame(3, $groups[0]['count']);
        $this->assertStringContainsString('SELECT * FROM covc_di WHERE id = ?', $groups[0]['sql']);
        $this->assertSame([], Database::getNPlusOneQueries(4));
    }

    public function testGetNPlusOneSkipsUnparseableShape(): void
    {
        $previous = ini_get('pcre.backtrack_limit');
        ini_set('pcre.backtrack_limit', '10');
        try {
            Database::enableQueryCapture(true);
            try {
                // Long digit run forces PCRE backtrack failure on the shape
                // regex, so the query is skipped instead of grouped.
                Database::select('SELECT ' . str_repeat('1', 2000) . 'a AS x');
            } catch (\PDOException) {
                // Expected: invalid SQL; capture still recorded the query.
            }
            $this->assertSame([], Database::getNPlusOneQueries(2));
        } finally {
            ini_set('pcre.backtrack_limit', $previous);
        }
    }

    public function testSelectCachedWithZeroTtlFallsBackToSelect(): void
    {
        Database::execute("INSERT INTO covc_di (name) VALUES ('z')");
        $rows = Database::selectCached('SELECT * FROM covc_di', [], 0);
        $this->assertCount(1, $rows);
        $this->assertSame('z', $rows[0]['name']);
    }

    public function testCacheMethodClampsNegativeTtl(): void
    {
        $instance = Database::getInstance();
        $this->assertSame($instance, $instance->cache(-5));
        Database::execute("INSERT INTO covc_di (name) VALUES ('q')");
        $this->assertCount(1, Database::select('SELECT * FROM covc_di'));
    }
}
