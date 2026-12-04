<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Cli;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Siro\Core\Console;

/**
 * Regression tests for audit #3 CLI findings R1C-C7, R1C-C8, R1C-C2.
 *
 * C7: `make:*` generators must reject names that would emit unparseable
 *   PHP (digit-leading names, reserved words) with a clean error and
 *   exit 1 — instead of reporting success and writing a broken file.
 * C8: `new`'s scaffold copy must not leak runtime/data files (SQLite
 *   databases, logs, caches, uploads) from the source app.
 * C2: the release-check composer resolver must verify candidates with
 *   `--version`, fail loudly on an explicit bad $COMPOSER, and never
 *   let the ancestor walk leave the repository.
 */
final class Audit3CliFixTest extends TestCase
{
    private Console $console;
    private string $tempDir;

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/siro_audit3_cli_' . bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0777, true);
        mkdir($this->tempDir . '/config', 0777, true);
        mkdir($this->tempDir . '/routes', 0777, true);
        file_put_contents(
            $this->tempDir . '/config/database.php',
            '<?php return [\'driver\' => \'sqlite\', \'database\' => \':memory:\', \'slow_query_threshold\' => 500];'
        );
        file_put_contents(
            $this->tempDir . '/routes/api.php',
            "<?php\n\ndeclare(strict_types=1);\n\$app->router->get('/api/health', function "
                . "() { return ['success' => true]; });\n"
        );
        file_put_contents(
            $this->tempDir . '/.env',
            "APP_ENV=testing\nAPP_DEBUG=true\nAPP_KEY=testing_app_key_for_hmac_32chars!!\n"
                . "JWT_SECRET=testing_jwt_secret_for_hmac_32chars!!\n"
        );

