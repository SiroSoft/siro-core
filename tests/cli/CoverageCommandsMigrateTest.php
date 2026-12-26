<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Cli;

use PDO;
use PHPUnit\Framework\TestCase;
use Siro\Core\Commands\MigrateFreshCommand;
use Siro\Core\Commands\MigrateRefreshCommand;
use Siro\Core\Commands\MigrateResetCommand;
use Siro\Core\Database;
use Siro\Core\Env;

/**
 * Coverage lane A: migrate:fresh / migrate:refresh / migrate:reset
 * (+ the shared MigrationBaseCommand trait they use).
 */
final class CoverageCommandsMigrateTest extends TestCase
{
    private string $tempDir = '';
    private string $dbFile = '';

    protected function setUp(): void
    {
        Env::reset();
        Database::purgeAll();
        $this->tempDir = sys_get_temp_dir() . '/siro_cov_a_mig_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir . '/config', 0777, true);
        mkdir($this->tempDir . '/database/migrations', 0777, true);
        $this->dbFile = $this->tempDir . '/app.sqlite';
        file_put_contents(
            $this->tempDir . '/config/database.php',
            "<?php return ['driver' => 'sqlite', 'database' => '" . $this->dbFile . "'];"
        );
        $this->writeEnv("APP_ENV=local\nDB_CONNECTION=sqlite\n");
    }

    protected function tearDown(): void
    {
        Database::purgeAll();
        Env::reset();
        $this->rrmdir($this->tempDir);
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (
            new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            ) as $entry
        ) {
            /** @var \SplFileInfo $entry */
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($dir);
    }

    private function writeEnv(string $content): void
    {
        file_put_contents($this->tempDir . '/.env', $content);
    }

    /** @return array{0: int, 1: string} */
    private function runCmd(object $cmd, array $args): array
    {
        ob_start();
        try {
            $code = $cmd->run($args);
        } finally {
            $out = (string) ob_get_clean();
        }
        return [$code, $out];
    }

