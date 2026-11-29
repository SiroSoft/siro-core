<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use DateTimeImmutable;
use Siro\Core\Ai\AiException;
use Siro\Core\Ai\Budget\BudgetTracker;
use Siro\Core\Tests\TestCase;

final class AiBudgetTest extends TestCase
{
    /** @var list<string> */
    private array $storeFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (!is_dir('/tmp/g9-a6')) {
            mkdir('/tmp/g9-a6', 0775, true);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->storeFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    private function storePath(): string
    {
        $path = '/tmp/g9-a6/budget-' . uniqid('', true) . '.json';
        $this->storeFiles[] = $path;
        return $path;
    }

    public function testDefaultsStartAtZero(): void
    {
        $tracker = new BudgetTracker(100000, $this->storePath());

        $this->assertSame(0, $tracker->usedToday());
        $this->assertSame(100000, $tracker->remaining());
    }

    public function testCheckPassesUnderLimit(): void
    {
        $tracker = new BudgetTracker(100, $this->storePath());
        $tracker->record(['total_tokens' => 90]);

        $tracker->check(10); // exactly at the limit: allowed

        $this->assertSame(90, $tracker->usedToday());
        $this->assertSame(10, $tracker->remaining());
    }

    public function testCheckThrowsAtExhaustionWithExactMessage(): void
    {
        $tracker = new BudgetTracker(100, $this->storePath());
        $tracker->record(['total_tokens' => 90]);

        $this->expectException(AiException::class);
        $this->expectExceptionMessage('AI daily token budget exhausted (100 tokens/day).');

        $tracker->check(11);
    }

    public function testRecordAccumulates(): void
    {
        $tracker = new BudgetTracker(1000, $this->storePath());

        $tracker->record(['total_tokens' => 120]);
        $tracker->record(['total_tokens' => 30]);
        $tracker->record([]); // no total_tokens: adds nothing

        $this->assertSame(150, $tracker->usedToday());
        $this->assertSame(850, $tracker->remaining());
    }

    public function testDayRolloverResetsCounter(): void
    {
        $day = '2026-11-29';
        $clock = function () use (&$day): DateTimeImmutable {
            return new DateTimeImmutable($day . ' 10:00:00');
        };

        $tracker = new BudgetTracker(1000, $this->storePath(), $clock);
        $tracker->record(['total_tokens' => 400]);
        $this->assertSame(400, $tracker->usedToday());

        $day = '2026-11-30';

        $this->assertSame(0, $tracker->usedToday());
        $this->assertSame(1000, $tracker->remaining());
    }

    public function testReset(): void
    {
        $tracker = new BudgetTracker(1000, $this->storePath());
        $tracker->record(['total_tokens' => 400]);
        $this->assertSame(400, $tracker->usedToday());

        $tracker->reset();

        $this->assertSame(0, $tracker->usedToday());
        $this->assertSame(1000, $tracker->remaining());
    }

    public function testStatePersistsAcrossInstances(): void
    {
        $path = $this->storePath();

        (new BudgetTracker(1000, $path))->record(['total_tokens' => 250]);

        $reloaded = new BudgetTracker(1000, $path);
        $this->assertSame(250, $reloaded->usedToday());
        $this->assertSame(750, $reloaded->remaining());
    }
}
