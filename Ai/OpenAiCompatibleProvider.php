<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * OpenAI-compatible chat + embeddings provider (the default).
 *
 * One implementation serves OpenAI, Groq, DeepSeek, OpenRouter and any
 * other vendor exposing the /chat/completions + /embeddings shape — only
 * the base URL, key and model change (see config/ai.php).
 *
 * @package Siro\Core\Ai
 */
final class OpenAiCompatibleProvider extends AbstractProvider
{
    public const DEFAULT_BASE_URL = 'https://api.openai.com/v1';

    public function name(): string
    {
        return 'openai';
    }

    /**
     * @param list<array{role: string, content: string|list<array<string, mixed>>}> $messages
     * @param array<string, mixed> $options
     * @return array{content: string, model: string, finish_reason: string|null,
     *     usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int},
     *     tool_calls?: list<array{id: string, name: string, arguments: array<string, mixed>}>}
     */
    public function chat(array $messages, array $options = []): array
    {
        $this->requireMessages($messages);

        $payload = [
            'model' => $this->model,
            'messages' => $messages,
        ];
        $temperature = $this->optionFloat($options, 'temperature', null);
        if ($temperature !== null) {
            $payload['temperature'] = $temperature;
        }
        $maxTokens = $this->optionInt($options, 'max_tokens', null);
        if ($maxTokens !== null) {
            $payload['max_tokens'] = $maxTokens;
        }
        $tools = $options['tools'] ?? null;
        if (is_array($tools) && $tools !== []) {
            $payload['tools'] = array_values($tools);
        }

        $response = $this->request('POST', $this->baseUrl . '/chat/completions', $payload, [
            'Authorization' => 'Bearer ' . $this->apiKey,
        ]);
        $data = $this->requireOk($response, 'chat');

        $choices = $data['choices'] ?? null;
        if (!is_array($choices) || $choices === []) {
            throw new AiException('openai: chat response has no choices.');
        }
        $first = $choices[0];
        if (!is_array($first)) {
            throw new AiException('openai: chat response choice is malformed.');
        }
        $message = $first['message'] ?? null;
        if (!is_array($message)) {
            throw new AiException('openai: chat response has no message.');
        }
        $toolCalls = $this->parseToolCalls($message);
        // content may be null/absent when the model only returns tool calls.
        $content = $message['content'] ?? null;
        if (!is_string($content)) {
            if ($toolCalls === []) {
                throw new AiException('openai: chat response has no message content.');
            }
            $content = '';
        }

        $usage = $data['usage'] ?? [];
        $model = isset($data['model']) && is_string($data['model']) ? $data['model'] : $this->model;
        $finishReason = isset($first['finish_reason']) && is_string($first['finish_reason'])
            ? $first['finish_reason']
            : null;

        $result = [
            'content' => $content,
            'model' => $model,
            'finish_reason' => $finishReason,
            'usage' => $this->normalizeUsage(is_array($usage) ? $usage : []),
        ];
        if ($toolCalls !== []) {
            $result['tool_calls'] = $toolCalls;
        }
        return $result;
    }

