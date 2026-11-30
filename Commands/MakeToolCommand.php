<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

/**
 * Generate a tool class for the AI agent (G9 A3).
 *
 * Creates a class implementing Siro\Core\Ai\Tool in app/Ai/Tools/ with
 * name(), description(), schema() and handle() stubs. Register it in a
 * ToolRegistry and hand the registry to an Agent. Mutability is declared
 * at registration (register($tool, mutating: true)), never on the tool.
 *
 * Usage:
 *   php siro make:tool Weather
 *   php siro make:tool WriteFile --mutating
 *
 * @package Siro\Core\Commands
 */
final class MakeToolCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport {
        confirmOverwrite as traitConfirmOverwrite;
    }

    private bool $forceOverwrite = false;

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
        $name = trim((string) ($args[0] ?? ''));

        if ($name === '') {
            $this->write('Usage: php siro make:tool <name> [--mutating] [--force]');
            return 1;
        }

        $this->forceOverwrite = in_array('--force', $args, true);
        $isMutating = in_array('--mutating', $args, true);

        // R1C-N5: validate the RAW name before studly()/normalize
        // mangling — mangling silently turned '../Evil' into 'Evil'
        // (exit 0, file written). Safety must not rest on mangling.
        if (!$this->requireSafeGeneratorName($name, 'Tool', 'php siro make:tool WeatherTool')) {
            return 1;
        }

        $className = $this->studly($name);
        if (!str_ends_with($className, 'Tool')) {
            $className .= 'Tool';
        }

        // Audit #3 R1C-C7: reject names that would emit unparseable PHP.
        if (!$this->requireValidClassName($className, 'Tool', 'php siro make:tool WeatherTool')) {
            return 1;
        }

        $base = (string) preg_replace('/Tool$/', '', $className);
        $snake = (string) preg_replace('/(?<!^)[A-Z]/', '_$0', $base);
        $toolName = strtolower($snake);
        $mutating = $isMutating ? 'true' : 'false';

        $dir = $this->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Ai' . DIRECTORY_SEPARATOR .
            'Tools';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $path = $dir . DIRECTORY_SEPARATOR . $className . '.php';
        if (is_file($path) && !$this->confirmOverwrite($this->basePath, $path)) {
            $this->write('Skipped: app/Ai/Tools/' . $className . '.php');
            return 0;
        }

        $content = <<<PHP
<?php

declare(strict_types=1);

namespace App\Ai\Tools;

use Siro\Core\Ai\Tool;

/**
 * {$className} — generated AI tool.
 *
 * Register it in a ToolRegistry and hand the registry to an Agent.
 * Mutability is declared at registration, not on the tool:
 *   \$registry = new ToolRegistry();
 *   \$registry->register(new {$className}(), mutating: {$mutating});
 *   \$agent = new Agent(\$provider, \$registry);
 *
 * @package App\Ai\Tools
 */
final class {$className} implements Tool
{
    public function name(): string
    {
        return '{$toolName}';
    }

    public function description(): string
    {
        return 'TODO: describe what this tool does.';
    }

    /** @return array<string, mixed> */
    public function schema(): array
    {
        return [
            'type' => 'function',
            'function' => [
                'name' => \$this->name(),
                'description' => \$this->description(),
                'parameters' => [
                    'type' => 'object',
                    'properties' => [
                        'input' => ['type' => 'string', 'description' => 'Input for the tool.'],
                    ],
                    'required' => ['input'],
                ],
            ],
        ];
    }

    /** @param array<string, mixed> \$arguments */
    public function handle(array \$arguments): mixed
    {
        // TODO: implement the tool. Return a string (or JSON-encodable value)
        // that the agent feeds back to the provider as the tool result.
        return 'TODO: implement {$className}::handle().';
    }
}

PHP;

        file_put_contents($path, $content);
        $this->write('Generated: app/Ai/Tools/' . $className . '.php');
        if ($isMutating) {
            $this->write('Note: this tool is mutating — the agent requires approval before running it.');
        }

        return 0;
    }
}
