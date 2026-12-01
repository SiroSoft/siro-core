<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Cli;

use PHPUnit\Framework\TestCase;
use Siro\Core\Console;
use Siro\Core\Env;
use Siro\Core\Logger;

/**
 * Post-v1.6.1 CLI lane regression tests (F4/M23, F5–F13, M22, R1C-N7,
 * L15–L17, G4, R1A-note-2).
 *
 * Every test drives the real `Console` runner against a scratch app in
 * the system temp dir (the CLI-full-test pattern: `new Console($scratch)`,
 * stdin /dev/null), so each test FAILS on base `af26606f` and PASSES
 * after the fix.
 */
final class Post161CliTest extends TestCase
{
    private string $tmp = '';
    private string $origCwd = '';
    /** @var array<string, string|false> */
    private array $origEnv = [];

    private const STRONG_SECRET = 'post161-strong-jwt-secret-that-is-long-enough-0123456789abcdef';

    protected function setUp(): void
    {
        $this->origCwd = (string) getcwd();
        $this->tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-post161-' . bin2hex(random_bytes(4));
        mkdir($this->tmp, 0777, true);
        foreach (['APP_ENV', 'APP_DEBUG', 'SIRO_BASE_PATH', 'POST161_PHPUNIT_MARKER'] as $key) {
            $this->origEnv[$key] = getenv($key);
        }
        putenv('APP_ENV=local');
        putenv('APP_DEBUG=false');
        Env::reset();
    }

