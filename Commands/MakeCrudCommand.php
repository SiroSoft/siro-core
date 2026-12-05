<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

final class MakeCrudCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport {
        confirmOverwrite as traitConfirmOverwrite;
    }

    private bool $forceOverwrite = false;
    private bool $withRbac = false;
    private bool $isPublic = false;

    /** @var list<string> files skipped because they already exist (F10) */
    private array $skippedFiles = [];

    public function __construct(private readonly string $basePath)
    {
    }

    /**
     * Record an already-exists skip (F10). A skip is NOT a failure: the
     * command still succeeds when the migration and routes were written.
     */
    private function recordSkip(string $relativePath): bool
    {
        $this->skippedFiles[] = $relativePath;
        $this->write('Skipped: ' . $relativePath);
        return true;
    }

    protected function confirmOverwrite(string $basePath, string $path): bool
    {
        return $this->forceOverwrite ? true : $this->traitConfirmOverwrite($basePath, $path);
    }

    /** @param array<int, string> $args */
    public function run(array $args): int
    {
        $resource = trim((string) ($args[0] ?? ''));

        if ($resource === '') {
            $this
                ->write('Usage: php siro make:crud <name> [--seed] [--simple] [--force] [--with-rbac] [--public] ' .
                '[--without-service] [--without-repository]');
            return 1;
        }

        // R1C-N5: validate the RAW name before studly()/normalize
        // mangling — mangling silently turned '../Evil' into 'Evil'
        // (exit 0, file written). Safety must not rest on mangling.
        if (!$this->requireSafeGeneratorName($resource, 'CRUD resource', 'php siro make:crud Product')) {
            return 1;
        }

        $this->forceOverwrite = in_array('--force', $args, true);
        $isSimple = in_array('--simple', $args, true);
        $withSeed = in_array('--seed', $args, true);
        $withRbac = in_array('--with-rbac', $args, true);
        $this->withRbac = $withRbac;
        // P0-5: generated routes are auth + throttle protected by default
        // (like the template's products resource). --public keeps the old
        // fully-public routes and prints a warning instead.
        $this->isPublic = in_array('--public', $args, true);
        if ($this->isPublic && $withRbac) {
            $this->warn('--public was passed: --with-rbac is ignored, routes stay public.');
        }
        $resourceLower = strtolower($resource);
        $model = ucfirst($this->studly($this->singular($resource)));
        $classBase = $model;

        // Audit #3 R1C-C7: the model/controller/resource/service/repository
        // class names all derive from $model — reject names that would emit
        // unparseable PHP before generating anything.
        if (!$this->requireValidClassName($model, 'Model', 'php siro make:crud Product')) {
            return 1;
        }
        $controllerClass = $model . 'Controller';
        $resourceClass = $model . 'Resource';
        $table = $this->plural(strtolower($resource));

        // --simple is the canonical, copy-runnable module. Explicit opt-outs
        // remain available for genuinely small endpoints.
        $withoutService = $isSimple || in_array('--without-service', $args, true);
        $withoutRepository = $isSimple || in_array('--without-repository', $args, true);

        $serviceName = str_replace('Resource', 'Service', $resourceClass);
        $repoName = str_replace('Resource', 'Repository', $resourceClass);

        // #135: never shadow an existing resource. When routes/api.php
        // already serves this resource with hand-written routes (the
        // skeleton ships `products` that way), injecting a second route
        // set silently replaced the originals: GET became public and
        // POST with an admin token 403'd. Refuse before generating
        // anything — including with --force, which only overwrites
        // files/routes this generator itself created (marker present).
        if ($this->hasHandWrittenRoutes($resourceLower, $table)) {
            $this->error(
                'Resource "' . $resourceLower . '" already has routes in routes/api.php. ' .
                'Refusing to generate a duplicate CRUD that would shadow them.'
            );
            $this->write('  Pick a different resource name, or remove the existing routes first.');
            return 1;
        }

        $mode = $isSimple ? 'Simple' : 'Full';
        $this->write("Generating {$mode} CRUD for: {$resource}");
        $this->write('');

        $ok = true;
        $migrationOk = false;
        $routesOk = false;

        // 1. Model
        if (!$this->generateModel($model, $table)) {
            $ok = false;
        }

        // 2. Migration
        if (!$this->generateMigration($table, $model)) {
            $ok = false;
        } else {
            $migrationOk = true;
        }

        // 3. Repository (skip in simple mode)
        if (!$withoutRepository) {
            if (!$this->generateRepository($repoName, $model, $table)) {
                $ok = false;
            }
        }

        // 4. Service (skip in simple mode)
        if (!$withoutService) {
            if (!$this->generateService($serviceName, $model, $repoName, $withoutRepository)) {
                $ok = false;
            }
        }

        // 5. Controller
        if (!$this->generateController($controllerClass, $model, $resourceClass, $serviceName, $withoutService)) {
            $ok = false;
        }

        // 6. Resource (needed by both simple and full controllers)
        if (!$this->generateResource($resourceClass)) {
            $ok = false;
        }

        // 7. Routes
        if (!$this->generateRoutes($resource, $controllerClass)) {
            $ok = false;
        } else {
            $routesOk = true;
        }

        // 8. Feature test
        if (!$this->generateTest($resource, $model)) {
            $ok = false;
        }

        // 9. PHPUnit config (P0-2): a generated project has no phpunit.xml,
        // so the "Next steps" phpunit command, `php siro test` and
        // `composer test` all failed out of the box. Generate one when the
        // project has none.
        if (!$this->generatePhpunitConfig()) {
            $ok = false;
        }

        // 9. Seeder (only with --seed)
        if ($withSeed) {
            if (!$this->generateSeeder($model, $table)) {
                $ok = false;
            }
        }

        $this->write('');
        if ($ok) {
            $this->write('');
            $this->success(str_repeat('═', 54));
            $this->success($mode . ' CRUD — ' . $classBase . ' created successfully!');
            $this->success(str_repeat('═', 54));
            $this->write('');
            $this->write('  Next steps:');
            $this->write('');
            $step = 1;
            {
                $this->write('  ' . $step . '. Run migration:');
                $this->write('     php siro migrate');
                $this->write('');
                $step++;
            if ($withSeed) {
                $this->write('     php siro db:seed');
                $this->write('');
            }
            }
            $this->write('  ' . $step . '. Start dev server:');
            $this->write('     php siro serve');
            $this->write('');
            $step++;
            $this->write('  ' . $step . '. Test API:');
            $this->write('     php siro api:test GET /api/' . $resourceLower);
            $this->write('     php siro api:test POST /api/' . $resourceLower . ' --body name="test"');
            $this->write('');
            $step++;
            $this->write('  ' . $step . '. Debug request:');
            $this->write('     php siro debug:last');
            $this->write('     php siro log:trace <trace_id>');
            $this->write('     php siro log:replay <trace_id>');
            $this->write('');
            $this->write('  ' . str_repeat('-', 54));
            $this->write('  Need help? → php siro list');
        } elseif ($migrationOk && $routesOk && $this->skippedFiles !== []) {
            // F10: partial success — migration + routes landed, only
            // already-existing files were skipped. That is a success,
            // with the skipped files listed as a warning.
            $this->write('');
            $this->warn(
                'Partial success: migration and routes were written, but some files were skipped (already exist).'
            );
            foreach ($this->skippedFiles as $skipped) {
                $this->write('  Skipped: ' . $skipped);
            }
            $this->write('  Use --force to overwrite.');
        } elseif ($this->skippedFiles !== []) {
            $this->write('Some files were skipped (already exist). Use --force to overwrite.');
        } else {
            $this->write('CRUD generation failed. See the errors above.');
        }

        if ($ok) {
            return 0;
        }
        // F10: migration + routes succeeded, only skips otherwise.
        if ($migrationOk && $routesOk && $this->skippedFiles !== []) {
            return 0;
        }
        return 1;
    }

    private function generateModel(string $model, string $table): bool
    {
        $path = $this
            ->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Models' . DIRECTORY_SEPARATOR . $model .
            '.php';

        if (is_file($path) && !$this->confirmOverwrite($this->basePath, $path)) {
            return $this->recordSkip('app/Models/' . $model . '.php');
        }

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        file_put_contents($path, <<<PHP
<?php

declare(strict_types=1);

namespace App\Models;

use Siro\Core\Model;

final class {$model} extends Model
{
    protected string \$table = '{$table}';

    /** @var array<int, string> */
    protected array \$hidden = [];

    /** @var array<string, string> */
    protected array \$casts = [
        'id' => 'int',
    ];

    /** @var array<int, string> */
    protected array \$fillable = [
        'name', 'email', 'phone', 'status',
        'description', 'category', 'sku', 'price',
        'address', 'city', 'notes',
    ];
}

PHP);
        $this->write('Generated: app/Models/' . $model . '.php');
        return true;
    }

    private function generateMigration(string $table, string $model): bool
    {
        $dir = $this->basePath . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'migrations';
        $timestamp = date('YmdHis');
        $filename = $timestamp . '_create_' . $table . '_table.php';
        $path = $dir . DIRECTORY_SEPARATOR . $filename;

        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        // #135: a second create_{table}_table migration is never right —
        // re-running make:crud (or running it on a shipped resource)
        // used to stack duplicates that migrate then had to swallow.
        $existing = glob($dir . DIRECTORY_SEPARATOR . '*_create_' . $table . '_table.php');
        if (is_array($existing) && $existing !== []) {
            $this->warn(
                'Skipped: database/migrations/' . basename($existing[0]) .
                ' already creates table "' . $table . '"; not generating a duplicate migration.'
            );
            return true;
        }

        $columns = $this->detectColumns($model);

        file_put_contents($path, <<<PHP
<?php

declare(strict_types=1);

use Siro\Core\Schema;
use Siro\Core\DB\Blueprint;

return new class {
    public function up(): void
    {
        Schema::create('{$table}', function (Blueprint \$t) {
            \$t->id();
            \$t->string('name');
            {$columns}
            \$t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::drop('{$table}');
    }
};

PHP);
        $this->write('Generated: database/migrations/' . $filename);
        $this->write('  Run: php siro migrate');
        return true;
    }

    private function detectColumns(string $model): string
    {
        // Columns matching the generated Model's $fillable (see generateModel).
        // 'name' is already emitted by the migration template, so it is not
        // repeated here. Every other fillable field gets a column, otherwise
        // the generated controller's store/update would fail on unknown columns.
        $lines = [
            "\$t->string('email')->nullable();",
            "\$t->string('phone')->nullable();",
            "\$t->string('status')->default('active');",
            "\$t->text('description')->nullable();",
            "\$t->string('category')->nullable();",
            "\$t->string('sku')->nullable();",
            "\$t->decimal('price', 10, 2)->default(0);",
            "\$t->string('address')->nullable();",
            "\$t->string('city')->nullable();",
            "\$t->text('notes')->nullable();",
        ];

        return implode("\n            ", $lines);
    }

    private function generateSeeder(string $model, string $table): bool
    {
        $className = $model . 'Seeder';
        $path = $this
            ->basePath . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'seeds' . DIRECTORY_SEPARATOR .
            $className . '.php';

        if (is_file($path) && !$this->confirmOverwrite($this->basePath, $path)) {
            return $this->recordSkip('database/seeds/' . $className . '.php');
        }

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        file_put_contents($path, <<<PHP
<?php

declare(strict_types=1);

use Siro\Core\Database;

final class {$className}
{
    public function run(): void
    {
        \$now = date('Y-m-d H:i:s');

        Database::table('{$table}')->insertMany([
            ['name' => 'Sample {$model} 1', 'email' => 'sample1@example.com', 'status' => 'active', 'created_at' => \$now, 'updated_at' => \$now],
            ['name' => 'Sample {$model} 2', 'email' => 'sample2@example.com', 'status' => 'active', 'created_at' => \$now, 'updated_at' => \$now],
            ['name' => 'Sample {$model} 3', 'email' => 'sample3@example.com', 'status' => 'inactive', 'created_at' => \$now, 'updated_at' => \$now],
        ]);
    }
}

PHP);
        $this->write('Generated: database/seeds/' . $className . '.php');
        return true;
    }

    private function generateController(
        string $class,
        string $model,
        string $resource,
        string $serviceName,
        bool $withoutService
    ): bool {
        $path = $this
            ->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Controllers' . DIRECTORY_SEPARATOR .
            $class . '.php';

        if (is_file($path) && !$this->confirmOverwrite($this->basePath, $path)) {
            return $this->recordSkip('app/Controllers/' . $class . '.php');
        }

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        $rules = $this->guessValidationRules($model);

        if ($withoutService) {
            // Controller -> Model directly
            file_put_contents($path, $this->controllerWithModel($class, $model, $resource, $rules));
        } else {
            // Controller -> Service -> Model
            file_put_contents($path, $this->controllerWithService($class, $model, $resource, $serviceName, $rules));
        }
        $this->write('Generated: app/Controllers/' . $class . '.php');
        return true;
    }

    private function controllerWithModel(string $class, string $model, string $resource, string $rules): string
    {
        return <<<PHP
<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Models\\{$model};
use App\Resources\\{$resource};
use Siro\Core\Request;
use Siro\Core\Response;

final class {$class}
{
    public function index(Request \$request): Response
    {
        \$result = {$model}::query()->orderBy('id', 'DESC')->paginate(\$request->queryInt('per_page', 20), \$request->queryInt('page', 1));
        return Response::paginated({$resource}::collection(\$result['data']), \$result['meta'], '{$model} list');
    }

    public function show(Request \$request): Response
    {
        \$idParam = \$request->param('id');
        \$id = is_numeric(\$idParam) ? (int) \$idParam : 0;
        if (\$id <= 0) return Response::error('Invalid id', 422);
        \$item = {$model}::find(\$id);
        if (\$item === null) return Response::error('{$model} not found', 404);
        return Response::success({$resource}::make(\$item), '{$model} detail');
    }

    public function store(Request \$request): Response
    {
        \$data = \$request->validate([{$rules}]);
        \$item = {$model}::create(\$data);
        return Response::created({$resource}::make(\$item), '{$model} created');
    }

    public function update(Request \$request): Response
    {
        \$idParam = \$request->param('id');
        \$id = is_numeric(\$idParam) ? (int) \$idParam : 0;
        if (\$id <= 0) return Response::error('Invalid id', 422);
        \$item = {$model}::find(\$id);
        if (\$item === null) return Response::error('{$model} not found', 404);
        \$item->update(\$request->validate([{$rules}]));
        return Response::success({$resource}::make(\$item), '{$model} updated');
    }

    public function delete(Request \$request): Response
    {
        \$idParam = \$request->param('id');
        \$id = is_numeric(\$idParam) ? (int) \$idParam : 0;
        if (\$id <= 0) return Response::error('Invalid id', 422);
        \$item = {$model}::find(\$id);
        if (\$item === null) return Response::error('{$model} not found', 404);
        \$item->delete();
        return Response::success(null, '{$model} deleted');
    }
}
PHP;
    }

    private function controllerWithService(
        string $class,
        string $model,
        string $resource,
        string $serviceName,
        string $rules
    ): string {
        return <<<PHP
<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Services\\{$serviceName};
use App\Resources\\{$resource};
use Siro\Core\Request;
use Siro\Core\Response;

final class {$class}
{
    public function __construct(private readonly {$serviceName} \$service)
    {
    }

    public function index(Request \$request): Response
    {
        \$result = \$this->service->getAll(\$request->queryInt('page', 1), \$request->queryInt('per_page', 20));
        return Response::paginated({$resource}::collection(\$result['data']), \$result['meta'], '{$model} list');
    }

    public function show(Request \$request): Response
    {
        \$idParam = \$request->param('id');
        \$id = is_numeric(\$idParam) ? (int) \$idParam : 0;
        if (\$id <= 0) return Response::error('Invalid id', 422);
        \$item = \$this->service->getById(\$id);
        if (\$item === null) return Response::error('{$model} not found', 404);
        return Response::success({$resource}::make(\$item), '{$model} detail');
    }

    public function store(Request \$request): Response
    {
        \$item = \$this->service->create(\$request->validate([{$rules}]));
        return Response::created({$resource}::make(\$item), '{$model} created');
    }

    public function update(Request \$request): Response
    {
        \$idParam = \$request->param('id');
        \$id = is_numeric(\$idParam) ? (int) \$idParam : 0;
        if (\$id <= 0) return Response::error('Invalid id', 422);
        \$item = \$this->service->update(\$id, \$request->validate([{$rules}]));
        if (\$item === null) return Response::error('{$model} not found', 404);
        return Response::success({$resource}::make(\$item), '{$model} updated');
    }

    public function delete(Request \$request): Response
    {
        \$idParam = \$request->param('id');
        \$id = is_numeric(\$idParam) ? (int) \$idParam : 0;
        if (\$id <= 0) return Response::error('Invalid id', 422);
        return \$this->service->delete(\$id)
            ? Response::success(null, '{$model} deleted')
            : Response::error('{$model} not found', 404);
    }
}
PHP;
    }

    private function guessValidationRules(string $model): string
    {
        $name = strtolower($model);
        $rules = [];

        if (str_contains($name, 'user') || str_contains($name, 'customer') || str_contains($name, 'person')) {
            $rules[] = "'name' => 'required|min:2|max:100'";
            $rules[] = "'email' => 'required|email'";
        } elseif (str_contains($name, 'order') || str_contains($name, 'invoice')) {
            $rules[] = "'customer_id' => 'required|integer'";
            $rules[] = "'total' => 'required|numeric|min:0'";
        } elseif (str_contains($name, 'product') || str_contains($name, 'item')) {
            $rules[] = "'name' => 'required|min:2|max:200'";
            $rules[] = "'price' => 'required|numeric|min:0'";
        } elseif (str_contains($name, 'category') || str_contains($name, 'tag')) {
            $rules[] = "'name' => 'required|min:2|max:100'";
            $rules[] = "'slug' => 'required|min:2|max:100'";
        } else {
            $rules[] = "'name' => 'required|min:2|max:255'";
        }

        return implode(",\n            ", $rules);
    }

    private function generateService(
        string $serviceName,
        string $model,
        string $repoName,
        bool $withoutRepository
    ): bool {
        $path = $this->basePath . '/app/Services/' . $serviceName . '.php';
        if (is_file($path) && !$this->confirmOverwrite($this->basePath, $path)) {
            return $this->recordSkip('app/Services/' . $serviceName . '.php');
        }
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        if ($withoutRepository) {
            // Service -> Model directly
            file_put_contents($path, <<<PHP
<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\\{$model};

final class {$serviceName}
{
    public function __construct(private readonly {$model} \$model)
    {
    }

    /** @return array{data: array<int, \Siro\Core\Model>, meta: array{page: int, per_page: int, total: int, last_page: int}} */
    public function getAll(int \$page = 1, int \$perPage = 20): array
    {
        return {$model}::query()->orderBy('id', 'DESC')->paginate(\$perPage, \$page);
    }

    public function getById(int \$id): ?{$model}
    {
        return {$model}::find(\$id);
    }

    /** @param array<string, mixed> \$data */
    public function create(array \$data): {$model}
    {
        // P0-1: the model auto-manages created_at/updated_at itself.
        // Passing created_at explicitly used to trigger a fillable-discard
        // warning, which the HTTP runtime turns into a 500 while api:test
        // reported 201 (false-green). Keep ::create() to validated data only.
        return {$model}::create(\$data);
    }

    /** @param array<string, mixed> \$data */
    public function update(int \$id, array \$data): ?{$model}
    {
        \$item = {$model}::find(\$id);
        if (\$item === null) return null;
        \$item->update(\$data);
        return \$item;
    }

    public function delete(int \$id): bool
    {
        \$item = {$model}::find(\$id);
        return \$item !== null && (bool) \$item->delete();
    }
}

PHP);
        } else {
            // Service -> Repository -> Model
            file_put_contents($path, <<<PHP
<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\\{$repoName};
use App\Models\\{$model};

final class {$serviceName}
{
    public function __construct(private readonly {$repoName} \$repo)
    {
    }

    /** @return array{data: array<int, \Siro\Core\Model>, meta: array{page: int, per_page: int, total: int, last_page: int}} */
    public function getAll(int \$page = 1, int \$perPage = 20): array
    {
        return \$this->repo->findAll(\$page, \$perPage);
    }

    public function getById(int \$id): ?{$model}
    {
        return \$this->repo->findById(\$id);
    }

    /** @param array<string, mixed> \$data */
    public function create(array \$data): {$model}
    {
        return \$this->repo->store(\$data);
    }

    /** @param array<string, mixed> \$data */
    public function update(int \$id, array \$data): ?{$model}
    {
        return \$this->repo->update(\$id, \$data);
    }

    public function delete(int \$id): bool
    {
        return \$this->repo->destroy(\$id);
    }
}

PHP);
        }
        $this->write('Generated: app/Services/' . $serviceName . '.php');
        return true;
    }

    private function generateRepository(string $repoName, string $model, string $table): bool
    {
        $path = $this->basePath . '/app/Repositories/' . $repoName . '.php';
        if (is_file($path) && !$this->confirmOverwrite($this->basePath, $path)) {
            return $this->recordSkip('app/Repositories/' . $repoName . '.php');
        }
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents($path, <<<PHP
<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\\{$model};

final class {$repoName}
{
    /** @return array{data: array<int, \Siro\Core\Model>, meta: array{page: int, per_page: int, total: int, last_page: int}} */
    public function findAll(int \$page = 1, int \$perPage = 20): array
    {
        return {$model}::query()->orderBy('id', 'DESC')->paginate(\$perPage, \$page);
    }

    public function findById(int \$id): ?{$model}
    {
        return {$model}::find(\$id);
    }

    /** @param array<string, mixed> \$data */
    public function store(array \$data): {$model}
    {
        // P0-1: see generateService() — never pass created_at explicitly.
        return {$model}::create(\$data);
    }

    /** @param array<string, mixed> \$data */
    public function update(int \$id, array \$data): ?{$model}
    {
        \$item = {$model}::find(\$id);
        if (\$item === null) return null;
        \$item->update(\$data);
        return \$item;
    }

    public function destroy(int \$id): bool
    {
        \$item = {$model}::find(\$id);
        if (\$item === null) return false;
        return (bool) \$item->delete();
    }
}

PHP);
        $this->write('Generated: app/Repositories/' . $repoName . '.php');
        return true;
    }

    private function generateResource(string $class): bool
    {
        $path = $this
            ->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Resources' . DIRECTORY_SEPARATOR .
            $class . '.php';

        if (is_file($path) && !$this->confirmOverwrite($this->basePath, $path)) {
            return $this->recordSkip('app/Resources/' . $class . '.php');
        }

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        file_put_contents($path, <<<PHP
<?php

declare(strict_types=1);

namespace App\Resources;

use Siro\Core\Resource;

final class {$class} extends Resource
{
    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id' => \$this->data['id'] ?? null,
            'name' => \$this->data['name'] ?? null,
            'created_at' => \$this->data['created_at'] ?? null,
        ];
    }
}

PHP);
        $this->write('Generated: app/Resources/' . $class . '.php');
        return true;
    }

    /**
     * Remove ONLY this resource's own generated route block.
     *
     * The block is bounded by its own end: consumption stops at the delete
     * route's terminating semicolon (the block's last statement), or — for a
     * hand-edited block without a recognisable delete line — at the first
     * blank line, the next generated marker, a group closer ("});"), or EOF.
     * Nothing past the block is ever consumed, so the enclosing group's
     * closing "});" and any routes after the block always survive.
     */
    private function removeGeneratedRoutesBlock(string $content, string $resource): string
    {
        $marker = '// Generated by: php siro make:crud ' . $resource;
        $deleteRoute = "->delete('/" . strtolower($resource) . "/{id}'";
        $offset = 0;

        while (($pos = strpos($content, $marker, $offset)) !== false) {
            $before = substr($content, 0, $pos);
            $lastNewline = strrpos($before, "\n");
            $lineStart = $lastNewline === false ? 0 : $lastNewline + 1;

            $end = $lineStart;
            $length = strlen($content);
            $sawDelete = false;
            while ($end < $length) {
                $newlinePos = strpos($content, "\n", $end);
                $lineEnd = $newlinePos === false ? $length : $newlinePos;
                $line = substr($content, $end, $lineEnd - $end);
                $trimmed = trim($line);

                if ($end !== $lineStart) {
                    if ($trimmed === '') {
                        // Blank line terminates the block; consume it.
                        $end = $lineEnd + ($newlinePos === false ? 0 : 1);
                        break;
                    }
                    if (str_starts_with($trimmed, '// Generated')) {
                        break;
                    }
                    if (str_starts_with($trimmed, '});')) {
                        break;
                    }
                }

                $end = $lineEnd + ($newlinePos === false ? 0 : 1);
                if (str_contains($line, $deleteRoute)) {
                    $sawDelete = true;
                }
                if ($sawDelete && str_ends_with($trimmed, ';')) {
                    // Delete statement terminated: consume one trailing blank
                    // line (the block's separator) if present, then stop.
                    $nextNewline = strpos($content, "\n", $end);
                    $nextLineEnd = $nextNewline === false ? $length : $nextNewline;
                    if (trim(substr($content, $end, $nextLineEnd - $end)) === '') {
                        $end = $nextLineEnd + ($nextNewline === false ? 0 : 1);
                    }
                    break;
                }
            }

            $content = substr($content, 0, $lineStart) . substr($content, $end);
            // Removed text shifts later offsets; resume just after the cut so
            // a second block for the same resource is found, not re-scanned.
            $offset = $lineStart;
        }

        return $content;
    }

    private function generateRoutes(string $resource, string $controllerClass): bool
    {
        $resourceLower = strtolower($resource);
        $routesDir = $this->basePath . DIRECTORY_SEPARATOR . 'routes';
        $routeFile = $routesDir . DIRECTORY_SEPARATOR . 'api.php';
        $marker = "make:crud {$resource}";

        // M22: create the routes dir (a fresh app has no routes/ yet) and
        // check every write — the old code wrote into a missing dir, dropped
        // the failure, and still printed "Updated: routes/api.php".
        if (is_dir($routeFile)) {
            $this->error('Could not write routes/api.php: a directory with that name already exists.');
            return false;
        }
        if (!is_dir($routesDir)) {
            if (!mkdir($routesDir, 0775, true)) {
                $this->error('Could not create the routes directory: ' . $routesDir);
                return false;
            }
        }

        if (!is_file($routeFile)) {
            if (file_put_contents($routeFile, "<?php\n\ndeclare(strict_types=1);\n\n") === false) {
                $this->error('Could not write routes/api.php.');
                return false;
            }
        }
        $content = file_get_contents($routeFile);
        if ($content === false) {
            $this->error('Could not read routes/api.php.');
            return false;
        }

        if (str_contains($content, $marker)) {
            if (!$this->forceOverwrite) {
                $this->write('Routes already exist for ' . $resource . '. Skipped.');
                return $this->recordSkip('routes/api.php');
            }
            $content = $this->removeGeneratedRoutesBlock($content, $resource);
        }

        // P0-5: generated routes are auth + throttle protected by default,
        // exactly like the template's products resource
        // (['auth', 'throttle:60,1']). --with-rbac additionally requires
        // the admin role on mutations (the first registered user is an
        // admin; other users get 403). --public restores the old
        // fully-public routes and prints a warning instead.
        if ($this->isPublic) {
            $this->warn(
                'WARNING: generated routes for ' . $resource . ' are PUBLIC (no auth, no throttle). ' .
                'Anyone can read and write this resource. Re-run without --public to protect them.'
            );
            $readMw = '';
            $mutMw = "\n        ->middleware([JsonMiddleware::class])";
        } elseif ($this->withRbac) {
            $readMw = "\n        ->middleware(['auth', 'throttle:60,1'])";
            $mutMw = "\n        ->middleware([JsonMiddleware::class, 'auth:admin', 'throttle:60,1'])";
        } else {
            $readMw = "\n        ->middleware(['auth', 'throttle:60,1'])";
            $mutMw = "\n        ->middleware([JsonMiddleware::class, 'auth', 'throttle:60,1'])";
        }

        $routes = <<<PHP
    // Generated by: php siro make:crud {$resource}
    \$router->get('/{$resourceLower}', [\App\Controllers\\{$controllerClass}::class, 'index']){$readMw};
    \$router->get('/{$resourceLower}/{id}', [\App\Controllers\\{$controllerClass}::class, 'show']){$readMw};
    \$router->post('/{$resourceLower}', [\App\Controllers\\{$controllerClass}::class, 'store']){$mutMw};
    \$router->put('/{$resourceLower}/{id}', [\App\Controllers\\{$controllerClass}::class, 'update']){$mutMw};
    \$router->delete('/{$resourceLower}/{id}', [\App\Controllers\\{$controllerClass}::class, 'delete']){$mutMw};

PHP;

        // Insert routes BEFORE the last "});" (closing of the /api group)
        $lastClose = strrpos($content, '});');
        if ($lastClose !== false) {
            $content = substr_replace($content, $routes, $lastClose, 0);
        } else {
            $content = rtrim($content) . "\n" . $routes;
        }

        // M22: only claim success on an actual write.
        if (file_put_contents($routeFile, $content) === false) {
            $this->error('Could not write routes/api.php.');
            return false;
        }
        $this->write('Updated: routes/api.php');
        return true;
    }

    private function generateTest(string $resource, string $model): bool
    {
        $className = $this->studly($resource) . 'Test';
        // #135: the skeleton's phpunit.xml scans tests/feature
        // (lowercase); writing to tests/Feature made the printed
        // --testsuite=Feature command run 0 tests with exit 0 (false
        // green) on case-sensitive filesystems. Write into the
        // directory the project's own phpunit config scans.
        $testDir = $this->resolveFeatureTestDir();
        $path = $this->basePath . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $testDir)
            . DIRECTORY_SEPARATOR . $className . '.php';

        if (is_file($path) && !$this->confirmOverwrite($this->basePath, $path)) {
            return $this->recordSkip($testDir . '/' . $className . '.php');
        }

        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        // P0-2: the route is lowercase singular (/api/widget), never the
        // raw resource case (/api/Widget) the old template used.
        $resourceLower = strtolower($resource);
        $endpoint = '/api/' . $resourceLower;

        // P0-5: routes are auth-protected by default, so the generated test
        // must log in (like the template's ProductTest). --public keeps the
        // old unauthenticated test; --with-rbac logs in as a deterministic
        // admin instead of relying on the first-registered user.
        $headers = '';
        $roleUse = '';
        $authSetup = '';
        if (!$this->isPublic) {
            $headers = ', self::$authHeaders';
            if ($this->withRbac) {
                $roleUse = "\nuse App\\Role;";
                $authNote = '            // Mutations require the admin role: register a deterministic' . "\n" .
                    '            // admin instead of relying on the first-registered user.' . "\n";
                $authLine = 'self::$authHeaders = $this->registerUser(\'' . $resourceLower .
                    '\', Role::ADMIN)[\'headers\'];';
            } else {
                $authNote = '';
                $authLine = '$app = $this->createApp();' . "\n" .
                    '            /** @var array<string, string> $headers */' . "\n" .
                    '            $headers = $this->authenticate($app);' . "\n" .
                    '            self::$authHeaders = $headers;';
            }
            $authSetup = <<<'PHP'
    /** @var array<string, string> */
    private static array $authHeaders = [];
    private static bool $initialized = false;

    protected function setUp(): void
    {
        parent::setUp();
        if (!self::$initialized) {
            self::$initialized = true;
            $dbFile = dirname(__DIR__, 2) . '/storage/tests/' . str_replace('\\', '_', static::class) . '.db';
            if (is_file($dbFile)) {
                @unlink($dbFile);
            }
__AUTH__
        }
    }

PHP;
            $authSetup = str_replace('__AUTH__', $authNote . '            ' . $authLine, $authSetup);
        }

        file_put_contents($path, <<<PHP
<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Tests\TestCase;{$roleUse}

final class {$className} extends TestCase
{
{$authSetup}    public function testIndexReturns200(): void
    {
        \$this->get('{$endpoint}'{$headers})->assertOk();
    }

    public function testShowReturns404ForInvalidId(): void
    {
        \$this->get('{$endpoint}/999'{$headers})->assertNotFound();
    }

    public function testStoreReturns201WithValidData(): void
    {
        \$this->post('{$endpoint}', ['name' => 'Test {$model}']{$headers})->assertCreated();
    }

    public function testStoreReturns422WithoutRequiredFields(): void
    {
        \$this->post('{$endpoint}', []{$headers})->assertValidationError();
    }

    public function testUpdateReturns200ForExistingRecord(): void
    {
        \$response = \$this->post('{$endpoint}', ['name' => 'Test {$model}']{$headers});
        \$data = \$response->json()['data'] ?? null;
        \$id = is_array(\$data) && isset(\$data['id']) && is_numeric(\$data['id']) ? (int) \$data['id'] : 0;
        \$this->put('{$endpoint}/' . \$id, ['name' => 'Updated {$model}']{$headers})->assertOk();
    }

    public function testUpdateReturns404ForUnknownId(): void
    {
        \$this->put('{$endpoint}/999999', ['name' => 'Updated {$model}']{$headers})->assertNotFound();
    }

    public function testDeleteReturns200ForExistingRecord(): void
    {
        \$response = \$this->post('{$endpoint}', ['name' => 'Delete {$model}']{$headers});
        \$data = \$response->json()['data'] ?? null;
        \$id = is_array(\$data) && isset(\$data['id']) && is_numeric(\$data['id']) ? (int) \$data['id'] : 0;
        \$this->delete('{$endpoint}/' . \$id{$headers})->assertOk();
    }

    public function testDeleteReturns404ForUnknownId(): void
    {
        \$this->delete('{$endpoint}/999999'{$headers})->assertNotFound();
    }
}

PHP);
        $this->write('Generated: ' . $testDir . '/' . $className . '.php');
        $this->write('  Run: vendor/bin/phpunit --testsuite=Feature --filter=' . $className);
        return true;
    }

    /**
     * P0-2: generate phpunit.xml when the project has none, so the
     * "Next steps" phpunit command, `php siro test` and `composer test`
     * work out of the box. Never overwrites an existing
     * phpunit.xml(.dist).
     */
    private function generatePhpunitConfig(): bool
    {
        $xmlPath = $this->basePath . DIRECTORY_SEPARATOR . 'phpunit.xml';
        $distPath = $this->basePath . DIRECTORY_SEPARATOR . 'phpunit.xml.dist';
        if (is_file($xmlPath) || is_file($distPath)) {
            $this->write('Exists: phpunit.xml (skipped)');
            return true;
        }

        if (!is_file($this->basePath . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'bootstrap.php')) {
            $this->generateTestBootstrap();
        }

        // Suites for the directories that actually exist. The template
        // ships lowercase tests/unit etc.; make:crud itself creates
        // tests/Feature. A suite lists every existing case variant so
        // bare `vendor/bin/phpunit` runs the project's whole suite.
        $suites = [];
        foreach (
            [
                'Feature' => ['tests/Feature', 'tests/feature'],
                'Unit' => ['tests/Unit', 'tests/unit'],
                'Integration' => ['tests/Integration', 'tests/integration'],
                'EdgeCase' => ['tests/EdgeCase', 'tests/edge_case'],
                'Cli' => ['tests/Cli', 'tests/cli'],
            ] as $name => $candidates
        ) {
            $dirs = [];
            foreach ($candidates as $dir) {
                if (is_dir($this->basePath . DIRECTORY_SEPARATOR . $dir)) {
                    $dirs[] = $dir;
                }
            }
            if ($dirs !== []) {
                $suites[$name] = $dirs;
            }
        }
        if ($suites === []) {
            $suites = ['Feature' => ['tests/Feature']];
        }

        $suiteXml = '';
        foreach ($suites as $name => $dirs) {
            $suiteXml .= '        <testsuite name="' . $name . '">' . "\n";
            foreach ($dirs as $dir) {
                $suiteXml .= '            <directory suffix="Test.php">' . $dir . '</directory>' . "\n";
            }
            $suiteXml .= '        </testsuite>' . "\n";
        }

        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>

<phpunit xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
         xsi:noNamespaceSchemaLocation="https://schema.phpunit.de/11.5/phpunit.xsd"
         bootstrap="tests/bootstrap.php"
         colors="true"
         cacheDirectory=".phpunit.cache"
         failOnWarning="false">

    <testsuites>
{$suiteXml}    </testsuites>

</phpunit>

XML;
        if (file_put_contents($xmlPath, $xml) === false) {
            $this->error('Could not write phpunit.xml.');
            return false;
        }
        $this->write('Generated: phpunit.xml');
        return true;
    }

    /**
     * Minimal tests/bootstrap.php for projects that have none (the
     * `siro new` template ships one; a bare project running make:crud
     * does not). Mirrors the template bootstrap: autoload + the
     * App\Tests autoloader + APP_ENV=testing.
     */
    private function generateTestBootstrap(): void
    {
        $path = $this->basePath . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'bootstrap.php';
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        file_put_contents($path, <<<'PHP'
<?php

declare(strict_types=1);

define('BASE_PATH', dirname(__DIR__));

require_once __DIR__ . '/../vendor/autoload.php';

// Register tests namespace for PHPUnit test cases
spl_autoload_register(function (string $class): void {
    $prefix = 'App\\Tests\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $relativeClass = substr($class, strlen($prefix));
    $file = __DIR__ . DIRECTORY_SEPARATOR . str_replace('\\', DIRECTORY_SEPARATOR, $relativeClass) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

date_default_timezone_set('UTC');
error_reporting(E_ALL);

// Test runs are always the "testing" environment, even on a fresh checkout
// with no .env file. Only set it when the real environment does not
// already define APP_ENV, so CI or a developer override still wins.
if (getenv('APP_ENV') === false && !array_key_exists('APP_ENV', $_ENV)) {
    $_ENV['APP_ENV'] = 'testing';
    putenv('APP_ENV=testing');
}

PHP);
        $this->write('Generated: tests/bootstrap.php');
    }

    /**
     * #135: true when routes/api.php already serves this resource with
     * routes this generator did not write (no make:crud marker for the
     * resource, any input case). Matches both explicit verb routes
     * ('/products', '/products/{id}') and resource() registration, for
     * the singular and plural spellings of the name.
     */
    private function hasHandWrittenRoutes(string $resourceLower, string $table): bool
    {
        $routeFile = $this->basePath . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'api.php';
        if (!is_file($routeFile)) {
            return false;
        }
        $content = (string) file_get_contents($routeFile);
        $names = array_unique([$resourceLower, $table]);
        foreach ($names as $name) {
            if (preg_match('/make:crud\s+' . preg_quote($name, '/') . '\b/i', $content) === 1) {
                return false;
            }
        }
        foreach ($names as $name) {
            $quoted = preg_quote($name, '/');
            $patterns = [
                '/->resource\s*\(\s*[\'"]\/?' . $quoted . '[\'"]/',
                '/->(?:get|post|put|patch|delete|any)\s*\(\s*[\'"]\/' . $quoted . '(?:\/|\{|[\'"])/',
            ];
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $content) === 1) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * #135: the feature-test directory the project's phpunit config
     * actually scans. The skeleton ships tests/feature (lowercase);
     * a bare project gets tests/Feature (and generatePhpunitConfig()
     * then points the Feature suite at it).
     */
    private function resolveFeatureTestDir(): string
    {
        foreach (['phpunit.xml', 'phpunit.xml.dist'] as $config) {
            $path = $this->basePath . DIRECTORY_SEPARATOR . $config;
            if (!is_file($path)) {
                continue;
            }
            $xml = (string) file_get_contents($path);
            $hasLower = str_contains($xml, 'tests/feature');
            $hasUpper = str_contains($xml, 'tests/Feature');
            if ($hasLower && $hasUpper) {
                // Both scanned: prefer the directory that already exists.
                return is_dir($this->basePath . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'feature')
                    ? 'tests/feature'
                    : 'tests/Feature';
            }
            if ($hasLower) {
                return 'tests/feature';
            }
            if ($hasUpper) {
                return 'tests/Feature';
            }
        }
        if (is_dir($this->basePath . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'feature')) {
            return 'tests/feature';
        }
        return 'tests/Feature';
    }
}
