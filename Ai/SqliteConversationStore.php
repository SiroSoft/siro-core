<?php

declare(strict_types=1);

namespace Siro\Core\Ai;

use Siro\Core\Database;

/**
 * Default {@see ConversationStore} backed by the core database
 * (`ai_conversations` / `ai_messages` tables, see the sample migration
 * `database/migrations/*_create_ai_conversations_tables.php`).
 *
 * @package Siro\Core\Ai
 */
final class SqliteConversationStore implements ConversationStore
{
    /**
     * @param array{title?: string|null, user_id?: string|null, provider?: string|null, model?: string|null} $data
     */
    public function saveConversation(array $data): int
    {
        $now = date('Y-m-d H:i:s');

        return Database::table('ai_conversations')->insertGetId([
            'title' => $data['title'] ?? null,
            'user_id' => $data['user_id'] ?? null,
            'provider' => $data['provider'] ?? null,
            'model' => $data['model'] ?? null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param array{conversation_id: int|string, role: string, content: string, prompt_tokens?: int,
     *     completion_tokens?: int} $data
     */
    public function saveMessage(array $data): void
    {
        Database::table('ai_messages')->insert([
            'conversation_id' => $data['conversation_id'],
            'role' => $data['role'],
            'content' => $data['content'],
            'prompt_tokens' => (int) ($data['prompt_tokens'] ?? 0),
            'completion_tokens' => (int) ($data['completion_tokens'] ?? 0),
            'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /**
     * @return list<array{role: string, content: string, prompt_tokens: int, completion_tokens: int}>
     */
    public function messagesFor(int|string $conversationId): array
    {
        $rows = Database::table('ai_messages')
            ->where('conversation_id', $conversationId)
            ->orderBy('id', 'asc')
            ->get();

        $messages = [];
        foreach ($rows as $row) {
            $role = $row['role'] ?? '';
            $content = $row['content'] ?? '';
            $promptTokens = $row['prompt_tokens'] ?? 0;
            $completionTokens = $row['completion_tokens'] ?? 0;
            $messages[] = [
                'role' => is_scalar($role) ? (string) $role : '',
                'content' => is_scalar($content) ? (string) $content : '',
                'prompt_tokens' => is_numeric($promptTokens) ? (int) $promptTokens : 0,
                'completion_tokens' => is_numeric($completionTokens) ? (int) $completionTokens : 0,
            ];
        }

        return $messages;
    }
}
