<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * Vector-store hook (G9 A5).
 *
 * A store answers a natural-language query with ranked text chunks. The
 * framework ships two implementations: SimilaritySearch (in-memory,
 * cosine-ranked over indexed documents) and OpenAiFileSearchStore
 * (provider-hosted file search). A self-hosted store (e.g. pgvector) can
 * implement this interface without any change to callers — the framework
 * itself never builds a vector database.
 *
 * @package Siro\Core\Ai
 */
interface VectorStore
{
    /**
     * Search the store for chunks relevant to $query.
     *
     * @return list<array{score: float, text: string, metadata: array<string, mixed>}>
     *
     * @throws AiException when the search fails.
     */
    public function search(string $query, int $limit = 5): array;
}
