<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * Embeddings over an LLM provider (G9 A5).
 *
 * Thin wrapper around LlmProvider::embeddings(): it validates the input
 * (empty input throws before any provider call) and unwraps the single
 * vector for the one-text case. No network or key handling here — the
 * provider owns both.
 *
 * @package Siro\Core\Ai
 */
final class Embeddings
{
    public function __construct(private LlmProvider $provider)
    {
    }

    /**
     * Embed one or more texts via the provider.
     *
     * @param list<string> $texts
     * @param array<string, mixed> $options
     * @return array{embeddings: list<list<float>>, model: string,
     *     usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int}}
     *
     * @throws AiException when $texts is empty or the provider call fails.
     */
    public function embed(array $texts, array $options = []): array
    {
        if ($texts === []) {
            throw new AiException('Cannot embed an empty list of texts.');
        }

        return $this->provider->embeddings($texts, $options);
    }

    /**
     * Embed a single text and return its vector.
     *
     * @return list<float>
     *
     * @throws AiException when the provider returns no embedding.
     */
    public function embedOne(string $text): array
    {
        $result = $this->embed([$text]);

        // Read through a loose local so a non-conforming provider result
        // is a clean AiException instead of an undefined-offset error.
        /** @var array<string, mixed> $decoded */
        $decoded = $result;
        $embeddings = $decoded['embeddings'] ?? null;
        if (!is_array($embeddings) || $embeddings === []) {
            throw new AiException('Provider returned no embedding for the given text.');
        }
        $first = $embeddings[0] ?? null;
        if (!is_array($first)) {
            throw new AiException('Provider returned no embedding for the given text.');
        }

        /** @var list<float> */
        return array_map(static fn (mixed $value): float => is_numeric($value) ? (float) $value : 0.0, $first);
    }
}
