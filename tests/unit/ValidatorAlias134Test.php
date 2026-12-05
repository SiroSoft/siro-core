<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use InvalidArgumentException;
use Siro\Core\Tests\TestCase;
use Siro\Core\UploadedFile;
use Siro\Core\Validator;

/**
 * Issue #134 — Validator alias round.
 *
 * The strict unknown-rule check (post-1.6.1) rejected Laravel-style
 * rule names consumers actually use: 'bool' (x41 in the SiroERP-Lite
 * dogfood), 'size' (x3) and 'date_format' (x1). Decision: core grows
 * the aliases instead of every consumer renaming rules.
 *
 * Semantics pinned here:
 *  - 'bool' is exactly 'boolean'.
 *  - 'size:N' is exact equality, measured with the same uniform
 *    rule as min/max (numeric strings compare numerically,
 *    non-numeric strings by trimmed length, files by ceil KB),
 *    plus array element count.
 *  - 'date_format:FMT' is a real rule: strict parse + exact
 *    round-trip, wrong format is a validation failure.
 *  - A missing/invalid parameter for size/date_format is a
 *    programmer error and throws (it threw as an unknown rule
 *    before these aliases existed, so this is not a regression).
 */
final class ValidatorAlias134Test extends TestCase
{
    protected function tearDown(): void
    {
        Validator::resetCustomizations();
        parent::tearDown();
    }

    // =====================================================================
    // bool -> boolean alias
    // =====================================================================

    public function testBoolAliasAcceptsBooleanSpellings(): void
    {
        foreach ([true, false, 1, 0, '1', '0', 'true', 'false'] as $good) {
            $this->assertSame(
                [],
                Validator::make(['b' => $good], ['b' => 'bool']),
                'bool must accept ' . var_export($good, true)
            );
        }
    }

    public function testBoolAliasRejectsNonBooleanSpellings(): void
    {
        foreach (['yes', 'no', 'on', 'off', 2, '2', 'maybe', 1.0] as $bad) {
            $this->assertArrayHasKey(
                'b',
                Validator::make(['b' => $bad], ['b' => 'bool']),
                'bool must reject ' . var_export($bad, true)
            );
        }
    }

    public function testBoolAndBooleanAgree(): void
    {
        foreach ([true, false, 1, 0, '1', '0', 'yes', 2, 'true'] as $value) {
            $this->assertSame(
                Validator::make(['b' => $value], ['b' => 'boolean']),
                Validator::make(['b' => $value], ['b' => 'bool']),
                'bool/boolean disagree on ' . var_export($value, true)
            );
        }
    }

    public function testBoolComposesWithNullableAndRequired(): void
    {
        $this->assertSame([], Validator::make(['b' => null], ['b' => 'nullable|bool']));
        $this->assertSame([], Validator::make(['b' => false], ['b' => 'required|bool']));
        $this->assertArrayHasKey('b', Validator::make([], ['b' => 'required|bool']));
    }

    // =====================================================================
    // size:N
    // =====================================================================

    public function testSizeNumericValue(): void
    {
        $this->assertSame([], Validator::make(['n' => 3], ['n' => 'size:3']));
        $this->assertSame([], Validator::make(['n' => 3.0], ['n' => 'size:3']));
        $this->assertSame([], Validator::make(['n' => 2.5], ['n' => 'size:2.5']));
        $this->assertArrayHasKey('n', Validator::make(['n' => 4], ['n' => 'size:3']));
        $this->assertArrayHasKey('n', Validator::make(['n' => 2], ['n' => 'size:3']));
    }

    public function testSizeStringLength(): void
    {
        // The dogfood case: currency code / UUID length.
        $this->assertSame([], Validator::make(['currency' => 'VND'], ['currency' => 'required|size:3']));
        $this->assertArrayHasKey('currency', Validator::make(['currency' => 'VN'], ['currency' => 'size:3']));
        $this->assertArrayHasKey('currency', Validator::make(['currency' => 'VNDX'], ['currency' => 'size:3']));
        $uuid = '123e4567-e89b-12d3-a456-426614174000';
        $this->assertSame([], Validator::make(['id' => $uuid], ['id' => 'string|size:36']));
        // Trimmed length, same as min/max.
        $this->assertSame([], Validator::make(['s' => '  abc  '], ['s' => 'size:3']));
    }

    public function testSizeNumericStringComparesNumerically(): void
    {
        // Uniform min/max decision: a numeric string is a number,
        // not a length. '123' has size 123, not 3.
        $this->assertSame([], Validator::make(['n' => '123'], ['n' => 'size:123']));
        $this->assertArrayHasKey('n', Validator::make(['n' => '123'], ['n' => 'size:3']));
    }

