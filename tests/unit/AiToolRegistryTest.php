<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Ai\AiException;
use Siro\Core\Ai\Tool;
use Siro\Core\Ai\ToolRegistry;
use Siro\Core\Tests\TestCase;

/**
 * G9 A3 — tool registry.
 */
final class AiToolRegistryTest extends TestCase
{
    private function makeTool(string $name): Tool
    {
        return new class ($name) implements Tool {
            public function __construct(private readonly string $toolName)
            {
            }

            public function name(): string
            {
                return $this->toolName;
            }

            public function description(): string
            {
                return 'Test tool ' . $this->toolName . '.';
            }

            /** @return array<string, mixed> */
            public function schema(): array
            {
                return [
                    'type' => 'function',
                    'function' => [
                        'name' => $this->name(),
                        'description' => $this->description(),
                        'parameters' => ['type' => 'object', 'properties' => []],
                    ],
                ];
            }

            /** @param array<string, mixed> $arguments */
            public function handle(array $arguments): mixed
            {
                return 'ok';
            }
        };
    }

    public function testRegisterGetHasAll(): void
    {
        $registry = new ToolRegistry();
        $read = $this->makeTool('read_time');
        $write = $this->makeTool('write_file');

        $registry->register($read);
        $registry->register($write, mutating: true);

        $this->assertTrue($registry->has('read_time'));
        $this->assertTrue($registry->has('write_file'));
        $this->assertSame($read, $registry->get('read_time'));
        $this->assertSame($write, $registry->get('write_file'));
        $this->assertSame([$read, $write], $registry->all());
    }

    public function testMutatingFlagDefaultsToReadOnly(): void
    {
        $registry = new ToolRegistry();
        $registry->register($this->makeTool('read_time'));

        $this->assertFalse($registry->isMutating('read_time'));
    }

    public function testMutatingFlagRecordedAtRegistration(): void
    {
        $registry = new ToolRegistry();
        $registry->register($this->makeTool('write_file'), mutating: true);
        $registry->register($this->makeTool('read_time'), mutating: false);

        $this->assertTrue($registry->isMutating('write_file'));
        $this->assertFalse($registry->isMutating('read_time'));
    }

    public function testIsMutatingUnknownNameReturnsFalse(): void
    {
        $registry = new ToolRegistry();

        $this->assertFalse($registry->isMutating('nope'));
    }

    public function testDuplicateNameThrows(): void
    {
        $registry = new ToolRegistry();
        $registry->register($this->makeTool('read_time'));

        try {
            $registry->register($this->makeTool('read_time'));
            $this->fail('Expected AiException was not thrown.');
        } catch (AiException $e) {
            $this->assertStringContainsString('read_time', $e->getMessage());
            $this->assertStringContainsString('already registered', $e->getMessage());
        }
    }

    public function testGetUnknownReturnsNullAndHasFalse(): void
    {
        $registry = new ToolRegistry();

        $this->assertNull($registry->get('nope'));
        $this->assertFalse($registry->has('nope'));
        $this->assertSame([], $registry->all());
    }

    public function testAllPreservesRegistrationOrder(): void
    {
        $registry = new ToolRegistry();
        $first = $this->makeTool('aaa');
        $second = $this->makeTool('bbb');
        $third = $this->makeTool('ccc');

        $registry->register($third);
        $registry->register($first);
        $registry->register($second);

        $names = array_map(static fn (Tool $tool): string => $tool->name(), $registry->all());
        $this->assertSame(['ccc', 'aaa', 'bbb'], $names);
    }
}
