<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * Native Anthropic Messages API provider.
 *
 * Anthropic has no OpenAI-compatible chat endpoint and no embeddings
 * API, so it gets its own adapter: POST /v1/messages with the
 * x-api-key / anthropic-version headers, system prompt as a top-level
 * field, and content blocks in the response.
 *
 * @package Siro\Core\Ai
 */
final class AnthropicProvider extends AbstractProvider
{
    public const DEFAULT_BASE_URL = 'https://api.anthropic.com';
    public const API_VERSION = '2023-06-01';

    public function name(): string
    {
        return 'anthropic';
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

        $system = null;
        $converted = [];
        foreach ($messages as $message) {
            if ($message['role'] === 'system') {
                $system = $message['content'];
                continue;
            }
            $converted[] = ['role' => $message['role'], 'content' => $message['content']];
        }
        if ($converted === []) {
            throw new AiException('anthropic: at least one non-system message is required.');
        }

        $payload = [
            'model' => $this->model,
            'max_tokens' => $this->optionInt($options, 'max_tokens', 1024) ?? 1024,
            'messages' => $converted,
        ];
        if ($system !== null) {
            $payload['system'] = $system;
        }
        $temperature = $this->optionFloat($options, 'temperature', null);
        if ($temperature !== null) {
            $payload['temperature'] = $temperature;
        }

        $response = $this->request('POST', $this->baseUrl . '/v1/messages', $payload, $this->headers());
        $data = $this->requireOk($response, 'chat');

        $blocks = $data['content'] ?? null;
        if (!is_array($blocks) || $blocks === []) {
            throw new AiException('anthropic: chat response has no content blocks.');
        }
        $text = '';
        foreach ($blocks as $block) {
            if (
                is_array($block) && ($block['type'] ?? '') === 'text'
                && isset($block['text']) && is_string($block['text'])
            ) {
                $text .= $block['text'];
            }
        }
        if ($text === '') {
            throw new AiException('anthropic: chat response has no text content.');
        }

        $usage = $data['usage'] ?? [];
        if (is_array($usage)) {
            // Anthropic reports input_tokens / output_tokens.
            $usage['prompt_tokens'] = $usage['input_tokens'] ?? 0;
            $usage['completion_tokens'] = $usage['output_tokens'] ?? 0;
        }
        $model = isset($data['model']) && is_string($data['model']) ? $data['model'] : $this->model;
        $stopReason = isset($data['stop_reason']) && is_string($data['stop_reason']) ? $data['stop_reason'] : null;

        return [
            'content' => $text,
            'model' => $model,
            'finish_reason' => $stopReason,
            'usage' => $this->normalizeUsage(is_array($usage) ? $usage : []),
        ];
    }

    /**
     * Anthropic offers no embeddings API.
     *
     * @param list<string> $texts
     * @param array<string, mixed> $options
     * @return array{embeddings: list<list<float>>, model: string,
     *     usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int}}
     */
    public function embeddings(array $texts, array $options = []): array
    {
        throw new AiException(
            'anthropic: this provider has no embeddings API — use an OpenAI-compatible or Gemini provider.'
        );
    }

    public function testConnection(): bool
    {
        try {
            $response = $this->request('GET', $this->baseUrl . '/v1/models', [], $this->headers());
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

    /** @return array<string, string> */
    private function headers(): array
    {
        return [
            'x-api-key' => $this->apiKey,
            'anthropic-version' => self::API_VERSION,
        ];
    }
}