    public function testSizeArrayCount(): void
    {
        $this->assertSame([], Validator::make(['t' => [1, 2]], ['t' => 'size:2']));
        $this->assertSame([], Validator::make(['t' => [1, 2]], ['t' => 'array|size:2']));
        $this->assertSame([], Validator::make(['t' => []], ['t' => 'size:0']));
        $this->assertArrayHasKey('t', Validator::make(['t' => [1, 2, 3]], ['t' => 'size:2']));
        $this->assertArrayHasKey('t', Validator::make(['t' => [1]], ['t' => 'size:2']));
    }

    public function testSizeRejectsBooleansAndObjects(): void
    {
        $this->assertArrayHasKey('b', Validator::make(['b' => true], ['b' => 'size:1']));
        $this->assertArrayHasKey('b', Validator::make(['b' => false], ['b' => 'size:0']));
        $this->assertArrayHasKey('o', Validator::make(['o' => new \stdClass()], ['o' => 'size:1']));
    }

    public function testSizeInvalidFileFails(): void
    {
        // A positive file pass needs a genuine HTTP upload
        // (is_uploaded_file), same documented limitation as
        // image/min/max; an invalid upload must fail closed.
        $file = new UploadedFile([
            'tmp_name' => '/nonexistent/upload.tmp',
            'name' => 'a.txt',
            'type' => 'text/plain',
            'size' => 2048,
            'error' => UPLOAD_ERR_OK,
        ]);
        $this->assertArrayHasKey('f', Validator::make(['f' => $file], ['f' => 'size:2']));
    }

    public function testSizeMissingOrInvalidParameterThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Validator::make(['n' => 3], ['n' => 'size']);
    }

    public function testSizeNonNumericParameterThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Validator::make(['n' => 3], ['n' => 'size:abc']);
    }

    public function testSizeErrorMessageNamesSize(): void
    {
        $errors = Validator::make(['currency' => 'VN'], ['currency' => 'size:3']);
        $this->assertSame(['Currency must be 3'], $errors['currency'] ?? null);
    }

    // =====================================================================
    // date_format:FMT
    // =====================================================================

    public function testDateFormatAcceptsMatchingValue(): void
    {
        // The dogfood case.
        $this->assertSame([], Validator::make(['d' => '2026-12-05'], ['d' => 'date_format:Y-m-d']));
        $this->assertSame([], Validator::make(['d' => '05/12/2026'], ['d' => 'date_format:d/m/Y']));
        // A format may itself contain ':' — only the first one splits.
        $this->assertSame([], Validator::make(['t' => '23:59:58'], ['t' => 'date_format:H:i:s']));
        $this->assertSame(
            [],
            Validator::make(['d' => '2026-12-05 10:30:00'], ['d' => 'date_format:Y-m-d H:i:s'])
        );
    }

    public function testDateFormatRejectsWrongFormat(): void
    {
        $this->assertArrayHasKey('d', Validator::make(['d' => '05/12/2026'], ['d' => 'date_format:Y-m-d']));
        $this->assertArrayHasKey('d', Validator::make(['d' => '2026-12-05'], ['d' => 'date_format:d/m/Y']));
        $this->assertArrayHasKey('d', Validator::make(['d' => 'tomorrow'], ['d' => 'date_format:Y-m-d']));
        $this->assertArrayHasKey('d', Validator::make(['d' => '2026-12-05xyz'], ['d' => 'date_format:Y-m-d']));
    }

    public function testDateFormatRejectsImpossibleAndNonPaddedDates(): void
    {
        // Strict, like 'date': no silent normalisation, exact round-trip.
        $this->assertArrayHasKey('d', Validator::make(['d' => '2026-02-30'], ['d' => 'date_format:Y-m-d']));
        $this->assertArrayHasKey('d', Validator::make(['d' => '2026-2-3'], ['d' => 'date_format:Y-m-d']));
    }

    public function testDateFormatRejectsNonStringValues(): void
    {
        foreach ([20261205, 1.5, true] as $bad) {
            $this->assertArrayHasKey(
                'd',
                Validator::make(['d' => $bad], ['d' => 'date_format:Y-m-d']),
                'date_format must reject ' . var_export($bad, true)
            );
        }
    }

    public function testDateFormatMissingParameterThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Validator::make(['d' => '2026-12-05'], ['d' => 'date_format']);
    }

    public function testDateFormatErrorMessageNamesFormat(): void
    {
        $errors = Validator::make(['d' => '05/12/2026'], ['d' => 'date_format:Y-m-d']);
        $this->assertSame(['D must match the format Y-m-d'], $errors['d'] ?? null);
    }

    public function testDateFormatComposesWithNullable(): void
    {
        $this->assertSame([], Validator::make(['d' => null], ['d' => 'nullable|date_format:Y-m-d']));
        $this->assertSame([], Validator::make(['d' => '2026-12-05'], ['d' => 'nullable|date_format:Y-m-d']));
    }

    // =====================================================================
    // Strictness is unchanged for genuinely unknown rules
    // =====================================================================

    public function testUnknownRuleStillThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Validator::make(['x' => 'y'], ['x' => 'definitely_not_a_rule']);
    }
}
