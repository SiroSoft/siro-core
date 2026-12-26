<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Env;
use Siro\Core\Commands\ConfigCacheCommand;
use Siro\Core\Commands\ConfigClearCommand;
use Siro\Core\Commands\DownCommand;
use Siro\Core\Commands\EnvCacheCommand;
use Siro\Core\Commands\KeyGenerateCommand;
use Siro\Core\Commands\RouteListCommand;
use Siro\Core\Commands\ScheduleRunCommand;
use Siro\Core\Commands\StorageLinkCommand;
use Siro\Core\Commands\UpCommand;

/**
 * Runs small file-based CLI commands against a throwaway project scaffold.
 */
final class CommandSmokeTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        Env::reset();
        $this->basePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_cmd_' . uniqid('', true);
        $dirs = ['routes', 'config', 'storage/framework', 'storage/app/public'];
        foreach ($dirs as $d) {
            mkdir($this->basePath . DIRECTORY_SEPARATOR . $d, 0777, true);
        }
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . '.env',
            "APP_ENV=local\nAPP_URL=http://localhost\n" .
                "JWT_SECRET=this_is_a_sufficiently_long_jwt_secret_for_testing_1234\n" .
                "APP_KEY=dummy-test-key-not-a-secret\n"
        );
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php',
            "<?php\nreturn ['driver' => 'sqlite', 'database' => ':memory:', 'slow_query_threshold' => 500];\n"
        );
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'api.php',
            "<?php\n\$router->get('/health', fn () => 'ok');\n\$router->get('/users/{id}', " .
                "function (\$id) { return ['id' => \$id]; " . "});\n"
        );
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'schedule.php',
            "<?php\n\$schedule->call(function () { return 1; })->everyMinute();\n"
        );
        ob_start();
    }

    protected function tearDown(): void
    {
        ob_end_clean();
        Env::reset();
        \Siro\Core\Cache::reset();
        \Siro\Core\Logger::reset();
        if (is_dir($this->basePath)) {
            $this->rmDir($this->basePath);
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
            if (is_dir($path) && !is_link($path)) {
                $this->rmDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    public function testKeyGenerateCreatesSecret(): void
    {
        $cmd = new KeyGenerateCommand($this->basePath);
        $code = $cmd->run(['--force']);
        $this->assertSame(0, $code);
        $content = (string) file_get_contents($this->basePath . DIRECTORY_SEPARATOR . '.env');
        $this->assertStringContainsString('JWT_SECRET=', $content);
    }

    public function testKeyGenerateMissingEnv(): void
    {
        unlink($this->basePath . DIRECTORY_SEPARATOR . '.env');
        $cmd = new KeyGenerateCommand($this->basePath);
        $this->assertSame(1, $cmd->run([]));
    }

    public function testKeyGenerateRefusesWithoutForce(): void
    {
        // Production still refuses without --force, even with a secret
        // present (rotating the key invalidates every signed token).
        // Env::get() reads $_ENV before getenv(), so both must be set.
        $_ENV['APP_ENV'] = 'production';
        putenv('APP_ENV=production');
        putenv('JWT_SECRET=test_secret_for_refusal_check_32chars!!');
        try {
            $cmd = new KeyGenerateCommand($this->basePath);
            $this->assertSame(1, $cmd->run([]));
        } finally {
            $_ENV['APP_ENV'] = 'testing';
            putenv('APP_ENV=testing');
            putenv('JWT_SECRET=placeholder_jwt_secret_for_tests_only_0000');
        }
    }

    public function testKeyGenerateSkipsWhenSecretExistsOutsideProduction(): void
    {
        // P0-3: outside production a re-run is idempotent — the README
        // Quickstart chain re-runs key:generate after the installer
        // already generated a key, and must exit 0, not kill the chain.
        $_ENV['APP_ENV'] = 'local';
        putenv('APP_ENV=local');
        putenv('JWT_SECRET=test_secret_for_idempotency_check_32chars!!');
        try {
            $before = (string) file_get_contents($this->basePath . DIRECTORY_SEPARATOR . '.env');
            $cmd = new KeyGenerateCommand($this->basePath);
            $code = $cmd->run([]);
            // Output is captured by setUp()'s ob_start(); peek without closing it.
            $output = (string) ob_get_contents();
            $this->assertSame(0, $code);
            $this->assertStringContainsString('already exists', $output);
            $after = (string) file_get_contents($this->basePath . DIRECTORY_SEPARATOR . '.env');
            $this->assertSame($before, $after, 'idempotent re-run must not rotate the key');
        } finally {
            $_ENV['APP_ENV'] = 'testing';
            putenv('APP_ENV=testing');
            putenv('JWT_SECRET=placeholder_jwt_secret_for_tests_only_0000');
        }
    }

    public function testKeyGenerateGeneratesWhenNoSecretOutsideProduction(): void
    {
        // No secret anywhere (process env unset, .env has no JWT_SECRET
        // line) outside production: a real key is generated.
        $_ENV['APP_ENV'] = 'local';
        putenv('APP_ENV=local');
        putenv('JWT_SECRET');
        unset($_ENV['JWT_SECRET']);
        try {
            file_put_contents(
                $this->basePath . DIRECTORY_SEPARATOR . '.env',
                "APP_ENV=local\nAPP_URL=http://localhost\n" .
                "APP_KEY=dummy-test-key-not-a-secret\n"
            );
            $cmd = new KeyGenerateCommand($this->basePath);
            $code = $cmd->run([]);
            $this->assertSame(0, $code);
            $content = (string) file_get_contents($this->basePath . DIRECTORY_SEPARATOR . '.env');
            $this->assertMatchesRegularExpression('/^JWT_SECRET=[0-9a-f]{64}\r?$/m', $content);
        } finally {
            $_ENV['APP_ENV'] = 'testing';
            putenv('APP_ENV=testing');
            $_ENV['JWT_SECRET'] = 'placeholder_jwt_secret_for_tests_only_0000';
            putenv('JWT_SECRET=placeholder_jwt_secret_for_tests_only_0000');
        }
    }


    public function testKeyGenerateGeneratesWhenSecretIsShippedPlaceholder(): void
    {
        // P0-3: the skeleton's shipped .env.example placeholder is
        // "change-this-to-a-32-char-random-string" (38 chars once Env
        // strips the trailing comment). It must NOT count as a real key:
        // a fresh project copied from the example still generates one.
        $_ENV['APP_ENV'] = 'local';
        putenv('APP_ENV=local');
        putenv('JWT_SECRET');
        unset($_ENV['JWT_SECRET']);
        try {
            file_put_contents(
                $this->basePath . DIRECTORY_SEPARATOR . '.env',
                "APP_ENV=local\nAPP_URL=http://localhost\n" .
                "JWT_SECRET=change-this-to-a-32-char-random-string # change this\n"
            );
            $cmd = new KeyGenerateCommand($this->basePath);
            $this->assertSame(0, $cmd->run([]));
            $content = (string) file_get_contents($this->basePath . DIRECTORY_SEPARATOR . '.env');
            $this->assertMatchesRegularExpression('/^JWT_SECRET=[0-9a-f]{64}\r?$/m', $content);
            $this->assertStringNotContainsString('change-this-to-a-32-char-random-string', $content);
        } finally {
            $_ENV['APP_ENV'] = 'testing';
            putenv('APP_ENV=testing');
            $_ENV['JWT_SECRET'] = 'placeholder_jwt_secret_for_tests_only_0000';
            putenv('JWT_SECRET=placeholder_jwt_secret_for_tests_only_0000');
        }
    }

    public function testKeyGenerateFirstRunOnFreshAppFromExample(): void
    {
        // #136: fresh app — no .env, only .env.example (APP_ENV=local
        // with an inline comment, placeholder JWT_SECRET with an inline
        // comment), and the process env has neither APP_ENV nor
        // JWT_SECRET (bootstrap ran before .env existed). The first
        // documented run must generate, not refuse as "production".
        unlink($this->basePath . DIRECTORY_SEPARATOR . '.env');
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . '.env.example',
            "APP_ENV=local   # Environment: local, staging, production\n"
            . "JWT_SECRET=change-this-to-a-32-char-random-string   # generate with key:generate\n"
        );
        putenv('APP_ENV');
        unset($_ENV['APP_ENV']);
        putenv('JWT_SECRET');
        unset($_ENV['JWT_SECRET']);
        try {
            $cmd = new KeyGenerateCommand($this->basePath);
            $this->assertSame(0, $cmd->run([]));
            $content = (string) file_get_contents($this->basePath . DIRECTORY_SEPARATOR . '.env');
            $this->assertMatchesRegularExpression('/^JWT_SECRET=[0-9a-f]{64}\r?$/m', $content);
            $this->assertStringNotContainsString('change-this-to-a-32-char-random-string', $content);
        } finally {
            $_ENV['APP_ENV'] = 'testing';
            putenv('APP_ENV=testing');
            $_ENV['JWT_SECRET'] = 'placeholder_jwt_secret_for_tests_only_0000';
            putenv('JWT_SECRET=placeholder_jwt_secret_for_tests_only_0000');
        }
    }

    public function testKeyGenerateFirstRunInProductionWithPlaceholder(): void
    {
        // #136: even APP_ENV=production generates when the only secret
        // present is the shipped example placeholder — there is no real
        // key (and no signed token) to protect yet.
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . '.env',
            "APP_ENV=production\n"
            . "JWT_SECRET=change-this-to-a-32-char-random-string   # example\n"
        );
        putenv('APP_ENV');
        unset($_ENV['APP_ENV']);
        putenv('JWT_SECRET');
        unset($_ENV['JWT_SECRET']);
        try {
            $cmd = new KeyGenerateCommand($this->basePath);
            $this->assertSame(0, $cmd->run([]));
            $content = (string) file_get_contents($this->basePath . DIRECTORY_SEPARATOR . '.env');
            $this->assertMatchesRegularExpression('/^JWT_SECRET=[0-9a-f]{64}\r?$/m', $content);
        } finally {
            $_ENV['APP_ENV'] = 'testing';
            putenv('APP_ENV=testing');
            $_ENV['JWT_SECRET'] = 'placeholder_jwt_secret_for_tests_only_0000';
            putenv('JWT_SECRET=placeholder_jwt_secret_for_tests_only_0000');
        }
    }

    public function testKeyGenerateRefusesRotatingRealSecretInProductionFromFile(): void
    {
        // A real secret in a production .env is still protected when
        // the process env defines nothing (APP_ENV read from the file).
        $real = str_repeat('a1', 32);
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . '.env',
            "APP_ENV=production   # live\nJWT_SECRET=" . $real . "\n"
        );
        putenv('APP_ENV');
        unset($_ENV['APP_ENV']);
        putenv('JWT_SECRET');
        unset($_ENV['JWT_SECRET']);
        try {
            $cmd = new KeyGenerateCommand($this->basePath);
            $this->assertSame(1, $cmd->run([]));
            $content = (string) file_get_contents($this->basePath . DIRECTORY_SEPARATOR . '.env');
            $this->assertStringContainsString('JWT_SECRET=' . $real, $content);
        } finally {
            $_ENV['APP_ENV'] = 'testing';
            putenv('APP_ENV=testing');
            $_ENV['JWT_SECRET'] = 'placeholder_jwt_secret_for_tests_only_0000';
            putenv('JWT_SECRET=placeholder_jwt_secret_for_tests_only_0000');
        }
    }

    public function testKeyGenerateExampleSecretInProcessEnvIsNotAKey(): void
    {
        // #136: the bootstrap may have loaded the copied example secret
        // into the process env. Even a hex-looking example value (no
        // placeholder word) must not count as an existing key.
        $exampleSecret = str_repeat('b2', 32);
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . '.env.example',
            "APP_ENV=local\nJWT_SECRET=" . $exampleSecret . "   # example\n"
        );
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . '.env',
            "APP_ENV=local\nJWT_SECRET=" . $exampleSecret . "   # example\n"
        );
        $_ENV['APP_ENV'] = 'local';
        putenv('APP_ENV=local');
        $_ENV['JWT_SECRET'] = $exampleSecret;
        putenv('JWT_SECRET=' . $exampleSecret);
        try {
            $cmd = new KeyGenerateCommand($this->basePath);
            $this->assertSame(0, $cmd->run([]));
            $content = (string) file_get_contents($this->basePath . DIRECTORY_SEPARATOR . '.env');
            $this->assertMatchesRegularExpression('/^JWT_SECRET=[0-9a-f]{64}\r?$/m', $content);
            $this->assertStringNotContainsString($exampleSecret, $content);
        } finally {
            $_ENV['APP_ENV'] = 'testing';
            putenv('APP_ENV=testing');
            $_ENV['JWT_SECRET'] = 'placeholder_jwt_secret_for_tests_only_0000';
            putenv('JWT_SECRET=placeholder_jwt_secret_for_tests_only_0000');
        }
    }

    public function testUpDownCommands(): void
    {
        $down = new DownCommand($this->basePath);
        $this->assertSame(0, $down->run(['--message=Maintenance', '--retry=30', '--allow=1.2.3.4']));
        $this->assertFileExists($this->basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'framework' .
            DIRECTORY_SEPARATOR . 'down');

        $up = new UpCommand($this->basePath);
        $this->assertSame(0, $up->run([]));
        $this->assertFileDoesNotExist($this->basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR .
            'framework' . DIRECTORY_SEPARATOR . 'down');

        // Running up again when already live
        $this->assertSame(0, $up->run([]));
    }

    public function testStorageLinkCommand(): void
    {
        set_error_handler(static function (): bool {
            return true;
        });
        try {
            $cmd = new StorageLinkCommand($this->basePath);
            $code = $cmd->run([]);
        } finally {
            restore_error_handler();
        }
        $this->assertContains($code, [0, 1]);
    }

    public function testRouteListCommand(): void
    {
        $cmd = new RouteListCommand($this->basePath);
        $this->assertSame(0, $cmd->run([]));
    }

    public function testScheduleRunCommand(): void
    {
        $cmd = new ScheduleRunCommand($this->basePath);
        $this->assertSame(0, $cmd->run([]));
    }

    public function testConfigCacheAndClear(): void
    {
        $cache = new ConfigCacheCommand($this->basePath);
        $this->assertSame(0, $cache->run([]));
        $this->assertFileExists($this->basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'framework' .
            DIRECTORY_SEPARATOR . 'config.php');

        $clear = new ConfigClearCommand($this->basePath);
        $this->assertSame(0, $clear->run([]));
        $this->assertFileDoesNotExist($this->basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR .
            'framework' . DIRECTORY_SEPARATOR . 'config.php');
    }

    public function testEnvCacheCommand(): void
    {
        $cmd = new EnvCacheCommand($this->basePath);
        $this->assertSame(0, $cmd->run([]));
    }
}
