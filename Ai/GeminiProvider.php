<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * Native Gemini API provider (Google AI Studio / Generative Language API).
 *
 * Chat goes to :generateContent with the key as an x-goog-api-key header
 * (never in the URL, so it never lands in logs or traces); the system
 * prompt becomes systemInstruction and the assistant role is "model".
 * Embeddings use :batchEmbedContents.
 *
 * @package Siro\Core\Ai
 */
final class GeminiProvider extends AbstractProvider
{
    public const DEFAULT_BASE_URL = 'https://generativelanguage.googleapis.com';
    public const API_VERSION = 'v1beta';

    public function name(): string
    {
        return 'gemini';
    }

    /**
     * @param list<array{role: string, content: string|list<array<string, mixed>>}> $messages
     *   Content is a string for plain messages, or a list of parts (as
     *   produced by the Agent's per-provider translation) for tool rounds.
     *   A legacy `role: "function"` message is translated to a
     *   `functionResponse` part in a `role: "user"` content — the
     *   generateContent `Content.role` supports only `user`/`model`,
     *   so the legacy role is never sent.
     * @param array<string, mixed> $options
     * @return array{content: string, model: string, finish_reason: string|null,
     *     usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int},
     *     tool_calls?: list<array{id: string, name: string, arguments: array<string, mixed>}>}
     */
    public function chat(array $messages, array $options = []): array
    {
        $this->requireMessages($messages);

        $system = null;
        $contents = [];
        /** @var list<array<string, mixed>> $pendingResponses */
        $pendingResponses = [];
        $flushResponses = static function () use (&$contents, &$pendingResponses): void {
            if ($pendingResponses === []) {
                return;
            }
            $contents[] = ['role' => 'user', 'parts' => $pendingResponses];
            $pendingResponses = [];
        };
        foreach ($messages as $message) {
            if ($message['role'] === 'system') {
                $system = $message['content'];
                continue;
            }
            if ($message['role'] === 'function') {
                // Legacy role: translate to a functionResponse part in a
                // 'user' content, exactly like the Agent's
                // translateForGemini() does. Consecutive function results
                // merge into one content so user/model alternation holds.
                $pendingResponses = array_merge($pendingResponses, $this->functionMessageParts($message));
                continue;
            }
            $flushResponses();
            // Messages already translated by the Agent carry the native
            // 'model' role and parts lists; pass those through untouched.
            // Plain role/content pairs are wrapped as one text part,
            // with assistant mapped to 'model' as before.
            $role = $message['role'] === 'model' || $message['role'] === 'assistant' ? 'model' : 'user';
            $content = $message['content'];
            $parts = is_array($content) ? $content : [['text' => $content]];
            $contents[] = ['role' => $role, 'parts' => $parts];
        }
        $flushResponses();
        if ($contents === []) {
            throw new AiException('gemini: at least one non-system message is required.');
        }

        $payload = ['contents' => $contents];
        if ($system !== null) {
            $payload['systemInstruction'] = ['parts' => [['text' => $system]]];
        }
        $generationConfig = [];
        $temperature = $this->optionFloat($options, 'temperature', null);
        if ($temperature !== null) {
            $generationConfig['temperature'] = $temperature;
        }
        $maxTokens = $this->optionInt($options, 'max_tokens', null);
        if ($maxTokens !== null) {
            $generationConfig['maxOutputTokens'] = $maxTokens;
        }
        if ($generationConfig !== []) {
            $payload['generationConfig'] = $generationConfig;
        }
        $tools = $options['tools'] ?? null;
        if (is_array($tools) && $tools !== []) {
            $payload['tools'] = [['functionDeclarations' => $this->translateTools($tools)]];
        }

        $url = $this->baseUrl . '/' . self::API_VERSION . '/models/' . rawurlencode($this->model) . ':generateContent';
        $response = $this->request('POST', $url, $payload, $this->headers());
        $data = $this->requireOk($response, 'chat');

        $candidates = $data['candidates'] ?? null;
        if (!is_array($candidates) || $candidates === []) {
            throw new AiException('gemini: chat response has no candidates.');
        }
        $first = $candidates[0];
        if (!is_array($first)) {
            throw new AiException('gemini: chat response candidate is malformed.');
        }
        $content = $first['content'] ?? null;
        $parts = is_array($content) ? ($content['parts'] ?? null) : null;
        if (!is_array($parts) || $parts === []) {
            throw new AiException('gemini: chat response has no content parts.');
        }
        $text = '';
        $toolCalls = [];
        foreach ($parts as $part) {
            if (!is_array($part)) {
                continue;
            }
            if (isset($part['text']) && is_string($part['text'])) {
                $text .= $part['text'];
            } elseif (isset($part['functionCall']) && is_array($part['functionCall'])) {
                $toolCalls[] = $this->parseFunctionCallPart($part['functionCall']);
            }
        }
        // A response may carry only functionCall parts and no text.
        if ($text === '' && $toolCalls === []) {
            throw new AiException('gemini: chat response has no text content.');
        }

        $usage = $data['usageMetadata'] ?? [];
        if (is_array($usage)) {
            $usage['prompt_tokens'] = $usage['promptTokenCount'] ?? 0;
            $usage['completion_tokens'] = $usage['candidatesTokenCount'] ?? 0;
            $usage['total_tokens'] = $usage['totalTokenCount'] ?? 0;
        }
        $finishReason = isset($first['finishReason']) && is_string($first['finishReason'])
            ? $first['finishReason']
            : null;

        $result = [
            'content' => $text,
            'model' => $this->model,
            'finish_reason' => $finishReason,
            'usage' => $this->normalizeUsage(is_array($usage) ? $usage : []),
        ];
        if ($toolCalls !== []) {
            $result['tool_calls'] = $toolCalls;
        }
        return $result;
    }

