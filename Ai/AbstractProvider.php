<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

use Siro\Core\Http;
use Siro\Core\HttpResponse;

/**
 * Shared HTTP plumbing for LLM providers.
 *
 * The default transport goes through Http (SSRF protection stays on —
 * providers never disable it). Tests inject a fake transport instead:
 *
 *   fn(string $method, string $url, array $payload, array $headers): HttpResponse
 *
 * so no test ever touches the network or a real API key.
 *
 * @package Siro\Core\Ai
 */
abstract class AbstractProvider implements LlmProvider
{
    /**
     * Http's own default timeout (seconds). Http::timeout() is a
     * setter-only global with no getter, so callers that temporarily
     * change it can only restore this framework default afterwards.
     */
    private const HTTP_DEFAULT_TIMEOUT = 30;

    /** @var (callable(string, string, array<string, mixed>, array<string, string>): HttpResponse)|null */
    protected mixed $transport;

    protected ?string $error = null;

    /**
     * @param (callable(string, string, array<string, mixed>, array<string, string>): HttpResponse)|null $transport
     * @param string|null $embeddingModelName Model used for embeddings()
     *   (M28): when set it overrides the chat model for embedding
     *   calls only; null means "use the chat model".
     */
    public function __construct(
        protected string $baseUrl,
        protected string $apiKey,
        protected string $model,
        protected int $timeout = 30,
        ?callable $transport = null,
        protected ?string $embeddingModelName = null,
    ) {
        $this->baseUrl = rtrim($baseUrl, '/');
        $this->transport = $transport;
    }

    public function lastError(): ?string
    {
        return $this->error;
    }

    /**
     * The model embeddings() posts: the configured embedding model
     * when one was given, otherwise the chat model (M28 fallback).
     */
    protected function embeddingModel(): string
    {
        return $this->embeddingModelName !== null && $this->embeddingModelName !== ''
            ? $this->embeddingModelName
            : $this->model;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, string> $headers
     */
    protected function request(string $method, string $url, array $payload, array $headers): HttpResponse
    {
        if ($this->apiKey === '') {
            throw new AiException($this->name() . ': API key is not configured.');
        }

        if ($this->transport !== null) {
            // The callable's contract returns HttpResponse; the declared
            // return type enforces it (a bad transport fails loudly here).
            return ($this->transport)($method, $url, $payload, $headers);
        }

        // Per-provider timeout via the shared Http client. Http::timeout()
        // sets a process-global default, so only touch it when this
        // provider's timeout differs from Http's own default, and restore
        // that default afterwards (try/finally) so later callers are not
        // affected by this provider's setting.
        $restoreTimeout = $this->timeout !== self::HTTP_DEFAULT_TIMEOUT;
        if ($restoreTimeout) {
            Http::timeout($this->timeout);
        }

        try {
            if ($method === 'GET') {
                return Http::get($url, [], $headers);
            }

            $headers['Content-Type'] = 'application/json';
            return Http::post($url, $payload, $headers);
        } finally {
            if ($restoreTimeout) {
                Http::timeout(self::HTTP_DEFAULT_TIMEOUT);
            }
        }
    }

    /**
     * Throw on non-2xx, otherwise return the decoded JSON body.
     *
     * The status is checked through decodeJson()'s message: a non-JSON
     * error body (e.g. an HTML 500 page) still reports its HTTP status
     * instead of only "response is not valid JSON".
     *
     * @return array<string, mixed>
     */
    protected function requireOk(HttpResponse $response, string $action): array
    {
        $data = $this->decodeJson($response, $action);

        if ($response->status() >= 400) {
            $message = $this->extractErrorMessage($data, $response);
            $this->error = $message;
            throw new AiException(
                $this->name() . ' ' . $action . ' failed (HTTP ' . $response->status() . '): ' . $message
            );
        }

        $this->error = null;
        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeJson(HttpResponse $response, string $action): array
    {
        $body = trim($response->body());
        if ($body === '') {
            throw new AiException(
                $this->name() . ' ' . $action . ' failed (HTTP ' . $response->status() . '): empty response body.'
            );
        }

        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new AiException(
                $this->name() . ' ' . $action . ' failed (HTTP ' . $response->status()
                . '): response is not valid JSON.'
            );
        }

        /** @var array<string, mixed> $data */
        return $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    protected function extractErrorMessage(array $data, HttpResponse $response): string
    {
        $error = $data['error'] ?? null;
        if (is_array($error) && isset($error['message']) && is_string($error['message'])) {
            return $error['message'];
        }
        if (is_string($error) && $error !== '') {
            return $error;
        }
        if (isset($data['message']) && is_string($data['message']) && $data['message'] !== '') {
            return $data['message'];
        }

        $body = trim($response->body());
        return $body !== '' ? substr($body, 0, 200) : 'unknown provider error';
    }

    /**
     * @param array<mixed> $usage
     * @return array{prompt_tokens: int, completion_tokens: int, total_tokens: int}
     */
    protected function normalizeUsage(array $usage): array
    {
        // Negative provider-reported usage must never reduce a budget or
        // a counter: clamp every field to zero (mirrors Agent::usageInt()).
        $prompt = max(0, self::toInt($usage['prompt_tokens'] ?? $usage['input_tokens'] ?? 0));
        $completion = max(0, self::toInt($usage['completion_tokens'] ?? $usage['output_tokens'] ?? 0));
        $total = max(0, self::toInt($usage['total_tokens'] ?? ($prompt + $completion)));
        return ['prompt_tokens' => $prompt, 'completion_tokens' => $completion, 'total_tokens' => $total];
    }

    /**
     * A provider must return exactly one embedding per input text. A
     * short (or long) response is a loud AiException here, at the
     * provider layer, so every caller — Embeddings, SimilaritySearch,
     * direct provider callers — gets the check instead of silently
     * indexing the wrong vectors or taking a wrong [0].
     *
     * @param list<list<float>> $vectors
     */
    protected function requireEmbeddingCount(array $vectors, int $expected): void
    {
        $got = count($vectors);
        if ($got !== $expected) {
            throw new AiException(
                $this->name() . ': embeddings response returned ' . $got
                . ($got === 1 ? ' embedding' : ' embeddings') . ' for ' . $expected
                . ($expected === 1 ? ' text' : ' texts') . '.'
            );
        }
    }

    /** Non-numeric usage values (bad provider payloads) count as 0. */
    private static function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Runtime validation for caller-supplied messages (the declared shape
     * is trusted by callers, but a malformed array must fail here with a
     * clear AiException, not inside a provider payload build).
     *
     * Content is a string for plain messages, or a list of content
     * blocks/parts when the Agent has translated tool-round history for a
     * native provider (Anthropic `tool_use`/`tool_result` blocks, Gemini
     * `functionCall`/`functionResponse` parts).
     *
     * @param list<array<string, mixed>> $messages
     */
    protected function requireMessages(array $messages): void
    {
        if ($messages === []) {
            throw new AiException($this->name() . ': at least one message is required.');
        }
        foreach ($messages as $message) {
            if (
                !isset($message['role'], $message['content'])
                || !is_string($message['role'])
                || (!is_string($message['content']) && !is_array($message['content']))
            ) {
                throw new AiException(
                    $this->name() . ': each message needs a string role and string or list content.'
                );
            }
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function optionInt(array $options, string $key, ?int $default): ?int
    {
        $value = $options[$key] ?? $default;
        return is_numeric($value) ? (int) $value : $default;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function optionFloat(array $options, string $key, ?float $default): ?float
    {
        $value = $options[$key] ?? $default;
        return is_numeric($value) ? (float) $value : $default;
    }
}
