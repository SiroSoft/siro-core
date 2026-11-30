<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * Registry of tools an agent may call (G9 A3).
 *
 * Tools are keyed by name; registering two tools with the same name is a
 * programming error and throws.
 *
 * Mutability is declared here, at registration time — never by the tool
 * object itself (a tool cannot self-report as read-only to dodge the
 * approval gate). The agent consults the flag recorded here before
 * running a tool: mutating tools need an approver, read-only tools run
 * without approval. Register a tool as mutating when its handle()
 * writes files, patches code, or runs destructive commands; register
 * third-party or unreviewed tools as mutating.
 *
 * @package Siro\Core\Ai
 */
final class ToolRegistry
{
    /** @var array<string, Tool> */
    private array $tools = [];

    /** @var array<string, bool> Mutability flag per tool name, as registered. */
    private array $mutating = [];

    /**
     * @param bool $mutating True when the tool writes files, patches code,
     *   or runs destructive commands. Defaults to false (read-only).
     *
     * @throws AiException when a tool with the same name is already registered.
     */
    public function register(Tool $tool, bool $mutating = false): void
    {
        $name = $tool->name();
        if (isset($this->tools[$name])) {
            throw new AiException("Tool '{$name}' is already registered.");
        }
        $this->tools[$name] = $tool;
        $this->mutating[$name] = $mutating;
    }

    public function get(string $name): ?Tool
    {
        return $this->tools[$name] ?? null;
    }

    public function has(string $name): bool
    {
        return isset($this->tools[$name]);
    }

    /**
     * Whether the named tool was registered as mutating. Unknown names
     * report false, matching get()/has() returning null/false.
     */
    public function isMutating(string $name): bool
    {
        return $this->mutating[$name] ?? false;
    }

    /** @return list<Tool> */
    public function all(): array
    {
        return array_values($this->tools);
    }
}