    protected function tearDown(): void
    {
        if (is_dir($this->tmp)) {
            $this->rrmdir($this->tmp);
        }
        foreach ($this->origEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
        Env::reset();
        Logger::reset();
        if ($this->origCwd !== '' && is_dir($this->origCwd)) {
            chdir($this->origCwd);
        }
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
            ) as $f
        ) {
            $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
        }
        rmdir($dir);
    }

    /**
     * Build a minimal scratch app.
     *
     * @param array<string, string> $env extra .env lines (key => value)
     */
    private function makeApp(array $env = [], bool $withRoutes = true, bool $withPublic = true): void
    {
        $lines = [
            'APP_ENV=local',
            'APP_DEBUG=false',
            'JWT_SECRET=' . self::STRONG_SECRET,
            'DB_CONNECTION=sqlite',
        ];
        foreach ($env as $key => $value) {
            $lines[] = $key . '=' . $value;
        }
        file_put_contents($this->tmp . '/.env', implode("\n", $lines) . "\n");
        mkdir($this->tmp . '/config', 0777, true);
        file_put_contents(
            $this->tmp . '/config/database.php',
            '<?php return ["driver" => "sqlite", "database" => ":memory:"];'
        );
        mkdir($this->tmp . '/storage/logs/traces', 0777, true);
        mkdir($this->tmp . '/storage/framework', 0777, true);
        if ($withRoutes) {
            mkdir($this->tmp . '/routes', 0777, true);
            file_put_contents(
                $this->tmp . '/routes/api.php',
                "<?php\n\ndeclare(strict_types=1);\n\n"
                . "\$router->get('/health', function () {\n    return ['ok' => true];\n});\n"
            );
        }
        if ($withPublic) {
            mkdir($this->tmp . '/public', 0777, true);
            file_put_contents($this->tmp . '/public/router.php', "<?php http_response_code(200); echo 'ok';\n");
        }
    }

    /** @param array<int, string> $argv @return array{0:int, 1:string} */
    private function runConsole(array $argv): array
    {
        Env::reset();
        ob_start();
        try {
            $code = (new Console($this->tmp))->run($argv);
        } finally {
            $output = (string) ob_get_clean();
        }
        return [$code, $output];
    }

    /** @param array<string, mixed> $overrides */
    private function writeTrace(string $id, array $overrides = []): void
    {
        $data = array_merge([
            'trace_id' => $id,
            'timestamp' => '2026-11-30 10:00:00',
            'method' => 'GET',
            'path' => '/api/users',
            'status' => 200,
            'time_ms' => 15.2,
            'host' => 'localhost:8080',
            'request_body' => '',
        ], $overrides);
        file_put_contents(
            $this->tmp . '/storage/logs/traces/' . $id . '.json',
            (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    // ── F4/M23: top-level CLI exception handler + lazy JWT validation ──

    public function testF4TopLevelHandlerCatchesCommandThrowable(): void
    {
        $this->makeApp();
        // A routes file that throws: on base this escapes Console::run()
        // as an uncaught fatal (exit 255 with stack trace); after the
        // fix it is a clean `Error:` line with exit 1.
        file_put_contents(
            $this->tmp . '/routes/api.php',
            "<?php\n\ndeclare(strict_types=1);\n\nthrow new \\RuntimeException('boom-post161-marker at ' . __FILE__);\n"
        );
        [$code, $output] = $this->runConsole(['siro', 'route:list']);
        $this->assertSame(1, $code, 'uncaught command Throwable must exit 1, got: ' . $output);
        $this->assertStringContainsString('Error: boom-post161-marker', $output);
        $this->assertStringContainsString('routes/api.php', $output, 'path must be shown relative, not absolute');
        $this->assertStringNotContainsString('Fatal error', $output);
        $this->assertStringNotContainsString('Stack trace', $output);
        $this->assertStringNotContainsString($this->tmp, $output, 'no absolute paths in CLI errors');
    }

    public function testM23RouteListWorksWithWeakJwtSecret(): void
    {
        $this->makeApp(['JWT_SECRET' => 'short']);
        [$code, $output] = $this->runConsole(['siro', 'route:list']);
        $this->assertSame(0, $code, 'read-only route:list must not require a strong JWT_SECRET: ' . $output);
        $this->assertStringNotContainsString('JWT_SECRET is missing or too weak', $output);

        // Lazy validation: JWT use itself must still enforce the secret.
        Env::reset();
        putenv('JWT_SECRET=short');
        $_ENV['JWT_SECRET'] = 'short';
        try {
            \Siro\Core\Auth\JWT::encode(['sub' => 1]);
            $this->fail('JWT::encode() with a weak secret must still throw');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('too weak', $e->getMessage());
        } finally {
            unset($_ENV['JWT_SECRET']);
            putenv('JWT_SECRET');
            Env::reset();
        }
    }

    // ── F5: `db` must honour the Console base path, not getcwd() ──

    public function testF5DbUsesBasePathNotCwd(): void
    {
        $this->makeApp(['DB_CONNECTION' => 'mysql']);
        $elsewhere = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro-post161-elsewhere-' . bin2hex(random_bytes(4));
        mkdir($elsewhere, 0777, true);
        try {
            chdir($elsewhere);
            [$code, $output] = $this->runConsole(['siro', 'db']);
        } finally {
            chdir($this->origCwd);
            $this->rrmdir($elsewhere);
        }
        $this->assertSame(0, $code, 'db must configure SQLite from the app base path, not cwd: ' . $output);
        $this->assertStringContainsString('SQLite configured', $output);
        $env = (string) file_get_contents($this->tmp . '/.env');
        $this->assertStringContainsString('DB_CONNECTION=sqlite', $env);
        $this->assertFileExists($this->tmp . '/storage/app/database.sqlite');
    }

    // ── F6: doctor must not FAIL a fresh app over missing log files ──

    public function testF6DoctorWarnsInsteadOfFailingForMissingLogFiles(): void
    {
        $this->makeApp();
        mkdir($this->tmp . '/storage/logs/main', 0777, true);
        file_put_contents($this->tmp . '/storage/logs/.htaccess', "Deny from all\n");
        [$code, $output] = $this->runConsole(['siro', 'doctor']);
        $this->assertSame(0, $code, 'missing error.log/slow.log on a fresh app must not fail doctor: ' . $output);
        $this->assertStringContainsString('error.log', $output);
        $this->assertStringContainsString('Missing', $output);
        $this->assertStringNotContainsString('Some checks failed', $output);
    }

    // ── F7: serve/live must bind 127.0.0.1 by default ──

    /**
     * Start `serve`/`live` in a subprocess, capture the first output
     * lines, then kill the whole process group. Returns the output seen
     * before the kill.
     *
     * @return array{0:int, 1:string} exit code + captured output
     */
    private function runServerCommand(string $command, int $port): array
    {
        $runner = $this->tmp . '/run-server.php';
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        file_put_contents(
            $runner,
            '<?php' . "\n"
            . 'declare(strict_types=1);' . "\n"
            . 'require ' . var_export($autoload, true) . ";\n"
            . '$c = new \\Siro\\Core\\Console(__DIR__);' . "\n"
            . 'exit($c->run($argv));' . "\n"
        );
        // setsid: the runner becomes a session leader, so killing the
        // negative pid takes the php -S child down with it.
        $proc = proc_open(
            ['setsid', PHP_BINARY, $runner, $command, '--port=' . $port],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $this->tmp
        );
        $this->assertNotFalse($proc, 'could not start server subprocess');
        $output = '';
        $status = proc_get_status($proc);
        $pid = (int) ($status['pid'] ?? 0);
        stream_set_blocking($pipes[1], false);
        $deadline = microtime(true) + 10;
        $sawUrl = false;
        while (microtime(true) < $deadline) {
            $chunk = stream_get_contents($pipes[1]);
            if (is_string($chunk) && $chunk !== '') {
                $output .= $chunk;
                if (str_contains($output, 'http://')) {
                    $sawUrl = true;
                    break;
                }
            }
            $status = proc_get_status($proc);
            if (!($status['running'] ?? false)) {
                break;
            }
            usleep(100000);
        }
        $this->assertTrue($sawUrl, 'server did not print its URL in time: ' . $output);
        if ($pid > 0) {
            @posix_kill(-$pid, SIGKILL);
            @posix_kill($pid, SIGKILL);
        }
        // Belt and braces: nothing may stay listening on the port.
        @exec('fuser -k ' . $port . '/tcp 2>/dev/null');
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $code = proc_close($proc);
        return [$code, $output];
    }

    public function testF7ServeBindsLoopbackByDefault(): void
    {
        $this->makeApp();
        $port = random_int(18100, 18999);
        [, $output] = $this->runServerCommand('serve', $port);
        $this->assertStringContainsString('http://127.0.0.1:' . $port, $output);
        $this->assertStringNotContainsString('http://localhost:' . $port, $output);
    }

    public function testF7LiveBindsLoopbackByDefault(): void
    {
        $this->makeApp();
        $port = random_int(18100, 18999);
        [, $output] = $this->runServerCommand('live', $port);
        $this->assertStringContainsString('http://127.0.0.1:' . $port, $output);
        $this->assertStringNotContainsString('http://localhost:' . $port, $output);
    }

    // ── F8: log readers must share one source (trace files) ──

    public function testF8LogStatsReadsTraces(): void
    {
        $this->makeApp();
        // No daily logs at all — only traces (what api:test writes).
        $this->writeTrace('f8_a', ['method' => 'GET', 'path' => '/api/users', 'status' => 200, 'time_ms' => 15.2]);
        $this->writeTrace('f8_b', ['method' => 'POST', 'path' => '/api/users', 'status' => 201, 'time_ms' => 250.0]);
        [$code, $output] = $this->runConsole(['siro', 'log:stats']);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Total Requests:  2', $output);
        $this->assertStringNotContainsString('No request logs found', $output);
    }

    public function testF8LogTailReadsTraces(): void
    {
        $this->makeApp();
        $this->writeTrace('f8_a', ['method' => 'GET', 'path' => '/api/users', 'status' => 200, 'time_ms' => 15.2]);
        $this->writeTrace('f8_b', ['method' => 'POST', 'path' => '/api/orders', 'status' => 201, 'time_ms' => 40.0]);
        [$code, $output] = $this->runConsole(['siro', 'log:tail', '--lines=5']);
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('/api/users', $output);
        $this->assertStringContainsString('/api/orders', $output);
        $this->assertStringNotContainsString('No request log files found', $output);
    }

    public function testF8LogTailTypeFilters(): void
    {
        $this->makeApp();
        $this->writeTrace('f8_ok', ['method' => 'GET', 'path' => '/api/ok', 'status' => 200, 'time_ms' => 10.0]);
        $this->writeTrace('f8_slow', ['method' => 'GET', 'path' => '/api/slow', 'status' => 200, 'time_ms' => 850.0]);
        $this->writeTrace(
            'f8_err',
            ['method' => 'GET', 'path' => '/api/boom', 'status' => 500, 'time_ms' => 12.0,
                'exception' => 'RuntimeException: boom']
        );
        [, $slowOut] = $this->runConsole(['siro', 'log:tail', '--type=slow']);
        $this->assertStringContainsString('/api/slow', $slowOut);
        $this->assertStringNotContainsString('/api/ok', $slowOut);
        [, $errOut] = $this->runConsole(['siro', 'log:tail', '--type=error']);
        $this->assertStringContainsString('/api/boom', $errOut);
        $this->assertStringNotContainsString('/api/ok', $errOut);
    }

    // ── F9: empty result = success (exit 0) everywhere ──

    /** @return array<int, array{0: list<string>}> */
    public static function emptyResultCommandsProvider(): array
    {
        return [
            [['trace:list']],
            [['log:tail']],
            [['debug:last']],
            [['replay']],
            [['test:regression']],
            [['db:why', '--slow']],
        ];
    }

    /** @param list<string> $argv */
    #[\PHPUnit\Framework\Attributes\DataProvider('emptyResultCommandsProvider')]
    public function testF9EmptyResultExitsZero(array $argv): void
    {
        $this->makeApp();
        // Traces dir exists but holds no trace files.
        [$code, $output] = $this->runConsole(array_merge(['siro'], $argv));
        $this->assertSame(0, $code, implode(' ', $argv) . ' with no data must exit 0: ' . $output);
    }

    // ── F10: make:crud exits 0 on partial success (skipped files) ──

    public function testF10MakeCrudPartialSuccessExitsZero(): void
    {
        $this->makeApp();
        // Pre-existing model: the model step is skipped, but the
        // migration + routes are generated successfully.
        mkdir($this->tmp . '/app/Models', 0777, true);
        file_put_contents($this->tmp . '/app/Models/Widget.php', "<?php\n// pre-existing model\n");
        [$code, $output] = $this->runConsole(['siro', 'make:crud', 'Widget']);
        $this->assertSame(0, $code, 'make:crud must exit 0 when migration + routes succeeded: ' . $output);
        $this->assertStringContainsString('Skipped', $output);
        $migrations = glob($this->tmp . '/database/migrations/*_create_widgets_table.php') ?: [];
        $this->assertNotEmpty($migrations, 'migration must be generated');
        $routes = (string) file_get_contents($this->tmp . '/routes/api.php');
        $this->assertStringContainsString('make:crud Widget', $routes);
    }

    // ── M22: make:crud must create routes/ and check writes ──

    public function testM22MakeCrudCreatesRoutesDir(): void
    {
        $this->makeApp([], false);
        $this->assertDirectoryDoesNotExist($this->tmp . '/routes');
        [$code, $output] = $this->runConsole(['siro', 'make:crud', 'Widget']);
        $this->assertSame(0, $code, $output);
        $this->assertFileExists($this->tmp . '/routes/api.php');
        $routes = (string) file_get_contents($this->tmp . '/routes/api.php');
        $this->assertStringContainsString('Generated by: php siro make:crud Widget', $routes);
        $this->assertStringContainsString('Updated: routes/api.php', $output);
    }

    public function testM22MakeCrudReportsUnwritableRoutesFile(): void
    {
        $this->makeApp([], false);
        mkdir($this->tmp . '/routes/api.php', 0777, true); // a directory, not a file
        [$code, $output] = $this->runConsole(['siro', 'make:crud', 'Widget']);
        $this->assertSame(1, $code, 'unwritable routes file must fail, not print success: ' . $output);
        $this->assertStringNotContainsString('Updated: routes/api.php', $output);
        $this->assertStringContainsString('could not write', strtolower($output));
    }

    // ── F11: db:explain must route SQL to db:why --query= ──

    public function testF11DbExplainRoutesSqlToDbWhy(): void
    {
        $this->makeApp();
        [$code, $output] = $this->runConsole(['siro', 'db:explain', 'SELECT 1']);
        $this->assertSame(0, $code, 'db:explain "SELECT 1" must analyse the SQL: ' . $output);
        $this->assertStringContainsString('Query Analysis', $output);
        $this->assertStringNotContainsString('No traces found', $output);
    }

    public function testF11DbExplainLowercaseSqlIsRouted(): void
    {
        $this->makeApp();
        [, $output] = $this->runConsole(['siro', 'db:explain', 'select 1']);
        $this->assertStringContainsString('Query Analysis', $output);
    }

    public function testF11DbExplainHashStillTreatedAsHash(): void
    {
        $this->makeApp();
        [$code, $output] = $this->runConsole(['siro', 'db:explain', 'a1b2c3d4']);
        $this->assertSame(1, $code, 'a bare hash must still be looked up as a hash: ' . $output);
        $this->assertStringContainsString('No traces found', $output);
    }

    // ── F12: log:replay header hint must depend on APP_DEBUG ──

    public function testF12ReplayHintWhenDebugOn(): void
    {
        $this->makeApp(['APP_DEBUG' => 'true']);
        putenv('APP_DEBUG=true');
        // Trace with no headers at all, replayed against a closed port:
        // the header line is printed before the (expected) curl error.
        $this->writeTrace('f12_no_headers', ['host' => '127.0.0.1:1', 'path' => '/api/users']);
        [, $output] = $this->runConsole(['siro', 'log:replay', 'f12_no_headers']);
        $this->assertStringContainsString('(no headers captured in this trace)', $output);
        $this->assertStringNotContainsString('enable APP_DEBUG=true', $output);
    }

    public function testF12ReplayHintWhenDebugOff(): void
    {
        $this->makeApp(['APP_DEBUG' => 'false']);
        putenv('APP_DEBUG=false');
        $this->writeTrace('f12_no_headers', ['host' => '127.0.0.1:1', 'path' => '/api/users']);
        [, $output] = $this->runConsole(['siro', 'log:replay', 'f12_no_headers']);
        $this->assertStringContainsString('(none captured — enable APP_DEBUG=true)', $output);
    }

    // ── F13: test:run --filter <name> (space form) ──

    private function installPhpunitStub(): string
    {
        mkdir($this->tmp . '/tests', 0777, true);
        mkdir($this->tmp . '/vendor/bin', 0777, true);
        $marker = $this->tmp . '/phpunit-args.log';
        $stub = "#!/bin/sh\nfor a in \"\$@\"; do echo \"\$a\"; done >> "
            . escapeshellarg($marker) . "\nexit 0\n";
        file_put_contents($this->tmp . '/vendor/bin/phpunit', $stub);
        chmod($this->tmp . '/vendor/bin/phpunit', 0755);
        putenv('POST161_PHPUNIT_MARKER=' . $marker);
        return $marker;
    }

    public function testF13TestRunForwardsSpaceFormFilter(): void
    {
        $this->makeApp();
        $marker = $this->installPhpunitStub();
        try {
            [$code] = $this->runConsole(['siro', 'test:run', '--filter', 'ProbeTest']);
        } finally {
            chdir($this->origCwd);
        }
        $this->assertSame(0, $code);
        $seen = file_exists($marker) ? (string) file_get_contents($marker) : '';
        $this->assertStringContainsString(
            '--filter=ProbeTest',
            $seen,
            'space-form filter must reach phpunit: ' . $seen
        );
        $this->assertStringNotContainsString("\nProbeTest\n", "\n" . $seen);
    }

    public function testF13TestRunKeepsEqualsFormFilter(): void
    {
        $this->makeApp();
        $marker = $this->installPhpunitStub();
        try {
            [$code] = $this->runConsole(['siro', 'test:run', '--filter=ProbeTest']);
        } finally {
            chdir($this->origCwd);
        }
        $this->assertSame(0, $code);
        $seen = file_exists($marker) ? (string) file_get_contents($marker) : '';
        $this->assertStringContainsString('--filter=ProbeTest', $seen);
    }

    // ── R1C-N7: --output must stay in the project + refuse overwrite ──

    public function testR1CN7OpenApiRefusesOutsideRoot(): void
    {
        $this->makeApp();
        $outside = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'post161-outside-' . bin2hex(random_bytes(4)) . '.json';
        [$code, $output] = $this->runConsole(['siro', 'make:openapi', '--output=' . $outside]);
        $this->assertSame(1, $code, 'absolute --output outside the project must be refused: ' . $output);
        $this->assertFileDoesNotExist($outside);
    }

    public function testR1CN7OpenApiRefusesOverwriteWithoutForce(): void
    {
        $this->makeApp();
        $spec = $this->tmp . '/docs/openapi/openapi.json';
        mkdir($this->tmp . '/docs/openapi', 0777, true);
        file_put_contents($spec, 'SENTINEL-POST161');
        [$code, $output] = $this->runConsole(['siro', 'make:openapi']);
        $this->assertSame(1, $code, 'overwriting an existing spec without --force must be refused: ' . $output);
        $this->assertSame('SENTINEL-POST161', (string) file_get_contents($spec));
        [$code2, $output2] = $this->runConsole(['siro', 'make:openapi', '--force']);
        $this->assertSame(0, $code2, 'overwriting with --force must succeed: ' . $output2);
        $decoded = json_decode((string) file_get_contents($spec), true);
        $this->assertIsArray($decoded, 'forced run must write a real spec');
        $this->assertArrayHasKey('openapi', $decoded);
    }

    public function testR1CN7PostmanRefusesOutsideRootAndOverwrite(): void
    {
        $this->makeApp();
        $outside = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'post161-outside-' . bin2hex(random_bytes(4)) . '.json';
        [$code] = $this->runConsole(['siro', 'make:postman', '--output=' . $outside]);
        $this->assertSame(1, $code, 'absolute --output outside the project must be refused');
        $this->assertFileDoesNotExist($outside);

        $target = $this->tmp . '/docs/postman/collection.json';
        mkdir($this->tmp . '/docs/postman', 0777, true);
        file_put_contents($target, 'SENTINEL-POST161');
        [$code2] = $this->runConsole(['siro', 'make:postman', '--output=' . $target]);
        $this->assertSame(1, $code2, 'overwriting an existing collection without --force must be refused');
        $this->assertSame('SENTINEL-POST161', (string) file_get_contents($target));
        [$code3, $output3] = $this->runConsole(['siro', 'make:postman', '--output=' . $target, '--force']);
        $this->assertSame(0, $code3, 'overwriting with --force must succeed: ' . $output3);
    }

    // ── L15: no hardcoded replay password; no auto-register by default ──

    public function testL15NoHardcodedReplayPassword(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 2) . '/Commands/LogReplayCommand.php');
        $this->assertStringNotContainsString(
            'siro-replay-123',
            $source,
            'the hardcoded replay password must be gone from shipped source'
        );
    }

    /** @var resource|null */
    private $l15Server = null;
    private int $l15Port = 0;
    /** @var array<int, resource> */
    private array $l15Pipes = [];

    private function startL15Server(): void
    {
        $this->l15Port = random_int(19100, 19999);
        $recordFile = $this->tmp . '/register-requests.log';
        $router = $this->tmp . '/l15-router.php';
        file_put_contents(
            $router,
            '<?php' . "\n"
            . '$recordFile = ' . var_export($recordFile, true) . ";\n"
            . '$path = parse_url($_SERVER[\'REQUEST_URI\'] ?? \'/\', PHP_URL_PATH);' . "\n"
            . 'if ($path === \'/api/auth/register\') {' . "\n"
            . '    file_put_contents($recordFile, file_get_contents(\'php://input\') . "\\n", FILE_APPEND);' . "\n"
            . '    http_response_code(200); header(\'Content-Type: application/json\'); echo \'{}\'; return;' . "\n"
            . '}' . "\n"
            . 'if ($path === \'/api/auth/login\') {' . "\n"
            . '    http_response_code(200); header(\'Content-Type: application/json\');' . "\n"
            . '    echo \'{"data":{"token":"valid-token"}}\'; return;' . "\n"
            . '}' . "\n"
            . 'if ($path === \'/api/protected\') {' . "\n"
            . '    $auth = $_SERVER[\'HTTP_AUTHORIZATION\'] ?? \'\';' . "\n"
            . '    if ($auth === \'Bearer valid-token\') {' . "\n"
            . '        http_response_code(200); header(\'Content-Type: application/json\');'
            . ' echo \'{"ok":true}\';' . "\n"
            . '    } else {' . "\n"
            . '        http_response_code(401); header(\'Content-Type: application/json\');' . "\n"
            . '        echo \'{"error":"unauthorized"}\';' . "\n"
            . '    }' . "\n"
            . '    return;' . "\n"
            . '}' . "\n"
            . 'http_response_code(404); echo \'{}\';' . "\n"
        );
        $nul = '/dev/null';
        $proc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->l15Port, $router],
            [0 => ['pipe', 'r'], 1 => ['file', $nul, 'w'], 2 => ['file', $nul, 'w']],
            $pipes,
            $this->tmp
        );
        $this->assertNotFalse($proc, 'could not start L15 test server');
        $this->l15Server = $proc;
        $this->l15Pipes = $pipes;
        $ok = false;
        for ($i = 0; $i < 80; $i++) {
            usleep(150000);
            $conn = @fsockopen('127.0.0.1', $this->l15Port, $errno, $errstr, 0.2);
            if ($conn !== false) {
                fclose($conn);
                $ok = true;
                break;
            }
        }
        $this->assertTrue($ok, 'L15 test server did not start');
    }

    private function stopL15Server(): void
    {
        if ($this->l15Server !== null) {
            proc_terminate($this->l15Server);
            proc_close($this->l15Server);
            $this->l15Server = null;
        }
        foreach ($this->l15Pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
        $this->l15Pipes = [];
    }

    private function runL15Replay(bool $allowRegister): string
    {
        $this->writeTrace('l15_trace', [
            'method' => 'GET',
            'path' => '/api/protected',
            'host' => '127.0.0.1:' . $this->l15Port,
            'auth_header' => 'Bearer expired-token',
            'request_headers' => [],
        ]);
        $args = ['l15_trace', '--force'];
        if ($allowRegister) {
            $args[] = '--allow-register';
        }
        $cmd = new \Siro\Core\Commands\LogReplayCommand($this->tmp, static fn (): string => '');
        ob_start();
        $cmd->run($args);
        return (string) ob_get_clean();
    }

    public function testL15NoAutoRegisterByDefault(): void
    {
        $this->makeApp();
        $this->startL15Server();
        try {
            $this->runL15Replay(false);
        } finally {
            $this->stopL15Server();
        }
        $recordFile = $this->tmp . '/register-requests.log';
        $this->assertFileDoesNotExist($recordFile, 'replay must NOT auto-register without --allow-register');
    }

    public function testL15AllowRegisterUsesRandomPassword(): void
    {
        // Pin the auth field names via .env: discoverAuthConfig() only reads
        // an App\Models\User whose file lives under the replayed project's
        // basePath (N5 fix), so a User class loaded from elsewhere in the
        // process can no longer leak its fillable into discovery. The pin
        // stays as belt-and-braces so the register body uses 'password'
        // regardless of which tests ran first in the same process.
        $this->makeApp(['AUTH_EMAIL_FIELD' => 'email', 'AUTH_PASSWORD_FIELD' => 'password']);
        $this->startL15Server();
        try {
            $output = $this->runL15Replay(true);
        } finally {
            $this->stopL15Server();
        }
        $recordFile = $this->tmp . '/register-requests.log';
        $this->assertFileExists($recordFile, 'replay with --allow-register must register once');
        $body = (string) file_get_contents($recordFile);
        $decoded = json_decode($body, true);
        $this->assertIsArray($decoded, 'register body must be JSON: ' . $body);
        $password = (string) ($decoded['password'] ?? '');
        $this->assertNotSame('', $password, 'register body must carry a password');
        $this->assertNotSame('siro-replay-123', $password, 'register password must be random per run');
        $this->assertStringContainsString($password, $output, 'the random password must be printed once');
        $this->assertStringContainsString('Replay succeeded with refreshed token', $output);
    }

    // ── L16: db:backup must not pass the MySQL password on the cmdline ──

    public function testL16MysqldumpCommandHidesPassword(): void
    {
        $cmd = new \Siro\Core\Commands\DbBackupCommand($this->tmp);
        $this->assertTrue(
            method_exists($cmd, 'buildMysqldumpCommand'),
            'DbBackupCommand must build mysqldump via a helper that hides the password'
        );
        $this->assertTrue(method_exists($cmd, 'writeMysqlDefaultsFile'));
        $config = [
            'host' => '127.0.0.1', 'port' => 3306, 'username' => 'bakuser',
            'password' => 'Post161SecretPw!', 'database' => 'somedb',
        ];
        $writeRef = new \ReflectionMethod(\Siro\Core\Commands\DbBackupCommand::class, 'writeMysqlDefaultsFile');
        $writeRef->setAccessible(true);
        $file = $writeRef->invoke($cmd, $config);
        $this->assertIsString($file);
        try {
            $this->assertFileExists($file);
            $this->assertSame(0600, fileperms($file) & 0777, 'defaults file must be 0600');
            $this->assertStringContainsString('Post161SecretPw!', (string) file_get_contents($file));
            $buildRef = new \ReflectionMethod(\Siro\Core\Commands\DbBackupCommand::class, 'buildMysqldumpCommand');
            $buildRef->setAccessible(true);
            $built = $buildRef->invoke($cmd, 'mysqldump', $config, '/tmp/x.sql', $file);
            $this->assertIsString($built);
            $this->assertStringContainsString('--defaults-extra-file=', $built);
            $this->assertStringNotContainsString('Post161SecretPw!', $built, 'password must not be on the cmdline');
            $this->assertStringNotContainsString('--password', $built);
        } finally {
            if (is_string($file)) {
                @unlink($file);
            }
        }
    }

    public function testL16LiveBackupHidesPasswordFromPs(): void
    {
        // Root on this VM is auth_socket (TCP root/no-password is denied),
        // so setup/teardown use the Unix socket; the backup itself still
        // connects over TCP as the test user with a password.
        $socketDsn = 'mysql:unix_socket=/var/run/mysqld/mysqld.sock';
        try {
            $root = new \PDO($socketDsn, 'root', '', [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        } catch (\Throwable) {
            $this->markTestSkipped('live MySQL not reachable for the db:backup ps proof');
            return;
        }
        $password = 'Post161BakPw!';
        $root->exec('CREATE DATABASE IF NOT EXISTS siro_post161_test');
        $root->exec("CREATE USER IF NOT EXISTS 'post161bak'@'127.0.0.1' IDENTIFIED BY '{$password}'");
        $root->exec("GRANT ALL PRIVILEGES ON siro_post161_test.* TO 'post161bak'@'127.0.0.1'");
        $root->exec('FLUSH PRIVILEGES');
        $db = new \PDO(
            $socketDsn . ';dbname=siro_post161_test',
            'root',
            '',
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
        );
        $db->exec('DROP TABLE IF EXISTS bigdata');
        $db->exec('CREATE TABLE bigdata (id INT AUTO_INCREMENT PRIMARY KEY, data TEXT)');
        $db->exec("INSERT INTO bigdata (data) VALUES (REPEAT('x', 200))");
        for ($i = 0; $i < 18; $i++) {
            $db->exec('INSERT INTO bigdata (data) SELECT data FROM bigdata');
        }
        $this->makeApp();
        file_put_contents(
            $this->tmp . '/config/database.php',
            "<?php return ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => 3306,"
            . " 'username' => 'post161bak', 'password' => '{$password}', 'database' => 'siro_post161_test'];"
        );
        $runner = $this->tmp . '/run-console.php';
        $autoload = dirname(__DIR__, 2) . '/vendor/autoload.php';
        file_put_contents(
            $runner,
            '<?php' . "\n"
            . 'declare(strict_types=1);' . "\n"
            . 'require ' . var_export($autoload, true) . ";\n"
            . '$c = new \\Siro\\Core\\Console(__DIR__);' . "\n"
            . 'exit($c->run($argv));' . "\n"
        );
        $sawMysqldump = false;
        $leaked = false;
        $exitCode = -1;
        try {
            $proc = proc_open(
                [PHP_BINARY, $runner, 'db:backup'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                $this->tmp
            );
            $this->assertNotFalse($proc, 'could not start db:backup subprocess');
            $deadline = microtime(true) + 90;
            while (true) {
                $status = proc_get_status($proc);
                if (!($status['running'] ?? false)) {
                    break;
                }
                $ps = (string) shell_exec('ps -ef');
                if (str_contains($ps, 'mysqldump')) {
                    $sawMysqldump = true;
                }
                if (str_contains($ps, $password)) {
                    $leaked = true;
                    break;
                }
                if (microtime(true) > $deadline) {
                    break;
                }
                usleep(50000);
            }
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            $exitCode = proc_close($proc);
        } finally {
            $root->exec('DROP DATABASE IF EXISTS siro_post161_test');
            $root->exec("DROP USER IF EXISTS 'post161bak'@'127.0.0.1'");
        }
        $this->assertFalse($leaked, 'MySQL password must never appear in the process list during db:backup');
        $this->assertTrue($sawMysqldump, 'ps polling must actually have observed mysqldump running');
        $this->assertSame(0, $exitCode, 'db:backup must succeed');
        $backups = glob($this->tmp . '/storage/backups/backup-*.sql') ?: [];
        $this->assertNotEmpty($backups, 'a backup file must be created');
        $dump = (string) file_get_contents($backups[0]);
        $this->assertStringContainsString('CREATE TABLE `bigdata`', $dump);
    }

    // ── L17: api:test must not print absolute file paths ──

    public function testL17ApiTestPrintsRelativePath(): void
    {
        $this->makeApp();
        file_put_contents(
            $this->tmp . '/routes/api.php',
            "<?php\n\ndeclare(strict_types=1);\n\nthrow new \\RuntimeException('boom-api-test-marker');\n"
        );
        [$code, $output] = $this->runConsole(['siro', 'api:test', 'GET', '/health']);
        $this->assertSame(1, $code, 'api:test against a throwing app must exit 1: ' . $output);
        $this->assertStringContainsString('boom-api-test-marker', $output);
        $this->assertStringContainsString('routes/api.php', $output, 'path must be relative to the project root');
        $this->assertStringNotContainsString($this->tmp, $output, 'no absolute internal paths in api:test errors');
    }

    // ── G4: release-check.php must redirect phpunit's stdin itself ──

    public function testG4ReleaseCheckRedirectsPhpunitStdin(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 2) . '/scripts/release-check.php');
        $this->assertMatchesRegularExpression(
            '/phpunit[^\\n]*< \\/dev\\/null/',
            $script,
            'release-check.php must redirect phpunit stdin from /dev/null itself'
        );
    }

    // ── R1A-note-2: replay targets — allow private hosts, reject encoded literals ──

    public function testR1ANote2IsValidHostRejectsEncodedLiterals(): void
    {
        $isValid = \Siro\Core\Commands\LogReplayCommand::isValidHost(...);
        // Encoded inet_aton literals: curl would resolve these differently
        // from the host string the operator sees in the trace.
        foreach (['0x646464c8', '0x7f000001', '2130706433', '127.1', '0177.0.0.1', '0x7f.0.0.1'] as $host) {
            $this->assertFalse($isValid($host), "encoded literal '{$host}' must be rejected");
        }
        // Plain literals and hostnames are fine for replay (localhost is
        // the point of replay; a dotted quad means what it says).
        foreach (
            [
            '127.0.0.1',
            '127.0.0.1:8080',
            'localhost:8080',
            '[::1]:8080',
            'example.com',
            '169.254.169.254',
            ] as $host
        ) {
            $this->assertTrue($isValid($host), "host '{$host}' must be accepted");
        }
        $this->assertFalse($isValid('host:0'));
    }

    public function testR1ANote2FixCommandRefusesEncodedHost(): void
    {
        $this->makeApp();
        $this->writeTrace('r1a_bad', ['method' => 'GET', 'path' => '/api/x', 'host' => '0x7f000001']);
        [$code, $output] = $this->runConsole(['siro', 'fix', 'r1a_bad']);
        $this->assertSame(1, $code, 'fix must refuse an encoded-literal replay host: ' . $output);
        $this->assertStringContainsString('Refusing to replay', $output);
    }

    public function testR1ANote2TestRegressionSkipsEncodedHost(): void
    {
        $this->makeApp();
        $this->writeTrace('r1a_bad', ['method' => 'GET', 'path' => '/api/x', 'host' => '0x7f000001']);
        [$code, $output] = $this->runConsole(['siro', 'test:regression']);
        $this->assertSame(0, $code, 'regression must skip (not curl) an encoded-literal host: ' . $output);
        $this->assertStringContainsString('Skipping trace', $output);
    }
}
