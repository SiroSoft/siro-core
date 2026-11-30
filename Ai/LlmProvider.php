<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * Contract for a large-language-model provider (G9 A1).
 *
 * Providers talk to their vendor over the framework's own Http client
 * (ext-curl, zero extra dependencies). Keys are never logged; a provider
 * only ever sends its key as an Authorization / vendor API-key header.
 *
 * Implementations must not perform real network I/O in unit tests: the
 * constructor accepts an optional transport callable so tests can inject
 * a fake (see AbstractProvider).
 *
 * @package Siro\Core\Ai
 */
interface LlmProvider
{
    /**
     * Maximum tool-call rounds per agent session (port of the SiroERP
     * assistant's cap). Enforced by the A3 agent loop, not by providers.
     */
    public const MAX_TOOL_ROUNDS = 5;

    /**
     * Short provider key, e.g. "openai", "anthropic", "gemini".
     */
    public function name(): string;

    /**
     * Run one chat turn.
     *
     * @param list<array{role: string, content: string|list<array<string, mixed>>}> $messages
     *   Content is usually a string; the Agent may pass a list of content
     *   blocks/parts instead for native providers (Anthropic
     *   `tool_use`/`tool_result` blocks, Gemini
     *   `functionCall`/`functionResponse` parts) — see Agent.
     * @param array<string, mixed> $options e.g. ['temperature' => 0.7, 'max_tokens' => 1024]
     *   plus optional 'tools' (list of OpenAI function-tool shapes, as produced by
     *   Tool::schema()) — sent to the provider in native wire form.
     * @return array{content: string, model: string, finish_reason: string|null,
     *     usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int},
     *     tool_calls?: list<array{id: string, name: string, arguments: array<string, mixed>}>}
     *   When tool_calls is present, content may be '' (no text was returned).
     *   Tool-call arguments are JSON-decoded by the provider; malformed JSON
     *   arguments throw AiException.
     *
     * @throws AiException on transport failure, provider error, or malformed response.
     */
    public function chat(array $messages, array $options = []): array;

    /**
     * Embed one or more texts.
     *
     * @param list<string> $texts
     * @param array<string, mixed> $options
     * @return array{embeddings: list<list<float>>, model: string,
     *     usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int}}
     *
     * @throws AiException when the provider has no embeddings API or the call fails.
     */
    public function embeddings(array $texts, array $options = []): array;

    /**
     * Minimal liveness probe (provider models list, no tokens spent).
     * Returns false instead of throwing; inspect lastError() for the reason.
     */
    public function testConnection(): bool;

    /**
     * Human-readable reason for the most recent failed call, or null
     * when the last call succeeded / no call has been made. Never
     * contains the API key.
     */
    public function lastError(): ?string;
}
