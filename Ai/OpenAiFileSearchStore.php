<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

use RuntimeException;
use Siro\Core\Http;

/**
 * Provider-hosted vector store via OpenAI file search (G9 A5).
 *
 * Searches a remote vector store with POST
 * `{base}/vector_stores/{id}/search` through the framework's Http client.
 * SSRF protection stays ON (never disabled here); the API key is sent
 * only as an Authorization header and never logged or included in any
 * exception message.
 *
 * @package Siro\Core\Ai
 */
final class OpenAiFileSearchStore implements VectorStore
{
    /**
     * Http's own default timeout (seconds). Http::timeout() is a
     * setter-only global with no getter, so callers that temporarily
     * change it can only restore this framework default afterwards.
     */
    private const HTTP_DEFAULT_TIMEOUT = 30;

    private string $baseUrl;

    public function __construct(
        string $baseUrl,
        private string $apiKey,
        private string $vectorStoreId,
        private int $timeout = 30,
    ) {
        if ($apiKey === '') {
            throw new AiException('OpenAI file search requires a non-empty API key.');
        }
        if ($vectorStoreId === '') {
            throw new AiException('OpenAI file search requires a non-empty vector store id.');
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->timeout = max(1, $timeout);
    }

    /**
     * Search the remote vector store.
     *
     * @return list<array{score: float, text: string, metadata: array<string, mixed>}>
     *
     * @throws AiException when the request fails or the response is malformed.
     */
    public function search(string $query, int $limit = 5): array
    {
        if ($limit < 1) {
            return [];
        }

        $url = $this->baseUrl . '/vector_stores/' . rawurlencode($this->vectorStoreId) . '/search';

        // Http::timeout() sets a process-global default: only touch it
        // when this store's timeout differs from Http's own default,
        // and restore that default afterwards (try/finally).
        $restoreTimeout = $this->timeout !== self::HTTP_DEFAULT_TIMEOUT;
        if ($restoreTimeout) {
            Http::timeout($this->timeout);
        }

        try {
            $response = Http::post($url, ['query' => $query, 'max_num_results' => $limit], [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . $this->apiKey,
                'OpenAI-Beta' => 'assistants=v2',
            ]);
        } catch (RuntimeException $e) {
            throw new AiException('OpenAI file search request failed: ' . $e->getMessage(), 0, $e);
        } finally {
            if ($restoreTimeout) {
                Http::timeout(self::HTTP_DEFAULT_TIMEOUT);
            }
        }

        if (!$response->ok()) {
            throw new AiException(
                'OpenAI file search failed (HTTP ' . $response->status() . '): '
                . $this->errorMessage($response->body()),
            );
        }

        return $this->parseResults($response->json());
    }

    /**
     * @param array<string, mixed> $data
     * @return list<array{score: float, text: string, metadata: array<string, mixed>}>
     */
    private function parseResults(array $data): array
    {
        $results = $data['search_results'] ?? $data['data'] ?? null;
        if (!is_array($results)) {
            throw new AiException('OpenAI file search returned an unexpected response (no search results).');
        }

        $parsed = [];
        foreach ($results as $item) {
            if (!is_array($item)) {
                continue;
            }

            $text = '';
            $content = $item['content'] ?? [];
            if (is_array($content)) {
                foreach ($content as $chunk) {
                    $isTextChunk = is_array($chunk) && ($chunk['type'] ?? null) === 'text';
                    if ($isTextChunk && isset($chunk['text']) && is_string($chunk['text'])) {
                        $text .= $chunk['text'];
                    }
                }
            }
            // Some responses carry the chunk text inline instead of content blocks.
            if ($text === '' && isset($item['text']) && is_string($item['text'])) {
                $text = $item['text'];
            }

            /** @var array<string, mixed> $metadata */
            $metadata = [];
            foreach (['file_id', 'filename'] as $key) {
                if (isset($item[$key]) && is_string($item[$key]) && $item[$key] !== '') {
                    $metadata[$key] = $item[$key];
                }
            }

            $parsed[] = [
                'score' => isset($item['score']) && is_numeric($item['score']) ? (float) $item['score'] : 0.0,
                'text' => $text,
                'metadata' => $metadata,
            ];
        }

        return $parsed;
    }

    private function errorMessage(string $body): string
    {
        $decoded = json_decode($body, true);
        if (is_array($decoded)) {
            $error = $decoded['error'] ?? null;
            if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
                return $error['message'];
            }
            if (isset($decoded['message']) && is_string($decoded['message'])) {
                return $decoded['message'];
            }
        }

        return 'unexpected response from provider';
    }
}
