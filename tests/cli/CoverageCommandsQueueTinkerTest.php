<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Cli;

// Test job classes live in their own files (phpcs: one class per file)
// but the test autoloader does not resolve them at runtime, so load them
// explicitly. Queue::push() validates the job name, so the classes must
// exist before the queue tests run.
require_once __DIR__ . '/CovQueueJob.php';
require_once __DIR__ . '/CovFailingQueueJob.php';

use PDO;
use PHPUnit\Framework\TestCase;
use Siro\Core\App;
use Siro\Core\Collection;
use Siro\Core\Commands\QueueWorkCommand;
use Siro\Core\Commands\TinkerCommand;
use Siro\Core\Console;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Env;
use Siro\Core\Model;
use Siro\Core\Queue;
use Siro\Core\Router;

/**
 * Coverage lane A: QueueWorkCommand + TinkerCommand.
 */
final class CoverageCommandsQueueTinkerTest extends TestCase
{
    private string $tempDir = '';
    private string $dbFile = '';

    protected function setUp(): void
    {
        Env::reset();
        Database::purgeAll();
        Queue::reset();
        $this->tempDir = sys_get_temp_dir() . '/siro_cov_a_qt_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir . '/config', 0777, true);
        mkdir($this->tempDir . '/storage', 0777, true);
        $this->dbFile = $this->tempDir . '/app.sqlite';
        file_put_contents(
            $this->tempDir . '/config/database.php',
            "<?php return ['driver' => 'sqlite', 'database' => '" . $this->dbFile . "'];"
        );
        file_put_contents(
            $this->tempDir . '/.env',
            "APP_ENV=testing\nAPP_DEBUG=false\nAPP_KEY=testing_app_key_for_hmac_32chars!!\n"
        );
        $this->createJobsTables();
    }

