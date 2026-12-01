<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\DB\QueryBuilder;

/**
 * Major v2.0.0 — having() array-value guard.
 *
 * Mirrors the L14-1 where() guard (QC report §2g + §8 N3(c)): addHaving()
 * called the same resolveOperatorAndValue() as addWhere() and bound the
 * resolved value verbatim, so having('x', [1, 2]) was silently stringified
 * to "Array" by PDO. having()/orHaving() must now throw the same
 * InvalidArgumentException shape as where().
 *
 * These tests FAIL on base 06e115d0 (no throw) and PASS after the fix.
 */
final class MajorV2HavingTest extends TestCase
{
    public function testHavingArrayValueThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/having\(\) does not accept an array value/');
        (new QueryBuilder('orders'))->having('total', [1, 2]);
    }

    public function testHavingArrayValueWithOperatorThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/having\(\) does not accept an array value/');
        (new QueryBuilder('orders'))->having('total', '=', [1, 2]);
    }

    public function testOrHavingArrayValueThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/having\(\) does not accept an array value/');
        (new QueryBuilder('orders'))->having('total', 1)->orHaving('total', [3, 4]);
    }

    public function testHavingEmptyArrayValueThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/having\(\) does not accept an array value/');
        (new QueryBuilder('orders'))->having('total', []);
    }

    public function testHavingScalarStillWorks(): void
    {
        $sql = (new QueryBuilder('orders'))->groupBy('status')->having('total', '>', 10)->toSql();
        $this->assertStringContainsString('HAVING', $sql);
        $this->assertStringContainsString(':h_0', $sql);
    }

    public function testHavingRawStillWorks(): void
    {
        $sql = (new QueryBuilder('orders'))->groupBy('status')->havingRaw('total > ?', [10])->toSql();
        $this->assertStringContainsString('HAVING', $sql);
    }
}