    /**
     * Translate one legacy `role: "function"` message to
     * `functionResponse` parts for a `user` content.
     *
     * String content becomes a single functionResponse (name from the
     * message's `name`, as the legacy OpenAI function-message shape
     * carries it); a list content is already functionResponse parts
     * and passes through unchanged.
     *
     * @param array<string, mixed> $message
     * @return list<array<string, mixed>>
     */
    private function functionMessageParts(array $message): array
    {
        $content = $message['content'];
        if (is_string($content)) {
            $name = $message['name'] ?? '';
            return [[
                'functionResponse' => [
                    'name' => is_string($name) ? $name : '',
                    'response' => ['content' => $content],
                ],
            ]];
        }
        if (is_array($content)) {
            // A single part (associative) vs a list of parts.
            if (isset($content['functionResponse'])) {
                /** @var array<string, mixed> $content */
                return [$content];
            }
            /** @var list<array<string, mixed>> $parts */
            $parts = array_values($content);
            return $parts;
        }
        return [];
    }

    /**
     * Translate OpenAI function-tool shapes to Gemini function declarations:
     * `{name, description, parameters}` per tool. Entries already in
     * Gemini shape (`{name, ...}`) pass through.
     *
     * @param array<mixed, mixed> $tools
     * @return list<array<string, mixed>>
     */
    private function translateTools(array $tools): array
    {
        $declarations = [];
        foreach ($tools as $tool) {
            if (!is_array($tool)) {
                continue;
            }
            $function = $tool['function'] ?? null;
            if (is_array($function)) {
                $parameters = $function['parameters'] ?? ['type' => 'object', 'properties' => []];
                $declarations[] = [
                    'name' => $function['name'] ?? '',
                    'description' => $function['description'] ?? '',
                    'parameters' => is_array($parameters) ? $parameters : ['type' => 'object'],
                ];
                continue;
            }
            if (isset($tool['name']) && is_string($tool['name'])) {
                $declarations[] = [
                    'name' => $tool['name'],
                    'description' => $tool['description'] ?? '',
                    'parameters' => isset($tool['parameters']) && is_array($tool['parameters'])
                        ? $tool['parameters']
                        : ['type' => 'object'],
                ];
            }
        }
        return $declarations;
    }

