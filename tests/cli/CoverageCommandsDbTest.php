<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Cli;

use PDO;
use PHPUnit\Framework\TestCase;
use Siro\Core\Commands\DbBackupCommand;
use Siro\Core\Commands\DbCheckCommand;
use Siro\Core\Commands\DbHealthCommand;
use Siro\Core\Commands\DbOptimizeCommand;
use Siro\Core\Commands\DbStatsCommand;
use Siro\Core\Database;
use Siro\Core\Env;

/**
 * Coverage lane A: db:* commands (health/check/stats/optimize/backup).
 */
final class CoverageCommandsDbTest extends TestCase
{
    private string $tempDir = '';
    private string $dbFile = '';
    private ?PDO $mysqlRoot = null;
    private bool $mysqlDbCreated = false;

    protected function setUp(): void
    {
        Env::reset();
        Database::purgeAll();
        $this->tempDir = sys_get_temp_dir() . '/siro_cov_a_db_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir . '/config', 0777, true);
        mkdir($this->tempDir . '/storage', 0777, true);
        $this->dbFile = $this->tempDir . '/app.sqlite';
    }

    protected function tearDown(): void
    {
        Database::purgeAll();
        Env::reset();
        if ($this->mysqlDbCreated && $this->mysqlRoot !== null) {
            $this->mysqlRoot->exec('DROP DATABASE IF EXISTS `siro_cov_a`');
            $this->mysqlRoot->exec("DROP USER IF EXISTS 'cov_backup'@'127.0.0.1'");
        }
        $this->mysqlRoot = null;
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

    /** @param array<string, mixed> $config */
    private function writeConfig(array $config): void
    {
        file_put_contents(
            $this->tempDir . '/config/database.php',
            '<?php return ' . var_export($config, true) . ';'
        );
    }

    private function sqliteConfig(): array
    {
        return ['driver' => 'sqlite', 'database' => $this->dbFile];
    }

    /** Create a sqlite file DB with tables, an index and rows. Returns the PDO. */
    private function seedSqlite(int $rows = 25): PDO
    {
        $pdo = new PDO('sqlite:' . $this->dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT)');
        $pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT,'
            . ' FOREIGN KEY(user_id) REFERENCES users(id))');
        $pdo->exec('CREATE INDEX idx_users_email ON users(email)');
        $stmt = $pdo->prepare('INSERT INTO users (name, email) VALUES (?, ?)');
        for ($i = 1; $i <= $rows; $i++) {
            $stmt->execute(['User ' . $i, 'user' . $i . '@example.com']);
        }
        $stmt = $pdo->prepare('INSERT INTO posts (user_id, title) VALUES (?, ?)');
        for ($i = 1; $i <= 5; $i++) {
            $stmt->execute([$i, 'Post ' . $i]);
        }
        return $pdo;
    }

