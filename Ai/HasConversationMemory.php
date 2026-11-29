<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * Conversation-memory behaviour for a class that talks to an LLM.
 *
 * The store is injectable: call {@see setConversationStore()} (or override
 * {@see conversationStore()}) in tests to swap the default
 * {@see SqliteConversationStore} for a fake/in-memory store.
 *
 * @package Siro\Core\Ai
 */
trait HasConversationMemory
{
    private ?ConversationStore $conversationStore = null;

    public function setConversationStore(ConversationStore $store): void
    {
        $this->conversationStore = $store;
    }

    protected function conversationStore(): ConversationStore
    {
        if ($this->conversationStore === null) {
            $this->conversationStore = new SqliteConversationStore();
        }

        return $this->conversationStore;
    }

    /**
     * @param array{title?: string|null, user_id?: string|null, provider?: string|null, model?: string|null} $attributes
     */
    public function startConversation(array $attributes = []): int|string
    {
        return $this->conversationStore()->saveConversation($attributes);
    }

    /**
     * @param array{prompt_tokens?: int, completion_tokens?: int, total_tokens?: int} $usage
     */
    public function addMessage(int|string $conversationId, string $role, string $content, ?array $usage = null): void
    {
        $this->conversationStore()->saveMessage([
            'conversation_id' => $conversationId,
            'role' => $role,
            'content' => $content,
            'prompt_tokens' => (int) ($usage['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($usage['completion_tokens'] ?? 0),
        ]);
    }

    /**
     * @return list<array{role: string, content: string, prompt_tokens: int, completion_tokens: int}>
     */
    public function conversationMessages(int|string $conversationId): array
    {
        return $this->conversationStore()->messagesFor($conversationId);
    }
}