    /**
     * Map OpenAI `message.tool_calls[]` to the normalized shape
     * (CONTRACT.md amendment): `[{id, name, arguments}]` with arguments
     * JSON-decoded. Malformed arguments JSON throws AiException.
     *
     * @param array<mixed, mixed> $message
     * @return list<array{id: string, name: string, arguments: array<string, mixed>}>
     */
    private function parseToolCalls(array $message): array
    {
        $raw = $message['tool_calls'] ?? null;
        if ($raw === null) {
            return [];
        }
        if (!is_array($raw)) {
            throw new AiException('openai: chat response tool_calls is malformed.');
        }
        $calls = [];
        foreach ($raw as $entry) {
            if (!is_array($entry)) {
                throw new AiException('openai: chat response tool_call is malformed.');
            }
            $function = $entry['function'] ?? null;
            if (!is_array($function)) {
                throw new AiException('openai: chat response tool_call has no function.');
            }
            $name = $function['name'] ?? null;
            if (!is_string($name) || $name === '') {
                throw new AiException('openai: chat response tool_call has no function name.');
            }
            $argumentsRaw = $function['arguments'] ?? null;
            if ($argumentsRaw === null || $argumentsRaw === '') {
                $arguments = [];
            } elseif (is_array($argumentsRaw)) {
                // Already-decoded array form: a JSON list is not a
                // tool-arguments object — reject it (M5). An empty
                // list ([]) is the empty object, as elsewhere.
                if (array_is_list($argumentsRaw) && $argumentsRaw !== []) {
                    throw new AiException(
                        "openai: tool call arguments for tool '{$name}' must be a JSON object, got a list."
                    );
                }
                /** @var array<string, mixed> $argumentsRaw */
                $arguments = $argumentsRaw;
            } elseif (is_string($argumentsRaw)) {
                $decoded = json_decode($argumentsRaw, true);
                if (!is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
                    throw new AiException(
                        "openai: tool call arguments for tool '{$name}' are not valid JSON: "
                        . json_last_error_msg() . '.'
                    );
                }
                if (array_is_list($decoded) && $decoded !== []) {
                    throw new AiException(
                        "openai: tool call arguments for tool '{$name}' must be a JSON object, got a list."
                    );
                }
                /** @var array<string, mixed> $decoded */
                $arguments = $decoded;
            } else {
                throw new AiException(
                    "openai: tool call arguments for tool '{$name}' must be a JSON object string."
                );
            }
            $id = $entry['id'] ?? null;
            $calls[] = [
                // A missing or empty-string id is normalised to a
                // generated unique id (R3B-N12) — "" must never reach
                // the Agent, or two calls in one round collide.
                'id' => is_string($id) && $id !== '' ? $id : ToolCallId::generate(),
                'name' => $name,
                'arguments' => $arguments,
            ];
        }
        return $calls;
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
            throw new AiException('openai: at least one text is required for embeddings.');
        }

        $response = $this->request('POST', $this->baseUrl . '/embeddings', [
            // Embeddings use the configured embedding model when one
            // is set (M28); the chat model is only the fallback.
            'model' => $this->embeddingModel(),
            'input' => $texts,
        ], [
            'Authorization' => 'Bearer ' . $this->apiKey,
        ]);
        $data = $this->requireOk($response, 'embeddings');

        $rows = $data['data'] ?? null;
        if (!is_array($rows) || $rows === []) {
            throw new AiException('openai: embeddings response has no data.');
        }

        $vectors = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['embedding']) || !is_array($row['embedding'])) {
                throw new AiException('openai: embeddings response row is malformed.');
            }
            /** @var list<float> $vector */
            $vector = array_map(
                static fn (mixed $value): float => is_numeric($value)
                    ? (float) $value
                    : throw new AiException('openai: embeddings response contains a non-numeric value.'),
                $row['embedding']
            );
            $vectors[] = $vector;
        }
        $this->requireEmbeddingCount($vectors, count($texts));

        $usage = $data['usage'] ?? [];
        $model = isset($data['model']) && is_string($data['model']) ? $data['model'] : $this->embeddingModel();

        return [
            'embeddings' => $vectors,
            'model' => $model,
            'usage' => $this->normalizeUsage(is_array($usage) ? $usage : []),
        ];
    }

    public function testConnection(): bool
    {
        try {
            $response = $this->request('GET', $this->baseUrl . '/models', [], [
                'Authorization' => 'Bearer ' . $this->apiKey,
            ]);
            $data = $this->requireOk($response, 'test-connection');
            return isset($data['data']) && is_array($data['data']);
        } catch (AiException $e) {
            $this->error = $e->getMessage();
            return false;
        } catch (\RuntimeException $e) {
            $this->error = $e->getMessage();
            return false;
        }
    }
}
