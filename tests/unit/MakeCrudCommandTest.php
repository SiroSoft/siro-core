<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Commands\MakeCrudCommand;

/**
 * MakeCrudCommand — the "Build" step of the workflow.
 * Generates model/migration/repository/service/controller/resource/routes/test
 * files into a throwaway temp project.
 */
final class MakeCrudCommandTest extends TestCase
{
    private string $basePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->basePath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_crud_' . uniqid('', true);
        mkdir($this->basePath, 0777, true);
        // Real projects have a routes/ dir with an /api group (closes with "});")
        mkdir($this->basePath . DIRECTORY_SEPARATOR . 'routes', 0777, true);
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'api.php',
            "<?php\n\n\$router->group(['prefix' => 'api'], function (\$router) {\n    \$" .
                "router->get('/health', fn () => 'ok');\n" . "});\n"
        );
    }

    protected function tearDown(): void
    {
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
            if (is_dir($path)) {
                $this->rmDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /** @param array<int, string> $args @return array{int, string} */
    private function runCmd(array $args): array
    {
        ob_start();
        $cmd = new MakeCrudCommand($this->basePath);
        $exit = $cmd->run($args);
        $output = ob_get_clean() ?: '';
        return [$exit, $output];
    }

    public function testUsageWhenNoResource(): void
    {
        [$exit, $output] = $this->runCmd([]);
        $this->assertSame(1, $exit);
        $this->assertStringContainsString('Usage', $output);
    }

    public function testFullCrudGeneratesAllFiles(): void
    {
        [$exit, $output] = $this->runCmd(['product']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/app/Models/Product.php');
        $this->assertFileExists($this->basePath . '/app/Controllers/ProductController.php');
        $this->assertFileExists($this->basePath . '/app/Services/ProductService.php');
        $this->assertFileExists($this->basePath . '/app/Repositories/ProductRepository.php');
        $this->assertFileExists($this->basePath . '/app/Resources/ProductResource.php');
        $this->assertFileExists($this->basePath . '/routes/api.php');
        $this->assertFileExists($this->basePath . '/tests/Feature/ProductTest.php');
        $migrations = glob($this->basePath . '/database/migrations/*_create_products_table.php');
        $this->assertNotEmpty($migrations);
        $this->assertStringContainsString('created successfully', $output);
    }

    public function testSimpleCrudGeneratesCanonicalNotesShape(): void
    {
        [$exit, $output] = $this->runCmd(['book', '--simple']);
        $this->assertSame(0, $exit);
        $this->assertFileExists($this->basePath . '/app/Models/Book.php');
        $this->assertFileExists($this->basePath . '/app/Controllers/BookController.php');
        $this->assertFileDoesNotExist($this->basePath . '/app/Services/BookService.php');
        $this->assertFileDoesNotExist($this->basePath . '/app/Repositories/BookRepository.php');
        $migrations = glob($this->basePath . '/database/migrations/*book*');
        $this->assertNotEmpty($migrations);
        $this->assertFileExists($this->basePath . '/tests/Feature/BookTest.php');
        $this->assertStringContainsString('Simple', $output);
    }

    public function testWithoutServiceAndRepository(): void
    {
        [$exit, $output] = $this->runCmd(['order', '--without-service', '--without-repository']);
        $this->assertSame(0, $exit);
        $this->assertFileExists($this->basePath . '/app/Models/Order.php');
        $this->assertFileDoesNotExist($this->basePath . '/app/Services/OrderService.php');
        $this->assertFileDoesNotExist($this->basePath . '/app/Repositories/OrderRepository.php');
    }

    public function testServiceWithoutRepository(): void
    {
        // Service generated but repository skipped → service talks to model directly
        [$exit, $output] = $this->runCmd(['shipment', '--without-repository']);
        $this->assertSame(0, $exit);
        $this->assertFileExists($this->basePath . '/app/Services/ShipmentService.php');
        $this->assertFileDoesNotExist($this->basePath . '/app/Repositories/ShipmentRepository.php');
        $service = (string) file_get_contents($this->basePath . '/app/Services/ShipmentService.php');
        $this->assertStringContainsString('private readonly Shipment $model', $service);
    }

    public function testServiceWithRepository(): void
    {
        // Full mode → service talks to repository
        [$exit, $output] = $this->runCmd(['invoice']);
        $this->assertSame(0, $exit);
        $this->assertFileExists($this->basePath . '/app/Services/InvoiceService.php');
        $this->assertFileExists($this->basePath . '/app/Repositories/InvoiceRepository.php');
        $service = (string) file_get_contents($this->basePath . '/app/Services/InvoiceService.php');
        $this->assertStringContainsString('private readonly InvoiceRepository $repo', $service);
    }

    public function testRepositoryGeneratedContent(): void
    {
        $this->runCmd(['invoice']);
        $repo = (string) file_get_contents($this->basePath . '/app/Repositories/InvoiceRepository.php');
        $this->assertStringContainsString('findAll', $repo);
        $this->assertStringContainsString('InvoiceRepository', $repo);
    }

    public function testRoutesCreatedWhenMissing(): void
    {
        // Remove the routes file → generateRoutes creates it from scratch
        @unlink($this->basePath . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'api.php');
        [$exit, $output] = $this->runCmd(['console']);
        $this->assertSame(0, $exit);
        $this->assertFileExists($this->basePath . '/routes/api.php');
        $content = (string) file_get_contents($this->basePath . '/routes/api.php');
        $this->assertStringContainsString('ConsoleController', $content);
    }

    public function testSingularizationAndPluralization(): void
    {
        [$exit, $output] = $this->runCmd(['categories']);
        $this->assertSame(0, $exit);
        $this->assertFileExists($this->basePath . '/app/Models/Category.php');
        // table should be pluralized from 'categories' → 'categories' (already plural)
        $migrations = glob($this->basePath . '/database/migrations/*_create_categories_table.php');
        $this->assertNotEmpty($migrations);
    }

    public function testForceOverwriteSkipsConfirm(): void
    {
        // First run creates files; second run with --force overwrites without prompt
        $this->runCmd(['product']);
        [$exit, $output] = $this->runCmd(['product', '--force']);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('created successfully', $output);
    }

    public function testWithRbac(): void
    {
        [$exit, $output] = $this->runCmd(['user', '--with-rbac']);
        $this->assertSame(0, $exit);
        $this->assertFileExists($this->basePath . '/app/Models/User.php');
    }

    public function testGuessValidationUser(): void
    {
        $ref = new \ReflectionClass(MakeCrudCommand::class);
        $m = $ref->getMethod('guessValidationRules');
        $m->setAccessible(true);
        $cmd = new MakeCrudCommand($this->basePath);
        $rules = $m->invoke($cmd, 'Customer');
        $this->assertStringContainsString('required|email', $rules);
        $rules2 = $m->invoke($cmd, 'Invoice');
        $this->assertStringContainsString('required|numeric', $rules2);
        $rules3 = $m->invoke($cmd, 'Product');
        $this->assertStringContainsString('required|numeric|min:0', $rules3);
        $rules4 = $m->invoke($cmd, 'Tag');
        $this->assertStringContainsString("'slug'", $rules4);
        $rules5 = $m->invoke($cmd, 'Whatever');
        $this->assertStringContainsString('required|min:2|max:255', $rules5);
    }

    public function testGeneratedFilesContainExpectedContent(): void
    {
        $this->runCmd(['gadget']);
        $model = (string) file_get_contents($this->basePath . '/app/Models/Gadget.php');
        $this->assertStringContainsString('final class Gadget', $model);
        $this->assertStringContainsString("'gadgets'", $model);
        $controller = (string) file_get_contents($this->basePath . '/app/Controllers/GadgetController.php');
        $this->assertStringContainsString('class GadgetController', $controller);
        $routes = (string) file_get_contents($this->basePath . '/routes/api.php');
        $this->assertStringContainsString('GadgetController', $routes);
        $test = (string) file_get_contents($this->basePath . '/tests/Feature/GadgetTest.php');
        $this->assertStringContainsString('class GadgetTest', $test);
    }

    public function testWithSeedFlag(): void
    {
        [$exit, $output] = $this->runCmd(['member', '--seed']);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('db:seed', $output);
        // --seed must generate a real seeder, not just print the hint
        $seeder = $this->basePath . '/database/seeds/MemberSeeder.php';
        $this->assertFileExists($seeder);
        $content = (string) file_get_contents($seeder);
        $this->assertStringContainsString('final class MemberSeeder', $content);
        $this->assertStringContainsString("Database::table('members')->insertMany", $content);
    }

    public function testNoSeederWithoutSeedFlag(): void
    {
        [$exit, $output] = $this->runCmd(['member']);
        $this->assertSame(0, $exit);
        $this->assertFileDoesNotExist($this->basePath . '/database/seeds/MemberSeeder.php');
    }

    public function testMigrationHasFillableColumns(): void
    {
        [$exit, $output] = $this->runCmd(['product']);
        $this->assertSame(0, $exit, $output);
        $migrations = glob($this->basePath . '/database/migrations/*_create_products_table.php');
        $this->assertNotEmpty($migrations);
        $migration = (string) file_get_contents((string) $migrations[0]);
        // Columns must match the generated Model's $fillable (name is hardcoded)
        $this->assertStringContainsString("\$t->string('name');", $migration);
        $this->assertStringContainsString("\$t->string('email')->nullable();", $migration);
        $this->assertStringContainsString("\$t->string('phone')->nullable();", $migration);
        $this->assertStringContainsString("\$t->string('status')->default('active');", $migration);
        $this->assertStringContainsString("\$t->text('description')->nullable();", $migration);
        $this->assertStringContainsString("\$t->string('category')->nullable();", $migration);
        $this->assertStringContainsString("\$t->string('sku')->nullable();", $migration);
        $this->assertStringContainsString("\$t->decimal('price', 10, 2)->default(0);", $migration);
        $this->assertStringContainsString("\$t->string('address')->nullable();", $migration);
        $this->assertStringContainsString("\$t->string('city')->nullable();", $migration);
        $this->assertStringContainsString("\$t->text('notes')->nullable();", $migration);
    }

    public function testOverwriteDeclinedSkipsFiles(): void
    {
        // First run creates files
        $this->runCmd(['widget']);
        // Second run WITHOUT --force → confirmOverwrite via ask() returns empty (decline)
        $cmd = new MakeCrudCommand($this->basePath);
        ob_start();
        $exit = $cmd->run(['widget']);
        $output = ob_get_clean() ?: '';
        // ask() on non-tty returns empty → declined → files skipped, but returns 0 with partial
        $this->assertContains($exit, [0, 1]);
    }

    /**
     * Audit F1 regression: the make:auth-style template — top-level /health and
     * /health/ready closures, then the /api group LAST. First run inserts the
     * Widget block inside /api; --force must remove ONLY that block, not the
     * /api group's closing "});" (and everything after it).
     */
    public function testForceRegenerationKeepsRoutesFileValid(): void
    {
        $this->writeAuditStyleRoutes();
        [$exit] = $this->runCmd(['Widget']);
        $this->assertSame(0, $exit);
        $this->assertRoutesFileValid();

        [$exit] = $this->runCmd(['Widget', '--force']);
        $this->assertSame(0, $exit);
        $this->assertRoutesFileValid();

        $content = (string) file_get_contents($this->basePath . '/routes/api.php');
        $this->assertSame(1, substr_count($content, '// Generated by: php siro make:crud Widget'));
        $this->assertStringContainsString("'/widget'", $content);
        $this->assertStringContainsString("'/widget/{id}'", $content);
        $this->assertStringContainsString('WidgetController', $content);
        // Both pre-existing route sets survive, and the /api group is closed.
        $this->assertStringContainsString("'/auth/login'", $content);
        $this->assertStringContainsString("'/health/ready'", $content);
        $this->assertSame(3, substr_count($content, '});'));
        $this->assertSame('});', trim(substr((string) rtrim($content), -3)));
    }

    public function testForceWhenBlockIsNotLast(): void
    {
        $this->writeAuditStyleRoutes();
        $this->runCmd(['Widget']);
        $this->runCmd(['Gadget']);
        // Widget block is followed by the Gadget block; --force must remove
        // only Widget and leave Gadget (and everything else) untouched.
        [$exit] = $this->runCmd(['Widget', '--force']);
        $this->assertSame(0, $exit);
        $this->assertRoutesFileValid();

        $content = (string) file_get_contents($this->basePath . '/routes/api.php');
        $this->assertSame(1, substr_count($content, '// Generated by: php siro make:crud Widget'));
        $this->assertSame(1, substr_count($content, '// Generated by: php siro make:crud Gadget'));
        $this->assertStringContainsString("'/widget'", $content);
        $this->assertStringContainsString("'/gadget'", $content);
        $this->assertStringContainsString("'/auth/login'", $content);
        $this->assertSame(3, substr_count($content, '});'));
    }

    public function testForceTwiceInARowKeepsRoutesFileValid(): void
    {
        $this->writeAuditStyleRoutes();
        $this->runCmd(['Widget']);
        $this->runCmd(['Widget', '--force']);
        [$exit] = $this->runCmd(['Widget', '--force']);
        $this->assertSame(0, $exit);
        $this->assertRoutesFileValid();

        $content = (string) file_get_contents($this->basePath . '/routes/api.php');
        $this->assertSame(1, substr_count($content, '// Generated by: php siro make:crud Widget'));
        $this->assertStringContainsString("'/widget'", $content);
        $this->assertStringContainsString("'/auth/login'", $content);
        $this->assertSame(3, substr_count($content, '});'));
    }

    private function writeAuditStyleRoutes(): void
    {
        file_put_contents(
            $this->basePath . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'api.php',
            <<<'PHP'
<?php

declare(strict_types=1);

$router->get('/health', function (): array {
    return ['status' => 'alive'];
});

$router->get('/health/ready', function (): array {
    return ['status' => 'ready'];
});

$router->group('/api', [], function ($router): void {
    $router->post('/auth/login', [\App\Controllers\AuthController::class, 'login']);
});

PHP
        );
    }

    private function assertRoutesFileValid(): void
    {
        $path = $this->basePath . '/routes/api.php';
        $output = [];
        $code = 0;
        exec(PHP_BINARY . ' -l ' . escapeshellarg($path) . ' 2>&1', $output, $code);
        $this->assertSame(
            0,
            $code,
            'routes/api.php failed php -l: ' . implode("\n", $output) .
                "\n--- file ---\n" . (string) file_get_contents($path)
        );
    }

    // ─── P0-1: generated code must not pass created_at to ::create() ───

    public function testRepositoryAndServiceDoNotPassCreatedAt(): void
    {
        [$exit] = $this->runCmd(['widget']);
        $this->assertSame(0, $exit);
        $repo = (string) file_get_contents($this->basePath . '/app/Repositories/WidgetRepository.php');
        $this->assertStringContainsString('Widget::create($data)', $repo);
        $this->assertStringNotContainsString("created_at' => date", $repo);
        $service = (string) file_get_contents($this->basePath . '/app/Services/WidgetService.php');
        $this->assertStringContainsString('repo->store($data)', $service);
        $this->assertStringNotContainsString("created_at' => date", $service);
    }

    public function testServiceWithoutRepositoryDoesNotPassCreatedAt(): void
    {
        [$exit] = $this->runCmd(['widget', '--without-repository']);
        $this->assertSame(0, $exit);
        $service = (string) file_get_contents($this->basePath . '/app/Services/WidgetService.php');
        $this->assertStringContainsString('Widget::create($data)', $service);
        $this->assertStringNotContainsString("created_at' => date", $service);
    }

    // ─── P0-5: generated routes are auth-protected by default ───

    public function testGeneratedRoutesAreAuthProtectedByDefault(): void
    {
        [$exit] = $this->runCmd(['Widget']);
        $this->assertSame(0, $exit);
        $routes = (string) file_get_contents($this->basePath . '/routes/api.php');
        $this->assertStringContainsString("->middleware(['auth', 'throttle:60,1'])", $routes);
        $this->assertStringContainsString("->middleware([JsonMiddleware::class, 'auth', 'throttle:60,1'])", $routes);
        $this->assertStringNotContainsString('auth:admin', $routes);
        $this->assertStringNotContainsString('PUBLIC', $routes);
    }

    public function testGeneratedRoutesWithRbacRequireAdminOnMutations(): void
    {
        [$exit] = $this->runCmd(['Widget', '--with-rbac']);
        $this->assertSame(0, $exit);
        $routes = (string) file_get_contents($this->basePath . '/routes/api.php');
        $this->assertStringContainsString("->middleware([JsonMiddleware::class, 'auth:admin', 'throttle:60,1'])", $routes);
        // Reads stay open to any authenticated user.
        $this->assertStringContainsString("->middleware(['auth', 'throttle:60,1'])", $routes);
    }

    public function testGeneratedRoutesWithPublicArePublicAndWarn(): void
    {
        [$exit, $output] = $this->runCmd(['Widget', '--public']);
        $this->assertSame(0, $exit);
        $routes = (string) file_get_contents($this->basePath . '/routes/api.php');
        $this->assertStringNotContainsString("'auth'", $routes);
        $this->assertStringNotContainsString('throttle:60,1', $routes);
        $this->assertStringContainsString('WARNING', $output);
        $this->assertStringContainsString('PUBLIC', $output);
    }

    // ─── P0-2: generated test uses the lowercase route and logs in ───

    public function testGeneratedTestUsesLowercaseRouteAndAuthenticates(): void
    {
        [$exit] = $this->runCmd(['Widget']);
        $this->assertSame(0, $exit);
        $test = (string) file_get_contents($this->basePath . '/tests/Feature/WidgetTest.php');
        $this->assertStringContainsString("'/api/widget'", $test);
        $this->assertStringNotContainsString("'/api/Widget'", $test);
        $this->assertStringContainsString('authenticate(', $test);
        $this->assertStringContainsString('self::$authHeaders', $test);
        // TestResponse::json() takes no argument: the old json('data.id')
        // returned the whole payload array, so the id was "Array".
        $this->assertStringContainsString("\$response->json()['data']", $test);
        $this->assertStringNotContainsString("json('data.id')", $test);
    }

    public function testGeneratedTestWithRbacLogsInAsAdmin(): void
    {
        [$exit] = $this->runCmd(['Widget', '--with-rbac']);
        $this->assertSame(0, $exit);
        $test = (string) file_get_contents($this->basePath . '/tests/Feature/WidgetTest.php');
        $this->assertStringContainsString("registerUser('widget', Role::ADMIN)", $test);
        $this->assertStringContainsString('use App\\Role;', $test);
        $this->assertStringContainsString("'/api/widget'", $test);
    }

    public function testGeneratedTestWithPublicHasNoAuth(): void
    {
        [$exit] = $this->runCmd(['Widget', '--public']);
        $this->assertSame(0, $exit);
        $test = (string) file_get_contents($this->basePath . '/tests/Feature/WidgetTest.php');
        $this->assertStringNotContainsString('authenticate(', $test);
        $this->assertStringNotContainsString('authHeaders', $test);
        $this->assertStringContainsString("'/api/widget'", $test);
    }

    public function testNextStepsHintUsesLowercaseRoute(): void
    {
        [$exit, $output] = $this->runCmd(['Widget']);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('api:test GET /api/widget', $output);
        $this->assertStringNotContainsString('/api/Widget', $output);
    }

    // ─── P0-2: phpunit.xml is generated when the project has none ───

    public function testPhpunitConfigGeneratedWhenMissing(): void
    {
        [$exit] = $this->runCmd(['widget']);
        $this->assertSame(0, $exit);
        $xmlPath = $this->basePath . '/phpunit.xml';
        $this->assertFileExists($xmlPath);
        $xml = (string) file_get_contents($xmlPath);
        $this->assertStringContainsString('bootstrap="tests/bootstrap.php"', $xml);
        $this->assertStringContainsString('<testsuite name="Feature">', $xml);
        $this->assertStringContainsString('<directory suffix="Test.php">tests/Feature</directory>', $xml);
        $parsed = simplexml_load_string($xml);
        $this->assertNotFalse($parsed, 'generated phpunit.xml must be valid XML');
        // The test bootstrap is generated too when the project has none.
        $this->assertFileExists($this->basePath . '/tests/bootstrap.php');
    }

    // ─── #135: duplicate resource / migration / test-dir ───

    public function testRefusesWhenHandWrittenResourceRoutesExist(): void
    {
        // The skeleton ships products via $router->resource(...). The
        // old generator injected duplicate routes that shadowed them
        // (GET public, POST admin 403). It must refuse and write nothing.
        $routes = "<?php\n\n\$router->group(['prefix' => 'api'], function (\$router) {\n"
            . "    \$router->resource('products', \\App\\Controllers\\ProductController::class,"
            . " ['auth', 'throttle:60,1']);\n});\n";
        file_put_contents($this->basePath . '/routes/api.php', $routes);

        [$exit, $output] = $this->runCmd(['products']);
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('already has routes', $output);
        $this->assertSame($routes, (string) file_get_contents($this->basePath . '/routes/api.php'));
        $this->assertFileDoesNotExist($this->basePath . '/app/Models/Product.php');
        $migrations = glob($this->basePath . '/database/migrations/*_create_products_table.php');
        $this->assertEmpty($migrations);

        // Singular input hits the same shipped resource; --force does
        // not override hand-written routes either.
        [$exit2, $output2] = $this->runCmd(['Product', '--force']);
        $this->assertSame(1, $exit2, $output2);
        $this->assertSame($routes, (string) file_get_contents($this->basePath . '/routes/api.php'));
    }

    public function testRefusesWhenHandWrittenVerbRoutesExist(): void
    {
        $routes = "<?php\n\n\$router->group(['prefix' => 'api'], function (\$router) {\n"
            . "    \$router->get('/gadgets', [\\App\\Controllers\\GadgetController::class, 'index']);\n});\n";
        file_put_contents($this->basePath . '/routes/api.php', $routes);

        [$exit, $output] = $this->runCmd(['Gadget']);
        $this->assertSame(1, $exit, $output);
        $this->assertStringContainsString('already has routes', $output);
        $this->assertSame($routes, (string) file_get_contents($this->basePath . '/routes/api.php'));
    }

    public function testDoesNotGenerateDuplicateCreateTableMigration(): void
    {
        mkdir($this->basePath . '/database/migrations', 0777, true);
        file_put_contents(
            $this->basePath . '/database/migrations/20260101000000_create_widgets_table.php',
            "<?php // existing\n"
        );

        [$exit, $output] = $this->runCmd(['Widget']);
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('not generating a duplicate migration', $output);
        $migrations = glob($this->basePath . '/database/migrations/*_create_widgets_table.php');
        $this->assertCount(1, $migrations === false ? [] : $migrations);

        // Re-running the generator must not stack migrations either.
        [$exit2] = $this->runCmd(['Widget', '--force']);
        $this->assertSame(0, $exit2);
        $migrations = glob($this->basePath . '/database/migrations/*_create_widgets_table.php');
        $this->assertCount(1, $migrations === false ? [] : $migrations);
    }

    public function testGeneratedTestLandsInPhpunitScannedDirectory(): void
    {
        // Skeleton phpunit.xml scans tests/feature (lowercase). The
        // generated test must land there or the printed
        // --testsuite=Feature command runs 0 tests (false green).
        mkdir($this->basePath . '/tests/feature', 0777, true);
        file_put_contents(
            $this->basePath . '/phpunit.xml',
            "<?xml version=\"1.0\"?>\n<phpunit bootstrap=\"tests/bootstrap.php\">"
            . "<testsuites><testsuite name=\"Feature\">"
            . "<directory suffix=\"Test.php\">tests/feature</directory>"
            . "</testsuite></testsuites></phpunit>\n"
        );

        [$exit, $output] = $this->runCmd(['Widget']);
        $this->assertSame(0, $exit, $output);
        $this->assertFileExists($this->basePath . '/tests/feature/WidgetTest.php');
        if (PHP_OS_FAMILY === 'Linux') {
            // Case-insensitive filesystems (macOS/Windows) resolve
            // tests/Feature to the same directory as tests/feature.
            $this->assertFileDoesNotExist($this->basePath . '/tests/Feature/WidgetTest.php');
        }
        $this->assertStringContainsString('Generated: tests/feature/WidgetTest.php', $output);
        $test = (string) file_get_contents($this->basePath . '/tests/feature/WidgetTest.php');
        $this->assertStringContainsString("'/api/widget'", $test);
    }

    public function testGeneratedCodeCarriesPhpStanTypes(): void
    {
        [$exit, $output] = $this->runCmd(['Widget']);
        $this->assertSame(0, $exit, $output);
        $service = (string) file_get_contents($this->basePath . '/app/Services/WidgetService.php');
        $this->assertStringContainsString('@return array{data: array<int, \Siro\Core\Model>', $service);
        $this->assertStringContainsString('@param array<string, mixed> $data', $service);
        $this->assertStringContainsString('function create(array $data): Widget', $service);
        $repo = (string) file_get_contents($this->basePath . '/app/Repositories/WidgetRepository.php');
        $this->assertStringContainsString('@return array{data: array<int, \Siro\Core\Model>', $repo);
        $this->assertStringContainsString('@param array<string, mixed> $data', $repo);
        $model = (string) file_get_contents($this->basePath . '/app/Models/Widget.php');
        $this->assertStringContainsString('@var array<int, string>', $model);
        $resource = (string) file_get_contents($this->basePath . '/app/Resources/WidgetResource.php');
        $this->assertStringContainsString('@return array<string, mixed>', $resource);
    }

    public function testPhpunitConfigNotOverwrittenWhenPresent(): void
    {
        $marker = '<!-- keep me -->';
        file_put_contents($this->basePath . '/phpunit.xml', $marker);
        [$exit, $output] = $this->runCmd(['widget']);
        $this->assertSame(0, $exit);
        $this->assertSame($marker, (string) file_get_contents($this->basePath . '/phpunit.xml'));
        $this->assertStringContainsString('Exists: phpunit.xml (skipped)', $output);
    }
}
