<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\RuntimeManager;

/**
 * Lane B coverage: RuntimeManager lifecycle, process management and
 * config paths, against a fake HOME runtime directory.
 */
final class CoverageCoreRuntimeTest extends TestCase
{
    private string $home;
    private string $runtimeDir;
    private string $binDir;
    private string|false $origHome;
    private string|false $origUserProfile;

    protected function setUp(): void
    {
        parent::setUp();
        $this->origHome = getenv('HOME');
        $this->origUserProfile = getenv('USERPROFILE');
        $this->home = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_rt_covb_' . uniqid('', true);
        $this->runtimeDir = $this->home . DIRECTORY_SEPARATOR . '.siro' . DIRECTORY_SEPARATOR . 'runtime';
        $this->binDir = $this->home . DIRECTORY_SEPARATOR . '.siro' . DIRECTORY_SEPARATOR . 'bin';
        mkdir($this->runtimeDir, 0777, true);
        mkdir($this->binDir, 0777, true);
        putenv('HOME=' . $this->home);
        putenv('USERPROFILE=' . $this->home);
    }

    protected function tearDown(): void
    {
        if ($this->origHome === false) {
            putenv('HOME');
        } else {
            putenv('HOME=' . $this->origHome);
        }
        if ($this->origUserProfile === false) {
            putenv('USERPROFILE');
        } else {
            putenv('USERPROFILE=' . $this->origUserProfile);
        }
        if (is_dir($this->home)) {
            $this->rmDir($this->home);
        }
        parent::tearDown();
    }

    private function rmDir(string $dir): void
    {
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->rmDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    private function resolve(string $v): string
    {
        return match ($v) {
            '8.0' => '8.0.30',
            '8.1' => '8.1.31',
            '8.2' => '8.2.31',
            '8.3' => '8.3.17',
            '8.4' => '8.4.5',
            default => $v,
        };
    }

    private function makeRuntime(string $version, bool $withPhpBin = true, string $phpEcho = '8.4.5'): string
    {
        $full = $this->resolve($version);
        $dir = $this->runtimeDir . DIRECTORY_SEPARATOR . $full;
        mkdir($dir . DIRECTORY_SEPARATOR . 'bin', 0777, true);
        if ($withPhpBin) {
            $phpBin = $dir . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'php';
            file_put_contents($phpBin, "#!/bin/sh\necho {$phpEcho}\n");
            chmod($phpBin, 0755);
        }
        return $full;
    }

    private function makePhpExe(string $version, string $phpEcho = '8.1.31'): string
    {
        $full = $this->resolve($version);
        $dir = $this->runtimeDir . DIRECTORY_SEPARATOR . $full;
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $exe = $dir . DIRECTORY_SEPARATOR . 'php.exe';
        file_put_contents($exe, "#!/bin/sh\necho {$phpEcho}\n");
        chmod($exe, 0755);
        return $full;
    }

    private function invokePrivate(object $obj, string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod($obj, $method);
        $m->setAccessible(true);
        return $m->invoke($obj, ...$args);
    }

    private static function invokeStatic(string $class, string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod($class, $method);
        $m->setAccessible(true);
        return $m->invoke(null, ...$args);
    }

    // ── Constructor / dirs ──────────────────────────────────────────

    public function testConstructorFallsBackToTempDirWhenNoHome(): void
    {
        putenv('HOME');
        putenv('USERPROFILE');
        $mgr = new RuntimeManager();
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . '.siro' . DIRECTORY_SEPARATOR . 'runtime';
        $this->assertSame($tmp, $mgr->runtimeDir());
    }

    public function testConstructorFallsBackToUserProfile(): void
    {
        putenv('HOME');
        putenv('USERPROFILE=' . $this->home);
        $mgr = new RuntimeManager();
        $this->assertSame($this->runtimeDir, $mgr->runtimeDir());
        $this->assertSame($this->binDir, $mgr->binDir());
    }

    public function testRuntimeDirAndBinDir(): void
    {
        $mgr = new RuntimeManager();
        $this->assertSame($this->runtimeDir, $mgr->runtimeDir());
        $this->assertSame($this->binDir, $mgr->binDir());
    }

    // ── resolveVersion / getDownloadUrl ─────────────────────────────

    public function testResolveVersionMapsShortVersions(): void
    {
        $this->assertSame('8.0.30', self::invokeStatic(RuntimeManager::class, 'resolveVersion', '8.0'));
        $this->assertSame('8.1.31', self::invokeStatic(RuntimeManager::class, 'resolveVersion', '8.1'));
        $this->assertSame('8.2.31', self::invokeStatic(RuntimeManager::class, 'resolveVersion', '8.2'));
        $this->assertSame('8.3.17', self::invokeStatic(RuntimeManager::class, 'resolveVersion', '8.3'));
        $this->assertSame('8.4.5', self::invokeStatic(RuntimeManager::class, 'resolveVersion', '8.4'));
        $this->assertSame('9.9.9', self::invokeStatic(RuntimeManager::class, 'resolveVersion', '9.9.9'));
    }

    public function testGetDownloadUrlWindowsAndOthers(): void
    {
        $url = self::invokeStatic(RuntimeManager::class, 'getDownloadUrl', 'Windows', '8.4.5');
        $this->assertIsString($url);
        $this->assertStringContainsString('php-8.4.5-Win32-vs16-x64.zip', $url);
        $this->assertNull(self::invokeStatic(RuntimeManager::class, 'getDownloadUrl', 'Linux', '8.4.5'));
        $this->assertNull(self::invokeStatic(RuntimeManager::class, 'getDownloadUrl', 'Darwin', '8.4.5'));
    }

    // ── install / switch ────────────────────────────────────────────

    public function testInstallAlreadyInstalledReturnsDir(): void
    {
        $full = $this->makeRuntime('8.2');
        $mgr = new RuntimeManager();
        $result = $mgr->install('8.2');
        $this->assertTrue($result['success']);
        $this->assertStringContainsString('already installed', $result['message']);
        $dir = $result['dir'] ?? null;
        $this->assertIsString($dir);
        $this->assertSame($this->runtimeDir . DIRECTORY_SEPARATOR . $full, $dir);
    }

    public function testInstallUnsupportedOnLinux(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows install() downloads a zip; not a unit-test path');
        }
        $mgr = new RuntimeManager();
        $result = $mgr->install('9.9');
        $this->assertFalse($result['success']);
        $this->assertStringContainsString(
            'Auto-install not yet supported on ' . PHP_OS,
            $result['message']
        );
        $this->assertStringContainsString('Install PHP 9.9 manually', $result['message']);
    }

