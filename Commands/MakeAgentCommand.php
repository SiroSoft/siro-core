<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

/**
 * Generate an agent class (G9 A3).
 *
 * Creates a class extending Siro\Core\Ai\Agent in app/Ai/Agents/ with
 * default instructions. Wire it with a provider, a ToolRegistry, and —
 * for mutating tools — an approver callable:
 *
 *   \$agent = new SupportAgent(\$provider, \$registry, [
 *       'approver' => fn (string \$tool, array \$args): bool => true,
 *   ]);
 *   \$result = \$agent->run([['role' => 'user', 'content' => 'Hi']]);
 *
 * Usage:
 *   php siro make:agent Support
 *
 * @package Siro\Core\Commands
 */
final class MakeAgentCommand implements \Siro\Core\Commands\CommandInterface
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
            $this->write('Usage: php siro make:agent <name> [--force]');
            return 1;
        }

        $this->forceOverwrite = in_array('--force', $args, true);

        // R1C-N5: validate the RAW name before studly()/normalize
        // mangling — mangling silently turned '../Evil' into 'Evil'
        // (exit 0, file written). Safety must not rest on mangling.
        if (!$this->requireSafeGeneratorName($name, 'Agent', 'php siro make:agent SupportAgent')) {
            return 1;
        }

        $className = $this->studly($name);
        if (!str_ends_with($className, 'Agent')) {
            $className .= 'Agent';
        }

        // Audit #3 R1C-C7: reject names that would emit unparseable PHP.
        if (!$this->requireValidClassName($className, 'Agent', 'php siro make:agent SupportAgent')) {
            return 1;
        }

        $dir = $this->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Ai' . DIRECTORY_SEPARATOR .
            'Agents';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $path = $dir . DIRECTORY_SEPARATOR . $className . '.php';
        if (is_file($path) && !$this->confirmOverwrite($this->basePath, $path)) {
            $this->write('Skipped: app/Ai/Agents/' . $className . '.php');
            return 0;
        }

        $content = <<<PHP
<?php

declare(strict_types=1);

namespace App\Ai\Agents;

use Siro\Core\Ai\Agent;
use Siro\Core\Ai\LlmProvider;
use Siro\Core\Ai\ToolRegistry;

/**
 * {$className} — generated AI agent.
 *
 * Give it a provider and a ToolRegistry (register your tools first):
 *   \$registry = new ToolRegistry();
 *   \$agent = new {$className}(\$provider, \$registry);
 *   \$result = \$agent->run([['role' => 'user', 'content' => 'Hello']]);
 *
 * Mutating tools run only when the 'approver' option allows them
 * (declare mutability at registration: \$registry->register(\$tool, mutating: true)):
 *   new {$className}(\$provider, \$registry, [
 *       'approver' => fn (string \$tool, array \$args): bool => true,
 *   ]);
 *
 * @package App\Ai\Agents
 */
final class {$className} extends Agent
{
    /** @param array<string, mixed> \$options */
    public function __construct(LlmProvider \$provider, ToolRegistry \$registry, array \$options = [])
    {
        parent::__construct(
            \$provider,
            \$registry,
            'You are a helpful assistant. Answer concisely and use the available tools when needed.',
            \$options
        );
    }
}

PHP;

        file_put_contents($path, $content);
        $this->write('Generated: app/Ai/Agents/' . $className . '.php');

        return 0;
    }
}
