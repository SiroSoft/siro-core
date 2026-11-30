<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Siro\Core\Database;
use Siro\Core\DB\Relations\HasMany;
use Siro\Core\Env;
use Siro\Core\Model;

/**
 * Regression test for audit #2 R1B N4: ModelQueryBuilder::has() silently
 * coerced every operator except != / <> / >= to '>=', returning wrong rows
 * (e.g. has('pets','<',2) compiled to COUNT >= 2 and returned Alice).
 *
 * Fixture is the audit's exact one: owners Alice=2 pets, Bob=1, Charlie=0.
 */
final class ModelQueryBuilderHasOperatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Env::reset();
        Database::purgeAll();
        Database::configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'charset' => 'utf8mb4',
            'slow_query_threshold' => 500,
        ]);
        Database::execute('CREATE TABLE owners (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT,
            created_at TEXT,
            updated_at TEXT,
            deleted_at TEXT
        )');
        Database::execute('CREATE TABLE pets (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            owner_id INTEGER,
            name TEXT
        )');
        HasOpOwner::create(['name' => 'Alice']);
        HasOpOwner::create(['name' => 'Bob']);
        HasOpOwner::create(['name' => 'Charlie']);
        Database::table('pets')->insert(['owner_id' => 1, 'name' => 'Rex']);
        Database::table('pets')->insert(['owner_id' => 1, 'name' => 'Milo']);
        Database::table('pets')->insert(['owner_id' => 2, 'name' => 'Bella']);
    }

    protected function tearDown(): void
    {
        Database::purgeAll();
        parent::tearDown();
    }

    /** @return array<int, string> Owner names ordered by id. */
    private function namesFor(string $operator, int $count): array
    {
        $owners = HasOpOwner::has('pets', $operator, $count)->orderBy('id')->get();

        return array_map(static fn ($owner) => $owner->name, $owners);
    }

    public function testHasLessThan(): void
    {
        $this->assertSame(['Bob', 'Charlie'], $this->namesFor('<', 2));
    }

    public function testHasEquals(): void
    {
        $this->assertSame(['Bob'], $this->namesFor('=', 1));
    }

    public function testHasGreaterThan(): void
    {
        $this->assertSame(['Alice'], $this->namesFor('>', 1));
    }

    public function testHasLessThanOrEqual(): void
    {
        $this->assertSame(['Bob', 'Charlie'], $this->namesFor('<=', 1));
    }

    public function testHasNotEquals(): void
    {
        $this->assertSame(['Alice', 'Charlie'], $this->namesFor('!=', 1));
    }

    public function testHasNotEqualsAngle(): void
    {
        $this->assertSame(['Alice', 'Charlie'], $this->namesFor('<>', 1));
    }

    public function testHasGreaterThanOrEqual(): void
    {
        $this->assertSame(['Alice'], $this->namesFor('>=', 2));
    }

    public function testHasDefaultIsExistenceCheck(): void
    {
        $owners = HasOpOwner::has('pets')->orderBy('id')->get();
        $names = array_map(static fn ($owner) => $owner->name, $owners);
        $this->assertSame(['Alice', 'Bob'], $names);
    }

    public function testHasUnknownOperatorThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported SQL operator');
        HasOpOwner::has('pets', '~~', 1)->get();
    }
}

final class HasOpOwner extends Model
{
    protected string $table = 'owners';

    /** @var array<int, string> */
    protected array $fillable = ['name'];

    public function pets(): HasMany
    {
        return $this->hasMany(HasOpPet::class, 'owner_id');
    }
}

final class HasOpPet extends Model
{
    protected string $table = 'pets';

    /** @var array<int, string> */
    protected array $fillable = ['owner_id', 'name'];
}