    private function pdo(): PDO
    {
        $pdo = new PDO('sqlite:' . $this->dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    private function writeMigration(string $name, string $body): void
    {
        file_put_contents($this->tempDir . '/database/migrations/' . $name, $body);
    }

    private function goodMigrations(): void
    {
        $this->writeMigration('2026_01_01_000001_create_alpha.php', <<<'PHP'
<?php
return new class {
    public function up(PDO $db): void { $db->exec('CREATE TABLE alpha (id INTEGER PRIMARY KEY, name TEXT)'); }
    public function down(PDO $db): void { $db->exec('DROP TABLE IF EXISTS alpha'); }
};
PHP);
        $this->writeMigration('2026_01_01_000002_create_beta.php', <<<'PHP'
<?php
return new class {
    public function up(PDO $db): void { $db->exec('CREATE TABLE beta (id INTEGER PRIMARY KEY, alpha_id INTEGER)'); }
    public function down(PDO $db): void { $db->exec('DROP TABLE IF EXISTS beta'); }
};
PHP);
    }

    private function tableExists(string $table): bool
    {
        $stmt = $this->pdo()->prepare("SELECT name FROM sqlite_master WHERE type='table' AND name=?");
        $stmt->execute([$table]);
        return $stmt->fetchColumn() !== false;
    }

    /** @return array<int, array<string, mixed>> */
    private function migrationRows(): array
    {
        if (!$this->tableExists('migrations')) {
            return [];
        }
        /** @var array<int, array<string, mixed>> $rows */
        $rows = $this->pdo()->query('SELECT migration, batch FROM migrations ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        return $rows;
    }

    // ── MigrateFreshCommand ──────────────────────────────────────────

    public function testMigrateFreshRunsMigrations(): void
    {
        $this->goodMigrations();
        [$code, $out] = $this->runCmd(new MigrateFreshCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Dropping all tables...', $out);
        $this->assertStringContainsString('All tables dropped.', $out);
        $this->assertStringContainsString('Migrated: 2026_01_01_000001_create_alpha.php', $out);
        $this->assertStringContainsString('Migrated: 2026_01_01_000002_create_beta.php', $out);
        $this->assertStringContainsString('Migration completed. Ran 2 migration(s).', $out);
        $this->assertTrue($this->tableExists('alpha'));
        $this->assertTrue($this->tableExists('beta'));
        $rows = $this->migrationRows();
        $this->assertCount(2, $rows);
        $this->assertSame(1, (int) $rows[0]['batch']);
        $this->assertSame(1, (int) $rows[1]['batch']);
    }

    public function testMigrateFreshDropsPreExistingTables(): void
    {
        $this->goodMigrations();
        $this->pdo()->exec('CREATE TABLE legacy (id INTEGER PRIMARY KEY)');
        $this->assertTrue($this->tableExists('legacy'));
        [$code] = $this->runCmd(new MigrateFreshCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertFalse($this->tableExists('legacy'));
        $this->assertTrue($this->tableExists('alpha'));
    }

    public function testMigrateFreshSkipsInvalidMigrations(): void
    {
        $this->goodMigrations();
        $this->writeMigration('2026_01_01_000003_broken.php', "<?php\nreturn 42;\n");
        $this->writeMigration('2026_01_01_000004_no_up.php', <<<'PHP'
<?php
return new class {
    public function down(PDO $db): void {}
};
PHP);
        [$code, $out] = $this->runCmd(new MigrateFreshCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Skipped invalid migration: 2026_01_01_000003_broken.php', $out);
        $this->assertStringContainsString('Skipped invalid migration: 2026_01_01_000004_no_up.php', $out);
        $this->assertStringContainsString('Migration completed. Ran 2 migration(s).', $out);
    }

    public function testMigrateFreshFailingMigrationReturnsOne(): void
    {
        $this->goodMigrations();
        $this->writeMigration('2026_01_01_000003_fails.php', <<<'PHP'
<?php
return new class {
    public function up(PDO $db): void { throw new RuntimeException('cov migration boom'); }
    public function down(PDO $db): void {}
};
PHP);
        [$code, $out] = $this->runCmd(new MigrateFreshCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Migration failed: 2026_01_01_000003_fails.php', $out);
        $this->assertStringContainsString('cov migration boom', $out);
        $this->assertTrue($this->tableExists('alpha'));
        $rows = $this->migrationRows();
        $this->assertCount(2, $rows);
    }

    public function testMigrateFreshWithSeedAndNoSeeders(): void
    {
        $this->goodMigrations();
        [$code, $out] = $this->runCmd(new MigrateFreshCommand($this->tempDir), ['--seed']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Running seeders...', $out);
        $this->assertStringContainsString('No seeders found', $out);
    }

    public function testMigrateFreshProductionRefusalWithoutForce(): void
    {
        // Env::load() never lets a .env file override a key that already
        // exists in the real process environment (bootstrap sets
        // APP_ENV=testing), so production must be set in the real env.
        putenv('APP_ENV=production');
        $_ENV['APP_ENV'] = 'production';
        try {
            $this->writeEnv("APP_ENV=production\nDB_CONNECTION=sqlite\n");
            $this->goodMigrations();
            [$code, $out] = $this->runCmd(new MigrateFreshCommand($this->tempDir), []);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('Refusing to run migrate:fresh in production', $out);
            $this->assertFalse($this->tableExists('alpha'));
        } finally {
            putenv('APP_ENV=testing');
            $_ENV['APP_ENV'] = 'testing';
        }
    }

    public function testMigrateFreshProductionWithForce(): void
    {
        putenv('APP_ENV=production');
        $_ENV['APP_ENV'] = 'production';
        try {
            $this->writeEnv("APP_ENV=production\nDB_CONNECTION=sqlite\n");
            $this->goodMigrations();
            [$code, $out] = $this->runCmd(new MigrateFreshCommand($this->tempDir), ['--force']);
            $this->assertSame(0, $code);
            $this->assertStringContainsString('WARNING: Dropping all tables in production (--force).', $out);
            $this->assertTrue($this->tableExists('alpha'));
        } finally {
            putenv('APP_ENV=testing');
            $_ENV['APP_ENV'] = 'testing';
        }
    }

    public function testMigrateFreshConnectionFailure(): void
    {
        file_put_contents(
            $this->tempDir . '/config/database.php',
            "<?php return ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 59999,"
            . " 'database' => 'nope', 'username' => 'root', 'password' => ''];"
        );
        [$code] = $this->runCmd(new MigrateFreshCommand($this->tempDir), []);
        $this->assertSame(1, $code);
    }

    public function testMigrateFreshAddsBatchColumnToLegacyMigrationsTable(): void
    {
        // Pre-create a migrations table WITHOUT the batch column: the
        // shared ensureMigrationTable() must add it via ALTER TABLE.
        $this->pdo()->exec('CREATE TABLE migrations (id INTEGER PRIMARY KEY, migration VARCHAR(255) NOT NULL UNIQUE,'
            . ' created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP)');
        $this->goodMigrations();
        [$code] = $this->runCmd(new MigrateFreshCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $cols = $this->pdo()->query('PRAGMA table_info(migrations)')->fetchAll(PDO::FETCH_ASSOC);
        $names = array_column($cols, 'name');
        $this->assertContains('batch', $names);
        $rows = $this->migrationRows();
        $this->assertCount(2, $rows);
    }

    // ── MigrateRefreshCommand ────────────────────────────────────────

    public function testMigrateRefreshRollsBackAndReruns(): void
    {
        $this->goodMigrations();
        $this->assertSame(0, $this->runCmd(new MigrateFreshCommand($this->tempDir), [])[0]);
        [$code, $out] = $this->runCmd(new MigrateRefreshCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Rolled back: 2026_01_01_000002_create_beta.php', $out);
        $this->assertStringContainsString('Rolled back: 2026_01_01_000001_create_alpha.php', $out);
        $this->assertStringContainsString('Re-running all migrations...', $out);
        $this->assertStringContainsString('Refresh completed. Ran 2 migration(s).', $out);
        $this->assertTrue($this->tableExists('alpha'));
        $this->assertTrue($this->tableExists('beta'));
        // nextBatch() reads MAX(batch) AFTER reset deleted every row,
        // so the re-run starts a new history at batch 1.
        foreach ($this->migrationRows() as $row) {
            $this->assertSame(1, (int) $row['batch']);
        }
    }

    public function testMigrateRefreshSkipsInvalidMigration(): void
    {
        $this->goodMigrations();
        $this->assertSame(0, $this->runCmd(new MigrateFreshCommand($this->tempDir), [])[0]);
        $this->writeMigration('2026_01_01_000003_broken.php', "<?php\nreturn 'nope';\n");
        [$code, $out] = $this->runCmd(new MigrateRefreshCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Skipped invalid migration: 2026_01_01_000003_broken.php', $out);
    }

    public function testMigrateRefreshFailingMigrationReturnsOne(): void
    {
        $this->goodMigrations();
        $this->assertSame(0, $this->runCmd(new MigrateFreshCommand($this->tempDir), [])[0]);
        $this->writeMigration('2026_01_01_000003_fails.php', <<<'PHP'
<?php
return new class {
    public function up(PDO $db): void { throw new RuntimeException('cov refresh boom'); }
    public function down(PDO $db): void {}
};
PHP);
        [$code, $out] = $this->runCmd(new MigrateRefreshCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Migration failed: 2026_01_01_000003_fails.php', $out);
        $this->assertStringContainsString('cov refresh boom', $out);
    }

    public function testMigrateRefreshWithSeed(): void
    {
        $this->goodMigrations();
        [$code, $out] = $this->runCmd(new MigrateRefreshCommand($this->tempDir), ['--seed']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Refresh completed. Ran 2 migration(s).', $out);
        $this->assertStringContainsString('Running seeders...', $out);
    }

    // ── MigrateResetCommand ──────────────────────────────────────────

    public function testMigrateResetRollsBackAll(): void
    {
        $this->goodMigrations();
        $this->assertSame(0, $this->runCmd(new MigrateFreshCommand($this->tempDir), [])[0]);
        [$code, $out] = $this->runCmd(new MigrateResetCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Rolled back: 2026_01_01_000002_create_beta.php', $out);
        $this->assertStringContainsString('Rolled back: 2026_01_01_000001_create_alpha.php', $out);
        $this->assertStringContainsString('Reset completed. Rolled back 2 migration(s).', $out);
        $this->assertFalse($this->tableExists('alpha'));
        $this->assertFalse($this->tableExists('beta'));
        $this->assertSame([], $this->migrationRows());
    }

    public function testMigrateResetNothingToReset(): void
    {
        [$code, $out] = $this->runCmd(new MigrateResetCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Nothing to reset.', $out);
    }

    public function testMigrateResetMissingFileDeletesRow(): void
    {
        $this->goodMigrations();
        $this->assertSame(0, $this->runCmd(new MigrateFreshCommand($this->tempDir), [])[0]);
        unlink($this->tempDir . '/database/migrations/2026_01_01_000001_create_alpha.php');
        [$code, $out] = $this->runCmd(new MigrateResetCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Skipped (missing file): 2026_01_01_000001_create_alpha.php', $out);
        $this->assertStringContainsString('Rolled back: 2026_01_01_000002_create_beta.php', $out);
        $this->assertFalse($this->tableExists('beta'));
        $this->assertSame([], $this->migrationRows());
    }

    public function testMigrateResetSkipsMigrationWithoutDown(): void
    {
        $this->writeMigration('2026_01_01_000001_no_down.php', <<<'PHP'
<?php
return new class {
    public function up(PDO $db): void { $db->exec('CREATE TABLE nodown (id INTEGER PRIMARY KEY)'); }
};
PHP);
        $this->assertSame(0, $this->runCmd(new MigrateFreshCommand($this->tempDir), [])[0]);
        [$code, $out] = $this->runCmd(new MigrateResetCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Skipped (no down()): 2026_01_01_000001_no_down.php', $out);
        $this->assertTrue($this->tableExists('nodown'));
        $this->assertCount(1, $this->migrationRows());
    }

    public function testMigrateResetFailingDownReturnsOne(): void
    {
        $this->writeMigration('2026_01_01_000001_bad_down.php', <<<'PHP'
<?php
return new class {
    public function up(PDO $db): void { $db->exec('CREATE TABLE baddown (id INTEGER PRIMARY KEY)'); }
    public function down(PDO $db): void { throw new RuntimeException('cov down boom'); }
};
PHP);
        $this->assertSame(0, $this->runCmd(new MigrateFreshCommand($this->tempDir), [])[0]);
        [$code, $out] = $this->runCmd(new MigrateResetCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Reset failed: 2026_01_01_000001_bad_down.php', $out);
        $this->assertStringContainsString('cov down boom', $out);
        $this->assertTrue($this->tableExists('baddown'));
    }

    public function testMigrateResetSkipsEmptyMigrationName(): void
    {
        $this->goodMigrations();
        $this->assertSame(0, $this->runCmd(new MigrateFreshCommand($this->tempDir), [])[0]);
        $this->pdo()->exec("INSERT INTO migrations (migration, batch) VALUES ('', 1)");
        [$code, $out] = $this->runCmd(new MigrateResetCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Reset completed. Rolled back 2 migration(s).', $out);
        // The empty-name row is skipped, not deleted: it stays behind.
        $this->assertSame([['migration' => '', 'batch' => 1]], $this->migrationRows());
    }

    public function testMigrateFreshOnMysql(): void
    {
        try {
            $root = new PDO('mysql:host=127.0.0.1;port=3306;dbname=mysql', 'root', '');
        } catch (\PDOException) {
            $this->markTestSkipped('MySQL not available at 127.0.0.1:3306');
        }
        $root->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $root->exec('CREATE DATABASE IF NOT EXISTS `siro_cov_a`');
        try {
            $root->exec('USE `siro_cov_a`');
            $root->exec('DROP TABLE IF EXISTS stray');
            $root->exec('CREATE TABLE stray (id INT PRIMARY KEY)');
            file_put_contents(
                $this->tempDir . '/config/database.php',
                "<?php return ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306,"
                . " 'database' => 'siro_cov_a', 'username' => 'root', 'password' => ''];"
            );
            $this->writeEnv("APP_ENV=local\nDB_CONNECTION=mysql\n");
            $this->goodMigrations();
            [$code, $out] = $this->runCmd(new MigrateFreshCommand($this->tempDir), []);
            $this->assertSame(0, $code, $out);
            $this->assertStringContainsString('Migration completed. Ran 2 migration(s).', $out);
            $tables = $root->query('SELECT table_name FROM information_schema.TABLES'
                . " WHERE table_schema = 'siro_cov_a'")->fetchAll(PDO::FETCH_COLUMN);
            $this->assertContains('alpha', $tables);
            $this->assertContains('beta', $tables);
            $this->assertContains('migrations', $tables);
            $this->assertNotContains('stray', $tables);
        } finally {
            $root->exec('DROP DATABASE IF EXISTS `siro_cov_a`');
        }
    }
}
