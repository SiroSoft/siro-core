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
use Siro\Core\Commands\LogTailCommand;
use Siro\Core\Commands\MigrateStatusCommand;
use Siro\Core\Database;
use Siro\Core\Env;

/**
 * Lane 4 (Commands) bug-fix round — failing tests first.
 *
 * Bug 1: relative `database` paths resolve against the process CWD, not
 *   the project root, in the five Db* commands (health/check/stats/
 *   optimize/backup). Each test runs the command with CWD set to an
 *   unrelated empty directory (no `storage/` subdir, so a CWD-relative
 *   PDO open fails outright) and asserts the command still reports on
 *   the project database.
 * Bug 2: `log:tail --follow` misses traces created in the same second
 *   as the newest file seen at startup (mtime granularity is 1s).
 *   The fresh trace is forced to the seed trace's mtime so the miss
 *   is deterministic, not a timing race.
 * Bug 3: `MigrateStatusCommand` has a dead `catch (\PDOException)` —
 *   `Database::connection()` throws `DatabaseConnectionException`
 *   (a RuntimeException), so a refused connection escapes as an
 *   uncaught exception instead of the friendly guidance + exit 1.
 */
final class FixBugsCommandsTest extends TestCase
{
    private string $tempDir = '';
    private string $otherCwd = '';
    private string $origCwd = '';
    private string $tracesDir = '';

    protected function setUp(): void
    {
        Env::reset();
        Database::purgeAll();
        $this->origCwd = (string) getcwd();
        $this->tempDir = sys_get_temp_dir() . '/siro_fixb_cmd_' . bin2hex(random_bytes(4));
        $this->otherCwd = sys_get_temp_dir() . '/siro_fixb_cwd_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir . '/config', 0777, true);
        mkdir($this->tempDir . '/storage', 0777, true);
        $this->tracesDir = $this->tempDir . '/storage/logs/traces';
        mkdir($this->tracesDir, 0777, true);
        mkdir($this->tempDir . '/database/migrations', 0777, true);
        mkdir($this->otherCwd, 0777, true);
    }

