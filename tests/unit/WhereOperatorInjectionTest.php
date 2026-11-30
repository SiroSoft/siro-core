<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Siro\Core\Database;
use Siro\Core\Env;

/**
 * Regression (audit H6, HIGH): whereColumn() / whereDate() / whereMonth() /
 * whereDay() / whereYear() / whereTime() interpolated the operator verbatim
 * into SQL, so whereColumn('a', '= 1 OR 1=1 -- ', 'b') returned all rows.
 * where() already rejected such operators via normalizeOperator(); these six
 * methods must do the same — throw instead of interpolating.
 */
final class WhereOperatorInjectionTest extends TestCase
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
        Database::execute('CREATE TABLE users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT,
            email TEXT,
            age INTEGER DEFAULT 0,
            role TEXT DEFAULT "user",
            created_at TEXT
        )');
        Database::table('users')->insert(['name' => 'Alice', 'email' => 'alice@test.com', 'age' => 30,
            'role' => 'admin', 'created_at' => '2024-01-10 10:00:00']);
        Database::table('users')->insert(['name' => 'Bob', 'email' => 'bob@test.com', 'age' => 25, 'role' => 'user',
            'created_at' => '2024-02-15 11:00:00']);
        Database::table('users')->insert(['name' => 'Carol', 'email' => 'carol@test.com', 'age' => 35, 'role' => 'user',
            'created_at' => '2024-03-20 12:00:00']);
    }

    protected function tearDown(): void
    {
        Database::purgeAll();
        parent::tearDown();
    }

    public function testWhereColumnInjectionOperatorThrows(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported SQL operator');
        Database::table('users')->whereColumn('name', '= 1 OR 1=1 -- ', 'email')->get();
    }

    #[DataProvider('dateMethodProvider')]
    public function testDatePartInjectionOperatorThrows(string $method): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported SQL operator');
        Database::table('users')->$method('created_at', '= 1 OR 1=1 -- ', '2024-01-01')->get();
    }

    /** @return array<string, array{0: string}> */
    public static function dateMethodProvider(): array
    {
        return [
            'whereDate' => ['whereDate'],
            'whereMonth' => ['whereMonth'],
            'whereDay' => ['whereDay'],
            'whereYear' => ['whereYear'],
            'whereTime' => ['whereTime'],
        ];
    }

    public function testWhereControlStillThrowsForInjectionOperator(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported SQL operator');
        Database::table('users')->where('age', '= 1 OR 1=1 -- ', 1)->get();
    }

    public function testWhereColumnLegitimateOperatorsStillWork(): void
    {
        foreach (['=', '!=', '<>', '>', '>=', '<', '<=', 'LIKE', 'NOT LIKE', 'like', 'not like'] as $op) {
            $rows = Database::table('users')->whereColumn('age', $op, 'age')->get();
            $this->assertIsArray($rows, "operator {$op}");
        }
        // Semantics spot-check: 'age >= age' matches every row.
        $rows = Database::table('users')->whereColumn('age', '>=', 'age')->get();
        $this->assertCount(3, $rows);
        // 'age > age' matches none.
        $rows = Database::table('users')->whereColumn('age', '>', 'age')->get();
        $this->assertCount(0, $rows);
    }

    #[DataProvider('dateMethodProvider')]
    public function testDatePartLegitimateOperatorsStillWork(string $method): void
    {
        // MONTH()/DAY()/YEAR() are MySQL functions — SQLite has no such
        // functions, so assert on the compiled SQL (as WhereDateBindingTest
        // does) rather than executing. This proves the operator survives
        // normalization and lands in the SQL verbatim-but-allowlisted.
        $values = [
            'whereDate' => '2024-02-15',
            'whereMonth' => '2',
            'whereDay' => '15',
            'whereYear' => '2024',
            'whereTime' => '11:00:00',
        ];
        $normalized = [
            '=' => '=', '!=' => '!=', '<>' => '<>', '>' => '>', '>=' => '>=',
            '<' => '<', '<=' => '<=', 'LIKE' => 'LIKE', 'NOT LIKE' => 'NOT LIKE',
            'like' => 'LIKE', 'not like' => 'NOT LIKE',
        ];
        foreach ($normalized as $op => $expected) {
            [$sql, $bindings] = Database::table('users')
                ->$method('created_at', $op, $values[$method])
                ->toCompiled();
            $this->assertStringContainsString($expected, $sql, "{$method} operator {$op}");
            $this->assertContains($values[$method], $bindings, "{$method} operator {$op}");
        }
        // Semantics spot-check, executed: DATE() exists in SQLite.
        $rows = Database::table('users')->whereDate('created_at', '=', '2024-02-15')->get();
        $this->assertCount(1, $rows);
        $this->assertSame('Bob', $rows[0]['name']);
    }

    public function testTwoArgShorthandStillDefaultsToEquals(): void
    {
        $rows = Database::table('users')->whereColumn('age', 'age')->get();
        $this->assertCount(3, $rows);
        $rows = Database::table('users')->whereDate('created_at', '2024-02-15')->get();
        $this->assertCount(1, $rows);
    }
}
