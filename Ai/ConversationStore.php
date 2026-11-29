<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

/**
 * Persistence for AI conversations and their messages.
 *
 * @package Siro\Core\Ai
 */
interface ConversationStore
{
    /**
     * Persist a conversation row and return its id.
     *
     * @param array{title?: string|null, user_id?: string|null, provider?: string|null, model?: string|null} $data
     */
    public function saveConversation(array $data): int|string;

    /**
     * Persist one message of a conversation.
     *
     * @param array{conversation_id: int|string, role: string, content: string, prompt_tokens?: int,
     *     completion_tokens?: int} $data
     */
    public function saveMessage(array $data): void;

    /**
     * Messages of a conversation, oldest first.
     *
     * @return list<array{role: string, content: string, prompt_tokens: int, completion_tokens: int}>
     */
    public function messagesFor(int|string $conversationId): array;
}
