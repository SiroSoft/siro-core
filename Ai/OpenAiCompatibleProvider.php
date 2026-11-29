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
     * @param list<array{role: string, content: string}> $messages
     * @param array<string, mixed> $options
     * @return array{content: string, model: string, finish_reason: string|null,
     *     usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int}}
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
        if (!is_array($message) || !isset($message['content']) || !is_string($message['content'])) {
            throw new AiException('openai: chat response has no message content.');
        }

        $usage = $data['usage'] ?? [];
        $model = isset($data['model']) && is_string($data['model']) ? $data['model'] : $this->model;
        $finishReason = isset($first['finish_reason']) && is_string($first['finish_reason'])
            ? $first['finish_reason']
            : null;

        return [
            'content' => $message['content'],
            'model' => $model,
            'finish_reason' => $finishReason,
            'usage' => $this->normalizeUsage(is_array($usage) ? $usage : []),
        ];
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
            'model' => $this->model,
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
                static fn (mixed $value): float => is_numeric($value) ? (float) $value : 0.0,
                $row['embedding']
            );
            $vectors[] = $vector;
        }

        $usage = $data['usage'] ?? [];
        $model = isset($data['model']) && is_string($data['model']) ? $data['model'] : $this->model;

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