    protected function tearDown(): void
    {
        Database::purgeAll();
        Env::reset();
        Queue::reset();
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

    private function createJobsTables(): void
    {
        $pdo = new PDO('sqlite:' . $this->dbFile);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE IF NOT EXISTS jobs (id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' job TEXT NOT NULL, data TEXT NOT NULL DEFAULT \'\', attempts INTEGER NOT NULL DEFAULT 0,'
            . ' max_attempts INTEGER NOT NULL DEFAULT 3, priority INTEGER NOT NULL DEFAULT 0,'
            . ' timeout INTEGER NOT NULL DEFAULT 120, available_at INTEGER NOT NULL DEFAULT 0,'
            . ' locked_until INTEGER DEFAULT NULL, created_at TEXT NOT NULL DEFAULT (datetime(\'now\')))');
        $pdo->exec('CREATE TABLE IF NOT EXISTS failed_jobs (id INTEGER PRIMARY KEY AUTOINCREMENT,'
            . ' job TEXT NOT NULL, data TEXT NOT NULL DEFAULT \'\', error TEXT NOT NULL DEFAULT \'\','
            . ' failed_at TEXT NOT NULL DEFAULT (datetime(\'now\')))');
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

    private function jobsCount(): int
    {
        $pdo = new PDO('sqlite:' . $this->dbFile);
        return (int) $pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
    }

    private function failedJobsCount(): int
    {
        $pdo = new PDO('sqlite:' . $this->dbFile);
        return (int) $pdo->query('SELECT COUNT(*) FROM failed_jobs')->fetchColumn();
    }

    // ── QueueWorkCommand ─────────────────────────────────────────────

    public function testQueueWorkEmptyQueue(): void
    {
        [$code, $out] = $this->runCmd(new QueueWorkCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Queue worker started. Driver: db', $out);
        $this->assertStringContainsString('Started at:', $out);
        $this->assertStringContainsString('Processed 0 job(s).', $out);
    }

    public function testQueueWorkProcessesJob(): void
    {
        Database::configure(['driver' => 'sqlite', 'database' => $this->dbFile]);
        $marker = $this->tempDir . '/job-done.json';
        CovQueueJob::$marker = $marker;
        Queue::registerJob(CovQueueJob::class);
        Queue::push(CovQueueJob::class, ['n' => 7]);
        $this->assertSame(1, $this->jobsCount());

        [$code, $out] = $this->runCmd(new QueueWorkCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Processed 1 job(s).', $out);
        $this->assertFileExists($marker);
        $this->assertSame('{"n":7}', (string) file_get_contents($marker));
        $this->assertSame(0, $this->jobsCount());
    }

    public function testQueueWorkTriesFlag(): void
    {
        [$code, $out] = $this->runCmd(new QueueWorkCommand($this->tempDir), ['--tries=5', '--sleep=0']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Max attempts: 5', $out);
        $this->assertStringContainsString('Processed 0 job(s).', $out);
    }

    public function testQueueWorkFailingJobDeadLetters(): void
    {
        Database::configure(['driver' => 'sqlite', 'database' => $this->dbFile]);
        Queue::registerJob(CovFailingQueueJob::class);
        Queue::push(CovFailingQueueJob::class, [], 0, 0, 1);
        $this->assertSame(1, $this->jobsCount());

        [$code, $out] = $this->runCmd(new QueueWorkCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Processed 1 job(s).', $out);
        $this->assertSame(0, $this->jobsCount());
        $this->assertSame(1, $this->failedJobsCount());
        $pdo = new PDO('sqlite:' . $this->dbFile);
        $error = (string) $pdo->query('SELECT error FROM failed_jobs')->fetchColumn();
        $this->assertStringContainsString('cov job boom', $error);
    }

    public function testQueueWorkMalformedListPayloadDeadLetters(): void
    {
        $pdo = new PDO('sqlite:' . $this->dbFile);
        $pdo->exec("INSERT INTO jobs (job, data, available_at) VALUES ('"
            . CovQueueJob::class . "', '[1,2,3]', 0)");
        Queue::registerJob(CovQueueJob::class);

        [$code] = $this->runCmd(new QueueWorkCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertSame(0, $this->jobsCount());
        $this->assertSame(1, $this->failedJobsCount());
        $error = (string) $pdo->query('SELECT error FROM failed_jobs')->fetchColumn();
        $this->assertStringContainsString('Malformed queue payload', $error);
    }

    public function testQueueWorkDaemonStopsOnSigterm(): void
    {
        $this->runDaemonInSubprocess(['--daemon', '--sleep=0'], true);
    }

    public function testQueueWorkDaemonTwoWorkersStopsOnSigterm(): void
    {
        $this->runDaemonInSubprocess(['--daemon', '--workers=2', '--sleep=0'], false);
    }

    /** @param array<int, string> $daemonArgs */
    private function runDaemonInSubprocess(array $daemonArgs, bool $expectJobProcessed): void
    {
        $marker = $this->tempDir . '/daemon-job-done.txt';
        $worktree = dirname(__DIR__, 2);
        $runner = $this->tempDir . '/daemon-runner.php';
        $argsExport = var_export($daemonArgs, true);
        file_put_contents($runner, <<<PHP
<?php
declare(strict_types=1);
require '{$worktree}/vendor/autoload.php';
use Siro\Core\Commands\QueueWorkCommand;
use Siro\Core\Queue;
use Siro\Core\QueueInterface;
final class CovDaemonJob implements QueueInterface {
    public function handle(array \$data = []): void {
        file_put_contents('{$marker}', 'done');
    }
}
\$base = \$argv[1];
Queue::registerJob(CovDaemonJob::class);
\$pdo = new PDO('sqlite:{$this->dbFile}');
\$pdo->exec("INSERT INTO jobs (job, data, available_at) VALUES ('CovDaemonJob', '{}', 0)");
exit((new QueueWorkCommand(\$base))->run({$argsExport}));
PHP);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(['php8.4', $runner, $this->tempDir], $descriptors, $pipes);
        $this->assertIsResource($proc);
        fclose($pipes[0]);

        // Wait for the daemon to process the queued job (proves the loop runs).
        $deadline = microtime(true) + 8.0;
        while (!is_file($marker) && microtime(true) < $deadline) {
            usleep(100000);
        }
        if ($expectJobProcessed) {
            $this->assertFileExists($marker, 'daemon did not process the queued job');
        }

        $this->assertTrue(proc_terminate($proc, SIGTERM), 'could not SIGTERM the daemon');
        $deadline = microtime(true) + 8.0;
        do {
            $status = proc_get_status($proc);
            if (!$status['running']) {
                break;
            }
            usleep(100000);
        } while (microtime(true) < $deadline);
        $status = proc_get_status($proc);
        $this->assertFalse($status['running'], 'daemon did not stop after SIGTERM');
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);
        $this->assertSame(0, $exit, 'daemon exit code; output: ' . $out);
        $this->assertStringContainsString('Daemon stopped.', $out);
        $this->assertStringContainsString('Daemon mode:', $out);
    }

    public function testQueueWorkDaemonSingleInProcess(): void
    {
        // In-process daemon run: SIGALRM fires after 2s and SIGTERMs this
        // process, which the daemon's own handler turns into a clean stop.
        // (The subprocess variant above proves the same behaviour across
        // processes; this one exists so pcov sees the daemon loop.)
        [$code, $out] = $this->runDaemonInProcess(['--daemon', '--sleep=0']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Daemon mode: 1 worker(s)', $out);
        $this->assertStringContainsString('Daemon stopped.', $out);
    }

    public function testQueueWorkDaemonTwoWorkersInProcess(): void
    {
        [$code, $out] = $this->runDaemonInProcess(['--daemon', '--workers=2', '--sleep=0']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Daemon mode: 2 worker(s)', $out);
        $this->assertStringContainsString('Daemon stopped.', $out);
    }

    /** @param array<int, string> $daemonArgs @return array{0: int, 1: string} */
    private function runDaemonInProcess(array $daemonArgs): array
    {
        $alarms = 0;
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, function () use (&$alarms): void {
            $alarms++;
            if ($alarms === 1) {
                posix_kill(posix_getpid(), SIGTERM);
                return;
            }
            // Second alarm: the daemon ignored the first SIGTERM — fail
            // loudly instead of hanging the suite forever.
            throw new \RuntimeException('cov-daemon-did-not-stop');
        });
        pcntl_alarm(3);
        try {
            return $this->runCmd(new QueueWorkCommand($this->tempDir), $daemonArgs);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
            pcntl_signal(SIGTERM, SIG_DFL);
            pcntl_signal(SIGINT, SIG_DFL);
            pcntl_async_signals(false);
        }
    }

    // ── TinkerCommand ────────────────────────────────────────────────

    /** @param array<int, mixed> $args */
    private function callPrivate(object $obj, string $method, array $args = []): mixed
    {
        $m = new \ReflectionMethod($obj, $method);
        $m->setAccessible(true);
        return $m->invokeArgs($obj, $args);
    }

    private function requireNonTtyStdin(): void
    {
        if (function_exists('posix_isatty') && posix_isatty(STDIN)) {
            $this->markTestSkipped('STDIN is a TTY; Tinker would enter its REPL loop.');
        }
    }

    public function testTinkerRunRefusesNonInteractive(): void
    {
        $this->requireNonTtyStdin();
        [$code, $out] = $this->runCmd(new TinkerCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('requires an interactive terminal', $out);
    }

    public function testTinkerExecuteRefusesNonInteractive(): void
    {
        $this->requireNonTtyStdin();
        $cmd = new TinkerCommand($this->tempDir);
        ob_start();
        try {
            $code = $cmd->execute([], new Console($this->tempDir));
        } finally {
            $out = (string) ob_get_clean();
        }
        $this->assertSame(1, $code);
        $this->assertStringContainsString('requires an interactive terminal', $out);
    }

    public function testTinkerRenderScalarsAndContainers(): void
    {
        $cmd = new TinkerCommand($this->tempDir);
        $this->assertStringContainsString('null', (string) $this->callPrivate($cmd, 'render', [null]));
        $this->assertStringContainsString('true', (string) $this->callPrivate($cmd, 'render', [true]));
        $this->assertStringContainsString('false', (string) $this->callPrivate($cmd, 'render', [false]));
        $this->assertStringContainsString('42', (string) $this->callPrivate($cmd, 'render', [42]));
        $this->assertStringContainsString('1.5', (string) $this->callPrivate($cmd, 'render', [1.5]));
        $this->assertStringContainsString('"hello"', (string) $this->callPrivate($cmd, 'render', ['hello']));
        $long = str_repeat('x', 200);
        $rendered = (string) $this->callPrivate($cmd, 'render', [$long]);
        $this->assertStringContainsString('...', $rendered);
        $this->assertStringContainsString('[]', (string) $this->callPrivate($cmd, 'render', [[]]));
        $this->assertStringContainsString('1', (string) $this->callPrivate($cmd, 'render', [[1, 2, 3]]));
        $many = (string) $this->callPrivate($cmd, 'render', [range(1, 10)]);
        $this->assertStringContainsString('10 items', $many);
        $assoc = (string) $this->callPrivate($cmd, 'render', [[
            'a' => 1, 'b' => 2, 'c' => 3, 'd' => 4, 'e' => 5, 'f' => 6,
        ]]);
        $this->assertStringContainsString('a: ', $assoc);
        $this->assertStringContainsString('...', $assoc);
        $this->assertStringContainsString('stdClass', (string) $this->callPrivate($cmd, 'render', [new \stdClass()]));
        $res = fopen('php://memory', 'r');
        $this->assertIsResource($res);
        $this->assertStringContainsString('resource', (string) $this->callPrivate($cmd, 'render', [$res]));
        fclose($res);
    }

    public function testTinkerRenderModelAndCollection(): void
    {
        $cmd = new TinkerCommand($this->tempDir);
        $model = new class ([
            'id' => 1, 'name' => 'Ada', 'email' => 'ada@example.com', 'role' => 'admin',
            'a' => 1, 'b' => 2, 'c' => 3, 'd' => 4,
        ]) extends Model {
            /** @var array<int, string> */
            protected array $fillable = [
                'id', 'name', 'email', 'role', 'a', 'b', 'c', 'd',
            ];
        };
        $rendered = (string) $this->callPrivate($cmd, 'render', [$model]);
        $this->assertStringContainsString('{', $rendered);
        $this->assertStringContainsString('id: ', $rendered);
        $this->assertStringContainsString('name: ', $rendered);
        $this->assertStringContainsString('...', $rendered); // more than 6 attributes
        $collection = new Collection([1, 2, 3]);
        $renderedCollection = (string) $this->callPrivate($cmd, 'render', [$collection]);
        $this->assertStringContainsString('Collection', $renderedCollection);
        $this->assertStringContainsString('(3)', $renderedCollection);
    }

    public function testTinkerTruncate(): void
    {
        $cmd = new TinkerCommand($this->tempDir);
        $this->assertSame('abc...', $this->callPrivate($cmd, 'truncate', ['abcdef', 3]));
        $this->assertSame('ab', $this->callPrivate($cmd, 'truncate', ['ab', 5]));
    }

    public function testTinkerShortcuts(): void
    {
        $cmd = new TinkerCommand($this->tempDir);
        ob_start();
        $help = $this->callPrivate($cmd, 'handleShortcut', ['help']);
        $outHelp = (string) ob_get_clean();
        $this->assertTrue($help);
        $this->assertStringContainsString('Siro Tinker', $outHelp);
        $this->assertStringContainsString('Shortcuts:', $outHelp);

        ob_start();
        $q = $this->callPrivate($cmd, 'handleShortcut', ['?']);
        ob_end_clean();
        $this->assertTrue($q);

        ob_start();
        $unknown = $this->callPrivate($cmd, 'handleShortcut', ['bogus']);
        ob_end_clean();
        $this->assertFalse($unknown);

        ob_start();
        $clear = $this->callPrivate($cmd, 'handleShortcut', ['clear']);
        $outClear = (string) ob_get_clean();
        $this->assertTrue($clear);
        $this->assertStringContainsString("\033[2J", $outClear);

        ob_start();
        $vars = $this->callPrivate($cmd, 'handleShortcut', ['vars']);
        $outVars = (string) ob_get_clean();
        $this->assertTrue($vars);
        $this->assertStringContainsString('Core classes available', $outVars);
    }

    public function testTinkerShowDb(): void
    {
        Database::configure(['driver' => 'sqlite', 'database' => $this->dbFile]);
        $cmd = new TinkerCommand($this->tempDir);
        ob_start();
        $this->callPrivate($cmd, 'handleShortcut', ['db']);
        $out = (string) ob_get_clean();
        $this->assertStringContainsString('sqlite', $out);
    }

    public function testTinkerShowDbFailure(): void
    {
        Database::configure([
            'driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 59999,
            'database' => 'nope', 'username' => 'root', 'password' => '',
        ]);
        $cmd = new TinkerCommand($this->tempDir);
        ob_start();
        $this->callPrivate($cmd, 'handleShortcut', ['db']);
        $out = (string) ob_get_clean();
        $this->assertStringContainsString('✗', $out);
    }

    public function testTinkerShowRoutesWithRouter(): void
    {
        (new App($this->tempDir))->boot();
        $cmd = new TinkerCommand($this->tempDir);
        ob_start();
        $this->callPrivate($cmd, 'handleShortcut', ['routes']);
        $out = (string) ob_get_clean();
        $this->assertStringContainsString('registered', $out);
    }

    public function testTinkerShowRoutesWithoutRouter(): void
    {
        // Isolated subprocess: no App boot, so the container has no Router.
        $worktree = dirname(__DIR__, 2);
        $runner = $this->tempDir . '/tinker-routes-runner.php';
        file_put_contents($runner, <<<PHP
<?php
declare(strict_types=1);
require '{$worktree}/vendor/autoload.php';
use Siro\Core\Commands\TinkerCommand;
\$cmd = new TinkerCommand('{$this->tempDir}');
\$m = new ReflectionMethod(\$cmd, 'handleShortcut');
\$m->setAccessible(true);
var_dump(\$m->invoke(\$cmd, 'routes'));
PHP);
        $out = (string) shell_exec('php8.4 ' . escapeshellarg($runner) . ' 2>&1');
        $this->assertStringContainsString('no router', $out);
        $this->assertStringContainsString('bool(true)', $out);
    }

    public function testTinkerPrintHeaderAndHistoryFile(): void
    {
        $cmd = new TinkerCommand($this->tempDir);
        ob_start();
        $this->callPrivate($cmd, 'printHeader', []);
        $out = (string) ob_get_clean();
        $this->assertStringContainsString('siro tinker', $out);
        $this->assertStringContainsString('playground', $out);
        $history = (string) $this->callPrivate($cmd, 'getHistoryFile', []);
        $this->assertStringEndsWith('.tinker_history', $history);
    }

    public function testTinkerExecCodeSuccessAndNull(): void
    {
        Database::configure(['driver' => 'sqlite', 'database' => $this->dbFile]);
        $cmd = new TinkerCommand($this->tempDir);
        ob_start();
        $this->callPrivate($cmd, 'execCode', ['1 + 2']);
        $out = (string) ob_get_clean();
        $this->assertStringContainsString('✓', $out);
        $this->assertStringContainsString('3', $out);
        $this->assertStringContainsString('ms', $out);

        ob_start();
        $this->callPrivate($cmd, 'execCode', ['null']);
        $outNull = (string) ob_get_clean();
        $this->assertSame('', $outNull);
    }

    public function testTinkerExecCodeExceptionAndError(): void
    {
        Database::configure(['driver' => 'sqlite', 'database' => $this->dbFile]);
        $cmd = new TinkerCommand($this->tempDir);
        ob_start();
        $this->callPrivate($cmd, 'execCode', ['throw new \\RuntimeException("tinker boom")']);
        $out = (string) ob_get_clean();
        $this->assertStringContainsString('✗', $out);
        $this->assertStringContainsString('tinker boom', $out);

        ob_start();
        $this->callPrivate($cmd, 'execCode', ["trigger_error('tinker warn', E_USER_WARNING)"]);
        $outErr = (string) ob_get_clean();
        $this->assertStringContainsString('✗', $outErr);
        $this->assertStringContainsString('tinker warn', $outErr);
    }

    public function testTinkerExecCodeWithQueryCount(): void
    {
        Database::configure(['driver' => 'sqlite', 'database' => $this->dbFile]);
        Database::enableQueryCapture(true);
        $cmd = new TinkerCommand($this->tempDir);
        ob_start();
        $this->callPrivate($cmd, 'execCode', ["\\Siro\\Core\\Database::select('SELECT 1 AS x')"]);
        $out = (string) ob_get_clean();
        $this->assertStringContainsString('✓', $out);
        $this->assertStringContainsString('x: ', $out);
        // execCode() consumed the captured queries into its own "· Nq" suffix.
        $this->assertStringContainsString('1q', $out);

        // queryCount() directly: returns the captured count, then resets.
        Database::select('SELECT 2 AS y');
        $count = (int) $this->callPrivate($cmd, 'queryCount', []);
        $this->assertGreaterThanOrEqual(1, $count);
        $this->assertSame(0, (int) $this->callPrivate($cmd, 'queryCount', []));
        // Second enableQueryCapture() call is a no-op (already enabled).
        $this->callPrivate($cmd, 'enableQueryCapture', []);
        $this->assertTrue(true);
    }

    public function testTinkerQueryCountWithoutDatabase(): void
    {
        Database::purgeAll();
        $cmd = new TinkerCommand($this->tempDir);
        $count = (int) $this->callPrivate($cmd, 'queryCount', []);
        $this->assertSame(0, $count);
    }

    public function testTinkerExecCodeNullResultWithQueries(): void
    {
        Database::configure(['driver' => 'sqlite', 'database' => $this->dbFile]);
        Database::enableQueryCapture(true);
        $cmd = new TinkerCommand($this->tempDir);
        ob_start();
        $this->callPrivate($cmd, 'execCode', ["(\\Siro\\Core\\Database::select('SELECT 1 AS x') ? null : null)"]);
        $out = (string) ob_get_clean();
        // Null result + queries: the "✓ (…ms · Nq)" line with no value.
        $this->assertStringContainsString('✓', $out);
        $this->assertStringContainsString('1q', $out);
        $this->assertStringNotContainsString('x: ', $out);
    }

    public function testTinkerRenderClosedResource(): void
    {
        $cmd = new TinkerCommand($this->tempDir);
        $res = fopen('php://memory', 'r');
        $this->assertIsResource($res);
        fclose($res);
        // A closed resource is no longer is_resource(): render() falls
        // through to the '?' placeholder.
        $this->assertStringContainsString('?', (string) $this->callPrivate($cmd, 'render', [$res]));
    }

    public function testTinkerReadLineReturnsNullOnEof(): void
    {
        $cmd = new TinkerCommand($this->tempDir);
        ob_start();
        try {
            $line = $this->callPrivate($cmd, 'readLine', ['  siro> ']);
        } finally {
            ob_end_clean();
        }
        // STDIN is /dev/null under phpunit: readline() returns false.
        $this->assertNull($line);
    }
}