    public function testInstallResolvesShortVersionInMessage(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Windows install() downloads a zip; not a unit-test path');
        }
        $mgr = new RuntimeManager();
        $result = $mgr->install('8.4');
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('Install PHP 8.4 manually', $result['message']);
    }

    public function testSwitchMissing(): void
    {
        $mgr = new RuntimeManager();
        $result = $mgr->switch('9.9');
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not installed', $result['message']);
    }

    public function testSwitchSuccessCreatesWrappers(): void
    {
        $full = $this->makeRuntime('8.2', true, '8.2.31');
        $mgr = new RuntimeManager();
        $result = $mgr->switch($full);
        $this->assertTrue($result['success']);
        $this->assertStringContainsString('Switched to Siro Runtime 8.2.31', $result['message']);
        $this->assertSame($full, $mgr->getActive());

        $phpSrc = $this->runtimeDir . DIRECTORY_SEPARATOR . $full . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'php';
        $sh = (string) file_get_contents($this->runtimeDir . DIRECTORY_SEPARATOR . 'current.sh');
        $this->assertStringContainsString($phpSrc, $sh);
        $this->assertFileExists($this->runtimeDir . DIRECTORY_SEPARATOR . 'current.bat');
        $this->assertFileExists($this->binDir . DIRECTORY_SEPARATOR . 'siro');
        $this->assertFileExists($this->binDir . DIRECTORY_SEPARATOR . 'siro.bat');
        $bat = (string) file_get_contents($this->runtimeDir . DIRECTORY_SEPARATOR . 'current.bat');
        $this->assertStringContainsString($phpSrc, $bat);
    }

    public function testSwitchPrefersPhpExe(): void
    {
        $full = $this->makePhpExe('8.1');
        $mgr = new RuntimeManager();
        $result = $mgr->switch($full);
        $this->assertTrue($result['success']);
        $phpSrc = $this->runtimeDir . DIRECTORY_SEPARATOR . $full . DIRECTORY_SEPARATOR . 'php.exe';
        $sh = (string) file_get_contents($this->runtimeDir . DIRECTORY_SEPARATOR . 'current.sh');
        $this->assertStringContainsString($phpSrc, $sh);
    }

    public function testSwitchWithoutBinarySetsActiveButNoWrappers(): void
    {
        $full = $this->resolve('8.3');
        mkdir($this->runtimeDir . DIRECTORY_SEPARATOR . $full, 0777, true);
        $mgr = new RuntimeManager();
        $result = $mgr->switch($full);
        $this->assertTrue($result['success']);
        $this->assertSame($full, $mgr->getActive());
        $this->assertFileDoesNotExist($this->runtimeDir . DIRECTORY_SEPARATOR . 'current.sh');
    }

    // ── listVersions / getActive / currentPhpBinary ─────────────────

    public function testListVersionsEmptyWhenRuntimeDirMissing(): void
    {
        $this->rmDir($this->runtimeDir);
        $mgr = new RuntimeManager();
        $this->assertSame([], $mgr->listVersions());
    }

    public function testListVersionsUnknownPhpVersionWhenNoBinary(): void
    {
        $full = $this->resolve('8.3');
        mkdir($this->runtimeDir . DIRECTORY_SEPARATOR . $full, 0777, true);
        $mgr = new RuntimeManager();
        $versions = $mgr->listVersions();
        $this->assertCount(1, $versions);
        $this->assertSame($full, $versions[0]['version']);
        $this->assertSame('?', $versions[0]['php_version']);
        $this->assertFalse($versions[0]['active']);
        $this->assertSame($this->runtimeDir . DIRECTORY_SEPARATOR . $full, $versions[0]['path']);
    }

    public function testListVersionsReportsFakePhpVersionAndActive(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Fake POSIX shell binary cannot execute on Windows');
        }
        $full = $this->makeRuntime('8.2', true, '8.2.31');
        $mgr = new RuntimeManager();
        $this->invokePrivate($mgr, 'setActive', $full);
        $versions = $mgr->listVersions();
        $this->assertCount(1, $versions);
        $this->assertSame('8.2.31', $versions[0]['php_version']);
        $this->assertTrue($versions[0]['active']);
    }

    public function testListVersionsPrefersPhpExeForVersionProbe(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Fake POSIX shell binary cannot execute on Windows');
        }
        $full = $this->makePhpExe('8.1', '8.1.31');
        // Also add a bin/php that would report a different version.
        $this->makeRuntime('8.1', true, '8.4.5');
        $mgr = new RuntimeManager();
        $versions = $mgr->listVersions();
        $this->assertCount(1, $versions);
        $this->assertSame('8.1.31', $versions[0]['php_version']);
    }

    public function testGetActiveTrimsContent(): void
    {
        $mgr = new RuntimeManager();
        $this->assertSame('', $mgr->getActive());
        file_put_contents($this->runtimeDir . DIRECTORY_SEPARATOR . 'current', "8.2.31\n");
        $this->assertSame('8.2.31', $mgr->getActive());
    }

    public function testCurrentPhpBinaryNoActive(): void
    {
        $mgr = new RuntimeManager();
        $this->assertSame(PHP_BINARY, $mgr->currentPhpBinary());
    }

    public function testCurrentPhpBinaryUsesActiveBinPhp(): void
    {
        $full = $this->makeRuntime('8.2', true, '8.2.31');
        $mgr = new RuntimeManager();
        $this->invokePrivate($mgr, 'setActive', $full);
        $expected = $this->runtimeDir . DIRECTORY_SEPARATOR . $full . DIRECTORY_SEPARATOR . 'bin'
            . DIRECTORY_SEPARATOR . 'php';
        $this->assertSame($expected, $mgr->currentPhpBinary());
    }

    public function testCurrentPhpBinaryUsesActivePhpExe(): void
    {
        $full = $this->makePhpExe('8.1');
        $mgr = new RuntimeManager();
        $this->invokePrivate($mgr, 'setActive', $full);
        $expected = $this->runtimeDir . DIRECTORY_SEPARATOR . $full . DIRECTORY_SEPARATOR . 'php.exe';
        $this->assertSame($expected, $mgr->currentPhpBinary());
    }

    public function testCurrentPhpBinaryFallsBackWhenActiveHasNoBinary(): void
    {
        $full = $this->resolve('8.3');
        mkdir($this->runtimeDir . DIRECTORY_SEPARATOR . $full, 0777, true);
        $mgr = new RuntimeManager();
        $this->invokePrivate($mgr, 'setActive', $full);
        $this->assertSame(PHP_BINARY, $mgr->currentPhpBinary());
    }

    // ── remove ──────────────────────────────────────────────────────

    public function testRemoveMissing(): void
    {
        $mgr = new RuntimeManager();
        $result = $mgr->remove('9.9');
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not installed', $result['message']);
    }

    public function testRemoveNonActiveKeepsActive(): void
    {
        $keep = $this->makeRuntime('8.2');
        $drop = $this->makeRuntime('8.3');
        $mgr = new RuntimeManager();
        $this->invokePrivate($mgr, 'setActive', $keep);
        $result = $mgr->remove($drop);
        $this->assertTrue($result['success']);
        $this->assertDirectoryDoesNotExist($this->runtimeDir . DIRECTORY_SEPARATOR . $drop);
        $this->assertSame($keep, $mgr->getActive());
    }

    public function testRemoveActiveSwitchesToFirstRemaining(): void
    {
        $first = $this->makeRuntime('8.2');
        $active = $this->makeRuntime('8.3');
        $mgr = new RuntimeManager();
        $this->invokePrivate($mgr, 'setActive', $active);
        $result = $mgr->remove($active);
        $this->assertTrue($result['success']);
        $this->assertSame($first, $mgr->getActive());
    }

    public function testRemoveLastActiveUnlinksCurrentFile(): void
    {
        $only = $this->makeRuntime('8.2');
        $mgr = new RuntimeManager();
        $this->invokePrivate($mgr, 'setActive', $only);
        $result = $mgr->remove($only);
        $this->assertTrue($result['success']);
        $this->assertSame('', $mgr->getActive());
        $this->assertFileDoesNotExist($this->runtimeDir . DIRECTORY_SEPARATOR . 'current');
    }

    // ── MySQL / MariaDB detection & lifecycle ───────────────────────

    public function testDetectExistingMySQLFindsRunningServer(): void
    {
        $mgr = new RuntimeManager();
        if ($mgr->detectExistingMySQL() === null) {
            $this->markTestSkipped('No MySQL/MariaDB listening on 3306 on this host');
        }
        $this->assertSame(3306, $mgr->detectExistingMySQL());
    }

    public function testInstallMySQLReturnsExistingWhenServerRunning(): void
    {
        $mgr = new RuntimeManager();
        if ($mgr->detectExistingMySQL() === null) {
            $this->markTestSkipped('No MySQL/MariaDB listening on 3306 on this host');
        }
        $result = $mgr->installMySQL();
        $this->assertTrue($result['success']);
        $this->assertTrue($result['existing'] ?? false);
        $port = $result['port'] ?? null;
        $this->assertIsString($port);
        $this->assertSame('3306', $port);
        $this->assertStringContainsString('Existing MySQL/MariaDB detected', $result['message']);
    }

    public function testInstallMariaDBReturnsExistingWhenServerRunning(): void
    {
        $mgr = new RuntimeManager();
        if ($mgr->detectExistingMySQL() === null) {
            // Without an existing server installMariaDB() downloads and
            // starts a real MariaDB (Windows) or brew/apt-installs one —
            // not a unit-test path, and the started mysqld inherits the
            // shell_exec pipe so the suite hangs (Windows CI, 27 Dec 2026).
            $this->markTestSkipped('No MySQL/MariaDB listening on 3306 on this host');
        }
        $result = $mgr->installMariaDB();
        $this->assertTrue($result['success']);
        $this->assertTrue($result['existing'] ?? false);
        $port = $result['port'] ?? null;
        $this->assertIsString($port);
        $this->assertSame('3306', $port);
    }

    public function testStartMySQLNotInstalled(): void
    {
        $mgr = new RuntimeManager();
        $result = $mgr->startMySQL();
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('MySQL not installed', $result['message']);
    }

    public function testStartMariaDBNotInstalled(): void
    {
        $mgr = new RuntimeManager();
        $result = $mgr->startMariaDB();
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('MariaDB not installed', $result['message']);
    }

    /** Open a listening socket and return its port; caller must close it. */
    /** @return array{0: \Socket, 1: int} */
    private function openListeningSocket(): array
    {
        $sock = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        $this->assertNotFalse($sock);
        socket_bind($sock, '127.0.0.1', 0);
        socket_listen($sock);
        socket_getsockname($sock, $addr, $port);
        $this->assertIsInt($port);
        return [$sock, $port];
    }

    public function testStartMySQLAlreadyRunning(): void
    {
        [$sock, $port] = $this->openListeningSocket();
        try {
            $mgr = new RuntimeManager();
            $this->invokePrivate($mgr, 'saveDbActive', $port, '/tmp/covb-data', 'mysql');
            $result = $mgr->startMySQL();
            $this->assertTrue($result['success']);
            $this->assertStringContainsString("already running on port {$port}", $result['message']);
        } finally {
            socket_close($sock);
        }
    }

    public function testStartMariaDBAlreadyRunning(): void
    {
        [$sock, $port] = $this->openListeningSocket();
        try {
            $mgr = new RuntimeManager();
            $this->invokePrivate($mgr, 'saveDbActive', $port, '/tmp/covb-data', 'mariadb');
            $result = $mgr->startMariaDB();
            $this->assertTrue($result['success']);
            $this->assertStringContainsString("already running on port {$port}", $result['message']);
        } finally {
            socket_close($sock);
        }
    }

    public function testStartMariaDBMysqldNotFound(): void
    {
        $mariaDir = $this->runtimeDir . DIRECTORY_SEPARATOR . 'mariadb-11.4';
        mkdir($mariaDir . DIRECTORY_SEPARATOR . 'data', 0777, true);
        $mgr = new RuntimeManager();
        $this->invokePrivate($mgr, 'saveDbActive', 59998, $mariaDir . DIRECTORY_SEPARATOR . 'data', 'mariadb');
        $result = $mgr->startMariaDB();
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('mysqld not found', $result['message']);
    }

    public function testStartMySQLProcessMysqldNotFound(): void
    {
        $mgr = new RuntimeManager();
        $target = $this->runtimeDir . DIRECTORY_SEPARATOR . 'mysql-8.4';
        mkdir($target . DIRECTORY_SEPARATOR . 'data', 0777, true);
        $result = $this->invokePrivate(
            $mgr,
            'startMySQLProcess',
            $target,
            $target . DIRECTORY_SEPARATOR . 'data',
            59998
        );
        $this->assertIsArray($result);
        $this->assertFalse($result['success']);
        $this->assertIsString($result['message']);
        $this->assertStringContainsString('mysqld not found', $result['message']);
    }

    public function testStartMySQLProcessFailsWhenPortNeverOpens(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Fake POSIX shell binary cannot execute on Windows');
        }
        $mgr = new RuntimeManager();
        $target = $this->runtimeDir . DIRECTORY_SEPARATOR . 'mysql-8.4';
        $bin = $target . DIRECTORY_SEPARATOR . 'bin';
        $data = $target . DIRECTORY_SEPARATOR . 'data';
        mkdir($bin, 0777, true);
        mkdir($data, 0777, true);
        $fake = $bin . DIRECTORY_SEPARATOR . 'mysqld';
        file_put_contents($fake, "#!/bin/sh\nexit 0\n");
        chmod($fake, 0755);
        // Use a port that is free right now: bind+close immediately.
        $probe = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        $this->assertNotFalse($probe);
        socket_bind($probe, '127.0.0.1', 0);
        socket_getsockname($probe, $addr, $freePort);
        $this->assertIsInt($freePort);
        socket_close($probe);
        $result = $this->invokePrivate($mgr, 'startMySQLProcess', $target, $data, (int) $freePort);
        $this->assertIsArray($result);
        $this->assertFalse($result['success']);
        $this->assertIsString($result['message']);
        $this->assertStringContainsString("failed to start on port {$freePort}", $result['message']);
    }

    public function testStopMariaDBNotRunning(): void
    {
        $mgr = new RuntimeManager();
        $result = $mgr->stopMariaDB();
        $this->assertFalse($result['success']);
        $this->assertStringContainsString('not running', $result['message']);
    }

    public function testStopMariaDBRemovesActiveFile(): void
    {
        $mgr = new RuntimeManager();
        // Write the active file directly: saveDbActive() records
        // getmypid(), and stopMariaDB() kills that pid — never use it here.
        $activeFile = $this->runtimeDir . DIRECTORY_SEPARATOR . 'db_active.json';
        file_put_contents($activeFile, (string) json_encode([
            'port' => 59998,
            'datadir' => '/tmp/covb-data',
            'pid' => 999999,
            'type' => 'mariadb',
            'started_at' => date('c'),
        ]));
        $this->assertFileExists($activeFile);
        $result = $mgr->stopMariaDB();
        $this->assertTrue($result['success']);
        $this->assertSame('MariaDB stopped', $result['message']);
        $this->assertFileDoesNotExist($activeFile);
    }

    public function testDbStatusDefaultsAndWithActive(): void
    {
        $mgr = new RuntimeManager();
        $status = $mgr->dbStatus();
        $this->assertFalse($status['installed']);
        $this->assertFalse($status['running']);
        $this->assertSame(3306, $status['port']);
        $this->assertNull($status['pid']);
        $this->assertStringEndsWith('data', $status['datadir']);

        [$sock, $port] = $this->openListeningSocket();
        try {
            $this->invokePrivate($mgr, 'saveDbActive', $port, '/tmp/covb-data', 'mysql');
            $status = $mgr->dbStatus();
            $this->assertTrue($status['running']);
            $this->assertSame($port, $status['port']);
            $this->assertSame(getmypid(), $status['pid']);
            $this->assertSame('/tmp/covb-data', $status['datadir']);
        } finally {
            socket_close($sock);
        }
    }

    public function testRemoveMariaDBRemovesDirAndActiveFile(): void
    {
        $mariaDir = $this->runtimeDir . DIRECTORY_SEPARATOR . 'mariadb-11.4';
        mkdir($mariaDir . DIRECTORY_SEPARATOR . 'data', 0777, true);
        file_put_contents($mariaDir . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'x.txt', 'x');
        $mgr = new RuntimeManager();
        // Direct JSON write (see testStopMariaDBRemovesActiveFile):
        // saveDbActive() would record this process's pid.
        file_put_contents($this->runtimeDir . DIRECTORY_SEPARATOR . 'db_active.json', (string) json_encode([
            'port' => 59998,
            'datadir' => $mariaDir . DIRECTORY_SEPARATOR . 'data',
            'pid' => 999999,
            'type' => 'mariadb',
            'started_at' => date('c'),
        ]));
        $result = $mgr->removeMariaDB();
        $this->assertTrue($result['success']);
        $this->assertSame('MariaDB removed', $result['message']);
        $this->assertDirectoryDoesNotExist($mariaDir);
        $this->assertFileDoesNotExist($this->runtimeDir . DIRECTORY_SEPARATOR . 'db_active.json');
    }

    // ── db_active.json round-trip ───────────────────────────────────

    public function testSaveAndReadDbActive(): void
    {
        $mgr = new RuntimeManager();
        $initial = $this->invokePrivate($mgr, 'readDbActive');
        $this->assertNull($initial);
        $this->invokePrivate($mgr, 'saveDbActive', 3307, '/tmp/covb-data', 'mysql');
        $active = $this->invokePrivate($mgr, 'readDbActive');
        $this->assertIsArray($active);
        $this->assertSame(3307, $active['port']);
        $this->assertSame('/tmp/covb-data', $active['datadir']);
        $this->assertSame('mysql', $active['type']);
        $this->assertSame(getmypid(), $active['pid']);
    }

    public function testReadDbActiveCorruptAndDefaults(): void
    {
        $mgr = new RuntimeManager();
        $file = $this->runtimeDir . DIRECTORY_SEPARATOR . 'db_active.json';
        file_put_contents($file, '{not json');
        $initial = $this->invokePrivate($mgr, 'readDbActive');
        $this->assertNull($initial);
        file_put_contents($file, '{"port":"abc","datadir":5,"pid":"x"}');
        $active = $this->invokePrivate($mgr, 'readDbActive');
        $this->assertIsArray($active);
        $this->assertSame(3306, $active['port']);
        $this->assertSame('', $active['datadir']);
        $this->assertSame(0, $active['pid']);
        $this->assertSame('mariadb', $active['type']);
    }

    // ── findMariaBin / extractMariaZip / findFreePort / isPortOpen ──

    public function testFindMariaBinPrefersExe(): void
    {
        $target = $this->runtimeDir . DIRECTORY_SEPARATOR . 'mariadb-11.4';
        mkdir($target . DIRECTORY_SEPARATOR . 'bin', 0777, true);
        $exe = $target . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'mysqld.exe';
        $plain = $target . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'mysqld';
        file_put_contents($plain, 'x');
        $this->assertSame($plain, self::invokeStatic(RuntimeManager::class, 'findMariaBin', $target, 'mysqld'));
        file_put_contents($exe, 'x');
        $this->assertSame($exe, self::invokeStatic(RuntimeManager::class, 'findMariaBin', $target, 'mysqld'));
        $this->assertNull(self::invokeStatic(RuntimeManager::class, 'findMariaBin', $target, 'nope'));
    }

    public function testExtractMariaZip(): void
    {
        $zipFile = $this->home . DIRECTORY_SEPARATOR . 'mariadb.zip';
        $zip = new \ZipArchive();
        $zip->open($zipFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('mariadb-11.4.2-winx64/bin/mysqld.exe', 'fake');
        $zip->addFromString('mariadb-11.4.2-winx64/data/keep.txt', 'keep');
        $zip->close();

        $target = $this->runtimeDir . DIRECTORY_SEPARATOR . 'mariadb-11.4';
        $this->assertTrue(self::invokeStatic(RuntimeManager::class, 'extractMariaZip', $zipFile, $target));
        $this->assertFileExists($target . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'mysqld.exe');
        $this->assertFileExists($target . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'keep.txt');
    }

    public function testExtractMariaZipInvalidAndNoDir(): void
    {
        $bad = $this->home . DIRECTORY_SEPARATOR . 'bad.zip';
        file_put_contents($bad, 'not a zip');
        $target = $this->runtimeDir . DIRECTORY_SEPARATOR . 'mariadb-11.4';
        $this->assertFalse(self::invokeStatic(RuntimeManager::class, 'extractMariaZip', $bad, $target));

        $flat = $this->home . DIRECTORY_SEPARATOR . 'flat.zip';
        $zip = new \ZipArchive();
        $zip->open($flat, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('lonely.txt', 'x');
        $zip->close();
        $this->assertFalse(self::invokeStatic(RuntimeManager::class, 'extractMariaZip', $flat, $target));
    }

    public function testFindFreePortAndIsPortOpen(): void
    {
        $port = self::invokeStatic(RuntimeManager::class, 'findFreePort');
        $this->assertIsInt($port);
        $this->assertGreaterThanOrEqual(3306, $port);
        $this->assertLessThanOrEqual(3400, $port);
        // findFreePort must return a port that is actually free on this
        // host (CI runners have no MySQL on 3306, dev hosts may).
        $this->assertFalse(self::invokeStatic(RuntimeManager::class, 'isPortOpen', $port));

        [$sock, $openPort] = $this->openListeningSocket();
        try {
            $this->assertTrue(self::invokeStatic(RuntimeManager::class, 'isPortOpen', $openPort));
        } finally {
            socket_close($sock);
        }
        $this->assertFalse(self::invokeStatic(RuntimeManager::class, 'isPortOpen', $openPort));
        $this->assertFalse(self::invokeStatic(RuntimeManager::class, 'isPortOpen', 59998));
    }

    // ── extract / writePhpIni / getPhpVersion / rmdirRecursive ──────

    public function testExtractValidAndInvalidZip(): void
    {
        $zipFile = $this->home . DIRECTORY_SEPARATOR . 'rt.zip';
        $zip = new \ZipArchive();
        $zip->open($zipFile, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('php.exe', 'fake');
        $zip->addFromString('bin/php', 'fake');
        $zip->close();

        $target = $this->runtimeDir . DIRECTORY_SEPARATOR . '8.4.5';
        $this->assertTrue(self::invokeStatic(RuntimeManager::class, 'extract', $zipFile, $target));
        $this->assertFileExists($target . DIRECTORY_SEPARATOR . 'php.exe');

        $bad = $this->home . DIRECTORY_SEPARATOR . 'bad2.zip';
        file_put_contents($bad, 'nope');
        $this->assertFalse(
            self::invokeStatic(RuntimeManager::class, 'extract', $bad, $target . '-bad')
        );
    }

    public function testWritePhpIniContent(): void
    {
        $target = $this->runtimeDir . DIRECTORY_SEPARATOR . '8.4.5';
        mkdir($target, 0777, true);
        self::invokeStatic(RuntimeManager::class, 'writePhpIni', $target);
        $ini = (string) file_get_contents($target . DIRECTORY_SEPARATOR . 'php.ini');
        $this->assertStringContainsString('[PHP]', $ini);
        $this->assertStringContainsString('extension=openssl', $ini);
        $this->assertStringContainsString('extension=pdo_mysql', $ini);
        $this->assertStringContainsString('zend_extension=opcache', $ini);
        $this->assertStringContainsString('date.timezone=UTC', $ini);
        $this->assertStringContainsString('memory_limit=256M', $ini);
    }

    public function testGetPhpVersionFromFakeBinary(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Fake POSIX shell binary cannot execute on Windows');
        }
        $bin = $this->home . DIRECTORY_SEPARATOR . 'fake-php';
        file_put_contents($bin, "#!/bin/sh\necho 8.4.5\n");
        chmod($bin, 0755);
        $this->assertSame('8.4.5', self::invokeStatic(RuntimeManager::class, 'getPhpVersion', $bin));
    }

    public function testRmdirRecursive(): void
    {
        $dir = $this->home . DIRECTORY_SEPARATOR . 'tree';
        mkdir($dir . DIRECTORY_SEPARATOR . 'sub', 0777, true);
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'sub' . DIRECTORY_SEPARATOR . 'f.txt', 'x');
        file_put_contents($dir . DIRECTORY_SEPARATOR . 'top.txt', 'y');
        self::invokeStatic(RuntimeManager::class, 'rmdirRecursive', $dir);
        $this->assertDirectoryDoesNotExist($dir);
        // Non-existent dir is a no-op, not an error.
        self::invokeStatic(RuntimeManager::class, 'rmdirRecursive', $dir);
        $this->assertDirectoryDoesNotExist($dir);
    }

    // ── download / downloadOnce / resolveRedirectTarget ─────────────

    public function testDownloadRejectsNonHttpScheme(): void
    {
        $dest = $this->home . DIRECTORY_SEPARATOR . 'x.zip';
        $this->assertFalse(self::invokeStatic(RuntimeManager::class, 'download', 'ftp://example.com/x.zip', $dest));
        $this->assertFileDoesNotExist($dest);
    }

    public function testDownloadRejectsPrivateIp(): void
    {
        $dest = $this->home . DIRECTORY_SEPARATOR . 'y.zip';
        $this->assertFalse(
            self::invokeStatic(RuntimeManager::class, 'download', 'http://127.0.0.1:59998/x.zip', $dest)
        );
        $this->assertFileDoesNotExist($dest);
    }

    public function testDownloadRetriesWhenDestUnwritable(): void
    {
        // fopen() fails before any network I/O, so each attempt is instant;
        // the 2s sleeps between the 3 attempts are the only cost (~4s).
        $dest = $this->home . DIRECTORY_SEPARATOR . 'no-such-dir' . DIRECTORY_SEPARATOR . 'x.zip';
        $start = microtime(true);
        // downloadOnce() calls fopen() on the bad path (3 attempts); the
        // PHP warning it raises is the behaviour under test, not noise.
        set_error_handler(static fn (): bool => true);
        try {
            ob_start();
            $result = self::invokeStatic(RuntimeManager::class, 'download', 'http://example.com/', $dest);
            $output = (string) ob_get_clean();
        } finally {
            restore_error_handler();
        }
        $this->assertFalse($result);
        $this->assertStringContainsString('retry 2/3', $output);
        $this->assertGreaterThanOrEqual(3.5, microtime(true) - $start);
    }

    public function testDownloadFailureLeavesNoFile(): void
    {
        // A closed local port fails at transport on every host (CI
        // runners have internet egress, so example.com would succeed
        // there); the destination must not be left behind.
        $dest = $this->home . DIRECTORY_SEPARATOR . 'page.html';
        ob_start();
        $result = self::invokeStatic(RuntimeManager::class, 'download', 'http://127.0.0.1:59998/page.html', $dest);
        ob_end_clean();
        $this->assertFalse($result);
        $this->assertFileDoesNotExist($dest);
    }

    public function testDownloadOnceClosedPortFails(): void
    {
        $dest = $this->home . DIRECTORY_SEPARATOR . 'z.zip';
        $this->assertFalse(
            self::invokeStatic(RuntimeManager::class, 'downloadOnce', 'http://127.0.0.1:59998/x.zip', $dest)
        );
    }

    // NOTE: downloadOnce() success / redirect-follow / non-200 branches
    // are not coverable in this sandbox: downloadOnce() deliberately
    // disables the ambient proxy (CURLOPT_PROXY => ''), and direct
    // egress is blocked, so every real fetch fails at transport.
    // The redirect-target resolver is covered directly below instead.

    public function testResolveRedirectTargetVariants(): void
    {
        $fn = static function (string $base, string $loc): string {
            $target = self::invokeStatic(
                RuntimeManager::class,
                'resolveRedirectTarget',
                $base,
                $loc
            );
            \PHPUnit\Framework\Assert::assertIsString($target);
            return $target;
        };

        $this->assertSame(
            'https://other.com/b',
            $fn('https://example.com/a', 'https://user:pass@other.com/b#frag')
        );
        $this->assertSame(
            'https://other.com/b?x=1',
            $fn('https://example.com/a', 'https://other.com/b?x=1#frag')
        );
        $this->assertSame(
            'https://cdn.example.com/x.js',
            $fn('https://example.com/a/b', '//cdn.example.com/x.js')
        );
        $this->assertSame('https://example.com/c/d', $fn('https://example.com/a/b?x=1', '/c/d'));
        $this->assertSame('https://example.com/a/c', $fn('https://example.com/a/b', 'c'));
        $this->assertSame('https://example.com/a/c?y=2', $fn('https://example.com/a/b', 'c?y=2'));
        $this->assertSame('https://example.com/a/b?z=3', $fn('https://example.com/a/b', '?z=3'));
        $this->assertSame('https://example.com:8443/c', $fn('https://example.com:8443/a/b', '/c'));
        $this->assertSame('http:///example.com', $fn('https://example.com/a', 'http:///example.com'));
    }

    // ── createDatabase / createMySQLDatabase ────────────────────────

    public function testCreateDatabaseUsesMariaBinAndFallback(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Fake POSIX shell binary cannot execute on Windows');
        }
        $mgr = new RuntimeManager();
        $target = $this->runtimeDir . DIRECTORY_SEPARATOR . 'mariadb-11.4';
        $bin = $target . DIRECTORY_SEPARATOR . 'bin';
        mkdir($bin, 0777, true);
        $marker = $this->home . DIRECTORY_SEPARATOR . 'mysql-called.txt';
        $fake = $bin . DIRECTORY_SEPARATOR . 'mysql';
        file_put_contents($fake, "#!/bin/sh\necho \"\$@\" >> " . escapeshellarg($marker) . "\n");
        chmod($fake, 0755);
        $this->invokePrivate($mgr, 'createDatabase', $target, 59998);
        $called = (string) file_get_contents($marker);
        $this->assertStringContainsString('CREATE DATABASE IF NOT EXISTS siro_dev', $called);
        $this->assertStringContainsString('59998', $called);

        // No mysql binary at all: falls back to the `mysql` CLI (fails
        // silently against a closed port, must not throw).
        $target2 = $this->runtimeDir . DIRECTORY_SEPARATOR . 'mariadb-none';
        mkdir($target2, 0777, true);
        $this->invokePrivate($mgr, 'createDatabase', $target2, 59998);
        $this->assertDirectoryExists($target2);
    }

    public function testCreateMySQLDatabaseUsesBinAndFallback(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Fake POSIX shell binary cannot execute on Windows');
        }
        $mgr = new RuntimeManager();
        $target = $this->runtimeDir . DIRECTORY_SEPARATOR . 'mysql-8.4';
        $bin = $target . DIRECTORY_SEPARATOR . 'bin';
        mkdir($bin, 0777, true);
        $marker = $this->home . DIRECTORY_SEPARATOR . 'mysql2-called.txt';
        $fake = $bin . DIRECTORY_SEPARATOR . 'mysql.exe';
        file_put_contents($fake, "#!/bin/sh\necho \"\$@\" >> " . escapeshellarg($marker) . "\n");
        chmod($fake, 0755);
        $this->invokePrivate($mgr, 'createMySQLDatabase', $target, $bin, 59998);
        $called = (string) file_get_contents($marker);
        $this->assertStringContainsString('CREATE DATABASE IF NOT EXISTS siro_dev', $called);

        // Fallback to the `mysql` CLI when no mysql.exe exists.
        $bin2 = $target . DIRECTORY_SEPARATOR . 'bin2';
        mkdir($bin2, 0777, true);
        $this->invokePrivate($mgr, 'createMySQLDatabase', $target, $bin2, 59998);
        $this->assertFileExists($marker);
    }

    // ── startProcess (MariaDB) timeout path ─────────────────────────

    public function testStartProcessFailsAfterWaitWhenPortNeverOpens(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Fake POSIX shell binary cannot execute on Windows');
        }
        $mgr = new RuntimeManager();
        $target = $this->runtimeDir . DIRECTORY_SEPARATOR . 'mariadb-11.4';
        $bin = $target . DIRECTORY_SEPARATOR . 'bin';
        $data = $target . DIRECTORY_SEPARATOR . 'data';
        mkdir($bin, 0777, true);
        mkdir($data, 0777, true);
        $fake = $bin . DIRECTORY_SEPARATOR . 'mysqld';
        file_put_contents($fake, "#!/bin/sh\nexit 0\n");
        chmod($fake, 0755);
        $probe = socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        $this->assertNotFalse($probe);
        socket_bind($probe, '127.0.0.1', 0);
        socket_getsockname($probe, $addr, $freePort);
        $this->assertIsInt($freePort);
        socket_close($probe);
        $start = microtime(true);
        $result = $this->invokePrivate($mgr, 'startProcess', $target, $data, (int) $freePort);
        $elapsed = microtime(true) - $start;
        $this->assertIsArray($result);
        $this->assertFalse($result['success']);
        $this->assertIsString($result['message']);
        $this->assertStringContainsString('Failed to start MariaDB', $result['message']);
        $this->assertGreaterThanOrEqual(14.0, $elapsed);
        $this->assertFileExists($target . DIRECTORY_SEPARATOR . 'my.ini');
    }
}
