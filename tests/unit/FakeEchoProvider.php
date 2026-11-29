<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Ai\LlmProvider;

/**
 * Test double: echoes the last user message. No network, no keys.
 *
 * @internal
 */
final class FakeEchoProvider implements LlmProvider
{
    /** @var list<array{role: string, content: string}> */
    public array $lastMessages = [];

    public function name(): string
    {
        return 'fake';
    }

    /**
     * @param list<array{role: string, content: string}> $messages
     * @param array<string, mixed> $options
     */
    public function chat(array $messages, array $options = []): array
    {
        $this->lastMessages = $messages;
        $lastUser = '';
        foreach (array_reverse($messages) as $message) {
            if ($message['role'] === 'user') {
                $lastUser = $message['content'];
                break;
            }
        }
        return [
            'content' => 'Echo: ' . $lastUser,
            'model' => 'fake',
            'finish_reason' => 'stop',
            'usage' => ['prompt_tokens' => 1, 'completion_tokens' => 1, 'total_tokens' => 2],
        ];
    }

    /**
     * @param list<string> $texts
     * @param array<string, mixed> $options
     */
    public function embeddings(array $texts, array $options = []): array
    {
        return [
            'embeddings' => array_map(static fn (): array => [0.1, 0.2], $texts),
            'model' => 'fake',
            'usage' => ['prompt_tokens' => 0, 'completion_tokens' => 0, 'total_tokens' => 0],
        ];
    }

    public function testConnection(): bool
    {
        return true;
    }

    public function lastError(): ?string
    {
        return null;
    }
}