    protected function tearDown(): void
    {
        Database::purgeAll();
        Env::reset();
        chdir($this->origCwd);
        $this->rrmdir($this->tempDir);
        $this->rrmdir($this->otherCwd);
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

    /** Seed storage/app.sqlite (the project DB) with users + posts. */
    private function seedSqlite(int $rows = 25): void
    {
        $pdo = new PDO('sqlite:' . $this->tempDir . '/storage/app.sqlite');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, name TEXT, email TEXT)');
        $pdo->exec('CREATE TABLE posts (id INTEGER PRIMARY KEY, user_id INTEGER, title TEXT)');
        $stmt = $pdo->prepare('INSERT INTO users (name, email) VALUES (?, ?)');
        for ($i = 1; $i <= $rows; $i++) {
            $stmt->execute(['User ' . $i, 'user' . $i . '@example.com']);
        }
        $pdo = null;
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

    /**
     * Run a command with the process CWD set to an unrelated empty
     * directory (no `storage/` subdir). Restores the CWD afterwards.
     *
     * @return array{0: int, 1: string}
     */
    private function runCmdFromOtherCwd(object $cmd, array $args): array
    {
        chdir($this->otherCwd);
        try {
            return $this->runCmd($cmd, $args);
        } finally {
            chdir($this->origCwd);
        }
    }

    // ── Bug 1: relative database path resolves against CWD ───────────

    public function testDbHealthRelativePathResolvesAgainstProjectRoot(): void
    {
        $this->seedSqlite();
        $this->writeConfig(['driver' => 'sqlite', 'database' => 'storage/app.sqlite']);
        [$code, $out] = $this->runCmdFromOtherCwd(new DbHealthCommand($this->tempDir), []);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('SQLite Health', $out);
    }

    public function testDbCheckRelativePathResolvesAgainstProjectRoot(): void
    {
        $this->seedSqlite();
        $this->writeConfig(['driver' => 'sqlite', 'database' => 'storage/app.sqlite']);
        [$code, $out] = $this->runCmdFromOtherCwd(new DbCheckCommand($this->tempDir), []);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Database integrity OK', $out);
    }

    public function testDbStatsRelativePathResolvesAgainstProjectRoot(): void
    {
        $this->seedSqlite();
        $this->writeConfig(['driver' => 'sqlite', 'database' => 'storage/app.sqlite']);
        [$code, $out] = $this->runCmdFromOtherCwd(new DbStatsCommand($this->tempDir), []);
        $this->assertSame(0, $code, $out);
        // The output must describe the project DB (25 users), not an
        // empty/CWD database.
        $this->assertStringContainsString('users', $out);
        $this->assertStringContainsString('25', $out);
    }

    public function testDbOptimizeRelativePathResolvesAgainstProjectRoot(): void
    {
        $this->seedSqlite();
        $this->writeConfig(['driver' => 'sqlite', 'database' => 'storage/app.sqlite']);
        [$code, $out] = $this->runCmdFromOtherCwd(new DbOptimizeCommand($this->tempDir), []);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Optimization complete', $out);
    }

    public function testDbBackupRelativePathResolvesAgainstProjectRoot(): void
    {
        $this->seedSqlite();
        $this->writeConfig(['driver' => 'sqlite', 'database' => 'storage/app.sqlite']);
        [$code, $out] = $this->runCmdFromOtherCwd(new DbBackupCommand($this->tempDir), []);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Backup created', $out);
        $files = glob($this->tempDir . '/storage/backups/backup-*');
        $this->assertIsArray($files);
        $this->assertCount(1, $files);
        // The backup must contain the PROJECT database (25 users), not
        // whatever a CWD-relative open would have produced.
        $backup = new PDO('sqlite:' . $files[0]);
        $count = (int) $backup->query('SELECT COUNT(*) FROM users')->fetchColumn();
        $this->assertSame(25, $count);
        $backup = null;
    }

    // ── Bug 2: log:tail --follow misses same-second traces ───────────

    /** @param array<string, mixed> $data */
    private function writeTrace(string $name, array $data, ?int $mtime = null): void
    {
        $path = $this->tracesDir . '/' . $name;
        file_put_contents($path, (string) json_encode($data));
        if ($mtime !== null) {
            touch($path, $mtime);
        }
    }

    /** @return array<string, mixed> */
    private function trace(string $path, int $status = 200, float $ms = 12.0): array
    {
        return [
            'started_at' => '2026-12-04 10:00:00',
            'method' => 'GET',
            'path' => $path,
            'status' => $status,
            'time_ms' => $ms,
        ];
    }

    public function testLogTailFollowPrintsSameSecondTraceInProcess(): void
    {
        $seedMtime = time();
        $this->writeTrace('a.json', $this->trace('/api/first'), $seedMtime);
        $pid = pcntl_fork();
        $this->assertGreaterThanOrEqual(0, $pid);
        if ($pid === 0) {
            // Child: drop a fresh trace after the parent starts
            // following, then force its mtime to the SAME second as
            // the seed trace — the exact case the old `> $lastSeen`
            // check misses.
            sleep(1);
            file_put_contents(
                $this->tracesDir . '/fresh.json',
                (string) json_encode($this->trace('/api/fresh', 201, 5.0))
            );
            touch($this->tracesDir . '/fresh.json', $seedMtime);
            exit(0);
        }
        // Parent: SIGALRM stops the endless follow loop by throwing
        // out of it.
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function (): void {
            throw new \RuntimeException('fixb-stop-follow');
        });
        pcntl_alarm(4);
        $out = '';
        try {
            ob_start();
            try {
                (new LogTailCommand($this->tempDir))->run(['-f']);
            } finally {
                $out = (string) ob_get_clean();
            }
        } catch (\RuntimeException $e) {
            $this->assertSame('fixb-stop-follow', $e->getMessage());
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_async_signals(false);
            $deadline = microtime(true) + 3.0;
            $status = 0;
            while (pcntl_waitpid($pid, $status, WNOHANG) === 0 && microtime(true) < $deadline) {
                usleep(100000);
            }
        }
        $this->assertStringContainsString('/api/fresh 201', $out);
        // No duplicates: neither the seed nor the fresh trace may be
        // printed twice (a naive `>=` fix would re-print the seed).
        $this->assertSame(1, substr_count($out, '/api/first'));
        $this->assertSame(1, substr_count($out, '/api/fresh'));
    }

