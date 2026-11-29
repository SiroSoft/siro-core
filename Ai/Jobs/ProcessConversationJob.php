<?php

declare(strict_types=1);

namespace Siro\Core\Ai\Jobs;

use InvalidArgumentException;
use Siro\Core\Ai\Budget\BudgetTracker;
use Siro\Core\Ai\ConversationStore;
use Siro\Core\Ai\SqliteConversationStore;
use Siro\Core\QueueInterface;

/**
 * Runs one long conversation turn off the request path, via the queue.
 *
 * Queue workers instantiate jobs with no arguments
 * (`new $job()` in Queue::work()), so every dependency here is optional
 * and defaults are built lazily inside {@see handle()}. Tests run the
 * handler directly with the payload below — no worker needed.
 *
 * Payload:
 *   conversation_id (int|string, required), role (string, required),
 *   content (string, required),
 *   usage (array{prompt_tokens?: int, completion_tokens?: int,
 *     total_tokens?: int}, optional — recorded against the token budget),
 *   budget_store_path (string, optional — BudgetTracker store file),
 *   daily_token_budget (int, optional — default 100000).
 *
 * @package Siro\Core\Ai\Jobs
 */
final class ProcessConversationJob implements QueueInterface
{
    private ?ConversationStore $store;

    private ?BudgetTracker $budget;

    private ?string $budgetStorePath;

    public function __construct(
        ?ConversationStore $store = null,
        ?BudgetTracker $budget = null,
        ?string $budgetStorePath = null,
    ) {
        $this->store = $store;
        $this->budget = $budget;
        $this->budgetStorePath = $budgetStorePath;
    }

    /** @param array<string, mixed> $data */
    public function handle(array $data = []): void
    {
        $conversationId = $data['conversation_id'] ?? null;
        $role = $data['role'] ?? null;
        $content = $data['content'] ?? null;

        if ((!is_int($conversationId) && !is_string($conversationId)) || $conversationId === '') {
            throw new InvalidArgumentException('ProcessConversationJob requires a conversation_id.');
        }
        if (!is_string($role) || $role === '') {
            throw new InvalidArgumentException('ProcessConversationJob requires a role.');
        }
        if (!is_string($content) || $content === '') {
            throw new InvalidArgumentException('ProcessConversationJob requires content.');
        }

        $usage = $data['usage'] ?? [];
        /** @var array{prompt_tokens?: int, completion_tokens?: int, total_tokens?: int} $usage */
        $usage = is_array($usage) ? $usage : [];
        $promptTokens = (int) ($usage['prompt_tokens'] ?? 0);
        $completionTokens = (int) ($usage['completion_tokens'] ?? 0);
        $totalTokens = (int) ($usage['total_tokens'] ?? ($promptTokens + $completionTokens));

        $store = $this->store ?? new SqliteConversationStore();
        $store->saveMessage([
            'conversation_id' => $conversationId,
            'role' => $role,
            'content' => $content,
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
        ]);

        $budget = $this->budget;
        if ($budget === null) {
            $dailyLimit = $data['daily_token_budget'] ?? null;
            $storePath = $data['budget_store_path'] ?? $this->budgetStorePath;
            $budget = new BudgetTracker(
                is_numeric($dailyLimit) ? (int) $dailyLimit : 100000,
                is_string($storePath) ? $storePath : null,
            );
        }
        $budget->record(['total_tokens' => $totalTokens]);
    }
}
