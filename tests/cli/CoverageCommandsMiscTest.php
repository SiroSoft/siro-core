<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Cli;

use PDO;
use PHPUnit\Framework\TestCase;
use Siro\Core\Commands\DatabaseCommand;
use Siro\Core\Commands\EnvCheckCommand;
use Siro\Core\Commands\FrankenphpServeCommand;
use Siro\Core\Commands\MakeOAuthClientCommand;
use Siro\Core\Commands\MakeOAuthKeysCommand;
use Siro\Core\Commands\MakeWebhookCommand;
use Siro\Core\Commands\NewProjectCommand;
use Siro\Core\Commands\RuntimeCommand;
use Siro\Core\Commands\ServeCommand;
use Siro\Core\Database;
use Siro\Core\Env;

/**
 * Coverage lane A: EnvCheck / FrankenphpServe / Runtime / Serve /
 * Database / MakeWebhook / MakeOAuthClient / MakeOAuthKeys / NewProject.
 */
final class CoverageCommandsMiscTest extends TestCase
{
    private string $tempDir = '';
    private string $dbFile = '';

    protected function setUp(): void
    {
        Env::reset();
        Database::purgeAll();
        $this->tempDir = sys_get_temp_dir() . '/siro_cov_a_misc_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir . '/config', 0777, true);
        $this->dbFile = $this->tempDir . '/app.sqlite';
        file_put_contents(
            $this->tempDir . '/config/database.php',
            "<?php return ['driver' => 'sqlite', 'database' => '" . $this->dbFile . "'];"
        );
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

    private function writeEnv(string $content): void
    {
        file_put_contents($this->tempDir . '/.env', $content);
    }

    private function validEnv(string $extra = ''): string
    {
        return "APP_NAME=CovApp\nAPP_ENV=local\nAPP_DEBUG=false\n"
            . "JWT_SECRET=0123456789abcdef0123456789abcdef\nDB_CONNECTION=sqlite\n" . $extra;
    }

    // ── EnvCheckCommand ──────────────────────────────────────────────

    public function testEnvCheckValid(): void
    {
        $this->writeEnv($this->validEnv());
        [$code, $out] = $this->runCmd(new EnvCheckCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('[OK]   .env file exists', $out);
        $this->assertStringContainsString('[OK]   APP_NAME = CovApp', $out);
        $this->assertStringContainsString('[OK]   pdo_sqlite', $out);
        $this->assertStringContainsString('Results: ', $out);
        $this->assertStringContainsString('0 failed', $out);
        $this->assertDirectoryExists($this->tempDir . '/storage/cache');
        $this->assertDirectoryExists($this->tempDir . '/storage/logs');
    }

    public function testEnvCheckMissingEnvFile(): void
    {
        [$code, $out] = $this->runCmd(new EnvCheckCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('[FAIL] .env file not found', $out);
    }

    public function testEnvCheckMissingRequiredKey(): void
    {
        // APP_NAME comes from the framework's bundled .env.siro fallback
        // and JWT_SECRET from the phpunit bootstrap's real env, so both
        // must be removed for the "not set" branch: unset the real-env
        // JWT_SECRET and omit it from .env (it has no .env.siro fallback).
        putenv('JWT_SECRET');
        unset($_ENV['JWT_SECRET']);
        try {
            $this->writeEnv("APP_NAME=CovApp\nAPP_ENV=local\nAPP_DEBUG=false\nDB_CONNECTION=sqlite\n");
            [$code, $out] = $this->runCmd(new EnvCheckCommand($this->tempDir), []);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('[FAIL] JWT_SECRET is not set', $out);
        } finally {
            putenv('JWT_SECRET=placeholder_jwt_secret_for_tests_only_0000');
            $_ENV['JWT_SECRET'] = 'placeholder_jwt_secret_for_tests_only_0000';
        }
    }

    public function testEnvCheckWeakJwtSecret(): void
    {
        $this->writeEnv("APP_NAME=CovApp\nAPP_ENV=local\nAPP_DEBUG=false\nJWT_SECRET=short\nDB_CONNECTION=sqlite\n");
        [$code, $out] = $this->runCmd(new EnvCheckCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('is too weak (min 32 chars, currently 5)', $out);
    }

    public function testEnvCheckPlaceholderJwtSecret(): void
    {
        $this->writeEnv("APP_NAME=CovApp\nAPP_ENV=local\nAPP_DEBUG=false\n"
            . "JWT_SECRET=change_this_secret_please_1234567890\nDB_CONNECTION=sqlite\n");
        [$code, $out] = $this->runCmd(new EnvCheckCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('looks like a placeholder', $out);
    }

    public function testEnvCheckProductionDebugTrue(): void
    {
        // APP_ENV must come from the real process env: .env values never
        // override keys already present in the environment (see Migrate tests).
        putenv('APP_ENV=production');
        $_ENV['APP_ENV'] = 'production';
        try {
            $this->writeEnv("APP_NAME=CovApp\nAPP_ENV=production\nAPP_DEBUG=true\n"
                . "JWT_SECRET=0123456789abcdef0123456789abcdef\nDB_CONNECTION=sqlite\n");
            [$code, $out] = $this->runCmd(new EnvCheckCommand($this->tempDir), []);
            $this->assertSame(1, $code);
            $this->assertStringContainsString('APP_DEBUG must be false in production', $out);
        } finally {
            putenv('APP_ENV=testing');
            $_ENV['APP_ENV'] = 'testing';
        }
    }

    public function testEnvCheckMysqlUnreachableWarns(): void
    {
        $this->writeEnv("APP_NAME=CovApp\nAPP_ENV=local\nAPP_DEBUG=false\n"
            . "JWT_SECRET=0123456789abcdef0123456789abcdef\nDB_CONNECTION=mysql\n");
        Database::purgeAll();
        [$code, $out] = $this->runCmd(new EnvCheckCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Database:', $out);
        $this->assertStringContainsString('Could not connect to MySQL', $out);
        $this->assertStringContainsString('1 warnings', $out);
    }

    public function testEnvCheckSkipsCommentsAndBareLines(): void
    {
        $this->writeEnv("# a comment\n\nBARELINE\n" . $this->validEnv());
        [$code, $out] = $this->runCmd(new EnvCheckCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('[OK]   APP_NAME = CovApp', $out);
    }

    public function testEnvCheckMasksSecretAndStripsInlineComments(): void
    {
        $secret = str_repeat('c3', 32);
        $this->writeEnv(
            "APP_NAME=\"Cov App\"   # application name\n"
            . "APP_ENV=local   # environment\n"
            . "APP_DEBUG=false   # debug\n"
            . "JWT_SECRET=" . $secret . "   # signing secret\n"
            . "DB_CONNECTION=sqlite   # engine\n"
        );
        [$code, $out] = $this->runCmd(new EnvCheckCommand($this->tempDir), []);
        $this->assertSame(0, $code, $out);
        $this->assertStringNotContainsString($secret, $out, 'env:check must never print the secret');
        $this->assertStringContainsString('[OK]   JWT_SECRET = ******** (set, 64 chars)', $out);
        $this->assertStringContainsString('[OK]   DB_CONNECTION = sqlite', $out);
        $this->assertStringNotContainsString('# engine', $out);
    }

    // ── FrankenphpServeCommand ───────────────────────────────────────

    public function testFrankenphpInvalidPorts(): void
    {
        [$code, $out] = $this->runCmd(new FrankenphpServeCommand($this->tempDir), ['--port=abc']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Invalid port.', $out);
        [$code2] = $this->runCmd(new FrankenphpServeCommand($this->tempDir), ['--port=0']);
        $this->assertSame(1, $code2);
        [$code3] = $this->runCmd(new FrankenphpServeCommand($this->tempDir), ['--port=70000']);
        $this->assertSame(1, $code3);
    }

    public function testFrankenphpInvalidDockerPort(): void
    {
        [$code, $out] = $this->runCmd(
            new FrankenphpServeCommand($this->tempDir),
            ['--docker', '--docker-port=abc']
        );
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Invalid docker port.', $out);
    }

    public function testFrankenphpBinaryNotFound(): void
    {
        // No frankenphp binary on this machine (verified: `which` empty).
        [$code, $out] = $this->runCmd(new FrankenphpServeCommand($this->tempDir), ['--port=8080']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('FrankenPHP binary not found.', $out);
        $this->assertStringContainsString('php siro serve (uses php -S)', $out);
    }

    public function testFrankenphpDockerWithoutDockerBinary(): void
    {
        // No docker binary on this machine: the build command fails fast.
        [$code, $out] = $this->runCmd(new FrankenphpServeCommand($this->tempDir), ['--docker']);
        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('Starting FrankenPHP via Docker...', $out);
        $this->assertStringContainsString('Building image...', $out);
    }

    // ── RuntimeCommand ───────────────────────────────────────────────

    public function testRuntimeListEmpty(): void
    {
        // ~/.siro/runtime does not exist on this machine.
        [$code, $out] = $this->runCmd(new RuntimeCommand($this->tempDir), ['list']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('No Siro Runtimes installed.', $out);
        $this->assertStringContainsString('siro runtime:install 8.2', $out);
    }

    public function testRuntimeListDefaultAction(): void
    {
        [$code, $out] = $this->runCmd(new RuntimeCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('No Siro Runtimes installed.', $out);
    }

    public function testRuntimeCurrentAndPathWithNoActive(): void
    {
        [$code, $out] = $this->runCmd(new RuntimeCommand($this->tempDir), ['current']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('No active Siro Runtime.', $out);
        [$code2, $out2] = $this->runCmd(new RuntimeCommand($this->tempDir), ['path']);
        $this->assertSame(0, $code2);
        $this->assertStringContainsString(PHP_BINARY, trim($out2));
    }

    public function testRuntimeUsageErrors(): void
    {
        [$code, $out] = $this->runCmd(new RuntimeCommand($this->tempDir), ['install']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Usage: siro runtime:install <version>', $out);
        [$code2, $out2] = $this->runCmd(new RuntimeCommand($this->tempDir), ['switch']);
        $this->assertSame(1, $code2);
        $this->assertStringContainsString('Usage: siro runtime:switch <version>', $out2);
        [$code3, $out3] = $this->runCmd(new RuntimeCommand($this->tempDir), ['remove']);
        $this->assertSame(1, $code3);
        $this->assertStringContainsString('Usage: siro runtime:remove <version>', $out3);
    }

    public function testRuntimeSwitchAndRemoveNotInstalled(): void
    {
        [$code, $out] = $this->runCmd(new RuntimeCommand($this->tempDir), ['switch', '9.9']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('not installed', $out);
        [$code2, $out2] = $this->runCmd(new RuntimeCommand($this->tempDir), ['remove', '9.9']);
        $this->assertSame(1, $code2);
        $this->assertStringContainsString('not installed', $out2);
    }

    public function testRuntimeHelp(): void
    {
        [$code, $out] = $this->runCmd(new RuntimeCommand($this->tempDir), ['bogus']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Siro Runtime Manager', $out);
        $this->assertStringContainsString('runtime:list', $out);
    }

    // ── ServeCommand ─────────────────────────────────────────────────

    public function testServeInvalidHostAndPorts(): void
    {
        [$code, $out] = $this->runCmd(new ServeCommand($this->tempDir), ['--host=bad host!']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Invalid host.', $out);
        [$code2] = $this->runCmd(new ServeCommand($this->tempDir), ['--port=abc']);
        $this->assertSame(1, $code2);
        [$code3] = $this->runCmd(new ServeCommand($this->tempDir), ['--port=0']);
        $this->assertSame(1, $code3);
        [$code4] = $this->runCmd(new ServeCommand($this->tempDir), ['--port=70000']);
        $this->assertSame(1, $code4);
    }

    public function testServeMissingPublicDir(): void
    {
        [$code, $out] = $this->runCmd(new ServeCommand($this->tempDir), ['myhost', '9090']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('public directory not found', $out);
    }

    public function testServeMissingRouterScript(): void
    {
        mkdir($this->tempDir . '/public', 0777, true);
        [$code, $out] = $this->runCmd(new ServeCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Router script not found', $out);
    }

    public function testServeActuallyServesRequests(): void
    {
        mkdir($this->tempDir . '/public', 0777, true);
        file_put_contents($this->tempDir . '/public/router.php', "<?php echo 'cov-serve-ok';\n");
        $port = $this->freePort();
        $worktree = dirname(__DIR__, 2);
        $runner = $this->tempDir . '/serve-runner.php';
        file_put_contents($runner, <<<PHP
<?php
declare(strict_types=1);
require '{$worktree}/vendor/autoload.php';
exit((new \Siro\Core\Commands\ServeCommand(\$argv[1]))->run(['--port=' . \$argv[2]]));
PHP);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        // setsid: the runner + its php -S child share a process group, so
        // one SIGTERM to the group kills both (no orphaned server).
        $proc = proc_open(
            ['setsid', 'php8.4', $runner, $this->tempDir, (string) $port],
            $descriptors,
            $pipes
        );
        $this->assertIsResource($proc);
        fclose($pipes[0]);
        $status = proc_get_status($proc);
        $pgid = (int) $status['pid'];
        try {
            $body = null;
            $deadline = microtime(true) + 10.0;
            while (microtime(true) < $deadline) {
                $ctx = stream_context_create(['http' => ['timeout' => 1]]);
                $body = @file_get_contents('http://127.0.0.1:' . $port . '/', false, $ctx);
                if ($body === 'cov-serve-ok') {
                    break;
                }
                usleep(200000);
            }
            $this->assertSame('cov-serve-ok', $body, 'dev server did not answer on port ' . $port);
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
        }
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        $this->assertStringContainsString('Siro dev server at http://127.0.0.1:' . $port, $out);
        // Port must be free again after the group kill.
        $this->assertFalse($this->portStillOpen($port), 'dev server port still bound after kill');
    }

    private function portStillOpen(int $port): bool
    {
        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.5);
        if ($conn === false) {
            return false;
        }
        fclose($conn);
        return true;
    }

    private function freePort(): int
    {
        for ($i = 0; $i < 20; $i++) {
            $port = random_int(20000, 39999);
            if (!$this->portStillOpen($port)) {
                return $port;
            }
        }
        $this->fail('could not find a free port for the serve test');
    }

    // ── DatabaseCommand ──────────────────────────────────────────────

    public function testDatabaseHelp(): void
    {
        [$code, $out] = $this->runCmd(new DatabaseCommand($this->tempDir), ['bogus']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Database Manager', $out);
        $this->assertStringContainsString('db:init --mysql', $out);
    }

    public function testDatabaseInitSqliteWithoutEnv(): void
    {
        [$code, $out] = $this->runCmd(new DatabaseCommand($this->tempDir), ['init']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('No .env file found', $out);
    }

    public function testDatabaseInitSqliteRewritesEnv(): void
    {
        $this->writeEnv("APP_ENV=local\nDB_CONNECTION=mysql\nDB_HOST=127.0.0.1\nDB_PORT=3306\n"
            . "DB_DATABASE=siro_dev\n");
        [$code, $out] = $this->runCmd(new DatabaseCommand($this->tempDir), ['init']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('SQLite configured', $out);
        $env = (string) file_get_contents($this->tempDir . '/.env');
        $this->assertStringContainsString('DB_CONNECTION=sqlite', $env);
        $this->assertStringContainsString('DB_DATABASE=storage/app/database.sqlite', $env);
        $this->assertFileExists($this->tempDir . '/storage/app/database.sqlite');
    }

    public function testDatabaseInitSqliteAppendsWhenKeysAbsent(): void
    {
        $this->writeEnv("APP_ENV=local\n");
        [$code] = $this->runCmd(new DatabaseCommand($this->tempDir), ['init']);
        $this->assertSame(0, $code);
        $env = (string) file_get_contents($this->tempDir . '/.env');
        $this->assertStringContainsString('DB_CONNECTION=sqlite', $env);
        $this->assertStringContainsString('DB_DATABASE=storage/app/database.sqlite', $env);
    }

    public function testDatabaseInitMysqlDetectsRunningMysql(): void
    {
        // MySQL 8.0.46 is running on 3306, so installMariaDB() short-circuits.
        // The command only rewrites DB_* lines that already exist in .env.
        $this->writeEnv("APP_ENV=local\nDB_CONNECTION=sqlite\nDB_HOST=\nDB_PORT=\n"
            . "DB_DATABASE=storage/app/database.sqlite\n");
        [$code, $out] = $this->runCmd(new DatabaseCommand($this->tempDir), ['init', '--mysql']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Existing MySQL/MariaDB found on port 3306', $out);
        $this->assertStringContainsString('Using system database', $out);
        $env = (string) file_get_contents($this->tempDir . '/.env');
        $this->assertStringContainsString('DB_CONNECTION=mysql', $env);
        $this->assertStringContainsString('DB_PORT=3306', $env);
        $this->assertStringContainsString('DB_DATABASE=siro_dev', $env);
    }

    public function testDatabaseInitMysqlOfficialDetectsRunningMysql(): void
    {
        $this->writeEnv("APP_ENV=local\nDB_CONNECTION=sqlite\n");
        [$code, $out] = $this->runCmd(new DatabaseCommand($this->tempDir), ['init', '--mysql-official']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Existing MySQL found on port 3306', $out);
        $env = (string) file_get_contents($this->tempDir . '/.env');
        $this->assertStringContainsString('DB_CONNECTION=mysql', $env);
    }

    public function testDatabaseInitMysqlWithoutEnvAndWithoutExampleFails(): void
    {
        // No .env and no .env.example: copy() fails, then the read fails.
        [$code, $out] = $this->runCmd(new DatabaseCommand($this->tempDir), ['init', '--mysql']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Failed to read .env', $out);
    }

    public function testDatabaseInitMysqlCreatesEnvFromExample(): void
    {
        file_put_contents($this->tempDir . '/.env.example', "APP_ENV=local\nDB_CONNECTION=sqlite\n");
        [$code, $out] = $this->runCmd(new DatabaseCommand($this->tempDir), ['init', '--mysql']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('No .env file found. Creating one...', $out);
        $this->assertFileExists($this->tempDir . '/.env');
        $env = (string) file_get_contents($this->tempDir . '/.env');
        $this->assertStringContainsString('DB_CONNECTION=mysql', $env);
    }

    public function testDatabaseStartStopStatusRemove(): void
    {
        // No portable MariaDB runtime installed (~/.siro has none).
        [$code, $out] = $this->runCmd(new DatabaseCommand($this->tempDir), ['start']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('MariaDB not installed', $out);

        [$code2, $out2] = $this->runCmd(new DatabaseCommand($this->tempDir), ['stop']);
        $this->assertSame(1, $code2);
        $this->assertStringContainsString('MariaDB not running', $out2);

        $this->writeEnv("APP_ENV=local\nDB_CONNECTION=sqlite\n");
        [$code3, $out3] = $this->runCmd(new DatabaseCommand($this->tempDir), ['status']);
        $this->assertSame(0, $code3);
        $this->assertStringContainsString('MariaDB not installed.', $out3);
        $this->assertStringContainsString('Run: siro db:init --mysql', $out3);
        $this->assertStringContainsString('Active driver: sqlite', $out3);

        [$code4, $out4] = $this->runCmd(new DatabaseCommand($this->tempDir), ['remove']);
        $this->assertSame(0, $code4);
        $this->assertStringContainsString('MariaDB removed', $out4);
    }

    // ── MakeWebhookCommand ───────────────────────────────────────────

    public function testMakeWebhookGeneratesListener(): void
    {
        [$code, $out] = $this->runCmd(new MakeWebhookCommand($this->tempDir), ['OrderCreated']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Generated: app/Webhooks/OrderCreatedWebhook.php', $out);
        $path = $this->tempDir . '/app/Webhooks/OrderCreatedWebhook.php';
        $this->assertFileExists($path);
        $content = (string) file_get_contents($path);
        $this->assertStringContainsString('final class OrderCreatedWebhook', $content);
        $this->assertStringContainsString('function handle(string $event, array $payload = []): void', $content);
        $this->assertStringContainsString('namespace App\\Webhooks;', $content);
        $lint = shell_exec('php8.4 -l ' . escapeshellarg($path) . ' 2>&1');
        $this->assertIsString($lint);
        $this->assertStringContainsString('No syntax errors detected', $lint);
    }

    public function testMakeWebhookDashedNameAndExistingSuffix(): void
    {
        [$code] = $this->runCmd(new MakeWebhookCommand($this->tempDir), ['order-created']);
        $this->assertSame(0, $code);
        $this->assertFileExists($this->tempDir . '/app/Webhooks/OrderCreatedWebhook.php');

        [$code2] = $this->runCmd(new MakeWebhookCommand($this->tempDir), ['PaymentWebhook']);
        $this->assertSame(0, $code2);
        $this->assertFileExists($this->tempDir . '/app/Webhooks/PaymentWebhook.php');
        $this->assertFileDoesNotExist($this->tempDir . '/app/Webhooks/PaymentWebhookWebhook.php');
    }

    public function testMakeWebhookAlreadyExists(): void
    {
        $this->assertSame(0, $this->runCmd(new MakeWebhookCommand($this->tempDir), ['OrderCreated'])[0]);
        [$code, $out] = $this->runCmd(new MakeWebhookCommand($this->tempDir), ['OrderCreated']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Already exists: app/Webhooks/OrderCreatedWebhook.php', $out);
    }

    public function testMakeWebhookInvalidNames(): void
    {
        [$code, $out] = $this->runCmd(new MakeWebhookCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Webhook name is required', $out);

        [$code2, $out2] = $this->runCmd(new MakeWebhookCommand($this->tempDir), ['../Evil']);
        $this->assertSame(1, $code2);
        $this->assertStringContainsString('must not contain path separators', $out2);

        [$code3, $out3] = $this->runCmd(new MakeWebhookCommand($this->tempDir), ['123abc']);
        $this->assertSame(1, $code3);
        $this->assertStringContainsString('must start with a letter or underscore', $out3);
        $this->assertFileDoesNotExist($this->tempDir . '/app/Webhooks/123abcWebhook.php');
    }

    public function testMakeWebhookReservedWordRejectedByValidator(): void
    {
        // The 'Webhook' suffix is always appended, so a raw name can never
        // reach requireValidClassName() as a bare reserved word through
        // run() — exercise the shared validator directly instead.
        $cmd = new MakeWebhookCommand($this->tempDir);
        $m = new \ReflectionMethod($cmd, 'requireValidClassName');
        $m->setAccessible(true);
        ob_start();
        $ok = $m->invoke($cmd, 'Class', 'Webhook', 'php siro make:webhook OrderCreated');
        $out = (string) ob_get_clean();
        $this->assertFalse($ok);
        $this->assertStringContainsString('reserved PHP word', $out);
        ob_start();
        $ok2 = $m->invoke($cmd, 'OrderCreatedWebhook', 'Webhook', 'php siro make:webhook OrderCreated');
        ob_end_clean();
        $this->assertTrue($ok2);
    }

    // ── MakeOAuthClientCommand ───────────────────────────────────────

    public function testMakeOAuthClientUsageError(): void
    {
        [$code, $out] = $this->runCmd(new MakeOAuthClientCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Usage: php siro make:oauth-client', $out);
    }

    public function testMakeOAuthClientDatabaseNotConfigured(): void
    {
        file_put_contents(
            $this->tempDir . '/config/database.php',
            "<?php return ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 59999,"
            . " 'database' => 'nope', 'username' => 'root', 'password' => ''];"
        );
        [$code, $out] = $this->runCmd(new MakeOAuthClientCommand($this->tempDir), ['Partner A']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Database not configured', $out);
    }

    public function testMakeOAuthClientConfidential(): void
    {
        [$code, $out] = $this->runCmd(new MakeOAuthClientCommand($this->tempDir), [
            'Partner A',
            '--redirect-uri=https://partner.example/callback',
            '--grants=authorization_code,refresh_token',
            '--scopes=read,write',
        ]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('OAuth2 client created.', $out);
        $this->assertStringContainsString('Client ID:     oauth_', $out);
        $this->assertStringContainsString('Client secret: ', $out);
        $this->assertStringContainsString('Store the secret now', $out);
        $this->assertStringContainsString('Grants:        authorization_code,refresh_token', $out);
        $this->assertStringContainsString('Scopes:        read,write', $out);
        $pdo = new PDO('sqlite:' . $this->dbFile);
        $row = $pdo->query("SELECT name, grants, scopes, is_confidential FROM oauth_clients")
            ->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame('Partner A', $row['name']);
        $this->assertSame('["authorization_code","refresh_token"]', $row['grants']);
        $this->assertSame('read,write', $row['scopes']);
        $this->assertSame(1, (int) $row['is_confidential']);
    }

    public function testMakeOAuthClientPublic(): void
    {
        [$code, $out] = $this->runCmd(new MakeOAuthClientCommand($this->tempDir), [
            'Mobile App', '--public', '--redirect-uri=myapp://callback',
        ]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Public client (no secret — use PKCE).', $out);
        $this->assertStringContainsString('Scopes:        (all configured scopes)', $out);
        $pdo = new PDO('sqlite:' . $this->dbFile);
        $row = $pdo->query('SELECT is_confidential, secret_hash FROM oauth_clients')->fetch(PDO::FETCH_ASSOC);
        $this->assertIsArray($row);
        $this->assertSame(0, (int) $row['is_confidential']);
        $this->assertSame('', $row['secret_hash']);
    }

    public function testMakeOAuthClientClientCredentialsWithoutRedirect(): void
    {
        [$code, $out] = $this->runCmd(new MakeOAuthClientCommand($this->tempDir), [
            'Backend Service', '--grants=client_credentials',
        ]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('OAuth2 client created.', $out);
    }

    public function testMakeOAuthClientAuthCodeWithoutRedirectFails(): void
    {
        [$code, $out] = $this->runCmd(new MakeOAuthClientCommand($this->tempDir), ['Partner B']);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Failed to create OAuth2 client', $out);
        $this->assertStringContainsString('at least one redirect URI', $out);
    }

    public function testMakeOAuthClientHelp(): void
    {
        $cmd = new MakeOAuthClientCommand($this->tempDir);
        ob_start();
        $cmd->help();
        $out = (string) ob_get_clean();
        $this->assertStringContainsString('Usage: php siro make:oauth-client', $out);
    }

    // ── MakeOAuthKeysCommand ─────────────────────────────────────────

    public function testMakeOAuthKeysGeneratesPairAndEnv(): void
    {
        $this->writeEnv("APP_ENV=local\n");
        [$code, $out] = $this->runCmd(new MakeOAuthKeysCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('OAuth2 keys generated.', $out);
        $priv = $this->tempDir . '/storage/oauth-private.key';
        $pub = $this->tempDir . '/storage/oauth-public.key';
        $this->assertFileExists($priv);
        $this->assertFileExists($pub);
        $this->assertSame('600', substr(sprintf('%o', fileperms($priv)), -3));
        $privKey = openssl_pkey_get_private((string) file_get_contents($priv));
        $this->assertNotFalse($privKey);
        $details = openssl_pkey_get_details($privKey);
        $this->assertIsArray($details);
        $this->assertSame(2048, $details['bits']);
        $pubKey = openssl_pkey_get_public((string) file_get_contents($pub));
        $this->assertNotFalse($pubKey);
        $pubDetails = openssl_pkey_get_details($pubKey);
        $this->assertIsArray($pubDetails);
        $this->assertSame(2048, $pubDetails['bits']);
        $env = (string) file_get_contents($this->tempDir . '/.env');
        $this->assertStringContainsString('OAUTH_PRIVATE_KEY_PATH=storage/oauth-private.key', $env);
        $this->assertStringContainsString('OAUTH_PUBLIC_KEY_PATH=storage/oauth-public.key', $env);
        $this->assertMatchesRegularExpression('/^OAUTH_ENCRYPTION_KEY=\S+$/m', $env);
    }

    public function testMakeOAuthKeysRefusesOverwriteWithoutForce(): void
    {
        $this->assertSame(0, $this->runCmd(new MakeOAuthKeysCommand($this->tempDir), [])[0]);
        [$code, $out] = $this->runCmd(new MakeOAuthKeysCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('OAuth keys already exist', $out);
        $this->assertStringContainsString('--force', $out);
    }

    public function testMakeOAuthKeysForceRotates(): void
    {
        $this->assertSame(0, $this->runCmd(new MakeOAuthKeysCommand($this->tempDir), [])[0]);
        $before = (string) file_get_contents($this->tempDir . '/storage/oauth-private.key');
        [$code, $out] = $this->runCmd(new MakeOAuthKeysCommand($this->tempDir), ['--force']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('OAuth2 keys generated.', $out);
        $after = (string) file_get_contents($this->tempDir . '/storage/oauth-private.key');
        $this->assertNotSame($before, $after);
    }

    public function testMakeOAuthKeysCreatesEnvFromExample(): void
    {
        file_put_contents($this->tempDir . '/.env.example', "APP_ENV=local\n");
        [$code] = $this->runCmd(new MakeOAuthKeysCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $env = (string) file_get_contents($this->tempDir . '/.env');
        $this->assertStringContainsString('APP_ENV=local', $env);
        $this->assertStringContainsString('OAUTH_PRIVATE_KEY_PATH=', $env);
    }

    public function testMakeOAuthKeysCreatesEmptyEnvWhenNoneExists(): void
    {
        [$code] = $this->runCmd(new MakeOAuthKeysCommand($this->tempDir), []);
        $this->assertSame(0, $code);
        $this->assertFileExists($this->tempDir . '/.env');
        $this->assertStringContainsString(
            'OAUTH_ENCRYPTION_KEY=',
            (string) file_get_contents($this->tempDir . '/.env')
        );
    }

    public function testMakeOAuthKeysStoragePathIsAFile(): void
    {
        // storage/ exists as a plain file: mkdir() fails, so key
        // generation must fail cleanly instead of warning.
        touch($this->tempDir . '/storage');
        // The production code does not suppress mkdir()'s warning when
        // the path already exists as a file; swallow that one expected
        // warning so the suite stays clean.
        set_error_handler(static fn (): bool => true);
        try {
            [$code, $out] = $this->runCmd(new MakeOAuthKeysCommand($this->tempDir), []);
        } finally {
            restore_error_handler();
        }
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Failed to generate OAuth2 keys', $out);
        $this->assertStringContainsString('Cannot create storage directory', $out);
    }

    public function testMakeOAuthKeysWriteFailure(): void
    {
        // The private-key path exists as a directory: writing the key
        // file fails and the command reports it.
        mkdir($this->tempDir . '/storage/oauth-private.key', 0777, true);
        // file_put_contents() warns on a directory target; swallow it.
        set_error_handler(static fn (): bool => true);
        try {
            [$code, $out] = $this->runCmd(new MakeOAuthKeysCommand($this->tempDir), []);
        } finally {
            restore_error_handler();
        }
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Failed to generate OAuth2 keys', $out);
        $this->assertStringContainsString('Failed to write key files', $out);
    }

    public function testMakeOAuthKeysHelp(): void
    {
        $cmd = new MakeOAuthKeysCommand($this->tempDir);
        ob_start();
        $cmd->help();
        $out = (string) ob_get_clean();
        $this->assertStringContainsString('Usage: php siro make:oauth-keys', $out);
    }

    public function testRuntimeWithFakeInstalledRuntimes(): void
    {
        // Hermetic: use a scratch HOME, never the ambient one. An earlier
        // test file (RuntimeManagerTest::tearDown) clears HOME/USERPROFILE
        // without restoring, so in the full suite getenv('HOME') is false
        // while RuntimeManager falls back to sys_get_temp_dir() — the test
        // would create fakes in one place and list them in another.
        $origHome = getenv('HOME');
        $origProfile = getenv('USERPROFILE');
        $home = sys_get_temp_dir() . '/siro_cov_a_rt_' . bin2hex(random_bytes(4));
        $runtimeDir = $home . '/.siro/runtime';
        $binDir = $home . '/.siro/bin';
        putenv('HOME=' . $home);
        putenv('USERPROFILE=' . $home);
        if (is_dir($runtimeDir)) {
            $this->markTestSkipped('~/.siro/runtime already exists; refusing to clobber real runtimes.');
        }
        $binExisted = is_dir($binDir);
        // Fake runtimes: 8.2.31 with a script that reports its version
        // (resolveVersion('8.2') is '8.2.31'), 9.9 as a bare directory
        // (no php binary -> version '?').
        mkdir($runtimeDir . '/8.2.31/bin', 0777, true);
        mkdir($runtimeDir . '/9.9', 0777, true);
        $fakePhp = $runtimeDir . '/8.2.31/bin/php';
        file_put_contents($fakePhp, "#!/bin/sh\necho 8.2.31\n");
        chmod($fakePhp, 0755);
        try {
            [$code, $out] = $this->runCmd(new RuntimeCommand($this->tempDir), ['list']);
            $this->assertSame(0, $code);
            $this->assertStringContainsString('Installed Siro Runtimes:', $out);
            $this->assertStringContainsString('PHP 8.2.31 (v8.2.31)', $out);
            $this->assertStringContainsString('PHP 9.9', $out);
            $this->assertStringContainsString('Active: (none)', $out);

            [$code2, $out2] = $this->runCmd(new RuntimeCommand($this->tempDir), ['install', '8.2']);
            $this->assertSame(0, $code2);
            $this->assertStringContainsString('already installed', $out2);
            $this->assertStringContainsString('Location: ' . $runtimeDir . '/8.2.31', $out2);

            [$code3, $out3] = $this->runCmd(new RuntimeCommand($this->tempDir), ['switch', '8.2']);
            $this->assertSame(0, $code3);
            $this->assertStringContainsString('Switched to Siro Runtime 8.2.31', $out3);

            [$code4, $out4] = $this->runCmd(new RuntimeCommand($this->tempDir), ['current']);
            $this->assertSame(0, $code4);
            $this->assertSame('8.2.31', trim($out4));

            [$code5, $out5] = $this->runCmd(new RuntimeCommand($this->tempDir), ['path']);
            $this->assertSame(0, $code5);
            $this->assertSame($fakePhp, trim($out5));

            [$code6, $out6] = $this->runCmd(new RuntimeCommand($this->tempDir), ['list']);
            $this->assertSame(0, $code6);
            $this->assertStringContainsString('👉 PHP 8.2.31', $out6);
            $this->assertStringContainsString('Active: PHP 8.2.31', $out6);

            [$code7, $out7] = $this->runCmd(new RuntimeCommand($this->tempDir), ['remove', '9.9']);
            $this->assertSame(0, $code7);
            $this->assertStringContainsString('removed', $out7);

            [$code8] = $this->runCmd(new RuntimeCommand($this->tempDir), ['remove', '8.2']);
            $this->assertSame(0, $code8);
            $this->assertFileDoesNotExist($runtimeDir . '/current');
            [$code9, $out9] = $this->runCmd(new RuntimeCommand($this->tempDir), ['current']);
            $this->assertSame(0, $code9);
            $this->assertStringContainsString('No active Siro Runtime.', $out9);
        } finally {
            $this->rrmdir($runtimeDir);
            if (!$binExisted) {
                $this->rrmdir($binDir);
            }
            if ($origHome === false) {
                putenv('HOME');
            } else {
                putenv('HOME=' . $origHome);
            }
            if ($origProfile === false) {
                putenv('USERPROFILE');
            } else {
                putenv('USERPROFILE=' . $origProfile);
            }
            $this->rrmdir($home);
        }
        $this->assertDirectoryDoesNotExist($runtimeDir);
        if (!$binExisted) {
            $this->assertDirectoryDoesNotExist($binDir);
        }
    }

    public function testServePortInUseFailsFast(): void
    {
        mkdir($this->tempDir . '/public', 0777, true);
        file_put_contents($this->tempDir . '/public/router.php', "<?php echo 'cov-serve-ok';\n");
        $port = $this->freePort();
        $holder = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
        $this->assertIsResource($holder);
        try {
            [$code, $out] = $this->runCmd(new ServeCommand($this->tempDir), ['--port=' . (string) $port]);
        } finally {
            fclose($holder);
        }
        // php -S cannot bind the occupied port and exits at once, so the
        // passthru path is exercised in-process instead of blocking.
        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('Siro dev server at http://127.0.0.1:' . $port, $out);
        $this->assertStringContainsString('Failed to listen', $out);
    }

    // ── NewProjectCommand ────────────────────────────────────────────

    public function testNewProjectUsageError(): void
    {
        [$code, $out] = $this->runCmd(new NewProjectCommand($this->tempDir), []);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Usage: php siro new:project', $out);
    }

    public function testNewProjectResolveTarget(): void
    {
        $this->assertSame('/tmp/foo', NewProjectCommand::resolveTarget('/tmp/foo'));
        $this->assertSame('\\server\\share', NewProjectCommand::resolveTarget('\\server\\share'));
        $this->assertSame('C:\\work\\app', NewProjectCommand::resolveTarget('C:\\work\\app'));
        $cwd = (string) getcwd();
        $this->assertSame($cwd . DIRECTORY_SEPARATOR . 'myapp', NewProjectCommand::resolveTarget('myapp'));
        $this->assertSame(
            $cwd . DIRECTORY_SEPARATOR . 'a' . DIRECTORY_SEPARATOR . 'b',
            NewProjectCommand::resolveTarget('a/b')
        );
    }

    public function testNewProjectExistingDirectoryRefused(): void
    {
        $existing = $this->tempDir . '/already-here';
        mkdir($existing, 0777, true);
        [$code, $out] = $this->runCmd(new NewProjectCommand($this->tempDir), [$existing]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Directory already exists:', $out);
    }
}