    public function testLogTailFollowPrintsSameSecondTraceSubprocess(): void
    {
        $seedMtime = time();
        $this->writeTrace('a.json', $this->trace('/api/first'), $seedMtime);
        $worktree = dirname(__DIR__, 2);
        $runner = $this->tempDir . '/logtail-runner.php';
        file_put_contents($runner, <<<PHP
<?php
declare(strict_types=1);
require '{$worktree}/vendor/autoload.php';
exit((new \\Siro\\Core\\Commands\\LogTailCommand(\$argv[1]))->run(['--follow']));
PHP);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(['setsid', 'php8.4', $runner, $this->tempDir], $descriptors, $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $status = proc_get_status($proc);
        $pgid = (int) $status['pid'];
        $out = '';
        try {
            $deadline = microtime(true) + 8.0;
            while (microtime(true) < $deadline && !str_contains($out, 'Watching for new entries')) {
                $chunk = stream_get_contents($pipes[1]);
                if (is_string($chunk)) {
                    $out .= $chunk;
                }
                usleep(100000);
            }
            $this->assertStringContainsString('Watching for new entries', $out);
            $this->assertStringContainsString('/api/first', $out);
            // Fresh trace in the SAME second as the seed trace.
            $this->writeTrace('fresh.json', $this->trace('/api/fresh', 201, 5.0), $seedMtime);
            $deadline = microtime(true) + 8.0;
            while (microtime(true) < $deadline && !str_contains($out, '/api/fresh')) {
                $chunk = stream_get_contents($pipes[1]);
                if (is_string($chunk)) {
                    $out .= $chunk;
                }
                usleep(100000);
            }
            $this->assertStringContainsString('/api/fresh 201', $out);
        } finally {
            if ($pgid > 0) {
                posix_kill(-$pgid, SIGTERM);
            }
            $deadline = microtime(true) + 5.0;
            do {
                $st = proc_get_status($proc);
                if (!$st['running']) {
                    break;
                }
                usleep(100000);
            } while (microtime(true) < $deadline);
            if (proc_get_status($proc)['running']) {
                posix_kill(-$pgid, SIGKILL);
            }
            $rest = stream_get_contents($pipes[1]);
            if (is_string($rest)) {
                $out .= $rest;
            }
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($proc);
        }
        $this->assertStringContainsString('/api/fresh 201', $out);
        $this->assertSame(1, substr_count($out, '/api/first'));
        $this->assertSame(1, substr_count($out, '/api/fresh'));
    }

    // ── Bug 3: MigrateStatusCommand dead catch (\PDOException) ───────

    public function testMigrateStatusConnectionFailurePrintsGuidance(): void
    {
        // migrate:status exits (1) on connection failure, so it must
        // run in a subprocess — an in-process run would kill the
        // PHPUnit runner.
        file_put_contents($this->tempDir . '/.env', "APP_ENV=local\nDB_CONNECTION=mysql\n");
        $this->writeConfig([
            'driver' => 'mysql',
            'host' => '127.0.0.1',
            'port' => 59999,
            'database' => 'nope',
            'username' => 'root',
            'password' => '',
        ]);
        $worktree = dirname(__DIR__, 2);
        $runner = $this->tempDir . '/migrate-status-runner.php';
        file_put_contents($runner, <<<PHP
<?php
declare(strict_types=1);
require '{$worktree}/vendor/autoload.php';
exit((new \\Siro\\Core\\Commands\\MigrateStatusCommand(\$argv[1]))->run([]));
PHP);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(['php8.4', $runner, $this->tempDir], $descriptors, $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $deadline = microtime(true) + 15.0;
        do {
            $st = proc_get_status($proc);
            $chunk = stream_get_contents($pipes[1]);
            if (is_string($chunk)) {
                $stdout .= $chunk;
            }
            $chunk = stream_get_contents($pipes[2]);
            if (is_string($chunk)) {
                $stderr .= $chunk;
            }
            if (!$st['running']) {
                break;
            }
            usleep(100000);
        } while (microtime(true) < $deadline);
        if (proc_get_status($proc)['running']) {
            proc_terminate($proc, SIGKILL);
        }
        $rest = stream_get_contents($pipes[1]);
        if (is_string($rest)) {
            $stdout .= $rest;
        }
        $rest = stream_get_contents($pipes[2]);
        if (is_string($rest)) {
            $stderr .= $rest;
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);
        // The friendly guidance path: exit 1 with the checklist on
        // stderr — NOT an uncaught-exception fatal (exit 255).
        $this->assertSame(1, $exitCode, "stdout: {$stdout}\nstderr: {$stderr}");
        $this->assertStringContainsString('Error: Cannot connect to database', $stderr);
        $this->assertStringContainsString('Please check:', $stderr);
        $this->assertStringNotContainsString('Uncaught', $stderr);
        $this->assertStringNotContainsString('DatabaseConnectionException', $stderr);
    }

    public function testMigrateStatusSqliteHappyPathStillWorks(): void
    {
        file_put_contents($this->tempDir . '/.env', "APP_ENV=local\nDB_CONNECTION=sqlite\n");
        $this->writeConfig(['driver' => 'sqlite', 'database' => $this->tempDir . '/storage/app.sqlite']);
        file_put_contents(
            $this->tempDir . '/database/migrations/2026_01_01_000001_create_alpha.php',
            "<?php return new class {\n"
            . " public function up(): void {}\n public function down(): void {}\n};\n"
        );
        [$code, $out] = $this->runCmd(new MigrateStatusCommand($this->tempDir), []);
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('2026_01_01_000001_create_alpha.php', $out);
        $this->assertStringContainsString('[N]', $out);
    }
}
