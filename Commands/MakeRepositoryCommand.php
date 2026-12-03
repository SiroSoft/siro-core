<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

final class MakeRepositoryCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport;

    public function __construct(private readonly string $basePath)
    {
    }

    /** @param array<int, string> $args */
    public function run(array $args): int
    {
        $name = trim((string) ($args[0] ?? ''));
        if ($name === '') {
            $this->write('Usage: php siro make:repository <name>');
            return 1;
        }

        // R1C-N5: validate the RAW name before studly()/normalize
        // mangling — mangling silently turned '../Evil' into 'Evil'
        // (exit 0, file written). Safety must not rest on mangling.
        if (!$this->requireSafeGeneratorName($name, 'Repository', 'php siro make:repository UserRepository')) {
            return 1;
        }

        $class = ucfirst($this->studly($name));
        if (!str_ends_with($class, 'Repository')) {
            $class .= 'Repository';
        }

        // Audit #3 R1C-C7: reject names that would emit unparseable PHP.
        if (!$this->requireValidClassName($class, 'Repository', 'php siro make:repository UserRepository')) {
            return 1;
        }

        $path = $this->basePath . '/app/Repositories/' . $class . '.php';
        if (is_file($path) && !$this->confirmOverwrite($this->basePath, $path)) {
            return 1;
        }

        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $model = str_replace('Repository', '', $class);

        file_put_contents($path, <<<PHP
<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Models\\{$model};

final class {$class}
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
        // P0-1: the model auto-manages created_at/updated_at itself;
        // passing created_at explicitly triggers a fillable-discard warning,
        // which the HTTP runtime turns into a 500 (see MakeCrudCommand).
        return {$model}::create(\$data);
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
        $this->write("Generated: app/Repositories/{$class}.php");
        return 0;
    }
}
