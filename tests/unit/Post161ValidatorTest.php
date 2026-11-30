<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use InvalidArgumentException;
use Siro\Core\Tests\TestCase;
use Siro\Core\UploadedFile;
use Siro\Core\Validator;

/**
 * Post-v1.6.1 validator enforcement round (M15, M25, L8, R1C-N4).
 *
 * Every test in this file FAILS on base af26606f and PASSES after the fix.
 * Decision (CONTRACT): ENFORCE the documented behaviour — implement the
 * rules instead of documenting them as silently ignored.
 */
final class Post161ValidatorTest extends TestCase
{
    protected function tearDown(): void
    {
        Validator::resetCustomizations();
        parent::tearDown();
    }

    // =====================================================================
    // M15 — type-juggling / silent non-enforcement
    // =====================================================================

    public function testIntegerRejectsBooleans(): void
    {
        $this->assertArrayHasKey('n', Validator::make(['n' => true], ['n' => 'integer']));
        $this->assertArrayHasKey('n', Validator::make(['n' => false], ['n' => 'integer']));
        // Controls: real integers and integer-like strings still pass.
        $this->assertSame([], Validator::make(['n' => 25], ['n' => 'integer']));
        $this->assertSame([], Validator::make(['n' => '25'], ['n' => 'integer']));
        $this->assertSame([], Validator::make(['n' => -3], ['n' => 'integer']));
    }

    public function testIntegerRejectsNonIntegralFloats(): void
    {
        $this->assertArrayHasKey('n', Validator::make(['n' => 1.0], ['n' => 'integer']));
        $this->assertArrayHasKey('n', Validator::make(['n' => 1.5], ['n' => 'integer']));
        $this->assertArrayHasKey('n', Validator::make(['n' => '1.5'], ['n' => 'integer']));
    }

    public function testRequiredFailsOnEmptyArray(): void
    {
        $this->assertArrayHasKey('t', Validator::make(['t' => []], ['t' => 'required']));
        // Controls: non-empty arrays pass when the array rule opts in;
        // 0 and false still pass (documented).
        $this->assertSame([], Validator::make(['t' => [0]], ['t' => 'required|array']));
        $this->assertSame([], Validator::make(['t' => 0], ['t' => 'required']));
        $this->assertSame([], Validator::make(['t' => false], ['t' => 'required']));
    }

    public function testLeafWildcardValidatesEveryElement(): void
    {
        $errors = Validator::make(['tags' => ['a', 123, null]], ['tags.*' => 'integer']);
        $this->assertArrayHasKey('tags.0', $errors, 'non-integer element must fail');
        $this->assertArrayNotHasKey('tags.1', $errors, 'integer element must pass');

        $this->assertSame([], Validator::make(['tags' => [1, '2', 3]], ['tags.*' => 'integer']));
        $this->assertSame([], Validator::make(['tags' => []], ['tags.*' => 'integer']));
        // Missing base field: no wildcard errors (the base needs its own rule).
        $this->assertSame([], Validator::make([], ['tags.*' => 'integer']));
    }

    public function testLeafWildcardFailsWhenBaseIsNotAnArray(): void
    {
        $errors = Validator::make(['tags' => 'notarray'], ['tags.*' => 'integer']);
        $this->assertArrayHasKey('tags', $errors);
    }

    public function testLeafWildcardRequiredAppliesPerElement(): void
    {
        $errors = Validator::make(['tags' => ['a', null]], ['tags.*' => 'required']);
        $this->assertArrayHasKey('tags.1', $errors, 'null element fails required');
        $this->assertArrayNotHasKey('tags.0', $errors);
    }

    public function testNestedWildcardNonArrayItemFailsInsteadOfBeingSkipped(): void
    {
        $errors = Validator::make(
            ['items' => [['product_id' => 5], 'oops', ['product_id' => 'x']]],
            ['items.*.product_id' => 'integer']
        );
        $this->assertArrayNotHasKey('items.0.product_id', $errors, 'valid item must pass');
        // The non-array item at index 1 must be reported, not skipped.
        $this->assertTrue(
            isset($errors['items.1']) || isset($errors['items.1.product_id']),
            'non-array item under a wildcard must fail validation'
        );
        $this->assertArrayHasKey('items.2.product_id', $errors, 'non-integer nested value must fail');
    }

