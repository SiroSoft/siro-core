<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Ai\AiException;
use Siro\Core\Ai\StructuredOutput;
use Siro\Core\Tests\TestCase;

final class AiStructuredOutputTest extends TestCase
{
    private const SCHEMA = [
        'type' => 'object',
        'required' => ['name', 'age'],
        'properties' => [
            'name' => ['type' => 'string'],
            'age' => ['type' => 'integer'],
            'score' => ['type' => 'number'],
            'active' => ['type' => 'boolean'],
            'tags' => ['type' => 'array', 'items' => ['type' => 'string']],
            'role' => ['type' => 'string', 'enum' => ['admin', 'user']],
            'address' => [
                'type' => 'object',
                'required' => ['city'],
                'properties' => ['city' => ['type' => 'string']],
            ],
        ],
    ];

    public function testDecodeValidJson(): void
    {
        $data = StructuredOutput::decode(
            '{"name":"Ada","age":36,"score":9.5,"active":true,"tags":["a"],"role":"admin","address":{"city":"HCMC"}}',
            self::SCHEMA
        );
        $this->assertSame('Ada', $data['name']);
        $this->assertSame(36, $data['age']);
        $this->assertSame(9.5, $data['score']);
    }

    public function testDecodeInvalidJsonThrowsClearMessage(): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/not valid JSON/');
        StructuredOutput::decode('{"name":', self::SCHEMA);
    }

    public function testDecodeNonObjectJsonThrows(): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/must decode to a JSON object or array/');
        StructuredOutput::decode('"just a string"', self::SCHEMA);
    }

    public function testValidateMissingRequiredField(): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches("/missing required field 'age'/");
        StructuredOutput::validate(['name' => 'Ada'], self::SCHEMA);
    }

    public function testValidateWrongTypeNamesFieldAndExpectedType(): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches("/validation failed at 'age': expected integer, got string/");
        StructuredOutput::validate(['name' => 'Ada', 'age' => '36'], self::SCHEMA);
    }

    public function testValidateIntegerRejectsFloat(): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches("/validation failed at 'age': expected integer/");
        StructuredOutput::validate(['name' => 'Ada', 'age' => 36.5], self::SCHEMA);
    }

    public function testValidateNumberAcceptsIntAndFloat(): void
    {
        $data = StructuredOutput::validate(['name' => 'Ada', 'age' => 36, 'score' => 9], self::SCHEMA);
        $this->assertSame(9, $data['score']);
    }

    public function testValidateEnumViolation(): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches("/validation failed at 'role': value must be one of/");
        StructuredOutput::validate(['name' => 'Ada', 'age' => 36, 'role' => 'root'], self::SCHEMA);
    }

    public function testValidateArrayItemsViolation(): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches("/validation failed at 'tags\\[1\\]': expected string/");
        StructuredOutput::validate(['name' => 'Ada', 'age' => 36, 'tags' => ['a', 7]], self::SCHEMA);
    }

    public function testValidateNestedObjectViolation(): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches("/validation failed at 'address': missing required field 'city'/");
        StructuredOutput::validate(['name' => 'Ada', 'age' => 36, 'address' => []], self::SCHEMA);
    }

    public function testValidateReturnsDataUnchanged(): void
    {
        $input = ['name' => 'Ada', 'age' => 36];
        $this->assertSame($input, StructuredOutput::validate($input, self::SCHEMA));
    }

    public function testValidateUnsupportedTypeThrows(): void
    {
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/unsupported type/');
        StructuredOutput::validate(['x' => 1], ['type' => 'object', 'properties' => ['x' => ['type' => 'date']]]);
    }

    public function testPropertiesWithoutTypeRejectsNonArrayValue(): void
    {
        // A schema with `properties` but no `type` must still require an
        // object value — it used to silently pass a non-array through.
        $this->expectException(AiException::class);
        $this->expectExceptionMessageMatches('/expected object/');
        StructuredOutput::validate(
            ['x' => 'not an object'],
            ['properties' => ['x' => ['properties' => ['y' => ['type' => 'string']]]]]
        );
    }
}
