<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * A callable capability an agent can invoke (G9 A3).
 *
 * Tools are described to the provider in the OpenAI function-tool shape
 * and executed locally by the agent loop.
 *
 * Mutability is NOT declared by the tool: a tool never decides for
 * itself whether it needs approval. The application declares it at
 * registration time — {@see ToolRegistry::register()} with
 * `mutating: true` — and the agent consults only that recorded flag.
 * A tool that writes files, patches code, or runs destructive commands
 * must be registered as mutating: the agent then requires explicit
 * approval before running it (deny-by-default).
 *
 * Trust boundary: a tool registered as read-only is trusted as
 * read-only — the framework cannot inspect what handle() does. Only
 * register a tool as read-only when its implementation has been
 * reviewed; register third-party or unreviewed tools as mutating.
 *
 * @package Siro\Core\Ai
 */
interface Tool
{
    public function name(): string;

    public function description(): string;

    /**
     * OpenAI function-tool shape:
     * ['type' => 'function', 'function' => ['name' => ..., 'description' => ..., 'parameters' => [...]]].
     *
     * @return array<string, mixed>
     */
    public function schema(): array;

    /**
     * @param array<string, mixed> $arguments
     */
    public function handle(array $arguments): mixed;
}
