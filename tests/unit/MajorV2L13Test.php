<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Siro\Core\Database;
use Siro\Core\DB\QueryBuilder;

/**
 * Major v2.0.0 — L13: select()/groupBy() raw restriction (BC BREAK).
 *
 * Before the fix, SqlCompiler::isRawColumn() treated any string containing
 * `(` / `)` (or an AS/DISTINCT/CASE keyword) as raw SQL, so a
 * user-influenced column string passed to select()/groupBy() was silently
 * executed as raw SQL — an injection sink.
 *
 * After the fix, select()/groupBy() accept only plain column names (plus
 * `*`, `table.*` and numeric literals) or an explicit RawExpression.
 * Function-like strings throw InvalidArgumentException directing the caller
 * to DB::raw() / selectRaw() / groupByRaw().
 *
 * Fail-before proof: on base 06e115d0 the "throws" tests below fail because
 * no exception is thrown and the function string is compiled verbatim into
 * the SQL.
 */
final class MajorV2L13Test extends TestCase
{
    public function testSelectFunctionStringThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Invalid identifier.*DB::raw/s');
        (new QueryBuilder('users'))->select('COUNT(*)');
    }

    public function testSelectDateFunctionStringThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/DB::raw|selectRaw/');
        (new QueryBuilder('users'))->select('DATE_FORMAT(created_at, "%Y")');
    }

    public function testSelectAliasStringThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("DB::raw('...')");
        (new QueryBuilder('users'))->select('id AS user_id');
    }

    public function testSelectCaseExpressionStringThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage("DB::raw('...')");
        (new QueryBuilder('users'))->select('CASE WHEN age > 18 THEN 1 ELSE 0 END');
    }

    public function testGroupByFunctionStringThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/DB::raw|groupByRaw/');
        (new QueryBuilder('orders'))->select('status')->groupBy('DATE(created_at)');
    }

    public function testSelectRawExpressionStillWorks(): void
    {
        $sql = (new QueryBuilder('users'))
            ->select(Database::raw('COUNT(*) AS total'))
            ->toSql();
        $this->assertStringContainsString('COUNT(*) AS total', $sql);
    }

    public function testSelectRawStillWorks(): void
    {
        $sql = (new QueryBuilder('users'))
            ->selectRaw('COUNT(*) AS total')
            ->toSql();
        $this->assertStringContainsString('COUNT(*) AS total', $sql);
    }

    public function testGroupByRawExpressionStillWorks(): void
    {
        $sql = (new QueryBuilder('orders'))
            ->select('status')
            ->groupBy(Database::raw('YEAR(created_at)'))
            ->toSql();
        $this->assertStringContainsString('GROUP BY YEAR(created_at)', $sql);
    }

    public function testGroupByRawStillWorks(): void
    {
        $sql = (new QueryBuilder('orders'))
            ->select('status')
            ->groupByRaw('YEAR(created_at)')
            ->toSql();
        $this->assertStringContainsString('GROUP BY YEAR(created_at)', $sql);
    }

    public function testPlainColumnsStillWork(): void
    {
        $sql = (new QueryBuilder('users'))->select('id', 'name')->toSql();
        $this->assertSame('SELECT `id`, `name` FROM `users`', $sql);

        $sql = (new QueryBuilder('users'))->select('users.name')->toSql();
        $this->assertSame('SELECT `users`.`name` FROM `users`', $sql);
    }

    public function testStarAndQualifiedStarStillWork(): void
    {
        $this->assertSame(
            'SELECT * FROM `users`',
            (new QueryBuilder('users'))->select('*')->toSql(),
        );
        $this->assertSame(
            'SELECT users.* FROM `users`',
            (new QueryBuilder('users'))->select('users.*')->toSql(),
        );
    }

    public function testNumericLiteralStillWorks(): void
    {
        $sql = (new QueryBuilder('users'))->select('1')->toSql();
        $this->assertSame('SELECT 1 FROM `users`', $sql);
    }

    public function testSelectSubStillWorks(): void
    {
        $sql = (new QueryBuilder('users'))
            ->select('name')
            ->selectSub(
                (new QueryBuilder('orders'))->selectRaw('MAX(total)'),
                'max_total',
            )
            ->toSql();
        $this->assertStringContainsString('(SELECT MAX(total) FROM `orders`) AS `max_total`', $sql);
    }

    public function testRawExpressionTriggersNoDeprecation(): void
    {
        // QC note N1: the L13 upgrade path directs callers to DB::raw() /
        // selectRaw() / groupByRaw(), but constructing a RawExpression used
        // to fire E_USER_DEPRECATED — the sanctioned path warned. Explicit
        // raw is now the supported escape hatch, so no deprecation may fire.
        $triggered = [];
        set_error_handler(static function (int $errno, string $errstr) use (&$triggered): bool {
            $triggered[] = [$errno, $errstr];

            return true;
        }, E_USER_DEPRECATED);
        try {
            Database::raw('COUNT(*)');
            (new QueryBuilder('users'))->selectRaw('COUNT(*) AS total')->toSql();
            (new QueryBuilder('orders'))->select('status')->groupByRaw('YEAR(created_at)')->toSql();
        } finally {
            restore_error_handler();
        }
        $this->assertSame([], $triggered);
    }

    public function testDistinctStillWorks(): void
    {
        $sql = (new QueryBuilder('users'))->distinct()->select('role')->toSql();
        $this->assertSame('SELECT DISTINCT `role` FROM `users`', $sql);
    }
}
