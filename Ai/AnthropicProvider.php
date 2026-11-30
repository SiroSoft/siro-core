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
     * @param list<array{role: string, content: string|list<array<string, mixed>>}> $messages
     *   Content is a string for plain messages, or a list of content blocks
     *   (as produced by the Agent's per-provider translation) for tool
     *   rounds — passed through verbatim to the Messages API.
     * @param array<string, mixed> $options
     * @return array{content: string, model: string, finish_reason: string|null,
     *     usage: array{prompt_tokens: int, completion_tokens: int, total_tokens: int},
     *     tool_calls?: list<array{id: string, name: string, arguments: array<string, mixed>}>}
     */
    public function chat(array $messages, array $options = []): array
    {
        $this->requireMessages($messages);

        // Multiple system messages are merged (concatenated with
        // blank lines), not last-wins: the Messages API takes a
        // single system prompt, and silently dropping all but the
        // last system message loses instructions.
        $systems = [];
        $converted = [];
        foreach ($messages as $message) {
            if ($message['role'] === 'system') {
                $content = $message['content'];
                if (is_string($content)) {
                    if ($content !== '') {
                        $systems[] = $content;
                    }
                } else {
                    // A list of content blocks: join the text blocks.
                    $text = '';
                    foreach ($content as $block) {
                        if (isset($block['text']) && is_string($block['text'])) {
                            $text .= $block['text'];
                        }
                    }
                    if ($text !== '') {
                        $systems[] = $text;
                    }
                }
                continue;
            }
            $converted[] = ['role' => $message['role'], 'content' => $message['content']];
        }
        $system = $systems !== [] ? implode("\n\n", $systems) : null;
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
        $tools = $options['tools'] ?? null;
        if (is_array($tools) && $tools !== []) {
            $payload['tools'] = $this->translateTools($tools);
        }

        $response = $this->request('POST', $this->baseUrl . '/v1/messages', $payload, $this->headers());
        $data = $this->requireOk($response, 'chat');

        $blocks = $data['content'] ?? null;
        if (!is_array($blocks) || $blocks === []) {
            throw new AiException('anthropic: chat response has no content blocks.');
        }
        $text = '';
        $toolCalls = [];
        foreach ($blocks as $block) {
            if (!is_array($block)) {
                continue;
            }
            if (($block['type'] ?? '') === 'text' && isset($block['text']) && is_string($block['text'])) {
                $text .= $block['text'];
            } elseif (($block['type'] ?? '') === 'tool_use') {
                $toolCalls[] = $this->parseToolUseBlock($block);
            }
        }
        // A response may carry only tool_use blocks and no text.
        if ($text === '' && $toolCalls === []) {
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

        $result = [
            'content' => $text,
            'model' => $model,
            'finish_reason' => $stopReason,
            'usage' => $this->normalizeUsage(is_array($usage) ? $usage : []),
        ];
        if ($toolCalls !== []) {
            $result['tool_calls'] = $toolCalls;
        }
        return $result;
    }

    /**
     * Translate OpenAI function-tool shapes to Anthropic tools:
     * `{name, description, input_schema: <parameters>}` per tool.
     * Entries already in Anthropic shape (`{name, ...}`) pass through.
     *
     * @param array<mixed, mixed> $tools
     * @return list<array<string, mixed>>
     */
    private function translateTools(array $tools): array
    {
        $translated = [];
        foreach ($tools as $tool) {
            if (!is_array($tool)) {
                continue;
            }
            $function = $tool['function'] ?? null;
            if (is_array($function)) {
                $parameters = $function['parameters'] ?? ['type' => 'object', 'properties' => []];
                $translated[] = [
                    'name' => $function['name'] ?? '',
                    'description' => $function['description'] ?? '',
                    'input_schema' => is_array($parameters) ? $parameters : ['type' => 'object'],
                ];
                continue;
            }
            if (isset($tool['name']) && is_string($tool['name'])) {
                $translated[] = [
                    'name' => $tool['name'],
                    'description' => $tool['description'] ?? '',
                    'input_schema' => isset($tool['input_schema']) && is_array($tool['input_schema'])
                        ? $tool['input_schema']
                        : ['type' => 'object'],
                ];
            }
        }
        return $translated;
    }

    /**
     * Map one Anthropic `tool_use` content block to the normalized shape.
     *
     * @param array<mixed, mixed> $block
     * @return array{id: string, name: string, arguments: array<string, mixed>}
     */
    private function parseToolUseBlock(array $block): array
    {
        $name = $block['name'] ?? null;
        if (!is_string($name) || $name === '') {
            throw new AiException('anthropic: chat response tool_use block has no name.');
        }
        $input = $block['input'] ?? [];
        if (!is_array($input)) {
            throw new AiException("anthropic: tool_use input for tool '{$name}' must be an object.");
        }
        // A JSON list is not a tool-arguments object (M5). An empty
        // list ([]) is the empty object, as elsewhere.
        if (array_is_list($input) && $input !== []) {
            throw new AiException("anthropic: tool_use input for tool '{$name}' must be an object, got a list.");
        }
        $id = $block['id'] ?? null;
        /** @var array<string, mixed> $input */
        return [
            // A missing or empty-string id is normalised to a
            // generated unique id (R3B-N12).
            'id' => is_string($id) && $id !== '' ? $id : ToolCallId::generate(),
            'name' => $name,
            'arguments' => $input,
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
