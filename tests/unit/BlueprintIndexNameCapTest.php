<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\DB\Blueprint;

/**
 * M20 (audit #3): Blueprint auto-generated index/unique names had no length
 * cap — a 133-char name was emitted and live MySQL 8.0.46 rejects it with
 * ERROR 1059 (42000) "Identifier name ... is too long" (MySQL limit: 64).
 *
 * Auto names must be capped to <= 64 chars, deterministic (same input ->
 * same name across runs/processes), and collision-free for distinct indexes
 * (deterministic hash suffix when truncating).
 */
final class BlueprintIndexNameCapTest extends TestCase
{
    private const TABLE = 'very_long_table_name_for_orders';
    private const COLUMNS = [
        'customer_account_reference_number',
        'shipping_destination_postal_code',
        'billing_address_line_one',
    ];

    private function longIndexSql(string $driver = 'mysql'): string
    {
        $b = new Blueprint(self::TABLE, $driver);
        $b->string(self::COLUMNS[0]);
        $b->string(self::COLUMNS[1]);
        $b->string(self::COLUMNS[2]);
        $b->index(self::COLUMNS);
        return $b->compileCreate()[0];
    }

    private function extractIndexName(string $sql): string
    {
        // Inline form:  INDEX `name` (cols...)   |   standalone form: CREATE INDEX `name` ON `table` (...)
        if (!preg_match('/INDEX\s+`?([A-Za-z0-9_]+)`?\s*(?:\(|ON\b)/', $sql, $m)) {
            $this->fail('No INDEX clause found in compiled SQL: ' . $sql);
        }
        return $m[1];
    }

    private function extractUniqueName(string $sql): string
    {
        if (!preg_match('/CONSTRAINT\s+`?([A-Za-z0-9_]+)`?\s+UNIQUE/', $sql, $m)) {
            $this->fail('No UNIQUE constraint found in compiled SQL: ' . $sql);
        }
        return $m[1];
    }

    public function testLongAutoIndexNameIsCappedTo64Chars(): void
    {
        // The audit #3 repro: full auto name is 133 chars on base.
        $full = 'idx_' . self::TABLE . '_' . implode('_', self::COLUMNS);
        $this->assertGreaterThan(64, strlen($full), 'Fixture must exceed the MySQL cap.');

        $name = $this->extractIndexName($this->longIndexSql());
        $this->assertLessThanOrEqual(64, strlen($name), 'Auto index name exceeds MySQL 64-char limit: ' . $name);
    }

    public function testLongAutoIndexNameIsStableAcrossRuns(): void
    {
        $first = $this->extractIndexName($this->longIndexSql());
        $second = $this->extractIndexName($this->longIndexSql());
        $this->assertSame($first, $second, 'Auto index name must be deterministic.');
        $this->assertLessThanOrEqual(64, strlen($first));
    }

    public function testDistinctLongIndexesGetDistinctNames(): void
    {
        $a = new Blueprint(self::TABLE, 'mysql');
        $a->string(self::COLUMNS[0]);
        $a->string(self::COLUMNS[1]);
        $a->string(self::COLUMNS[2]);
        $a->index(self::COLUMNS);
        $nameA = $this->extractIndexName($a->compileCreate()[0]);

        $b = new Blueprint(self::TABLE, 'mysql');
        $b->string(self::COLUMNS[0]);
        $b->string(self::COLUMNS[1]);
        // Same table, same first two columns, third column differs by one char.
        $b->string('billing_address_line_two');
        $b->index([self::COLUMNS[0], self::COLUMNS[1], 'billing_address_line_two']);
        $nameB = $this->extractIndexName($b->compileCreate()[0]);

        $this->assertLessThanOrEqual(64, strlen($nameA));
        $this->assertLessThanOrEqual(64, strlen($nameB));
        $this->assertNotSame($nameA, $nameB, 'Distinct indexes must not collide after truncation.');
    }

    public function testLongAutoUniqueNameIsCappedTo64Chars(): void
    {
        $b = new Blueprint(self::TABLE, 'mysql');
        $b->string(self::COLUMNS[0]);
        $b->string(self::COLUMNS[1]);
        $b->string(self::COLUMNS[2]);
        $b->unique(self::COLUMNS);
        $name = $this->extractUniqueName($b->compileCreate()[0]);
        $this->assertLessThanOrEqual(64, strlen($name), 'Auto unique name exceeds MySQL 64-char limit: ' . $name);
    }

    public function testShortAutoIndexNameIsUnchanged(): void
    {
        // Backwards compatibility: names that already fit must not change.
        $b = new Blueprint('users', 'mysql');
        $b->string('email');
        $b->index('email');
        $sql = $b->compileCreate()[0];
        $this->assertStringContainsString('idx_users_email', $sql);
        $this->assertSame('idx_users_email', $this->extractIndexName($sql));
    }

    public function testAutoIndexNameIsQuotedInMysqlCreate(): void
    {
        $sql = $this->longIndexSql();
        $name = $this->extractIndexName($sql);
        $this->assertStringContainsString('INDEX `' . $name . '` (', $sql);
    }

    public function testLongAutoIndexNameIsCappedInAlter(): void
    {
        $b = new Blueprint(self::TABLE, 'mysql');
        $b->index(self::COLUMNS);
        $sql = $b->compileAlter();
        $this->assertNotEmpty($sql);
        $name = $this->extractIndexName($sql[0]);
        $this->assertLessThanOrEqual(64, strlen($name), 'Auto index name exceeds MySQL 64-char limit in ALTER: ' . $name);
    }

    public function testAutoIndexNameHelperIsDeterministicAndCapped(): void
    {
        $name = Blueprint::autoIndexName('idx_', self::TABLE, self::COLUMNS);
        $this->assertLessThanOrEqual(64, strlen($name));
        $this->assertSame($name, Blueprint::autoIndexName('idx_', self::TABLE, self::COLUMNS));
        $this->assertNotSame(
            $name,
            Blueprint::autoIndexName('idx_', self::TABLE, [self::COLUMNS[0], self::COLUMNS[1], 'billing_address_line_two'])
        );
        $this->assertSame('idx_users_email', Blueprint::autoIndexName('idx_', 'users', ['email']));
    }
}
