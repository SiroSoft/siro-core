<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PDO;
use Siro\Core\Ai\Budget\BudgetTracker;
use Siro\Core\Ai\HasConversationMemory;
use Siro\Core\Ai\Jobs\ProcessConversationJob;
use Siro\Core\Ai\SqliteConversationStore;
use Siro\Core\Database;
use Siro\Core\Queue;
use Siro\Core\QueueInterface;
use Siro\Core\Tests\TestCase;

final class AiConversationMemoryTest extends TestCase
{
    private const MIGRATION = __DIR__ . '/../../database/migrations/'
        . '2026_11_29_082415_create_ai_conversations_tables.php';

    /** @var list<string> */
    private array $storeFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!is_dir('/tmp/g9-a6')) {
            mkdir('/tmp/g9-a6', 0775, true);
        }

        Database::purgeAll();
        Database::configure(['driver' => 'sqlite', 'database' => ':memory:']);
        $this->runMigrationUp();
    }

    protected function tearDown(): void
    {
        Queue::reset();
        Database::purgeAll();
        foreach ($this->storeFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    private function newHost(): object
    {
        return new class {
            use HasConversationMemory;
        };
    }

    private function runMigrationUp(): void
    {
        $migration = require self::MIGRATION;
        $migration->up(Database::connection());
    }

    private function storePath(): string
    {
        $path = '/tmp/g9-a6/budget-' . uniqid('', true) . '.json';
        $this->storeFiles[] = $path;
        return $path;
    }

    /** @return array<int, array<string, mixed>> */
    private function pragma(string $table): array
    {
        /** @var array<int, array<string, mixed>> $rows */
        $rows = Database::select("PRAGMA table_info({$table})");
        return $rows;
    }

    public function testTraitRoundTripWithUsage(): void
    {
        $host = $this->newHost();
        $host->setConversationStore(new SqliteConversationStore());

        $id = $host->startConversation(['title' => 'Hello', 'provider' => 'openai', 'model' => 'gpt-4o-mini']);

        $host->addMessage($id, 'user', 'Hi there', ['prompt_tokens' => 5, 'completion_tokens' => 0]);
        $host->addMessage($id, 'assistant', 'Hello!', ['prompt_tokens' => 5, 'completion_tokens' => 3]);

        $messages = $host->conversationMessages($id);

        $this->assertSame([
            ['role' => 'user', 'content' => 'Hi there', 'prompt_tokens' => 5, 'completion_tokens' => 0],
            ['role' => 'assistant', 'content' => 'Hello!', 'prompt_tokens' => 5, 'completion_tokens' => 3],
        ], $messages);
    }

    public function testStartConversationPersistsAttributes(): void
    {
        $host = $this->newHost();
        $host->setConversationStore(new SqliteConversationStore());

        $id = $host->startConversation([
            'title' => 'T',
            'user_id' => 'u-1',
            'provider' => 'openai',
            'model' => 'gpt-4o-mini',
        ]);

        $this->assertIsInt($id);
        $this->assertGreaterThan(0, $id);

        $row = Database::first('SELECT * FROM ai_conversations WHERE id = :id', ['id' => $id]);
        $this->assertNotNull($row);
        $this->assertSame('T', $row['title']);
        $this->assertSame('u-1', $row['user_id']);
        $this->assertSame('openai', $row['provider']);
        $this->assertSame('gpt-4o-mini', $row['model']);
        $this->assertSame([], $host->conversationMessages($id));
    }

    public function testMigrationCreatesBothTablesWithFrozenColumns(): void
    {
        $conversations = $this->pragma('ai_conversations');
        $this->assertSame(
            ['id', 'title', 'user_id', 'provider', 'model', 'created_at', 'updated_at'],
            array_column($conversations, 'name'),
        );
        $byName = array_column($conversations, null, 'name');
        $this->assertSame(1, (int) $byName['id']['pk']);
        $this->assertSame(0, (int) $byName['title']['notnull']);
        $this->assertSame(1, (int) $byName['created_at']['notnull']);
        $this->assertSame(1, (int) $byName['updated_at']['notnull']);

        $messages = $this->pragma('ai_messages');
        $this->assertSame(
            ['id', 'conversation_id', 'role', 'content', 'prompt_tokens', 'completion_tokens', 'created_at'],
            array_column($messages, 'name'),
        );
        $msgByName = array_column($messages, null, 'name');
        $this->assertSame(1, (int) $msgByName['conversation_id']['notnull']);
        $this->assertSame(1, (int) $msgByName['role']['notnull']);
        $this->assertSame('0', (string) $msgByName['prompt_tokens']['dflt_value']);
        $this->assertSame('0', (string) $msgByName['completion_tokens']['dflt_value']);

        /** @var array<int, array<string, mixed>> $fk */
        $fk = Database::select('PRAGMA foreign_key_list(ai_messages)');
        $this->assertNotSame([], $fk);
        $this->assertSame('ai_conversations', $fk[0]['table']);
        $this->assertSame('conversation_id', $fk[0]['from']);
        $this->assertSame('id', $fk[0]['to']);
    }

    public function testMigrationDownDropsBothTables(): void
    {
        $migration = require self::MIGRATION;
        $pdo = Database::connection();
        $this->assertInstanceOf(PDO::class, $pdo);
        $migration->down($pdo);

        $this->assertSame([], Database::select(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name IN ('ai_conversations', 'ai_messages')",
        ));
    }

    public function testJobHandlerSavesMessageAndRecordsUsage(): void
    {
        $store = new SqliteConversationStore();
        $id = $store->saveConversation(['title' => 'Job turn']);

        $budgetPath = $this->storePath();
        $job = new ProcessConversationJob($store, new BudgetTracker(100000, $budgetPath));
        $this->assertInstanceOf(QueueInterface::class, $job);

        $job->handle([
            'conversation_id' => $id,
            'role' => 'assistant',
            'content' => 'Done.',
            'usage' => ['prompt_tokens' => 12, 'completion_tokens' => 8, 'total_tokens' => 20],
        ]);

        $this->assertSame([
            ['role' => 'assistant', 'content' => 'Done.', 'prompt_tokens' => 12, 'completion_tokens' => 8],
        ], $store->messagesFor($id));
        $this->assertSame(20, (new BudgetTracker(100000, $budgetPath))->usedToday());
    }

    public function testJobHandlerWithDefaultsBuildsItsOwnBudget(): void
    {
        $store = new SqliteConversationStore();
        $id = $store->saveConversation(['title' => 'Defaults']);

        $budgetPath = $this->storePath();
        (new ProcessConversationJob())->handle([
            'conversation_id' => $id,
            'role' => 'user',
            'content' => 'Hello',
            'usage' => ['prompt_tokens' => 4, 'completion_tokens' => 6],
            'budget_store_path' => $budgetPath,
        ]);

        $this->assertSame(10, (new BudgetTracker(100000, $budgetPath))->usedToday());
        $this->assertCount(1, $store->messagesFor($id));
    }

    public function testJobCanBePushedViaQueueFake(): void
    {
        Queue::fake();
        Queue::registerJob(ProcessConversationJob::class);

        Queue::push(ProcessConversationJob::class, [
            'conversation_id' => 1,
            'role' => 'user',
            'content' => 'Hello',
        ]);

        Queue::assertPushed(ProcessConversationJob::class, static fn (array $data): bool =>
            ($data['content'] ?? null) === 'Hello');
    }
}
