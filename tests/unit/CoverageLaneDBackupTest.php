<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PDO;
use PHPUnit\Framework\TestCase;
use Siro\Core\Lite\BackupManager;

/**
 * Coverage for Lite/BackupManager: plain and compressed backups, restore
 * (plain + gz, invalid file, missing file, missing database path) and the
 * failure paths (unwritable backup dir, dead connection after restore).
 */
final class CoverageLaneDBackupTest extends TestCase
{
    private string $tmpDir = '';

    private string $dbPath = '';

    private PDO $pdo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_cov_lane_d_backup_' . uniqid('', true);
        mkdir($this->tmpDir, 0777, true);
        $this->dbPath = $this->tmpDir . DIRECTORY_SEPARATOR . 'app.db';
        $this->pdo = new PDO('sqlite:' . $this->dbPath);
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->pdo->exec('CREATE TABLE notes (id INTEGER PRIMARY KEY, body TEXT)');
        $this->pdo->exec("INSERT INTO notes (body) VALUES ('first'), ('second')");
    }

    protected function tearDown(): void
    {
        $this->pdo = new PDO('sqlite::memory:');
        foreach (glob($this->tmpDir . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            if (is_dir($file)) {
                foreach (glob($file . DIRECTORY_SEPARATOR . '*') ?: [] as $inner) {
                    @unlink($inner);
                }
                @rmdir($file);
            } else {
                @unlink($file);
            }
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    private function manager(): BackupManager
    {
        return new BackupManager($this->pdo, $this->dbPath);
    }

    /** @return array<int, string> */
    private function noteBodies(PDO $pdo): array
    {
        $rows = $pdo->query('SELECT body FROM notes ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
        return is_array($rows) ? array_map(strval(...), $rows) : [];
    }

    public function testPlainBackupAndRestore(): void
    {
        $backupDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'backups';
        $result = $this->manager()->backup($backupDir, false);
        $this->assertTrue($result['success']);
        $this->assertSame('Backup completed', $result['message']);
        $this->assertFalse($result['compressed']);
        $this->assertFileExists($result['path']);
        $this->assertGreaterThan(0, $result['size']);
        $this->assertStringEndsWith('.db', $result['path']);

        // Mutate the live DB, then restore and verify the snapshot content.
        $this->pdo->exec("INSERT INTO notes (body) VALUES ('third')");
        $this->assertSame(['first', 'second', 'third'], $this->noteBodies($this->pdo));
        $restored = $this->manager()->restore($result['path']);
        $this->assertTrue($restored['success']);
        $this->assertSame('Restore completed', $restored['message']);
        $check = new PDO('sqlite:' . $this->dbPath);
        $this->assertSame(['first', 'second'], $this->noteBodies($check));
    }

    public function testCompressedBackupAndRestore(): void
    {
        $backupDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'backups-gz';
        $result = $this->manager()->backup($backupDir, true);
        $this->assertTrue($result['success']);
        $this->assertTrue($result['compressed']);
        $this->assertStringEndsWith('.db.gz', $result['path']);
        $this->assertFileExists($result['path']);
        $this->assertGreaterThan(0, $result['size']);
        // The intermediate raw backup is removed after compression.
        $this->assertCount(1, glob($backupDir . DIRECTORY_SEPARATOR . '*'));

        $this->pdo->exec("DELETE FROM notes WHERE body = 'second'");
        $restored = $this->manager()->restore($result['path']);
        $this->assertTrue($restored['success']);
        $check = new PDO('sqlite:' . $this->dbPath);
        $this->assertSame(['first', 'second'], $this->noteBodies($check));
    }

    public function testBackupCreatesMissingBackupDir(): void
    {
        $backupDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'deep' . DIRECTORY_SEPARATOR . 'nested';
        $result = $this->manager()->backup($backupDir, false);
        $this->assertTrue($result['success']);
        $this->assertDirectoryExists($backupDir);
    }

    public function testBackupWithNullDbPathFails(): void
    {
        $manager = new BackupManager($this->pdo, null);
        $result = $manager->backup($this->tmpDir . DIRECTORY_SEPARATOR . 'b', false);
        $this->assertFalse($result['success']);
        $this->assertSame('Cannot resolve SQLite database path', $result['message']);
        $this->assertSame('', $result['path']);
        $this->assertSame(0, $result['size']);
    }

    public function testBackupWithEmptyDbPathFails(): void
    {
        $manager = new BackupManager($this->pdo, '');
        $result = $manager->backup($this->tmpDir . DIRECTORY_SEPARATOR . 'b', false);
        $this->assertFalse($result['success']);
        $this->assertSame('Cannot resolve SQLite database path', $result['message']);
    }

    public function testBackupWithUncreatableDirFails(): void
    {
        // A file where the backup directory should be: mkdir cannot succeed.
        $blocker = $this->tmpDir . DIRECTORY_SEPARATOR . 'blocker';
        file_put_contents($blocker, 'x');
        $result = $this->manager()->backup($blocker . DIRECTORY_SEPARATOR . 'sub', false);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Cannot create backup directory', $result['message']);
    }

    public function testRestoreMissingFileFails(): void
    {
        $result = $this->manager()->restore($this->tmpDir . DIRECTORY_SEPARATOR . 'nope.db');
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Backup file not found', $result['message']);
    }

    public function testRestoreWithNullDbPathFails(): void
    {
        $manager = new BackupManager($this->pdo, null);
        $result = $manager->restore($this->tmpDir . DIRECTORY_SEPARATOR . 'whatever.db');
        $this->assertFalse($result['success']);
        $this->assertSame('Cannot resolve SQLite database path', $result['message']);
    }

    public function testRestoreInvalidFileFails(): void
    {
        $bad = $this->tmpDir . DIRECTORY_SEPARATOR . 'bad.db';
        file_put_contents($bad, 'this is not a sqlite database at all, just text');
        $result = $this->manager()->restore($bad);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Invalid backup file', $result['message']);
        // The live database is untouched by a failed restore.
        $this->assertSame(['first', 'second'], $this->noteBodies($this->pdo));
    }

    public function testRestoreInvalidGzFileFails(): void
    {
        $badGz = $this->tmpDir . DIRECTORY_SEPARATOR . 'bad.db.gz';
        file_put_contents($badGz, 'not gzip data {{{');
        $result = $this->manager()->restore($badGz);
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Invalid backup file', $result['message']);
    }

    public function testBackupAfterRestoreFailsGracefully(): void
    {
        $backupDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'backups';
        $manager = $this->manager();
        $result = $manager->backup($backupDir, false);
        $this->assertTrue($result['success']);
        // restore() releases the live connection; a later backup has no PDO.
        $this->assertTrue($manager->restore($result['path'])['success']);
        $again = $manager->backup($backupDir, false);
        $this->assertFalse($again['success']);
        $this->assertStringContainsString('Backup failed', $again['message']);
        $this->assertStringContainsString('not available', $again['message']);
    }

    public function testRestoreToMissingDirectoryFailsGracefully(): void
    {
        $backupDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'backups';
        $result = $this->manager()->backup($backupDir, false);
        $this->assertTrue($result['success']);
        // Point the manager at a database path whose parent dir is gone.
        $goneDir = $this->tmpDir . DIRECTORY_SEPARATOR . 'gone';
        mkdir($goneDir, 0777, true);
        $goneDb = $goneDir . DIRECTORY_SEPARATOR . 'app.db';
        $pdo2 = new PDO('sqlite:' . $goneDb);
        $pdo2->exec('CREATE TABLE t (id INTEGER)');
        $pdo2 = null; // Windows locks open SQLite files; close before unlink
        @unlink($goneDb);
        rmdir($goneDir);
        $manager = new BackupManager(new PDO('sqlite::memory:'), $goneDb);
        $restored = $manager->restore($result['path']);
        $this->assertFalse($restored['success']);
        $this->assertStringContainsString('Could not copy backup', $restored['message']);
    }
}
