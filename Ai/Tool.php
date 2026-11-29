<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * A callable capability an agent can invoke (G9 A3).
 *
 * Tools are described to the provider in the OpenAI function-tool shape
 * and executed locally by the agent loop. A tool that writes files,
 * patches code, or runs destructive commands must report
 * {@see isMutating()} as true: the agent then requires explicit approval
 * before running it (deny-by-default).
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

    /**
     * True when the tool writes files, patches code, or runs destructive
     * commands. Read-only tools return false.
     */
    public function isMutating(): bool;
}
