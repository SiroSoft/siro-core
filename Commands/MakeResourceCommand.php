<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

final class MakeResourceCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport;

    public function __construct(private readonly string $basePath)
    {
    }

    /**
 * Generate an API Resource transformer.
 *
 * Creates a resource class extending Siro\Core\Resource with
 * a toArray() method stub for the given entity.
 *
 * @package Siro\Core\Commands
 * @param array<int, string> $args
 */
    public function run(array $args): int
    {
        $name = trim((string) ($args[0] ?? ''));
        if ($name === '') {
            $this->write('Resource name is required. Example: php siro make:resource UserResource');
            return 1;
        }

        // R1C-N5: validate the RAW name before studly()/normalize
        // mangling — mangling silently turned '../Evil' into 'Evil'
        // (exit 0, file written). Safety must not rest on mangling.
        if (!$this->requireSafeGeneratorName($name, 'Resource', 'php siro make:resource UserResource')) {
            return 1;
        }

        $class = $this->normalizeResourceClass($name);

        // Audit #3 R1C-C7: reject names that would emit unparseable PHP.
        if (!$this->requireValidClassName($class, 'Resource', 'php siro make:resource UserResource')) {
            return 1;
        }
        $path = $this
            ->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Resources' . DIRECTORY_SEPARATOR .
            $class . '.php';

        if (is_file($path) && !$this->confirmOverwrite($this->basePath, $path)) {
            $this->write('Skipped: app/Resources/' . $class . '.php');
            return 0;
        }

        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0775, true);
        }

        file_put_contents($path, $this->template($class));
        $this->write('Generated: app/Resources/' . $class . '.php');

        return 0;
    }

    private function normalizeResourceClass(string $name): string
    {
        $base = $this->studly($name);

        return str_ends_with($base, 'Resource') ? $base : ($base . 'Resource');
    }

    private function template(string $class): string
    {
        return <<<PHP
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

PHP;
    }
}
