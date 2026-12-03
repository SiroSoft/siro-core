<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Database;
use Siro\Core\DB\Relations\BelongsToMany;
use Siro\Core\Env;

/**
 * Coverage for DB/Relations/BelongsToMany.php against real SQLite.
 * The existing BelongsToMany* tests target MySQL on port 3307; these
 * exercise the same behaviour on the :memory: SQLite used by the suite.
 */
final class CoverageDbAiBelongsToManyTest extends TestCase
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
        $pdo = Database::connection();
        $pdo->exec('CREATE TABLE btm_users (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE btm_roles (id INTEGER PRIMARY KEY, name TEXT)');
        $pdo->exec('CREATE TABLE btm_role_user (user_id INTEGER, role_id INTEGER, created_at TEXT, PRIMARY KEY(user_id, role_id))');
        $pdo->exec("INSERT INTO btm_users (id, name) VALUES (1, 'U1'), (2, 'U2')");
        $pdo->exec("INSERT INTO btm_roles (id, name) VALUES (1, 'admin'), (2, 'editor'), (3, 'viewer')");
    }

    protected function tearDown(): void
    {
        Database::purgeAll();
        parent::tearDown();
    }

    private function user(int $id = 1): BTMUser
    {
        $user = BTMUser::find($id);
        $this->assertInstanceOf(BTMUser::class, $user);
        return $user;
    }

    public function testQuoteIdentifierPlainAndDotted(): void
    {
        $rel = $this->user()->roles();
        $this->assertSame('`users`', $rel->quoteIdentifier('users'));
        $this->assertSame('`pivot`.`role_id`', $rel->quoteIdentifier('pivot.role_id'));
        $this->assertSame('*', $rel->quoteIdentifier('*'));
        $this->assertSame('`my-table`', $rel->quoteIdentifier('my-table'));
    }

    public function testQuoteIdentifierRejectsIllegalCharacters(): void
    {
        $rel = $this->user()->roles();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid identifier: contains illegal characters');
        $rel->quoteIdentifier('users; DROP TABLE x');
    }

    public function testQuoteIdentifierRejectsSqlCommentInjection(): void
    {
        $rel = $this->user()->roles();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid identifier: SQL injection attempt detected');
        $rel->quoteIdentifier('users--comment');
    }

    public function testAccessors(): void
    {
        $rel = $this->user()->roles();
        $this->assertSame(BTMRole::class, $rel->getRelatedClass());
        $this->assertSame('btm_role_user', $rel->getPivotTable());
        $this->assertSame('user_id', $rel->getForeignKey());
        $this->assertSame('role_id', $rel->getRelatedKey());
        $this->assertSame('id', $rel->getLocalKey());
        $this->assertSame(['created_at'], $rel->getPivotColumns());
    }

    public function testQuerySelectsRelatedColumnsAndPivotColumns(): void
    {
        $sql = $this->user()->roles()->query()->toSql();
        $this->assertStringContainsString('btm_roles.*', $sql);
        $this->assertStringContainsString('btm_role_user.created_at', $sql);
    }

    public function testAttachAndGet(): void
    {
        $user = $this->user();
        $user->roles()->attach(1);
        $roles = $user->roles()->get();
        $this->assertCount(1, $roles);
        $this->assertSame('admin', $roles[0]->getAttribute('name'));
        $this->assertSame(1, (int) $roles[0]->getAttribute('id'));
    }

    public function testAttachIsIdempotent(): void
    {
        $user = $this->user();
        $user->roles()->attach(1);
        $user->roles()->attach(1);
        $this->assertCount(1, $user->roles()->get());
        $this->assertSame(1, Database::select('SELECT COUNT(*) c FROM btm_role_user')[0]['c']);
    }

    public function testAttachWithPivotData(): void
    {
        $user = $this->user();
        $user->roles()->attach(2, ['created_at' => '2024-01-01']);
        $roles = $user->roles()->get();
        $this->assertCount(1, $roles);
        $this->assertSame('2024-01-01', $roles[0]->getAttribute('created_at'));
        $this->assertSame('editor', $roles[0]->getAttribute('name'));
    }

    public function testGetReturnsCachedResultsWhenPopulated(): void
    {
        $rel = $this->user()->roles();
        $role = BTMRole::find(1);
        $this->assertInstanceOf(BTMRole::class, $role);
        $ref = new \ReflectionClass($rel);
        $prop = $ref->getProperty('cachedResults');
        $prop->setValue($rel, [$role]);
        $this->assertSame([$role], $rel->get());
    }

    public function testGetReturnsEmptyWhenNoneAttached(): void
    {
        $this->assertSame([], $this->user()->roles()->get());
    }

    public function testDetach(): void
    {
        $user = $this->user();
        $user->roles()->attach(1);
        $user->roles()->attach(2);
        $this->assertTrue($user->roles()->has(1));
        $user->roles()->detach(1);
        $this->assertFalse($user->roles()->has(1));
        $this->assertTrue($user->roles()->has(2));
        $roles = $user->roles()->get();
        $this->assertCount(1, $roles);
        $this->assertSame('editor', $roles[0]->getAttribute('name'));
    }

    public function testDetachMissingIdIsNoop(): void
    {
        $this->user()->roles()->detach(99);
        $this->assertSame([], $this->user()->roles()->get());
    }

    public function testDetachAll(): void
    {
        $user = $this->user();
        $user->roles()->attach(1);
        $user->roles()->attach(2);
        $user->roles()->attach(3);
        $this->assertCount(3, $user->roles()->get());
        $user->roles()->detachAll();
        $this->assertSame([], $user->roles()->get());
        $this->assertSame(0, Database::select('SELECT COUNT(*) c FROM btm_role_user')[0]['c']);
    }

    public function testSyncAddsAndRemoves(): void
    {
        $user = $this->user();
        $user->roles()->attach(1);
        $user->roles()->attach(2);
        $user->roles()->sync([2, 3]);
        $names = array_map(
            static fn($r): string => (string) $r->getAttribute('name'),
            $user->roles()->get()
        );
        sort($names);
        $this->assertSame(['editor', 'viewer'], $names);
        $this->assertFalse($user->roles()->has(1));
        $this->assertTrue($user->roles()->has(2));
        $this->assertTrue($user->roles()->has(3));
    }

    public function testSyncWithPivotData(): void
    {
        $user = $this->user();
        $user->roles()->sync([1 => ['created_at' => '2024-05-05'], 3 => ['created_at' => '2024-06-06']]);
        $roles = $user->roles()->get();
        $this->assertCount(2, $roles);
        $byName = [];
        foreach ($roles as $role) {
            $byName[(string) $role->getAttribute('name')] = $role->getAttribute('created_at');
        }
        $this->assertSame('2024-05-05', $byName['admin']);
        $this->assertSame('2024-06-06', $byName['viewer']);
    }

    public function testSyncToEmptyDetachesAll(): void
    {
        $user = $this->user();
        $user->roles()->attach(1);
        $user->roles()->attach(2);
        $user->roles()->sync([]);
        $this->assertSame([], $user->roles()->get());
    }

    public function testHasFalseWhenNotAttached(): void
    {
        $this->assertFalse($this->user()->roles()->has(1));
    }

    public function testToggleAddsThenRemoves(): void
    {
        $rel = $this->user()->roles();
        $this->assertFalse($rel->has(2));
        $rel->toggle(2);
        $this->assertTrue($rel->has(2));
        $rel->toggle(2);
        $this->assertFalse($rel->has(2));
    }

    public function testCallForwardsToModelQueryBuilder(): void
    {
        $user = $this->user();
        $user->roles()->attach(1);
        $user->roles()->attach(2);
        $count = $user->roles()->count();
        $this->assertSame(2, $count);
        $names = $user->roles()->where('btm_roles.name', 'admin')->get();
        $this->assertCount(1, $names);
        $this->assertSame('admin', $names[0]->getAttribute('name'));
    }

    public function testWithPivotChangesSelectedColumns(): void
    {
        $rel = new BelongsToMany(BTMRole::class, 'btm_role_user', 'user_id', 'role_id', 'id', 1);
        $this->assertSame([], $rel->getPivotColumns());
        $rel->withPivot(['created_at']);
        $this->assertSame(['created_at'], $rel->getPivotColumns());
        $this->user()->roles()->attach(1, ['created_at' => '2024-02-02']);
        $roles = $rel->get();
        $this->assertCount(1, $roles);
        $this->assertSame('2024-02-02', $roles[0]->getAttribute('created_at'));
    }
}
