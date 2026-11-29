<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * In-memory similarity search over embedded documents (G9 A5).
 *
 * Documents are embedded once via the provider and kept in memory;
 * search embeds the query and ranks documents by cosine similarity.
 * When a VectorStore is given, search delegates to it instead (the
 * provider-hosted store, e.g. OpenAiFileSearchStore) and the in-memory
 * index is not used for that call.
 *
 * @package Siro\Core\Ai
 */
final class SimilaritySearch
{
    private Embeddings $embeddings;

    /**
     * @var list<array{text: string, metadata: array<string, mixed>, embedding: list<float>}>
     */
    private array $documents = [];

    public function __construct(private LlmProvider $provider, private ?VectorStore $store = null)
    {
        $this->embeddings = new Embeddings($provider);
    }

    /**
     * Embed documents and keep them in memory for search.
     *
     * @param list<array{text: string, metadata?: array<string, mixed>}> $documents
     *
     * @throws AiException when a document has no string "text" or embedding fails.
     */
    public function index(array $documents): void
    {
        if ($documents === []) {
            return;
        }

        $texts = [];
        /** @var list<array<string, mixed>> $metas */
        $metas = [];
        foreach ($documents as $document) {
            // Validate through a loose local: the declared shape is the
            // contract, but a caller passing a malformed array deserves a
            // clean AiException instead of an undefined-offset error.
            /** @var array<string, mixed> $doc */
            $doc = $document;
            if (!isset($doc['text']) || !is_string($doc['text'])) {
                throw new AiException('Each document must have a string "text" field.');
            }
            $texts[] = $doc['text'];
            $cleanMeta = [];
            $rawMeta = $doc['metadata'] ?? [];
            if (is_array($rawMeta)) {
                foreach ($rawMeta as $key => $value) {
                    $cleanMeta[(string) $key] = $value;
                }
            }
            $metas[] = $cleanMeta;
        }

        $result = $this->embeddings->embed($texts);
        /** @var array<string, mixed> $decoded */
        $decoded = $result;
        $vectors = $decoded['embeddings'] ?? null;
        if (!is_array($vectors) || count($vectors) !== count($texts)) {
            throw new AiException('Provider returned a different number of embeddings than texts given.');
        }

        foreach ($texts as $i => $text) {
            $raw = $vectors[$i] ?? null;
            /** @var list<float> $vector */
            $vector = is_array($raw)
                ? array_map(static fn (mixed $value): float => is_numeric($value) ? (float) $value : 0.0, $raw)
                : [];
            $this->documents[] = [
                'text' => $text,
                'metadata' => $metas[$i],
                'embedding' => $vector,
            ];
        }
    }

    /**
     * Search indexed documents (or the configured store) for $query.
     *
     * @return list<array{score: float, text: string, metadata: array<string, mixed>}>
     *
     * @throws AiException when embedding the query or the store search fails.
     */
    public function search(string $query, int $limit = 5): array
    {
        if ($limit < 1) {
            return [];
        }

        if ($this->store !== null) {
            return $this->store->search($query, $limit);
        }

        if ($this->documents === []) {
            return [];
        }

        $queryVector = $this->embeddings->embedOne($query);

        $ranked = [];
        foreach ($this->documents as $document) {
            $ranked[] = [
                'score' => self::cosine($queryVector, $document['embedding']),
                'text' => $document['text'],
                'metadata' => $document['metadata'],
            ];
        }

        usort($ranked, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_slice($ranked, 0, $limit);
    }

    /**
     * Cosine similarity between two vectors in [-1, 1].
     *
     * Identical vectors score 1.0, orthogonal vectors 0.0, opposite
     * vectors -1.0. A zero vector scores 0.0 against anything.
     *
     * @param list<float> $a
     * @param list<float> $b
     *
     * @throws AiException when the vectors have different lengths.
     */
    public static function cosine(array $a, array $b): float
    {
        if (count($a) !== count($b)) {
            throw new AiException('Cannot compute cosine similarity for vectors of different lengths.');
        }

        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;
        foreach ($a as $i => $value) {
            $x = (float) $value;
            $y = (float) $b[$i];
            $dot += $x * $y;
            $normA += $x * $x;
            $normB += $y * $y;
        }

        $denominator = sqrt($normA) * sqrt($normB);
        if ($denominator === 0.0) {
            return 0.0;
        }

        return $dot / $denominator;
    }
}