        putenv('SIRO_BASE_PATH=' . $this->tempDir);
        $this->console = new Console($this->tempDir);
    }

    protected function tearDown(): void
    {
        $this->restoreEnv();
        putenv('SIRO_BASE_PATH');
        $this->rrmdir($this->tempDir);
    }

    private function runSilent(array $argv): array
    {
        ob_start();
        try {
            $code = $this->console->run($argv);
        } finally {
            $output = (string) ob_get_clean();
        }
        return [$code, $output];
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $entry;
            if (is_dir($path)) {
                $this->rrmdir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    // ==================== C7: make:* name validation ====================

    /**
     * @return array<string, array{0: string, 1: string, 2: string}>
     *   [command, invalid name, path of the file that must NOT be created]
     */
    public static function invalidClassNameProvider(): array
    {
        return [
            'model digit-only' => ['make:model', '123', 'app/Models/123.php'],
            'model digit-leading' => ['make:model', '9lives', 'app/Models/9lives.php'],
            'model reserved word' => ['make:model', 'class', 'app/Models/Class.php'],
            'model reserved word list' => ['make:model', 'list', 'app/Models/List.php'],
            'controller digit-only' => ['make:controller', '123', 'app/Controllers/123Controller.php'],
            'job digit-leading' => ['make:job', '9lives', 'app/Jobs/9livesJob.php'],
            'event digit-leading' => ['make:event', '9lives', 'app/Events/9livesEvent.php'],
            'mail digit-only' => ['make:mail', '123', 'app/Mails/123Mail.php'],
            'factory digit-only' => ['make:factory', '123', 'database/factories/123Factory.php'],
            'listener digit-only' => ['make:listener', '123', 'app/Listeners/123Listener.php'],
            'middleware digit-only' => ['make:middleware', '123', 'app/Middleware/123Middleware.php'],
            'observer digit-only' => ['make:observer', '123', 'app/Observers/123Observer.php'],
            'repository digit-only' => ['make:repository', '123', 'app/Repositories/123Repository.php'],
            'request digit-only' => ['make:request', '123', 'app/Requests/123Request.php'],
            'resource digit-only' => ['make:resource', '123', 'app/Resources/123Resource.php'],
            'rule digit-only' => ['make:rule', '123', 'app/Rules/123Rule.php'],
            'seeder digit-leading' => ['make:seeder', '9lives', 'database/seeds/9livesSeeder.php'],
            'service digit-only' => ['make:service', '123', 'app/Services/123Service.php'],
            'webhook digit-only' => ['make:webhook', '123', 'app/Webhooks/123Webhook.php'],
            'agent digit-only' => ['make:agent', '123', 'app/Ai/Agents/123Agent.php'],
            'tool digit-leading' => ['make:tool', '9lives', 'app/Ai/Tools/9livesTool.php'],
            'test digit-only' => ['make:test', '123', 'tests/Feature/123Test.php'],
            'crud digit-only' => ['make:crud', '123', 'app/Models/123.php'],
        ];
    }

    #[DataProvider('invalidClassNameProvider')]
    public function testMakeRejectsInvalidClassName(string $command, string $name, string $expectedPath): void
    {
        [$code, $output] = $this->runSilent(['siro', $command, $name]);

        $this->assertSame(1, $code, "{$command} {$name} must exit 1, output: {$output}");
        $this->assertStringContainsString('Invalid', $output);
        $this->assertFileDoesNotExist($this->tempDir . '/' . $expectedPath);
    }

    public function testMakeModelAcceptsValidNames(): void
    {
        // ('_Private' studlies to 'Private', which is correctly rejected as
        // a reserved word — see the reserved-word cases above.)
        foreach (['User' => 'User', 'user_profile' => 'UserProfile', 'user2' => 'User2'] as $input => $class) {
            [$code, $output] = $this->runSilent(['siro', 'make:model', $input]);
            $this->assertSame(0, $code, "make:model {$input} must exit 0, output: {$output}");
            $path = $this->tempDir . '/app/Models/' . $class . '.php';
            $this->assertFileExists($path);
            $this->assertStringContainsString("final class {$class} extends Model", (string) file_get_contents($path));
            $lint = shell_exec('php -l ' . escapeshellarg($path) . ' 2>&1');
            $this->assertStringContainsString('No syntax errors detected', (string) $lint);
        }
    }

    // ==================== C8: `new` scaffold copy ====================

    public function testNewExcludesRuntimeFiles(): void
    {
        $root = sys_get_temp_dir() . '/siro_audit3_cli_new_' . bin2hex(random_bytes(4));
        $src = $root . '/srcapp';
        foreach (['routes', 'public', 'storage/app', 'storage/cache', 'storage/logs', 'storage/rate_limit',
            'storage/lang/en', 'database'] as $dir) {
            mkdir($src . '/' . $dir, 0777, true);
        }

        // Template files that SHOULD be copied.
        file_put_contents($src . '/composer.json', '{"name": "sirosoft/api", "description": "Siro API Framework"}');
        file_put_contents($src . '/routes/api.php', "<?php // ROUTE-MARKER\n");
        file_put_contents($src . '/public/index.php', "<?php // PUBLIC-MARKER\n");
        file_put_contents($src . '/storage/lang/en/messages.php', "<?php return ['hi' => 'Hello'];\n");

        // Runtime artefacts that must NOT leak into the scaffold.
        file_put_contents($src . '/db.sqlite', 'DBSQLITE-MARKER');
        file_put_contents($src . '/data.db', 'DATA-DB-MARKER');
        file_put_contents($src . '/debug.log', 'LOG-MARKER');
        file_put_contents($src . '/.env', "APP_KEY=SOURCE-SECRET-MARKER\n");
        file_put_contents($src . '/database/dump.sqlite', 'DUMP-MARKER');
        file_put_contents($src . '/storage/app/database.sqlite', 'STORAGE-DB-MARKER');
        file_put_contents($src . '/storage/app/notes.txt', 'UPLOAD-MARKER');
        file_put_contents($src . '/storage/cache/cached.php', "<?php // CACHE-MARKER\n");
        file_put_contents($src . '/storage/logs/app.log', 'APPLOG-MARKER');
        file_put_contents($src . '/storage/rate_limit/x.json', '{"n":1}');

        try {
            $console = new Console($src);
            $target = $root . '/myapp';
            ob_start();
            try {
                $code = $console->run(['siro', 'new', $target]);
            } finally {
                $output = (string) ob_get_clean();
            }

            $this->assertSame(0, $code, "new must exit 0, output: {$output}");
            foreach (['db.sqlite', 'data.db', 'debug.log', 'database/dump.sqlite',
                'storage/app/database.sqlite', 'storage/app/notes.txt', 'storage/cache/cached.php',
                'storage/logs/app.log', 'storage/rate_limit/x.json'] as $leak) {
                $this->assertFileDoesNotExist($target . '/' . $leak, "runtime file {$leak} leaked into the scaffold");
            }
            // Template content still copies, including authored translations.
            $this->assertFileExists($target . '/routes/api.php');
            $this->assertFileExists($target . '/composer.json');
            $this->assertFileExists($target . '/public/index.php');
            $this->assertFileExists($target . '/storage/lang/en/messages.php');
            // The generated .env is fresh, never the source's secrets.
            $env = (string) file_get_contents($target . '/.env');
            $this->assertStringNotContainsString('SOURCE-SECRET-MARKER', $env);
        } finally {
            $this->rrmdir($root);
        }
    }

    // ==================== C2: composer resolver ====================

    private static function loadResolver(): void
    {
        // Required lazily (not at file load) so the C7/C8 tests in this
        // file can still run — and fail — on a base tree where the
        // extracted resolver file does not exist yet.
        require_once dirname(__DIR__, 2) . '/scripts/release-check-composer.php';
    }

    private function saveEnv(): void
    {
        $this->savedEnv = [
            'PATH' => getenv('PATH'),
            'HOME' => getenv('HOME'),
            'COMPOSER' => getenv('COMPOSER'),
            'SERVER_HOME' => $_SERVER['HOME'] ?? false,
        ];
    }

    private function restoreEnv(): void
    {
        // saveEnv() is only called by the C2 resolver tests; the other
        // tests in this file never save, so there is nothing to restore —
        // and blindly "restoring" an empty snapshot would clear
        // PATH/HOME/COMPOSER from the environment for the rest of the
        // process (tearDown runs after every test).
        if ($this->savedEnv === []) {
            return;
        }
        foreach (['PATH' => 'PATH', 'HOME' => 'HOME', 'COMPOSER' => 'COMPOSER'] as $key => $name) {
            $value = $this->savedEnv[$key] ?? false;
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        if (($this->savedEnv['SERVER_HOME'] ?? false) === false) {
            unset($_SERVER['HOME']);
        } else {
            $_SERVER['HOME'] = $this->savedEnv['SERVER_HOME'];
        }
        $this->savedEnv = [];
    }

    /**
     * Build an isolated resolver fixture: a repo root (with composer.json),
     * a parent dir with a `bin/composer` stub, and fake bin dirs.
     *
     * @return array{root: string, repo: string, parentBin: string, fakeBin: string, emptyBin: string, home: string}
     */
    private function makeResolverFixture(): array
    {
        $root = sys_get_temp_dir() . '/siro_audit3_cli_c2_' . bin2hex(random_bytes(4));
        $repo = $root . '/repo';
        $fakeBin = $root . '/fakebin';
        $emptyBin = $root . '/emptybin';
        mkdir($repo, 0777, true);
        mkdir($fakeBin, 0777, true);
        mkdir($emptyBin, 0777, true);
        mkdir($root . '/bin', 0777, true);
        file_put_contents($repo . '/composer.json', '{}');
        // Ancestor stub that LOOKS like Composer — must never be selected.
        file_put_contents($root . '/bin/composer', "#!/bin/sh\necho 'Composer version 2.11.2 2026-11-10 10:09:37'\n");
        chmod($root . '/bin/composer', 0755);
        $home = $root . '/home';
        mkdir($home, 0777, true);
        return ['root' => $root, 'repo' => $repo, 'parentBin' => $root . '/bin/composer',
            'fakeBin' => $fakeBin, 'emptyBin' => $emptyBin, 'home' => $home];
    }

    private function writeComposerStub(string $path, bool $valid): void
    {
        $body = $valid
            ? "#!/bin/sh\necho 'Composer version 2.11.2 2026-11-10 10:09:37'\necho 'PHP version 8.4.28'\n"
            : "#!/bin/sh\necho STUB-COMPOSER-RAN\n";
        file_put_contents($path, $body);
        chmod($path, 0755);
    }

    public function testComposerResolverRejectsPathStub(): void
    {
        self::loadResolver();
        $this->saveEnv();
        $fx = $this->makeResolverFixture();
        try {
            $this->writeComposerStub($fx['fakeBin'] . '/composer', false);
            putenv('PATH=' . $fx['fakeBin'] . ':/usr/bin:/bin');
            putenv('HOME=' . $fx['home']);
            $_SERVER['HOME'] = $fx['home'];
            putenv('COMPOSER');

            $result = releaseCheckResolveComposer($fx['repo']);

            $this->assertNull($result['command'], 'a stub composer on PATH must not be trusted');
            $this->assertSame('', $result['source']);
            $this->assertContains($fx['fakeBin'] . '/composer', $result['rejected']);
        } finally {
            $this->rrmdir($fx['root']);
        }
    }

    public function testComposerResolverFailsLoudlyOnBadExplicitComposer(): void
    {
        self::loadResolver();
        $this->saveEnv();
        $fx = $this->makeResolverFixture();
        try {
            // A VALID composer exists on PATH — the bad $COMPOSER must still
            // fail loudly instead of silently falling through to it.
            $this->writeComposerStub($fx['fakeBin'] . '/composer', true);
            putenv('PATH=' . $fx['fakeBin'] . ':/usr/bin:/bin');
            putenv('HOME=' . $fx['home']);
            $_SERVER['HOME'] = $fx['home'];

            putenv('COMPOSER=/tmp/does-not-exist-composer');
            $result = releaseCheckResolveComposer($fx['repo']);
            $this->assertNull($result['command']);
            $this->assertNotNull($result['error']);
            $this->assertStringContainsString('$COMPOSER', (string) $result['error']);

            // Same for an existing but non-executable text file.
            $textFile = $fx['root'] . '/not-composer.txt';
            file_put_contents($textFile, "hello\n");
            putenv('COMPOSER=' . $textFile);
            $result = releaseCheckResolveComposer($fx['repo']);
            $this->assertNull($result['command']);
            $this->assertNotNull($result['error']);
            $this->assertStringContainsString('$COMPOSER', (string) $result['error']);
        } finally {
            $this->rrmdir($fx['root']);
        }
    }

    public function testComposerResolverWalkNeverLeavesRepo(): void
    {
        self::loadResolver();
        $this->saveEnv();
        $fx = $this->makeResolverFixture();
        try {
            putenv('PATH=' . $fx['emptyBin']);
            putenv('HOME=' . $fx['home']);
            $_SERVER['HOME'] = $fx['home'];
            putenv('COMPOSER');

            $result = releaseCheckResolveComposer($fx['repo']);

            $this->assertNull($result['command'], 'the ancestor stub must never be selected');
            $this->assertSame('', $result['source']);
            $checked = implode("\n", $result['checked']);
            $this->assertStringNotContainsString($fx['parentBin'], $checked);
        } finally {
            $this->rrmdir($fx['root']);
        }
    }

    public function testComposerResolverAcceptsRealComposer(): void
    {
        self::loadResolver();
        $this->saveEnv();
        $fx = $this->makeResolverFixture();
        try {
            $this->writeComposerStub($fx['fakeBin'] . '/composer', true);
            putenv('PATH=' . $fx['fakeBin'] . ':/usr/bin:/bin');
            putenv('HOME=' . $fx['home']);
            $_SERVER['HOME'] = $fx['home'];
            putenv('COMPOSER');

            $result = releaseCheckResolveComposer($fx['repo']);

            $this->assertNotNull($result['command']);
            $this->assertStringContainsString('composer on PATH', $result['source']);
            $this->assertNull($result['error']);
        } finally {
            $this->rrmdir($fx['root']);
        }
    }

    public function testComposerResolverFallsBackToWorkspaceShim(): void
    {
        self::loadResolver();
        // R3C-N9 chain: a clean shell with no composer on PATH must still
        // resolve via ~/workspace/bin/composer. The shim is a fixture
        // stub, not the real one: the old test hardcoded HOME=/home/hatch
        // and relied on the real shim existing there — and on /usr/bin:/bin
        // having no composer, which is false on CI runners (setup-php
        // installs composer to /usr/bin), so the PATH candidate won and
        // the fallback was never exercised.
        $this->saveEnv();
        $fx = $this->makeResolverFixture();
        try {
            $shimDir = $fx['home'] . '/workspace/bin';
            mkdir($shimDir, 0777, true);
            $this->writeComposerStub($shimDir . '/composer', true);
            // PATH with no composer anywhere (the fixture emptyBin only).
            putenv('PATH=' . $fx['emptyBin']);
            putenv('HOME=' . $fx['home']);
            $_SERVER['HOME'] = $fx['home'];
            putenv('COMPOSER');

            $result = releaseCheckResolveComposer($fx['repo']);

            $this->assertNotNull($result['command']);
            $this->assertSame($shimDir . '/composer', $result['source']);
        } finally {
            $this->rrmdir($fx['root']);
        }
    }
}