    /** @return array{0: array<string, mixed>, 1: PDO} mysql config + root PDO on siro_cov_a */
    private function mysqlSetup(): array
    {
        try {
            // 127.0.0.1 (TCP), not localhost (unix socket): the CI MySQL
            // service container is reachable over TCP only.
            $root = new PDO('mysql:host=127.0.0.1;port=3306;dbname=mysql', 'root', '');
        } catch (\PDOException) {
            $this->markTestSkipped('MySQL not available at 127.0.0.1:3306');
        }
        $root->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $root->exec('CREATE DATABASE IF NOT EXISTS `siro_cov_a`');
        $this->mysqlRoot = $root;
        $this->mysqlDbCreated = true;
        $root->exec('USE `siro_cov_a`');
        $root->exec('DROP TABLE IF EXISTS widgets');
        $root->exec('CREATE TABLE widgets (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,'
            . ' name VARCHAR(100), qty INT)');
        $root->exec("INSERT INTO widgets (name, qty) VALUES ('alpha', 3), ('beta', 7)");
        $config = [
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => 3306,
            'database' => 'siro_cov_a',
            'username' => 'root',
            'password' => '',
        ];
        return [$config, $root];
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

    // ── DbHealthCommand ──────────────────────────────────────────────

    public function testDbHealthSqlite(): void
    {
        $this->seedSqlite();
        $this->writeConfig($this->sqliteConfig());
        [$code, $out] = $this->runCmd(new DbHealthCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('SQLite Health', $out);
        $this->assertStringContainsString('Tables:', $out);
        $this->assertStringContainsString('Indexes:', $out);
        $this->assertStringContainsString('Integrity: ✅ OK', $out);
        $this->assertStringContainsString('Status: ✅ Healthy', $out);
        $this->assertStringContainsString('WAL:', $out);
    }

    public function testDbHealthMysql(): void
    {
        [$config] = $this->mysqlSetup();
        $this->writeConfig($config);
        [$code, $out] = $this->runCmd(new DbHealthCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('MySQL Health', $out);
        $this->assertMatchesRegularExpression('/Version:\s+8\.\d+\./', $out);
        $this->assertStringContainsString('Tables:   1', $out);
        $this->assertStringContainsString('Largest tables:', $out);
        $this->assertStringContainsString('widgets', $out);
        $this->assertStringContainsString('Status: ✅ Healthy', $out);
    }

    public function testDbHealthUnsupportedDriver(): void
    {
        $this->writeConfig(['driver' => 'pgsql', 'database' => 'x']);
        [$code, $out] = $this->runCmd(new DbHealthCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('supports SQLite and MySQL', $out);
    }

    public function testDbHealthConnectionFailure(): void
    {
        $this->writeConfig([
            'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 59999,
            'database' => 'nope', 'username' => 'root', 'password' => '',
        ]);
        [$code, $out] = $this->runCmd(new DbHealthCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Cannot connect to database', $out);
    }

    public function testDbHealthNoConfigFileFailsToConnect(): void
    {
        // No config/database.php at all: loadConfig() defaults to sqlite
        // with no database path, so the connection attempt fails.
        [$code, $out] = $this->runCmd(new DbHealthCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Cannot connect to database', $out);
    }

    // ── DbCheckCommand ───────────────────────────────────────────────

    public function testDbCheckSqliteClean(): void
    {
        $this->seedSqlite();
        $this->writeConfig($this->sqliteConfig());
        [$code, $out] = $this->runCmd(new DbCheckCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Database integrity OK', $out);
        $this->assertStringContainsString('Foreign keys: all valid', $out);
        $this->assertStringContainsString('Indexes: 1 defined', $out);
    }

    public function testDbCheckSqliteForeignKeyViolation(): void
    {
        $pdo = $this->seedSqlite();
        $pdo->exec('PRAGMA foreign_keys = OFF');
        // Child row referencing a parent that does not exist.
        $pdo->exec("INSERT INTO posts (user_id, title) VALUES (9999, 'orphan')");
        $this->writeConfig($this->sqliteConfig());
        [$code, $out] = $this->runCmd(new DbCheckCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Foreign key violations', $out);
        $this->assertStringContainsString('rowid=', $out);
        $this->assertStringContainsString('Issues detected', $out);
    }

    public function testDbCheckMysql(): void
    {
        [$config] = $this->mysqlSetup();
        $this->writeConfig($config);
        [$code, $out] = $this->runCmd(new DbCheckCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('MySQL Integrity Check', $out);
        $this->assertStringContainsString('CHECK TABLE completed', $out);
        $this->assertStringContainsString('Foreign key constraints: 0', $out);
        $this->assertStringContainsString('Database integrity OK', $out);
    }

    public function testDbCheckUnsupportedDriver(): void
    {
        $this->writeConfig(['driver' => 'oracle']);
        [$code, $out] = $this->runCmd(new DbCheckCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('supports SQLite and MySQL', $out);
    }

    // ── DbStatsCommand ───────────────────────────────────────────────

    public function testDbStatsSqliteExactCounts(): void
    {
        $this->seedSqlite(10);
        $this->writeConfig($this->sqliteConfig());
        [$code, $out] = $this->runCmd(new DbStatsCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Database Statistics', $out);
        $this->assertStringContainsString('Tables (2)', $out);
        $this->assertStringContainsString('users', $out);
        $this->assertStringContainsString('10', $out);
        $this->assertStringContainsString('exact', $out);
        $this->assertStringContainsString('Indexes (1)', $out);
        $this->assertStringContainsString('idx_users_email', $out);
    }

    public function testDbStatsSqliteWithAnalyzedEstimates(): void
    {
        $pdo = $this->seedSqlite(10);
        $pdo->exec('ANALYZE');
        $this->writeConfig($this->sqliteConfig());
        [$code, $out] = $this->runCmd(new DbStatsCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('est', $out);
        $this->assertStringContainsString('users', $out);
    }

    public function testDbStatsMysql(): void
    {
        [$config] = $this->mysqlSetup();
        $this->writeConfig($config);
        [$code, $out] = $this->runCmd(new DbStatsCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('MySQL Statistics', $out);
        $this->assertStringContainsString('Tables (1)', $out);
        $this->assertStringContainsString('widgets', $out);
        $this->assertStringContainsString('Indexes (', $out);
    }

    public function testDbStatsUnsupportedDriver(): void
    {
        $this->writeConfig(['driver' => 'pgsql']);
        [$code, $out] = $this->runCmd(new DbStatsCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('supports SQLite and MySQL', $out);
    }

    // ── DbOptimizeCommand ────────────────────────────────────────────

    public function testDbOptimizeSqlite(): void
    {
        $pdo = $this->seedSqlite(50);
        // Create free pages so VACUUM has something to reclaim.
        $pdo->exec('DELETE FROM users WHERE id > 5');
        $before = (int) filesize($this->dbFile);
        $this->assertGreaterThan(0, $before);
        $this->writeConfig($this->sqliteConfig());
        [$code, $out] = $this->runCmd(new DbOptimizeCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('ANALYZE completed', $out);
        $this->assertStringContainsString('VACUUM completed', $out);
        $this->assertStringContainsString('Statistics refreshed', $out);
        $this->assertStringContainsString('Size:', $out);
        $this->assertStringContainsString('Optimization complete', $out);
        // DB still usable afterwards.
        $count = (int) $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $this->assertSame(5, $count);
    }

    public function testDbOptimizeSqliteMemorySkipsSizeLine(): void
    {
        $this->writeConfig(['driver' => 'sqlite', 'database' => ':memory:']);
        [$code, $out] = $this->runCmd(new DbOptimizeCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('VACUUM completed', $out);
        $this->assertStringNotContainsString('Size:', $out);
    }

    public function testDbOptimizeMysql(): void
    {
        [$config] = $this->mysqlSetup();
        $this->writeConfig($config);
        [$code, $out] = $this->runCmd(new DbOptimizeCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('MySQL Optimization', $out);
        $this->assertStringContainsString('ANALYZE completed', $out);
        $this->assertStringContainsString('OPTIMIZE TABLE completed', $out);
        $this->assertStringContainsString('Optimization complete', $out);
    }

    public function testDbOptimizeUnsupportedDriver(): void
    {
        $this->writeConfig(['driver' => 'sqlsrv']);
        [$code, $out] = $this->runCmd(new DbOptimizeCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('supports SQLite and MySQL', $out);
    }

    // ── DbBackupCommand ──────────────────────────────────────────────

    public function testDbBackupSqlite(): void
    {
        $this->seedSqlite(5);
        $this->writeConfig($this->sqliteConfig());
        [$code, $out] = $this->runCmd(new DbBackupCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Backup created', $out);
        $this->assertStringContainsString('Recent backups:', $out);
        $files = glob($this->tempDir . '/storage/backups/backup-*');
        $this->assertIsArray($files);
        $this->assertCount(1, $files);
        $this->assertGreaterThan(0, (int) filesize($files[0]));
        // Second run lists the previous backup too (sleep past the
        // one-second backup filename stamp so the two files differ).
        sleep(1);
        [$code2, $out2] = $this->runCmd(new DbBackupCommand($this->tempDir), []);
        $this->assertSame(0, $code2);
        $this->assertStringContainsString(basename($files[0]), $out2);
    }

    public function testDbBackupSqliteCompressed(): void
    {
        $this->seedSqlite(5);
        $this->writeConfig($this->sqliteConfig());
        [$code, $out] = $this->runCmd(new DbBackupCommand($this->tempDir), ['--compress']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('gzip compressed', $out);
        $files = glob($this->tempDir . '/storage/backups/backup-*.gz');
        $this->assertIsArray($files);
        $this->assertCount(1, $files);
    }

    public function testDbBackupSqliteMemoryFailsWithClearMessage(): void
    {
        $this->writeConfig(['driver' => 'sqlite', 'database' => ':memory:']);
        [$code, $out] = $this->runCmd(new DbBackupCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Cannot resolve SQLite database path', $out);
    }

    public function testDbBackupMysqlViaMysqldump(): void
    {
        [$config] = $this->mysqlSetup();
        $this->writeConfig($config);
        [$code, $out] = $this->runCmd(new DbBackupCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Backup created', $out);
        $files = glob($this->tempDir . '/storage/backups/backup-*.sql');
        $this->assertIsArray($files);
        $this->assertCount(1, $files);
        $sql = (string) file_get_contents($files[0]);
        $this->assertStringContainsString('CREATE TABLE', $sql);
        $this->assertStringContainsString('widgets', $sql);
        $this->assertStringContainsString('alpha', $sql);
    }

    public function testDbBackupMysqlCompressed(): void
    {
        [$config] = $this->mysqlSetup();
        $this->writeConfig($config);
        [$code, $out] = $this->runCmd(new DbBackupCommand($this->tempDir), ['--compress']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('gzip compressed', $out);
        $files = glob($this->tempDir . '/storage/backups/backup-*.sql.gz');
        $this->assertIsArray($files);
        $this->assertCount(1, $files);
        $this->assertGreaterThan(0, (int) filesize($files[0]));
    }

    public function testDbBackupMysqlEmptyDatabaseNameFails(): void
    {
        $this->writeConfig([
            'driver' => 'mysql', 'host' => 'localhost', 'port' => 3306,
            'database' => '', 'username' => 'root', 'password' => '',
        ]);
        [$code, $out] = $this->runCmd(new DbBackupCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('MySQL database name not configured', $out);
    }

    public function testDbBackupUnsupportedDriver(): void
    {
        $this->writeConfig(['driver' => 'pgsql']);
        [$code, $out] = $this->runCmd(new DbBackupCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('supports SQLite and MySQL', $out);
    }

    public function testDbBackupNoConfigFile(): void
    {
        // No config/database.php: loadConfig() defaults to sqlite with no
        // database path, so the connection itself fails first.
        [$code, $out] = $this->runCmd(new DbBackupCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Backup failed', $out);
    }

    public function testDbBackupRelativeDbPath(): void
    {
        $rel = $this->tempDir . '/app.sqlite';
        $pdo = new PDO('sqlite:' . $rel);
        $pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY)');
        $pdo = null;
        $this->writeConfig(['driver' => 'sqlite', 'database' => 'app.sqlite']);
        // A relative database path is resolved against the process CWD by
        // PDO itself, so run with CWD = the temp app dir; otherwise the
        // connection would open ./app.sqlite in the phpunit working dir.
        $oldCwd = (string) getcwd();
        chdir($this->tempDir);
        try {
            [$code, $out] = $this->runCmd(new DbBackupCommand($this->tempDir), []);
        } finally {
            chdir($oldCwd);
        }
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Backup created', $out);
        $files = glob($this->tempDir . '/storage/backups/backup-*');
        $this->assertIsArray($files);
        $this->assertCount(1, $files);
    }

    public function testDbBackupConnectionFailure(): void
    {
        $this->writeConfig(['driver' => 'sqlite', 'database' => '/nonexistent-dir-xyz/db.sqlite']);
        [$code, $out] = $this->runCmd(new DbBackupCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Backup failed', $out);
    }

    public function testDbBackupMysqlWithPasswordWritesDefaultsFile(): void
    {
        [$config, $root] = $this->mysqlSetup();
        // A real account with this password: root's password is empty
        // in CI, so a made-up 'secret' for root is denied by mysqldump.
        $root->exec("DROP USER IF EXISTS 'cov_backup'@'127.0.0.1'");
        $root->exec("CREATE USER 'cov_backup'@'127.0.0.1' IDENTIFIED BY 'secret'");
        $root->exec("GRANT ALL PRIVILEGES ON siro_cov_a.* TO 'cov_backup'@'127.0.0.1'");
        $config['username'] = 'cov_backup';
        $config['password'] = 'secret';
        $this->writeConfig($config);
        [$code, $out] = $this->runCmd(new DbBackupCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Backup created', $out);
        // No credential option file may leak after the run.
        $leaks = glob(sys_get_temp_dir() . '/siro-mysql-*.cnf');
        $this->assertIsArray($leaks);
        $this->assertSame([], $leaks);
    }

    public function testDbBackupMysqlPhpFallbackWhenNoMysqldump(): void
    {
        [$config] = $this->mysqlSetup();
        $this->writeConfig($config);
        // Hide mysqldump from PATH so findMysqldump() returns null and
        // the PHP logical-dump fallback runs instead.
        $emptyBin = $this->tempDir . '/emptybin';
        mkdir($emptyBin, 0777, true);
        $oldPath = getenv('PATH');
        putenv('PATH=' . $emptyBin);
        try {
            [$code, $out] = $this->runCmd(new DbBackupCommand($this->tempDir), []);
        } finally {
            // getenv() returns false when PATH is absent from the
            // environment (an earlier test may have cleared it). Concatenating
            // false would set PATH to the empty string, which — unlike an
            // unset PATH, where sh falls back to its compiled-in default —
            // breaks every later subprocess lookup ('php: not found').
            // Restore the absence instead.
            if ($oldPath === false) {
                putenv('PATH');
            } else {
                putenv('PATH=' . $oldPath);
            }
        }
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Backup created', $out);
        $files = glob($this->tempDir . '/storage/backups/backup-*.sql');
        $this->assertIsArray($files);
        $this->assertCount(1, $files);
        $sql = (string) file_get_contents($files[0]);
        $this->assertStringContainsString('CREATE TABLE', $sql);
        $this->assertStringContainsString('widgets', $sql);
        $this->assertStringContainsString("INSERT INTO `widgets`", $sql);
        $this->assertStringContainsString('alpha', $sql);
    }

    public function testDbOptimizeConnectionFailure(): void
    {
        $this->writeConfig([
            'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 59999,
            'database' => 'nope', 'username' => 'root', 'password' => '',
        ]);
        [$code, $out] = $this->runCmd(new DbOptimizeCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Cannot connect to database', $out);
    }

    public function testDbOptimizeCorruptDbFailsEveryStep(): void
    {
        $this->seedSqlite(5);
        $fp = fopen($this->dbFile, 'r+b');
        $this->assertIsResource($fp);
        fseek($fp, 16);
        fwrite($fp, 'GARBAGE!');
        fclose($fp);
        $this->writeConfig($this->sqliteConfig());
        [$code, $out] = $this->runCmd(new DbOptimizeCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('ANALYZE failed', $out);
        $this->assertStringContainsString('VACUUM failed', $out);
        $this->assertStringContainsString('PRAGMA optimize:', $out);
        $this->assertStringContainsString('Some steps failed', $out);
    }

    public function testDbOptimizeNoConfigFile(): void
    {
        // No config/database.php: loadConfig() defaults to sqlite with no
        // database path, so the connection fails.
        [$code, $out] = $this->runCmd(new DbOptimizeCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Cannot connect to database', $out);
    }

    public function testDbOptimizeNonArrayConfig(): void
    {
        file_put_contents($this->tempDir . '/config/database.php', '<?php return 42;');
        [$code, $out] = $this->runCmd(new DbOptimizeCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Cannot connect to database', $out);
    }

    public function testDbOptimizeRelativeDbPath(): void
    {
        $this->seedSqlite(5);
        // Re-point the config at the same file via a relative path (run
        // with CWD = the temp app dir: PDO resolves relative paths
        // against the CWD, see testDbBackupRelativeDbPath).
        $this->writeConfig(['driver' => 'sqlite', 'database' => 'app.sqlite']);
        $oldCwd = (string) getcwd();
        chdir($this->tempDir);
        try {
            [$code, $out] = $this->runCmd(new DbOptimizeCommand($this->tempDir), []);
        } finally {
            chdir($oldCwd);
        }
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Size:', $out);
    }

    public function testDbCheckCorruptDb(): void
    {
        $this->seedSqlite(5);
        $fp = fopen($this->dbFile, 'r+b');
        $this->assertIsResource($fp);
        fseek($fp, 16);
        fwrite($fp, 'GARBAGE!');
        fclose($fp);
        $this->writeConfig($this->sqliteConfig());
        [$code, $out] = $this->runCmd(new DbCheckCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('integrity_check failed', $out);
        $this->assertStringContainsString('Issues detected', $out);
    }

    public function testDbStatsCorruptDbReportsZeroTables(): void
    {
        $this->seedSqlite(5);
        $fp = fopen($this->dbFile, 'r+b');
        $this->assertIsResource($fp);
        fseek($fp, 16);
        fwrite($fp, 'GARBAGE!');
        fclose($fp);
        $this->writeConfig($this->sqliteConfig());
        [$code, $out] = $this->runCmd(new DbStatsCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Tables (0)', $out);
    }
}
