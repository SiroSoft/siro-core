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

    public function __construct(private readonly string $basePath)
    {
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
                ->write('Usage: php siro make:crud <name> [--seed] [--simple] [--force] [--with-rbac] ' .
                '[--without-service] [--without-repository]');
            return 1;
        }

        $this->forceOverwrite = in_array('--force', $args, true);
        $isSimple = in_array('--simple', $args, true);
        $withSeed = in_array('--seed', $args, true);
        $withRbac = in_array('--with-rbac', $args, true);
        $this->withRbac = $withRbac;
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

        $mode = $isSimple ? 'Simple' : 'Full';
        $this->write("Generating {$mode} CRUD for: {$resource}");
        $this->write('');

        $ok = true;

        // 1. Model
        if (!$this->generateModel($model, $table)) {
            $ok = false;
        }

        // 2. Migration
        if (!$this->generateMigration($table, $model)) {
            $ok = false;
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
        }

        // 8. Feature test
        if (!$this->generateTest($resource, $model)) {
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
            $this->write('     php siro api:test GET /api/' . $resource);
            $this->write('     php siro api:test POST /api/' . $resource . ' --body name="test"');
            $this->write('');
            $step++;
            $this->write('  ' . $step . '. Debug request:');
            $this->write('     php siro debug:last');
            $this->write('     php siro log:trace <trace_id>');
            $this->write('     php siro log:replay <trace_id>');
            $this->write('');
            $this->write('  ' . str_repeat('-', 54));
            $this->write('  Need help? → php siro list');
        } else {
            $this->write('Some files were skipped (already exist). Use --force to overwrite.');
        }

        return $ok ? 0 : 1;
    }

    private function generateModel(string $model, string $table): bool
    {
        $path = $this
            ->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Models' . DIRECTORY_SEPARATOR . $model .
            '.php';

        if (is_file($path) && !$this->confirmOverwrite($this->basePath, $path)) {
            $this->write('Skipped: app/Models/' . $model . '.php');
            return false;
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

    protected array \$hidden = [];

    protected array \$casts = [
        'id' => 'int',
    ];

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
            $this->write('Skipped: database/seeds/' . $className . '.php');
            return false;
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
            $this->write('Skipped: app/Controllers/' . $class . '.php');
            return false;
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
        \$id = (int) \$request->param('id');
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
        \$id = (int) \$request->param('id');
        if (\$id <= 0) return Response::error('Invalid id', 422);
        \$item = {$model}::find(\$id);
        if (\$item === null) return Response::error('{$model} not found', 404);
        \$item->update(\$request->validate([{$rules}]));
        return Response::success({$resource}::make(\$item), '{$model} updated');
    }

    public function delete(Request \$request): Response
    {
        \$id = (int) \$request->param('id');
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
        \$id = (int) \$request->param('id');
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
        \$id = (int) \$request->param('id');
        if (\$id <= 0) return Response::error('Invalid id', 422);
        \$item = \$this->service->update(\$id, \$request->validate([{$rules}]));
        if (\$item === null) return Response::error('{$model} not found', 404);
        return Response::success({$resource}::make(\$item), '{$model} updated');
    }

    public function delete(Request \$request): Response
    {
        \$id = (int) \$request->param('id');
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
            $this->write('Skipped: app/Services/' . $serviceName . '.php');
            return false;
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

    public function getAll(int \$page = 1, int \$perPage = 20): array
    {
        return {$model}::query()->orderBy('id', 'DESC')->paginate(\$perPage, \$page);
    }

    public function getById(int \$id): mixed
    {
        return {$model}::find(\$id);
    }

    public function create(array \$data): mixed
    {
        return {$model}::create(\$data + ['created_at' => date('Y-m-d H:i:s')]);
    }

    public function update(int \$id, array \$data): mixed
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

    public function getAll(int \$page = 1, int \$perPage = 20): array
    {
        return \$this->repo->findAll(\$page, \$perPage);
    }

    public function getById(int \$id): mixed
    {
        return \$this->repo->findById(\$id);
    }

    public function create(array \$data): mixed
    {
        return \$this->repo->store(\$data);
    }

    public function update(int \$id, array \$data): mixed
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
            $this->write('Skipped: app/Repositories/' . $repoName . '.php');
            return false;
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
    public function findAll(int \$page = 1, int \$perPage = 20): array
    {
        return {$model}::query()->orderBy('id', 'DESC')->paginate(\$perPage, \$page);
    }

    public function findById(int \$id): mixed
    {
        return {$model}::find(\$id);
    }

    public function store(array \$data): mixed
    {
        return {$model}::create(\$data + ['created_at' => date('Y-m-d H:i:s')]);
    }

    public function update(int \$id, array \$data): mixed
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
            $this->write('Skipped: app/Resources/' . $class . '.php');
            return false;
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
        $routeFile = $this->basePath . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'api.php';
        $marker = "make:crud {$resource}";

        if (!is_file($routeFile)) {
            file_put_contents($routeFile, "<?php\n\ndeclare(strict_types=1);\n\n");
            $content = (string) file_get_contents($routeFile);
        } else {
            $content = (string) file_get_contents($routeFile);
        }

        if (str_contains($content, $marker)) {
            if (!$this->forceOverwrite) {
                $this->write('Routes already exist for ' . $resource . '. Skipped.');
                return false;
            }
            $content = $this->removeGeneratedRoutesBlock($content, $resource);
        }

        $rbacMutation = $this->withRbac
            ? "->middleware([JsonMiddleware::class, 'auth:admin'])"
            : "->middleware([JsonMiddleware::class])";

        $routes = <<<PHP
    // Generated by: php siro make:crud {$resource}
    \$router->get('/{$resourceLower}', [\App\Controllers\\{$controllerClass}::class, 'index']);
    \$router->get('/{$resourceLower}/{id}', [\App\Controllers\\{$controllerClass}::class, 'show']);
    \$router->post('/{$resourceLower}', [\App\Controllers\\{$controllerClass}::class, 'store'])
        {$rbacMutation};
    \$router->put('/{$resourceLower}/{id}', [\App\Controllers\\{$controllerClass}::class, 'update'])
        {$rbacMutation};
    \$router->delete('/{$resourceLower}/{id}', [\App\Controllers\\{$controllerClass}::class, 'delete'])
        {$rbacMutation};

PHP;

        // Insert routes BEFORE the last "});" (closing of the /api group)
        $lastClose = strrpos($content, '});');
        if ($lastClose !== false) {
            $content = substr_replace($content, $routes, $lastClose, 0);
        } else {
            $content = rtrim($content) . "\n" . $routes;
        }

        file_put_contents($routeFile, $content);
        $this->write('Updated: routes/api.php');
        return true;
    }

    private function generateTest(string $resource, string $model): bool
    {
        $className = $this->studly($resource) . 'Test';
        $path = $this
            ->basePath . DIRECTORY_SEPARATOR . 'tests' . DIRECTORY_SEPARATOR . 'Feature' . DIRECTORY_SEPARATOR .
            $className . '.php';

        if (is_file($path) && !$this->confirmOverwrite($this->basePath, $path)) {
            $this->write('Skipped: tests/Feature/' . $className . '.php');
            return false;
        }

        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $endpoint = '/api/' . $resource;

        file_put_contents($path, <<<PHP
<?php

declare(strict_types=1);

namespace App\Tests\Feature;

use App\Tests\TestCase;

final class {$className} extends TestCase
{
    public function testIndexReturns200(): void
    {
        \$this->get('{$endpoint}')->assertOk();
    }

    public function testShowReturns404ForInvalidId(): void
    {
        \$this->get('{$endpoint}/999')->assertNotFound();
    }

    public function testStoreReturns201WithValidData(): void
    {
        \$this->post('{$endpoint}', ['name' => 'Test {$model}'])->assertCreated();
    }

    public function testStoreReturns422WithoutRequiredFields(): void
    {
        \$this->post('{$endpoint}', [])->assertValidationError();
    }

    public function testUpdateReturns200ForExistingRecord(): void
    {
        \$response = \$this->post('{$endpoint}', ['name' => 'Test {$model}']);
        \$id = \$response->json('data.id');
        \$this->put('{$endpoint}/' . \$id, ['name' => 'Updated {$model}'])->assertOk();
    }

    public function testUpdateReturns404ForUnknownId(): void
    {
        \$this->put('{$endpoint}/999999', ['name' => 'Updated {$model}'])->assertNotFound();
    }

    public function testDeleteReturns200ForExistingRecord(): void
    {
        \$response = \$this->post('{$endpoint}', ['name' => 'Delete {$model}']);
        \$id = \$response->json('data.id');
        \$this->delete('{$endpoint}/' . \$id)->assertOk();
    }

    public function testDeleteReturns404ForUnknownId(): void
    {
        \$this->delete('{$endpoint}/999999')->assertNotFound();
    }
}

PHP);
        $this->write('Generated: tests/Feature/' . $className . '.php');
        $this->write('  Run: vendor/bin/phpunit --testsuite=Feature --filter=' . $className);
        return true;
    }
}
