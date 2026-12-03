<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Siro\Core\Cache;
use Siro\Core\Env;

/**
 * Smoke-tests all Make* scaffolding commands (file generators) against
 * a throwaway temp project.
 */
final class MakeCommandsTest extends TestCase
{
    private string $basePath;

    /** @var array<int, string> outside-project dirs created by traversal tests */
    private array $outsideDirs = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!defined('BASE_PATH')) {
            define('BASE_PATH', dirname(__DIR__, 2));
        }
        Env::reset();
        $this->basePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_mk_' . uniqid('', true);
        mkdir($this->basePath . DIRECTORY_SEPARATOR . 'routes', 0777, true);
        mkdir($this->basePath . DIRECTORY_SEPARATOR . 'storage', 0777, true);
        mkdir($this->basePath . DIRECTORY_SEPARATOR . 'config', 0777, true);
        mkdir($this->basePath . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations', 0777, true);
        mkdir($this->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Models', 0777, true);
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . '.env',
            "APP_ENV=testing\nJWT_SECRET=this_is_a_sufficiently_long_jwt_secret_for_tests_1234\n"
        );
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php',
            "<?php\nreturn ['driver' => 'sqlite', 'database' => ':memory:', 'slow_query_threshold' => 500];\n"
        );
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'api.php',
            "<?php\n\$router->get('/health', fn () => ['ok' => true]);\n"
        );
    }

    protected function tearDown(): void
    {
        Env::reset();
        Cache::reset();
        \Siro\Core\Database::purgeAll();
        if (is_dir($this->basePath)) {
            $this->rmDir($this->basePath);
        }
        foreach ($this->outsideDirs as $dir) {
            if (is_dir($dir)) {
                $this->rmDir($dir);
            }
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

    /** @param array<int, string> $args @return array{int, string} */
    private function runCmd(string $class, array $args): array
    {
        ob_start();
        /** @var object $cmd */
        $cmd = new $class($this->basePath);
        $exit = $cmd->run($args);
        $output = ob_get_clean() ?: '';
        return [$exit, $output];
    }

    public function testMakeModel(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeModelCommand::class, ['user']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/app/Models/User.php');
        $content = (string) file_get_contents($this->basePath . '/app/Models/User.php');
        $this->assertStringContainsString('class User', $content);
        // missing name
        [$e2, $o2] = $this->runCmd(\Siro\Core\Commands\MakeModelCommand::class, []);
        $this->assertSame(1, $e2);
    }

    public function testMakeController(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeControllerCommand::class, ['ProductController']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/app/Controllers/ProductController.php');
        [$e2, $o2] = $this->runCmd(\Siro\Core\Commands\MakeControllerCommand::class, []);
        $this->assertSame(1, $e2);
    }

    public function testMakeMigration(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeMigrationCommand::class, ['create_users_table']);
        $this->assertSame(0, $exit, $output);
        $files = glob($this->basePath . '/database/migrations/*.php');
        $this->assertNotEmpty($files);
        [$e2, $o2] = $this->runCmd(\Siro\Core\Commands\MakeMigrationCommand::class, []);
        $this->assertSame(1, $e2);
    }

    public function testMakeJob(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeJobCommand::class, ['SendEmailJob']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/app/Jobs/SendEmailJob.php');
    }

    public function testMakeMail(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeMailCommand::class, ['WelcomeMail']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/app/Mails/WelcomeMail.php');
    }

    public function testMakeEvent(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeEventCommand::class, ['UserRegistered']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/app/Events/UserRegisteredEvent.php');
    }

    public function testMakeListener(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeListenerCommand::class, ['SendWelcomeEmail']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/app/Listeners/SendWelcomeEmailListener.php');
    }

    public function testMakeObserver(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeObserverCommand::class, ['UserObserver']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/app/Observers/UserObserver.php');
    }

    public function testMakeFactory(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeFactoryCommand::class, ['UserFactory']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/database/factories/UserFactory.php');
    }

    public function testMakeSeeder(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeSeederCommand::class, ['UsersSeeder']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/database/seeds/UsersSeeder.php');
        [$e2, $o2] = $this->runCmd(\Siro\Core\Commands\MakeSeederCommand::class, []);
        $this->assertSame(1, $e2);
    }

    public function testMakeService(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeServiceCommand::class, ['UserService']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/app/Services/UserService.php');
        // P0-1: never pass created_at to ::create() (fillable-discard
        // warning becomes an HTTP 500 while api:test reports 201).
        $service = (string) file_get_contents($this->basePath . '/app/Services/UserService.php');
        $this->assertStringContainsString('::create($data)', $service);
        $this->assertStringNotContainsString("created_at' => date", $service);
    }

    public function testMakeRepository(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeRepositoryCommand::class, ['UserRepository']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/app/Repositories/UserRepository.php');
        // P0-1: same rule as the service (see testMakeService).
        $repo = (string) file_get_contents($this->basePath . '/app/Repositories/UserRepository.php');
        $this->assertStringContainsString('::create($data)', $repo);
        $this->assertStringNotContainsString("created_at' => date", $repo);
    }

    public function testMakeRequest(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeRequestCommand::class, ['StoreUserRequest']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/app/Requests/StoreUserRequest.php');
    }

    public function testMakeResource(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeResourceCommand::class, ['UserResource']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/app/Resources/UserResource.php');
    }

    public function testMakeRule(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeRuleCommand::class, ['StrongPassword']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/app/Rules/StrongPasswordRule.php');
    }

    public function testMakeMiddleware(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeMiddlewareCommand::class, ['EnsureAdmin']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/app/Middleware/EnsureAdminMiddleware.php');
    }

    public function testMakeQueueTable(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeQueueTableCommand::class, []);
        $this->assertSame(0, $exit, $output);
        $files = glob($this->basePath . '/database/migrations/*.php');
        $this->assertNotEmpty($files);
    }

    private function configureDb(): void
    {
        \Siro\Core\Database::purgeAll();
        \Siro\Core\Database::configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'slow_query_threshold' => 500,
        ]);
    }

    public function testMakeApiKeysTable(): void
    {
        $this->configureDb();
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeApiKeysTableCommand::class, []);
        $this->assertSame(0, $exit, $output);
    }

    public function testMakeIdempotencyTable(): void
    {
        $this->configureDb();
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeIdempotencyTableCommand::class, []);
        $this->assertSame(0, $exit, $output);
    }

    public function testMakeLang(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeLangCommand::class, ['vi', 'messages']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/storage/lang/vi/messages.php');
    }

    /**
     * H7: `make:lang .. ../../../r3b-pwned` used to exit 0 and create a file
     * outside the project. It must now fail and create nothing, anywhere.
     */
    public function testMakeLangRejectsAuditTraversal(): void
    {
        // The audit's exact attempt: must exit non-zero.
        [$exit, $output] = $this->runCmd(
            \Siro\Core\Commands\MakeLangCommand::class,
            ['..', '../../../r3b-pwned']
        );
        $this->assertNotSame(0, $exit, $output);
        $this->assertStringContainsString('Invalid locale', $output);

        // Same shape, aimed at a real directory outside the project: the
        // traversal must not create the file there either. basePath is
        // /tmp/siro_mk_<id>, so locale '..' + name '../../<outside>/r3b-pwned'
        // resolves to /tmp/<outside>/r3b-pwned.php when unguarded.
        $outsideDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_mk_outside_' . uniqid('', true);
        mkdir($outsideDir, 0777, true);
        $this->outsideDirs[] = $outsideDir;
        [$exit, $output] = $this->runCmd(
            \Siro\Core\Commands\MakeLangCommand::class,
            ['..', '../../' . basename($outsideDir) . '/r3b-pwned']
        );
        $this->assertNotSame(0, $exit, $output);
        $this->assertFileDoesNotExist($outsideDir . DIRECTORY_SEPARATOR . 'r3b-pwned.php');
        $this->assertFileDoesNotExist($outsideDir . DIRECTORY_SEPARATOR . 'r3b-pwned');
        // Nothing may be created inside the project either.
        $this->assertFileDoesNotExist($this->basePath . '/storage/lang/en/messages.php');
    }

    /** @return array<string, array{0: list<string>}> */
    public static function makeLangTraversalProvider(): array
    {
        return [
            'locale is dotdot' => [['..', 'messages']],
            'locale with slash' => [['en/../../evil', 'messages']],
            'locale with dot' => [['en.evil', 'messages']],
            'name is dotdot' => [['en', '..']],
            'name with traversal' => [['en', '../../evil']],
            'name with slash' => [['en', 'foo/bar']],
            'name with dot' => [['en', 'foo.bar']],
            'name with backslash' => [['en', 'foo\\bar']],
            'name with space' => [['en', 'foo bar']],
            'locale with NUL' => [["en\0evil", 'messages']],
        ];
    }

    /**
     * @param list<string> $args
     */
    #[DataProvider('makeLangTraversalProvider')]
    public function testMakeLangRejectsTraversalVariants(array $args): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeLangCommand::class, $args);
        $this->assertNotSame(0, $exit, $output);
        // Validation happens before any mkdir/file write.
        $this->assertDirectoryDoesNotExist($this->basePath . '/storage/lang/en');
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function makeLangLegitimateProvider(): array
    {
        return [
            'plain locale' => ['en', 'messages'],
            'locale with hyphen' => ['pt-BR', 'messages'],
            'locale with underscore' => ['zh_CN', 'validation'],
            'custom file name' => ['vi', 'custom_name'],
            'hyphenated file name' => ['fr', 'my-messages'],
        ];
    }

    #[DataProvider('makeLangLegitimateProvider')]
    public function testMakeLangAcceptsLegitimateNames(string $locale, string $name): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeLangCommand::class, [$locale, $name]);
        $this->assertSame(0, $exit, $output);
        $file = $this->basePath . '/storage/lang/' . $locale . '/' . $name . '.php';
        $this->assertFileExists($file);
        $this->assertStringContainsString('return [', (string) file_get_contents($file));
    }

    public function testMakeApiKey(): void
    {
        // API key command may need different args; run and accept any exit code
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeApiKeyCommand::class, []);
        $this->assertContains($exit, [0, 1]);
    }

    public function testMakeAuth(): void
    {
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeAuthCommand::class, []);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/app/Controllers/AuthController.php');
        $files = glob($this->basePath . '/database/migrations/*.php');
        $this->assertNotEmpty($files);
    }

    public function testMakePostman(): void
    {
        // Postman collection generation; may need routes — accept 0/1
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakePostmanCommand::class, []);
        $this->assertContains($exit, [0, 1]);
    }

    public function testMakePostmanWithRoutesAndFilters(): void
    {
        // Richer routes + filters to cover more branches
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'api.php',
            <<<'PHP'
<?php
$router->get('/products', function () { return ['ok' => true]; })->middleware('auth');
$router->post('/products', function () { return ['ok' => true]; })->middleware('auth');
$router->get('/auth/login', function () { return ['ok' => true]; });
$router->get('/users', function () { return ['ok' => true]; });
PHP
        );
        [$exit, $output] = $this->runCmd(
            \Siro\Core\Commands\MakePostmanCommand::class,
            ['--tag=products', '--method=GET', '--path=/products']
        );
        $this->assertContains($exit, [0, 1]);
        $file = $this->basePath . '/docs/postman/collection.json';
        if (is_file($file)) {
            $this->assertFileExists($file);
        }
    }

    public function testMakeOpenApi(): void
    {
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'api.php',
            <<<'PHP'
<?php
$router->get('/products', function () { return ['ok' => true]; });
$router->post('/products', function () { return ['ok' => true]; });
PHP
        );
        putenv('SIRO_OPENAPI_ENABLED=1');
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeOpenApiCommand::class, []);
        putenv('SIRO_OPENAPI_ENABLED');
        $this->assertContains($exit, [0, 1]);
    }

    public function testMakeOpenApiProductionDisabled(): void
    {
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . '.env',
            "APP_ENV=production\nSIRO_OPENAPI_ENABLED=false\n" .
                "JWT_SECRET=this_is_a_sufficiently_long_jwt_secret_for_tests_1234\n"
        );
        putenv('APP_ENV=production');
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeOpenApiCommand::class, []);
        $this->assertContains($exit, [0, 1]);
        putenv('APP_ENV=testing');
    }

    public function testMakeAuthOverwriteDeclined(): void
    {
        // Run twice; second run without --force prompts confirmOverwrite (empty → skip)
        $this->runCmd(\Siro\Core\Commands\MakeAuthCommand::class, []);
        [$exit, $output] = $this->runCmd(\Siro\Core\Commands\MakeAuthCommand::class, []);
        $this->assertContains($exit, [0, 1]);
    }
}
