<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Siro\Core\DB\Blueprint;
use Siro\Core\Schema;

/**
 * Lane B coverage: Schema DDL across the SQLite (default) and MySQL
 * drivers — table()/duplicate-column skip, rename paths, foreign-key
 * inspection and hasDatabase().
 *
 * NOTE: the 'foreign' error-skip branch in Schema::table() fires on
 * SQLite (the message is lowercased before the check, so SQLite's
 * `near "FOREIGN": syntax error` matches) and rethrows on MySQL,
 * where the skip only applies to the sqlite driver. The pgsql
 * branches are not coverable in this environment (no PostgreSQL
 * server).
 */
final class CoverageCoreSchemaTest extends TestCase
{
    private PDO $sqlite;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sqlite = new PDO('sqlite::memory:');
        $this->sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        Schema::connect($this->sqlite);
    }

    protected function tearDown(): void
    {
        Schema::resetPdo();
        parent::tearDown();
    }

    private function createUsers(): void
    {
        Schema::create('covb_users', static function (Blueprint $t): void {
            $t->id();
            $t->string('name');
            $t->integer('age');
        });
    }

    /** @return PDO|null null when MySQL is unavailable (test is skipped) */
    private function mysqlPdo(): ?PDO
    {
        try {
            $pdo = new PDO('mysql:host=localhost;dbname=siro_cov_lane_b;charset=utf8mb4', 'root', '');
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            return $pdo;
        } catch (PDOException) {
            return null;
        }
    }

    private function requireMysql(): PDO
    {
        $pdo = $this->mysqlPdo();
        if ($pdo === null) {
            $this->markTestSkipped('MySQL unavailable.');
        }
        /** @var PDO $pdo */
        return $pdo;
    }

    /** @param array<int, string> $tables */
    private function dropMysqlTables(PDO $pdo, array $tables): void
    {
        foreach ($tables as $table) {
            try {
                $pdo->exec("DROP TABLE IF EXISTS `{$table}`");
            } catch (PDOException) {
                // Cleanup is best-effort.
            }
        }
    }

    // ── SQLite ──────────────────────────────────────────────────────

    public function testCreateHasTableDrop(): void
    {
        $this->assertFalse(Schema::hasTable('covb_users'));
        $this->createUsers();
        $this->assertTrue(Schema::hasTable('covb_users'));
        $this->assertSame(['id', 'name', 'age'], Schema::getColumnListing('covb_users'));
        $this->assertTrue(Schema::hasColumn('covb_users', 'name'));
        $this->assertFalse(Schema::hasColumn('covb_users', 'nope'));
        $this->assertFalse(Schema::hasColumn('covb_missing', 'name'));

        Schema::drop('covb_users');
        $this->assertFalse(Schema::hasTable('covb_users'));

        Schema::dropIfExists('covb_users');
        $this->assertFalse(Schema::hasTable('covb_users'));

        // drop() uses DROP TABLE IF EXISTS, so it is a no-op here.
        Schema::drop('covb_users');
        $this->assertFalse(Schema::hasTable('covb_users'));
    }

    public function testTableAddColumnAndDuplicateColumnSkipped(): void
    {
        $this->createUsers();
        Schema::table('covb_users', static function (Blueprint $t): void {
            $t->string('email');
        });
        $this->assertTrue(Schema::hasColumn('covb_users', 'email'));

        // Adding an existing column raises 'duplicate column name' on
        // SQLite — Schema::table() skips it silently.
        Schema::table('covb_users', static function (Blueprint $t): void {
            $t->string('name');
        });
        $this->assertSame(['id', 'name', 'age', 'email'], Schema::getColumnListing('covb_users'));
    }

    public function testTableRethrowsNonMatchingErrors(): void
    {
        $this->createUsers();
        $this->expectException(PDOException::class);
        $this->expectExceptionMessage('no such column');
        Schema::table('covb_users', static function (Blueprint $t): void {
            $t->dropColumn('nope');
        });
    }

    public function testTableDropForeignSkippedOnSqlite(): void
    {
        // Schema::table() lowercases the message before the check, so
        // SQLite's `near "FOREIGN": syntax error` matches the 'foreign'
        // skip and the statement is silently ignored.
        $this->createUsers();
        Schema::table('covb_users', static function (Blueprint $t): void {
            $t->dropForeign('fk_x');
        });
        $this->assertTrue(Schema::hasTable('covb_users'));
        $this->assertSame(['id', 'name', 'age'], Schema::getColumnListing('covb_users'));
    }

    public function testDropColumn(): void
    {
        $this->createUsers();
        Schema::dropColumn('covb_users', 'age');
        $this->assertFalse(Schema::hasColumn('covb_users', 'age'));
        $this->assertSame(['id', 'name'], Schema::getColumnListing('covb_users'));

        // Dropping a missing column is swallowed.
        Schema::dropColumn('covb_users', 'nope');
        $this->assertSame(['id', 'name'], Schema::getColumnListing('covb_users'));
    }

    public function testRenameColumnSqlite(): void
    {
        Schema::create('covb_pair', static function (Blueprint $t): void {
            $t->id();
            $t->string('a');
        });
        Schema::renameColumn('covb_pair', 'a', 'b');
        $this->assertTrue(Schema::hasColumn('covb_pair', 'b'));
        $this->assertFalse(Schema::hasColumn('covb_pair', 'a'));
    }

    public function testRenameTable(): void
    {
        $this->createUsers();
        Schema::rename('covb_users', 'covb_people');
        $this->assertTrue(Schema::hasTable('covb_people'));
        $this->assertFalse(Schema::hasTable('covb_users'));
    }

    public function testHasForeignKeySqlite(): void
    {
        Schema::create('covb_parent', static function (Blueprint $t): void {
            $t->id();
        });
        Schema::create('covb_child', static function (Blueprint $t): void {
            $t->id();
            $t->integer('parent_id');
            $t->foreign('parent_id')->references('id')->on('covb_parent');
        });
        $this->assertTrue(Schema::hasForeignKey('covb_child', 'parent_id'));
        $this->assertTrue(Schema::hasForeignKey('covb_child', 'parent_id', 'covb_parent'));
        $this->assertFalse(Schema::hasForeignKey('covb_child', 'parent_id', 'covb_other'));
        $this->assertFalse(Schema::hasForeignKey('covb_child', 'id'));
        $this->assertFalse(Schema::hasForeignKey('covb_missing', 'parent_id'));
    }

    public function testHasDatabaseSqliteAlwaysTrue(): void
    {
        $this->assertTrue(Schema::hasDatabase('whatever'));
    }

    // ── MySQL ───────────────────────────────────────────────────────

    public function testMysqlCreateRenameColumnAndRenameTable(): void
    {
        $pdo = $this->requireMysql();
        Schema::connect($pdo);
        $this->dropMysqlTables($pdo, ['covb_m_a', 'covb_m_b']);
        try {
            Schema::create('covb_m_a', static function (Blueprint $t): void {
                $t->id();
                $t->string('old_name');
            });
            $this->assertTrue(Schema::hasTable('covb_m_a'));
            $this->assertSame(['id', 'old_name'], Schema::getColumnListing('covb_m_a'));

            // MySQL renameColumn goes through the CHANGE branch.
            Schema::renameColumn('covb_m_a', 'old_name', 'new_name');
            $this->assertSame(['id', 'new_name'], Schema::getColumnListing('covb_m_a'));

            // MySQL rename goes through the RENAME TABLE branch.
            Schema::rename('covb_m_a', 'covb_m_b');
            $this->assertTrue(Schema::hasTable('covb_m_b'));
            $this->assertFalse(Schema::hasTable('covb_m_a'));
        } finally {
            $this->dropMysqlTables($pdo, ['covb_m_a', 'covb_m_b']);
        }
    }

    public function testMysqlHasTableAndDropColumn(): void
    {
        $pdo = $this->requireMysql();
        Schema::connect($pdo);
        $this->dropMysqlTables($pdo, ['covb_m_c']);
        try {
            $this->assertFalse(Schema::hasTable('covb_m_c'));
            Schema::create('covb_m_c', static function (Blueprint $t): void {
                $t->id();
                $t->string('keep');
                $t->string('drop_me');
            });
            $this->assertTrue(Schema::hasTable('covb_m_c'));

            Schema::dropColumn('covb_m_c', 'drop_me');
            $this->assertSame(['id', 'keep'], Schema::getColumnListing('covb_m_c'));

            // Dropping a missing column is swallowed on MySQL too.
            Schema::dropColumn('covb_m_c', 'nope');
            $this->assertSame(['id', 'keep'], Schema::getColumnListing('covb_m_c'));
        } finally {
            $this->dropMysqlTables($pdo, ['covb_m_c']);
        }
    }

    public function testMysqlHasForeignKey(): void
    {
        $pdo = $this->requireMysql();
        Schema::connect($pdo);
        $this->dropMysqlTables($pdo, ['covb_m_child', 'covb_m_parent']);
        try {
            Schema::create('covb_m_parent', static function (Blueprint $t): void {
                $t->id();
            });
            Schema::create('covb_m_child', static function (Blueprint $t): void {
                $t->id();
                // bigint() compiles to BIGINT UNSIGNED on MySQL, matching
                // id(). (foreignId() falls through to TEXT in
                // compileColumnType and would fail with MySQL 3780.)
                $t->bigint('parent_id');
                $t->foreign('parent_id')->references('id')->on('covb_m_parent');
            });
            $this->assertTrue(Schema::hasForeignKey('covb_m_child', 'parent_id'));
            $this->assertTrue(Schema::hasForeignKey('covb_m_child', 'parent_id', 'covb_m_parent'));
            $this->assertFalse(Schema::hasForeignKey('covb_m_child', 'parent_id', 'covb_m_other'));
            $this->assertFalse(Schema::hasForeignKey('covb_m_child', 'id'));
        } finally {
            $this->dropMysqlTables($pdo, ['covb_m_child', 'covb_m_parent']);
        }
    }

    public function testMysqlHasDatabase(): void
    {
        $pdo = $this->requireMysql();
        Schema::connect($pdo);
        $this->assertTrue(Schema::hasDatabase('siro_cov_lane_b'));
        $this->assertFalse(Schema::hasDatabase('covb_no_such_db_xyz'));
    }

    public function testMysqlTableForeignKeyErrorRethrows(): void
    {
        $pdo = $this->requireMysql();
        Schema::connect($pdo);
        $this->dropMysqlTables($pdo, ['covb_m_d', 'covb_m_d_parent']);
        try {
            Schema::create('covb_m_d_parent', static function (Blueprint $t): void {
                $t->id();
            });
            Schema::create('covb_m_d', static function (Blueprint $t): void {
                $t->id();
                // Signed INT vs the referenced BIGINT UNSIGNED id:
                // MySQL 3780 "are incompatible" — Schema::table() only
                // skips errors on sqlite, so on MySQL it rethrows.
                $t->integer('parent_id');
            });
            try {
                Schema::table('covb_m_d', static function (Blueprint $t): void {
                    $t->foreign('parent_id')->references('id')->on('covb_m_d_parent');
                });
                $this->fail('Expected PDOException.');
            } catch (PDOException $e) {
                $this->assertStringContainsString('foreign key constraint', $e->getMessage());
            }
            $this->assertFalse(Schema::hasForeignKey('covb_m_d', 'parent_id'));
        } finally {
            $this->dropMysqlTables($pdo, ['covb_m_d', 'covb_m_d_parent']);
        }
    }

    public function testMysqlRenameColumnPreservesDefinition(): void
    {
        $pdo = $this->requireMysql();
        Schema::connect($pdo);
        $this->dropMysqlTables($pdo, ['covb_m_f']);
        try {
            Schema::create('covb_m_f', static function (Blueprint $t): void {
                $t->id();
                $t->string('with_default')->default('hello');
                $t->timestamp('ts')->useCurrent();
                $t->integer('num')->default(42);
            });
            // String default is re-quoted; CURRENT_TIMESTAMP stays
            // unquoted; numeric default is inlined; the auto-increment
            // id keeps its EXTRA.
            Schema::renameColumn('covb_m_f', 'with_default', 'renamed_default');
            Schema::renameColumn('covb_m_f', 'ts', 'renamed_ts');
            Schema::renameColumn('covb_m_f', 'num', 'renamed_num');
            Schema::renameColumn('covb_m_f', 'id', 'renamed_id');
            $this->assertSame(
                ['renamed_id', 'renamed_default', 'renamed_ts', 'renamed_num'],
                Schema::getColumnListing('covb_m_f')
            );
            // Renaming a column that does not exist fails loudly.
            try {
                Schema::renameColumn('covb_m_f', 'nope', 'x');
                $this->fail('Expected RuntimeException.');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('does not exist', $e->getMessage());
            }
        } finally {
            $this->dropMysqlTables($pdo, ['covb_m_f']);
        }
    }

    public function testMysqlTableAddColumn(): void
    {
        $pdo = $this->requireMysql();
        Schema::connect($pdo);
        $this->dropMysqlTables($pdo, ['covb_m_e']);
        try {
            Schema::create('covb_m_e', static function (Blueprint $t): void {
                $t->id();
            });
            Schema::table('covb_m_e', static function (Blueprint $t): void {
                $t->string('added');
            });
            $this->assertTrue(Schema::hasColumn('covb_m_e', 'added'));
        } finally {
            $this->dropMysqlTables($pdo, ['covb_m_e']);
        }
    }
}
