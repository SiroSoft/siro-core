<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Auth\OAuth2\Entities\ClientEntity;
use Siro\Core\Auth\OAuth2\Entities\ScopeEntity;
use Siro\Core\Auth\OAuth2\ScopeRepository;
use Siro\Core\Config;
use Siro\Core\Database;
use Siro\Core\Env;
use Siro\Core\Tests\TestCase;

/**
 * Coverage for the two Ai migrations, config/ai.php and
 * Auth/OAuth2/ScopeRepository.php.
 *
 * @covers \Siro\Core\Auth\OAuth2\ScopeRepository
 */
final class CoverageDbAiMigrationsConfigScopeTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Env::reset();
        Database::purgeAll();
        Database::configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'slow_query_threshold' => 500,
        ]);
    }

    /** @return \PDO|null MySQL PDO on localhost/covc_lane_c, or null when unavailable. */
    private function mysqlPdo(): ?\PDO
    {
        try {
            $admin = new \PDO(
                'mysql:host=localhost',
                'root',
                '',
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
            $admin->exec('CREATE DATABASE IF NOT EXISTS covc_lane_c');
            return new \PDO(
                'mysql:host=localhost;dbname=covc_lane_c',
                'root',
                '',
                [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
            );
        } catch (\Throwable) {
            return null;
        }
    }

    private function requireMysql(): \PDO
    {
        $pdo = $this->mysqlPdo();
        if ($pdo === null) {
            $this->markTestSkipped('MySQL unavailable on this VM.');
        }
        Database::purgeAll();
        Database::configure([
            'driver' => 'mysql',
            'host' => 'localhost',
            'username' => 'root',
            'password' => '',
            'database' => 'covc_lane_c',
        ]);
        return Database::connection();
    }

    private function sqlitePlanColumns(): bool
    {
        $stmt = Database::connection()->query('PRAGMA table_info(api_keys)');
        if ($stmt === false) {
            return false;
        }
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $column) {
            if (is_array($column) && ($column['name'] ?? null) === 'plan') {
                return true;
            }
        }
        return false;
    }

    // ------------------------------------------------------------------
    // 2026_12_03 add_plan_to_api_keys migration
    // ------------------------------------------------------------------

    public function testPlanMigrationUpDownSqlite(): void
    {
        $pdo = Database::connection();
        $pdo->exec('CREATE TABLE api_keys (id INTEGER PRIMARY KEY, key_hash TEXT NOT NULL)');
        $pdo->exec("INSERT INTO api_keys (id, key_hash) VALUES (1, 'abc')");

        /** @var object{up: callable(\PDO): void, down: callable(\PDO): void} $migration */
        $migration = require __DIR__ . '/../../database/migrations/2026_12_03_130000_add_plan_to_api_keys.php';

        // No-op when the table does not exist is covered below; here the
        // table exists without the column.
        $migration->up($pdo);
        $this->assertTrue($this->sqlitePlanColumns());
        $row = $pdo->query("SELECT plan FROM api_keys WHERE id = 1")->fetch(\PDO::FETCH_ASSOC);
        $this->assertSame('free', $row['plan']);

        // Idempotent: second up() is a no-op.
        $migration->up($pdo);
        $this->assertTrue($this->sqlitePlanColumns());

        $migration->down($pdo);
        $this->assertFalse($this->sqlitePlanColumns());

        // Idempotent: second down() is a no-op.
        $migration->down($pdo);
        $this->assertFalse($this->sqlitePlanColumns());
    }

    public function testPlanMigrationTableExistsQueryFalse(): void
    {
        // A PDO whose query() always fails: tableExists() returns false and
        // both up() and down() return early.
        $fake = new class extends \PDO {
            public function __construct()
            {
            }

            public function getAttribute(int $attribute): mixed
            {
                return 'sqlite';
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
            {
                return false;
            }
        };
        $migration = require __DIR__ . '/../../database/migrations/2026_12_03_130000_add_plan_to_api_keys.php';
        $migration->up($fake);
        $migration->down($fake);
        $this->assertTrue(true);
    }

    public function testPlanMigrationColumnExistsQueryFalseSqlite(): void
    {
        // First query (tableExists) reports the table present; the second
        // (columnExists) fails, so up() treats the column as missing and
        // down() treats it as already gone.
        $fake = new class extends \PDO {
            public int $calls = 0;

            public function __construct()
            {
            }

            public function getAttribute(int $attribute): mixed
            {
                return 'sqlite';
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
            {
                $this->calls++;
                if ($this->calls === 1) {
                    return new class extends \PDOStatement {
                        public function __construct()
                        {
                        }

                        public function fetchColumn(int $column = 0): mixed
                        {
                            return 1;
                        }
                    };
                }
                return false;
            }

            public function exec(string $statement): int|false
            {
                return 0;
            }
        };
        $migration = require __DIR__ . '/../../database/migrations/2026_12_03_130000_add_plan_to_api_keys.php';
        $migration->up($fake);
        $migration->down($fake);
        $this->assertTrue(true);
    }

    public function testPlanMigrationColumnExistsQueryFalseMysql(): void
    {
        $fake = new class extends \PDO {
            public int $calls = 0;

            public function __construct()
            {
            }

            public function getAttribute(int $attribute): mixed
            {
                return 'mysql';
            }

            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): \PDOStatement|false
            {
                $this->calls++;
                if ($this->calls === 1) {
                    return new class extends \PDOStatement {
                        public function __construct()
                        {
                        }

                        public function fetchColumn(int $column = 0): mixed
                        {
                            return 1;
                        }
                    };
                }
                return false;
            }

            public function exec(string $statement): int|false
            {
                return 0;
            }
        };
        $migration = require __DIR__ . '/../../database/migrations/2026_12_03_130000_add_plan_to_api_keys.php';
        $migration->up($fake);
        $migration->down($fake);
        $this->assertTrue(true);
    }

    public function testPlanMigrationNoTableIsNoop(): void
    {
        $pdo = Database::connection();
        $migration = require __DIR__ . '/../../database/migrations/2026_12_03_130000_add_plan_to_api_keys.php';
        $migration->up($pdo);
        $migration->down($pdo);
        $stmt = $pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = 'api_keys'");
        $this->assertSame(0, (int) $stmt->fetchColumn());
    }

    public function testPlanMigrationUpDownMysql(): void
    {
        $pdo = $this->requireMysql();
        $pdo->exec('DROP TABLE IF EXISTS api_keys');
        $pdo->exec('CREATE TABLE api_keys (id INT AUTO_INCREMENT PRIMARY KEY, key_hash VARCHAR(255) NOT NULL)');
        $pdo->exec("INSERT INTO api_keys (key_hash) VALUES ('abc')");
        try {
            $migration = require __DIR__ . '/../../database/migrations/2026_12_03_130000_add_plan_to_api_keys.php';
            $migration->up($pdo);
            $stmt = $pdo->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
                . "AND TABLE_NAME = 'api_keys' AND COLUMN_NAME = 'plan'"
            );
            $this->assertSame(1, (int) $stmt->fetchColumn());
            $row = $pdo->query('SELECT plan FROM api_keys LIMIT 1')->fetch(\PDO::FETCH_ASSOC);
            $this->assertSame('free', $row['plan']);

            $migration->up($pdo);
            $migration->down($pdo);
            $stmt = $pdo->query(
                "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() "
                . "AND TABLE_NAME = 'api_keys' AND COLUMN_NAME = 'plan'"
            );
            $this->assertSame(0, (int) $stmt->fetchColumn());
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS api_keys');
        }
    }

    // ------------------------------------------------------------------
    // 2026_11_29 create_ai_conversations_tables migration
    // ------------------------------------------------------------------

    public function testAiConversationsMigrationUpDownSqlite(): void
    {
        $pdo = Database::connection();
        $migration = require __DIR__ . '/../../database/migrations/2026_11_29_082415_create_ai_conversations_tables.php';
        $migration->up($pdo);

        $pdo->exec(
            "INSERT INTO ai_conversations (title, user_id, provider, model, created_at, updated_at) "
            . "VALUES ('t', 'u1', 'openai', 'gpt-4o-mini', '2026-01-01', '2026-01-01')"
        );
        $convId = (int) $pdo->lastInsertId();
        $pdo->exec(
            "INSERT INTO ai_messages (conversation_id, role, content, prompt_tokens, completion_tokens, created_at) "
            . "VALUES ({$convId}, 'user', 'hi', 3, 0, '2026-01-01')"
        );
        $count = (int) $pdo->query('SELECT COUNT(*) FROM ai_messages')->fetchColumn();
        $this->assertSame(1, $count);

        $migration->down($pdo);
        $tables = $pdo->query(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN ('ai_conversations', 'ai_messages')"
        )->fetchColumn();
        $this->assertSame(0, (int) $tables);
    }

    public function testAiConversationsMigrationUpDownMysql(): void
    {
        $pdo = $this->requireMysql();
        $pdo->exec('DROP TABLE IF EXISTS ai_messages');
        $pdo->exec('DROP TABLE IF EXISTS ai_conversations');
        try {
            $migration = require __DIR__ . '/../../database/migrations/2026_11_29_082415_create_ai_conversations_tables.php';
            $migration->up($pdo);
            $tables = (int) $pdo->query(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() "
                . "AND TABLE_NAME IN ('ai_conversations', 'ai_messages')"
            )->fetchColumn();
            $this->assertSame(2, $tables);

            $pdo->exec(
                "INSERT INTO ai_conversations (title, user_id, provider, model, created_at, updated_at) "
                . "VALUES ('t', 'u1', 'openai', 'gpt-4o-mini', '2026-01-01', '2026-01-01')"
            );
            $convId = (int) $pdo->lastInsertId();
            $pdo->exec(
                "INSERT INTO ai_messages (conversation_id, role, content, prompt_tokens, completion_tokens, created_at) "
                . "VALUES ({$convId}, 'user', 'hi', 3, 0, '2026-01-01')"
            );
            $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM ai_messages')->fetchColumn());

            $migration->down($pdo);
            $tables = (int) $pdo->query(
                "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() "
                . "AND TABLE_NAME IN ('ai_conversations', 'ai_messages')"
            )->fetchColumn();
            $this->assertSame(0, $tables);
        } finally {
            $pdo->exec('DROP TABLE IF EXISTS ai_messages');
            $pdo->exec('DROP TABLE IF EXISTS ai_conversations');
        }
    }

    // ------------------------------------------------------------------
    // config/ai.php through the real config path
    // ------------------------------------------------------------------

    public function testConfigAiLoadsThroughConfigLoad(): void
    {
        try {
            Config::load(__DIR__ . '/../../config');

            $this->assertSame('openai', Config::get('ai.default'));
            $this->assertSame('gpt-4o-mini', Config::get('ai.model'));
            $this->assertNull(Config::get('ai.embedding_model'));
            $this->assertSame(30, Config::get('ai.timeout'));
            $this->assertSame(100000, Config::get('ai.daily_token_budget'));
            $this->assertNull(Config::get('ai.budget_store_path'));
            $this->assertSame(5, Config::get('ai.max_tool_rounds'));

            /** @var array<string, mixed> $openai */
            $openai = Config::get('ai.providers.openai');
            $this->assertSame('openai', $openai['driver']);
            $this->assertSame('https://api.openai.com/v1', $openai['base_url']);
            $this->assertSame('', $openai['key']);

            /** @var array<string, mixed> $anthropic */
            $anthropic = Config::get('ai.providers.anthropic');
            $this->assertSame('anthropic', $anthropic['driver']);
            $this->assertSame('claude-sonnet-4-5', $anthropic['model']);

            /** @var array<string, mixed> $gemini */
            $gemini = Config::get('ai.providers.gemini');
            $this->assertSame('gemini', $gemini['driver']);
            $this->assertSame('gemini-2.5-flash', $gemini['model']);
        } finally {
            Config::reset();
        }
    }

    // ------------------------------------------------------------------
    // ScopeRepository::finalizeScopes()
    // ------------------------------------------------------------------

    private function scope(string $id): ScopeEntity
    {
        $entity = new ScopeEntity();
        $entity->setIdentifier($id);
        return $entity;
    }

    private function client(array $allowedScopes): ClientEntity
    {
        $client = new ClientEntity();
        $client->setAllowedScopes($allowedScopes);
        return $client;
    }

    public function testFinalizeScopesNarrowsToClientAllowlist(): void
    {
        $repo = new ScopeRepository(['read', 'write']);
        $client = $this->client(['read']);
        $result = $repo->finalizeScopes(
            [$this->scope('read'), $this->scope('write'), $this->scope('admin')],
            'client_credentials',
            $client
        );
        $this->assertCount(1, $result);
        $this->assertSame('read', $result[0]->getIdentifier());
    }

    public function testFinalizeScopesGrantsDefaultWhenNoneRequested(): void
    {
        $repo = new ScopeRepository(['read', 'write']);
        $client = $this->client([]);
        $result = $repo->finalizeScopes([], 'client_credentials', $client);
        $this->assertCount(1, $result);
        $this->assertSame('read', $result[0]->getIdentifier());
    }

    public function testFinalizeScopesDropsScopesOutsideConfiguredAllowlist(): void
    {
        $repo = new ScopeRepository(['read', 'write']);
        // Client allowlist is empty (no restriction), but 'admin' is not a
        // configured scope, so only 'read' survives.
        $client = $this->client([]);
        $result = $repo->finalizeScopes(
            [$this->scope('read'), $this->scope('admin')],
            'client_credentials',
            $client
        );
        $this->assertCount(1, $result);
        $this->assertSame('read', $result[0]->getIdentifier());
    }

    public function testFinalizeScopesEmptyWhenDefaultNotAllowed(): void
    {
        // Configured allowlist has no 'read' (the default scope), so an
        // empty request grants nothing.
        $repo = new ScopeRepository(['write']);
        $client = $this->client([]);
        $result = $repo->finalizeScopes([], 'client_credentials', $client);
        $this->assertSame([], $result);
    }

    public function testFinalizeScopesWithNonSiroClient(): void
    {
        // A league client that is not Siro's ClientEntity has no allowlist,
        // so only the configured scopes apply.
        $client = new class implements \League\OAuth2\Server\Entities\ClientEntityInterface {
            public function getIdentifier(): string
            {
                return 'other';
            }

            public function setIdentifier(string $identifier): void
            {
            }

            public function getName(): string
            {
                return 'other';
            }

            public function getRedirectUri(): string|array
            {
                return '';
            }

            public function isConfidential(): bool
            {
                return false;
            }
        };
        $repo = new ScopeRepository(['read', 'write']);
        $result = $repo->finalizeScopes(
            [$this->scope('read'), $this->scope('write')],
            'client_credentials',
            $client
        );
        $this->assertCount(2, $result);
    }

    public function testFinalizeScopesNormalizesCaseAndWhitespace(): void
    {
        $repo = new ScopeRepository(['read', 'write']);
        $client = $this->client([]);
        $result = $repo->finalizeScopes(
            [$this->scope(' READ '), $this->scope('Write')],
            'client_credentials',
            $client
        );
        // finalizeScopes() keys by the normalized id but keeps the original
        // scope objects, so identifiers come back exactly as requested.
        $this->assertCount(2, $result);
        $this->assertSame(' READ ', $result[0]->getIdentifier());
        $this->assertSame('Write', $result[1]->getIdentifier());
    }
}
