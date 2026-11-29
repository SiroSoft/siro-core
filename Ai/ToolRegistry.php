<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * Registry of tools an agent may call (G9 A3).
 *
 * Tools are keyed by name; registering two tools with the same name is a
 * programming error and throws.
 *
 * @package Siro\Core\Ai
 */
final class ToolRegistry
{
    /** @var array<string, Tool> */
    private array $tools = [];

    /**
     * @throws AiException when a tool with the same name is already registered.
     */
    public function register(Tool $tool): void
    {
        $name = $tool->name();
        if (isset($this->tools[$name])) {
            throw new AiException("Tool '{$name}' is already registered.");
        }
        $this->tools[$name] = $tool;
    }

    public function get(string $name): ?Tool
    {
        return $this->tools[$name] ?? null;
    }

    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    /** @return list<Tool> */
    public function all(): array
    {
        return array_values($this->tools);
    }
}