    /**
     * Map one Gemini `functionCall` part to the normalized shape.
     * Gemini carries no per-call id, so a unique id is generated
     * (R3B-N12): using the tool name as the id makes two calls to the
     * same tool in one round collide.
     *
     * @param array<mixed, mixed> $call
     * @return array{id: string, name: string, arguments: array<string, mixed>}
     */
    private function parseFunctionCallPart(array $call): array
    {
        $name = $call['name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new AiException('gemini: chat response functionCall part has no name.');
        }
        $args = $call['args'] ?? [];
        if (!is_array($args)) {
            throw new AiException("gemini: functionCall args for tool '{$name}' must be an object.");
        }
        // A JSON list is not a tool-arguments object (M5). An empty
        // list ([]) is the empty object, as elsewhere.
        if (array_is_list($args) && $args !== []) {
            throw new AiException("gemini: functionCall args for tool '{$name}' must be an object, got a list.");
        }
        /** @var array<string, mixed> $args */
        return ['id' => ToolCallId::generate(), 'name' => $name, 'arguments' => $args];
    }

    /**
     * @param list<string> $texts
     * @param array<string, mixed> $options
     * @return array{embeddings: list<list<float>>, model: string,
     *     usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int}}
     */
    public function embeddings(array $texts, array $options = []): array
    {
        if ($texts === []) {
            throw new AiException('gemini: at least one text is required for embeddings.');
        }

        $requests = [];
        foreach ($texts as $text) {
            $requests[] = [
                // The per-request model is a resource name in the JSON
                // body, not a URL segment: the chat/embedding model
                // (M28) goes here verbatim, while the URL below encodes
                // it. (For :batchEmbedContents the model in the URL and
                // in each request must match.)
                'model' => 'models/' . $this->embeddingModel(),
                'content' => ['parts' => [['text' => $text]]],
            ];
        }

        $url = $this->baseUrl . '/' . self::API_VERSION . '/models/'
            . rawurlencode($this->embeddingModel()) . ':batchEmbedContents';
        $response = $this->request('POST', $url, ['requests' => $requests], $this->headers());
        $data = $this->requireOk($response, 'embeddings');

        $rows = $data['embeddings'] ?? null;
        if (!is_array($rows) || $rows === []) {
            throw new AiException('gemini: embeddings response has no embeddings.');
        }

        $vectors = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['values']) || !is_array($row['values'])) {
                throw new AiException('gemini: embeddings response row is malformed.');
            }
            /** @var list<float> $vector */
            $vector = array_map(
                static fn (mixed $value): float => is_numeric($value)
                    ? (float) $value
                    : throw new AiException('gemini: embeddings response contains a non-numeric value.'),
                $row['values']
            );
            $vectors[] = $vector;
        }
        $this->requireEmbeddingCount($vectors, count($texts));

        // The BatchEmbedContents API DOES return usage:
        // `usageMetadata.promptTokenCount` (vendor docs; the Go SDK
        // models the same field). There are no completion tokens for
        // embeddings, so completion stays 0 — honestly, not
        // fabricated. When the API omits usageMetadata (older
        // responses), all three stay 0.
        $usageMeta = $data['usageMetadata'] ?? [];
        $promptTokens = is_array($usageMeta) && is_numeric($usageMeta['promptTokenCount'] ?? null)
            ? (int) $usageMeta['promptTokenCount']
            : 0;
        $totalTokens = is_array($usageMeta) && is_numeric($usageMeta['totalTokenCount'] ?? null)
            ? (int) $usageMeta['totalTokenCount']
            : $promptTokens;

        return [
            'embeddings' => $vectors,
            'model' => $this->embeddingModel(),
            'usage' => $this->normalizeUsage([
                'prompt_tokens' => $promptTokens,
                'completion_tokens' => 0,
                'total_tokens' => $totalTokens,
            ]),
        ];
    }

    public function testConnection(): bool
    {
        try {
            $response = $this->request(
                'GET',
                $this->baseUrl . '/' . self::API_VERSION . '/models',
                [],
                $this->headers()
            );
            $data = $this->requireOk($response, 'test-connection');
            return isset($data['models']) && is_array($data['models']);
        } catch (AiException $e) {
            $this->error = $e->getMessage();
            return false;
        } catch (\RuntimeException $e) {
            $this->error = $e->getMessage();
            return false;
        }
    }

    /** @return array<string, string> */
    private function headers(): array
    {
        return ['x-goog-api-key' => $this->apiKey];
    }
}