    public function testRequiredIfMatchesJsonInteger(): void
    {
        // int 1 (e.g. decoded from JSON) must trigger required_if:flag,1.
        $this->assertArrayHasKey(
            'code',
            Validator::make(['flag' => 1], ['code' => 'required_if:flag,1'])
        );
        // String '1' still triggers (pre-existing behaviour).
        $this->assertArrayHasKey(
            'code',
            Validator::make(['flag' => '1'], ['code' => 'required_if:flag,1'])
        );
        // Float 1.0 is numerically equal to 1.
        $this->assertArrayHasKey(
            'code',
            Validator::make(['flag' => 1.0], ['code' => 'required_if:flag,1'])
        );
        // Controls: non-matching values do not trigger.
        $this->assertSame([], Validator::make(['flag' => 2], ['code' => 'required_if:flag,1']));
        $this->assertSame([], Validator::make(['flag' => 'yes'], ['code' => 'required_if:flag,1']));
        $this->assertSame([], Validator::make(['flag' => 1, 'code' => 'x'], ['code' => 'required_if:flag,1']));
    }

    // =====================================================================
    // M25 — image rule + unknown rules
    // =====================================================================

    public function testImageRejectsNonFileValues(): void
    {
        $this->assertArrayHasKey('avatar', Validator::make(['avatar' => 'notafile'], ['avatar' => 'image']));
        $this->assertArrayHasKey('avatar', Validator::make(['avatar' => 123], ['avatar' => 'image']));
        $this->assertArrayHasKey('avatar', Validator::make(['avatar' => ['x']], ['avatar' => 'image']));
    }

    public function testImageRejectsNonImageUploadedFile(): void
    {
        $txt = new UploadedFile([
            'tmp_name' => '/tmp/nope.txt',
            'name' => 'a.txt',
            'type' => 'text/plain',
            'size' => 3,
            'error' => UPLOAD_ERR_OK,
        ]);
        $this->assertArrayHasKey('avatar', Validator::make(['avatar' => $txt], ['avatar' => 'image']));

        // A file claiming an image extension but failing validity also fails.
        $fakePng = new UploadedFile([
            'tmp_name' => '/tmp/nope.png',
            'name' => 'a.png',
            'type' => 'image/png',
            'size' => 3,
            'error' => UPLOAD_ERR_NO_FILE,
        ]);
        $this->assertArrayHasKey('avatar', Validator::make(['avatar' => $fakePng], ['avatar' => 'image']));
    }

