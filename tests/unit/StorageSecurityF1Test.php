<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Env;
use Siro\Core\Storage;
use Siro\Core\Tests\TestCase;

/**
 * F1 regression matrix: arbitrary file deletion via unbooted Storage
 * resolving against the process CWD, plus the confinement hardening
 * around it. Canary files only, inside a temp project tree.
 */
final class StorageSecurityF1Test extends TestCase
{
    private string $base;
    private string $cwd;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cwd = (string) getcwd();
        $this->base = sys_get_temp_dir() . '/siro_f1_' . bin2hex(random_bytes(6));
        mkdir($this->base . '/public', 0777, true);
        mkdir($this->base . '/storage/app/uploads', 0777, true);
        mkdir($this->base . '/storage/app/uploads-evil', 0777, true);
        file_put_contents($this->base . '/.env', "CANARY=1\n");
        file_put_contents($this->base . '/public/index.php', "<?php // canary\n");
        file_put_contents($this->base . '/storage/app/database.sqlite', 'canary-db');
        file_put_contents($this->base . '/storage/app/uploads-evil/secret.txt', 'canary-sibling');
        putenv('STORAGE_DRIVER=local');
        putenv('STORAGE_PATH=storage/app/uploads');
        unset($_ENV['STORAGE_DRIVER'], $_ENV['STORAGE_PATH']);
        Env::reset();
        Storage::reset();
    }

    protected function tearDown(): void
    {
        chdir($this->cwd);
        Storage::reset();
        putenv('STORAGE_DRIVER');
        putenv('STORAGE_PATH');
        Env::reset();
        $this->removeTree($this->base);
        parent::tearDown();
    }

    private function removeTree(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            @unlink($dir);
            return;
        }
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($dir . '/' . $entry);
            }
        }
        @rmdir($dir);
    }

    private function boot(): void
    {
        Storage::reset();
        Storage::boot($this->base);
    }

    public function testUnbootedDeleteRefusesAndCanarySurvives(): void
    {
        chdir($this->base); // `siro serve` CWD = project root
        Storage::reset();
        try {
            Storage::delete('.env');
            $this->fail('unbooted delete must throw');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $this->assertFileExists($this->base . '/.env');
    }

    public function testUnbootedDeleteRefusesFromPublicCwd(): void
    {
        chdir($this->base . '/public'); // CGI CWD = public/
        Storage::reset();
        try {
            Storage::delete('index.php');
            $this->fail('unbooted delete must throw');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $this->assertFileExists($this->base . '/public/index.php');
    }

    public function testBootWithoutBasePathThrowsForLocalDriver(): void
    {
        if (defined('SIRO_BASE_PATH') || defined('BASE_PATH')) {
            $this->markTestSkipped('base path constant defined by another test');
        }
        Storage::reset();
        $this->expectException(\RuntimeException::class);
        Storage::boot();
    }

    public function testValidFileStillDeletes(): void
    {
        $this->boot();
        $this->assertTrue(Storage::put('posts/cover.jpg', 'img'));
        $this->assertTrue(Storage::exists('posts/cover.jpg'));
        $this->assertTrue(Storage::delete('posts/cover.jpg'));
        $this->assertFalse(Storage::exists('posts/cover.jpg'));
        $this->assertFalse(Storage::delete('posts/cover.jpg'));
    }

    /** @return array<string, array{string}> */
    public static function attackPaths(): array
    {
        return [
            'parent traversal' => ['../database.sqlite'],
            'deep traversal' => ['../../.env'],
            'traversal to index' => ['../../../public/index.php'],
            'absolute path' => ['/etc/passwd'],
            'absolute in-project' => ['/storage/app/database.sqlite'],
            'backslash traversal' => ['..\\..\\.env'],
            'backslash separator' => ['posts\\cover.jpg'],
            'null byte' => ["cover.jpg\0.png"],
            'empty' => [''],
            'dot only' => ['.'],
            'windows drive' => ['C:/windows/win.ini'],
            'env file' => ['.env'],
            'env variant' => ['.env.local'],
            'sqlite db' => ['database.sqlite'],
            'sqlite wal' => ['database.sqlite-wal'],
            'sqlite shm' => ['database.sqlite-shm'],
            'sqlite journal' => ['database.sqlite-journal'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('attackPaths')]
    public function testAttackPathsRefused(string $path): void
    {
        file_put_contents($this->base . '/storage/app/uploads/.env', 'canary');
        file_put_contents($this->base . '/storage/app/uploads/database.sqlite', 'canary');
        file_put_contents($this->base . '/storage/app/uploads/database.sqlite-wal', 'canary');
        $this->boot();
        try {
            Storage::delete($path);
            $this->fail("delete('{$path}') must throw");
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $this->assertFileExists($this->base . '/.env');
        $this->assertFileExists($this->base . '/public/index.php');
        $this->assertFileExists($this->base . '/storage/app/database.sqlite');
        $this->assertFileExists($this->base . '/storage/app/uploads/.env');
        $this->assertFileExists($this->base . '/storage/app/uploads/database.sqlite');
    }

    public function testSymlinkFileEscapeRefused(): void
    {
        symlink($this->base . '/.env', $this->base . '/storage/app/uploads/link.txt');
        $this->boot();
        try {
            Storage::delete('link.txt');
            $this->fail('symlink escape must throw');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $this->assertFileExists($this->base . '/.env');
    }

    public function testSymlinkDirEscapeRefused(): void
    {
        symlink($this->base . '/public', $this->base . '/storage/app/uploads/pub');
        $this->boot();
        try {
            Storage::delete('pub/index.php');
            $this->fail('symlinked dir escape must throw');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $this->assertFileExists($this->base . '/public/index.php');
    }

    public function testSiblingPrefixEscapeRefused(): void
    {
        symlink(
            $this->base . '/storage/app/uploads-evil',
            $this->base . '/storage/app/uploads/evil'
        );
        $this->boot();
        try {
            Storage::delete('evil/secret.txt');
            $this->fail('sibling-prefix escape must throw');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $this->assertFileExists($this->base . '/storage/app/uploads-evil/secret.txt');
    }

    public function testStoragePathResolvingToProjectRootRefused(): void
    {
        foreach (['.', '', '../outside', 'storage/../../etc'] as $bad) {
            putenv('STORAGE_PATH=' . $bad);
            Env::reset();
            Storage::reset();
            try {
                Storage::boot($this->base);
                $this->fail("STORAGE_PATH='{$bad}' must throw");
            } catch (\RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testFilesListingRootStillWorks(): void
    {
        $this->boot();
        Storage::put('listed.txt', 'x');
        $this->assertContains('listed.txt', Storage::files());
        Storage::delete('listed.txt');
    }

    public function testResetClearsBootState(): void
    {
        $this->boot();
        Storage::put('a.txt', 'x');
        Storage::reset();
        try {
            Storage::delete('a.txt');
            $this->fail('delete after reset must throw (unbooted)');
        } catch (\RuntimeException) {
            $this->addToAssertionCount(1);
        }
        $this->assertFileExists($this->base . '/storage/app/uploads/a.txt');
    }
}