    public function testUnknownRuleThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/frobnicate/');
        Validator::make(['x' => 'v'], ['x' => 'frobnicate']);
    }

    public function testUnknownRuleThrowsEvenWhenValueWouldPassOtherRules(): void
    {
        $this->expectException(InvalidArgumentException::class);
        Validator::make(['x' => 'a@b.com'], ['x' => 'email|frobnicate']);
    }

    public function testEmptyRuleSegmentDoesNotThrow(): void
    {
        // A trailing '|' (empty segment) is not a rule name; fuzz compat.
        $this->assertSame([], Validator::make(['x' => 'v'], ['x' => 'required|']));
    }

    // =====================================================================
    // L8 — regex / date / min-max / bool
    // =====================================================================

    public function testUncompilableRegexIsAValidationFailureWithoutWarning(): void
    {
        $warnings = [];
        set_error_handler(static function (int $no, string $str) use (&$warnings): bool {
            // @-suppressed errors (level masked out of error_reporting())
            // are not leaks: the @ in the regex strategy silences them.
            if ((error_reporting() & $no) === 0) {
                return true;
            }
            $warnings[] = $str;
            return true;
        });
        try {
            $errors = Validator::make(['c' => 'abc'], ['c' => 'regex:/[/']);
        } finally {
            restore_error_handler();
        }

        $this->assertArrayHasKey('c', $errors, 'uncompilable regex must fail validation');
        $this->assertSame([], $warnings, 'no raw PHP warning may leak from regex validation');

        // Control: a compilable pattern still works both ways.
        $this->assertSame([], Validator::make(['c' => 'ABC123'], ['c' => 'regex:/^[A-Z]{3}[0-9]{3}$/']));
        $this->assertArrayHasKey('c', Validator::make(['c' => 'abc'], ['c' => 'regex:/^[A-Z]{3}[0-9]{3}$/']));
    }

    public function testDateAcceptsOnlyRealCalendarDates(): void
    {
        foreach (
            [
            1,
            0,
            1700000000,
            'tomorrow',
            'yesterday',
            'next week',
            '2026-02-30',
            '2026-13-01',
            '2026-00-10',
            'not-a-date',
            '2026/02/30',
            ] as $bad
        ) {
            $this->assertArrayHasKey(
                'd',
                Validator::make(['d' => $bad], ['d' => 'date']),
                'date must reject ' . var_export($bad, true)
            );
        }

        foreach (['2026-02-28', '2000-01-01', '2024-02-29', '2026-02-28 10:00:00'] as $good) {
            $this->assertSame(
                [],
                Validator::make(['d' => $good], ['d' => 'date']),
                'date must accept ' . $good
            );
        }
    }

    public function testMinMaxNumericStringsCompareNumerically(): void
    {
        // Numeric strings compare by numeric value (uniform rule for min/max).
        $this->assertArrayHasKey('v', Validator::make(['v' => '3'], ['v' => 'min:5']));
        $this->assertSame([], Validator::make(['v' => '10'], ['v' => 'min:5']));
        $this->assertArrayHasKey('v', Validator::make(['v' => '10'], ['v' => 'max:5']));
        $this->assertSame([], Validator::make(['v' => '3'], ['v' => 'max:5']));
        $this->assertArrayHasKey('v', Validator::make(['v' => '3.5'], ['v' => 'min:5']));
    }

    public function testMinMaxNonNumericStringsCompareByLength(): void
    {
        $this->assertArrayHasKey('v', Validator::make(['v' => 'abc'], ['v' => 'min:5']));
        $this->assertSame([], Validator::make(['v' => 'abcde'], ['v' => 'min:5']));
        $this->assertArrayHasKey('v', Validator::make(['v' => 'abcdef'], ['v' => 'max:5']));
        $this->assertSame([], Validator::make(['v' => 'abc'], ['v' => 'max:5']));
    }

    public function testMinMaxRejectBooleans(): void
    {
        // A boolean is not numeric for min/max.
        $this->assertArrayHasKey('v', Validator::make(['v' => true], ['v' => 'min:100']));
        $this->assertArrayHasKey('v', Validator::make(['v' => true], ['v' => 'max:0']));
        $this->assertArrayHasKey('v', Validator::make(['v' => false], ['v' => 'min:1']));
        $this->assertArrayHasKey('v', Validator::make(['v' => false], ['v' => 'max:100']));
    }

    public function testMinMaxStillWorkForIntsAndFloats(): void
    {
        $this->assertArrayHasKey('v', Validator::make(['v' => 3], ['v' => 'min:5']));
        $this->assertSame([], Validator::make(['v' => 10], ['v' => 'min:5']));
        $this->assertArrayHasKey('v', Validator::make(['v' => 3.5], ['v' => 'min:5']));
        $this->assertSame([], Validator::make(['v' => 7.5], ['v' => 'max:10']));
    }

    // =====================================================================
    // R1C-N4 — array / string / boolean rules
    // =====================================================================

    public function testArrayRule(): void
    {
        $this->assertArrayHasKey('a', Validator::make(['a' => 'notarray'], ['a' => 'array']));
        $this->assertArrayHasKey('a', Validator::make(['a' => 123], ['a' => 'array']));
        $this->assertSame([], Validator::make(['a' => [1, 2]], ['a' => 'array']));
        $this->assertSame([], Validator::make(['a' => []], ['a' => 'array']));
        $this->assertSame([], Validator::make(['a' => ['k' => 'v']], ['a' => 'array']));
    }

    public function testStringRule(): void
    {
        $this->assertArrayHasKey('s', Validator::make(['s' => 123], ['s' => 'string']));
        $this->assertArrayHasKey('s', Validator::make(['s' => true], ['s' => 'string']));
        $this->assertArrayHasKey('s', Validator::make(['s' => 1.5], ['s' => 'string']));
        $this->assertSame([], Validator::make(['s' => 'abc'], ['s' => 'string']));
        $this->assertSame([], Validator::make(['s' => '123'], ['s' => 'string']));
    }

    public function testBooleanRule(): void
    {
        foreach (['yes', 'no', 'on', 'off', 2, '2', 'maybe'] as $bad) {
            $this->assertArrayHasKey(
                'b',
                Validator::make(['b' => $bad], ['b' => 'boolean']),
                'boolean must reject ' . var_export($bad, true)
            );
        }

        foreach ([true, false, 1, 0, '1', '0', 'true', 'false'] as $good) {
            $this->assertSame(
                [],
                Validator::make(['b' => $good], ['b' => 'boolean']),
                'boolean must accept ' . var_export($good, true)
            );
        }
    }
}
