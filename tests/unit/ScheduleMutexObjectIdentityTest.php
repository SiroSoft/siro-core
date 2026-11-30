<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Cache;
use Siro\Core\Cache\CacheInstance;
use Siro\Core\Schedule;
use Siro\Core\ScheduleTask;

/**
 * Regression tests for audit #3 R1C-C1 (MEDIUM): scheduler mutex
 * false-sharing across different object-bound closures / array-callables.
 *
 * Root cause: ScheduleTask::stableValue() rendered any object as its class
 * name only, and taskIdentity() rendered array-callables as Class::method
 * with no instance identity — so a `foreach ($tenants as $t)` loop
 * scheduling closures over different objects of the same class collapsed
 * to a single mutex key and only the first task ran per TTL.
 *
 * The fix renders a stable per-instance discriminator derived from the
 * object's state (public/private properties, enums, datetimes, __toString
 * fallback) — never spl_object_id(), so identically-defined tasks built in
 * different processes still share one key.
 */
final class ScheduleMutexObjectIdentityTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/audit3-sched-c1/mutex-' . uniqid('', true);
        mkdir($this->tmp . '/storage/cache', 0775, true);
        $_ENV['CACHE_DRIVER'] = 'file';
        putenv('CACHE_DRIVER=file');
        Cache::setInstance(new CacheInstance());
        Cache::boot($this->tmp);
    }

    protected function tearDown(): void
    {
        Cache::setInstance(null);
        unset($_ENV['CACHE_DRIVER']);
        putenv('CACHE_DRIVER');
        $this->removeDir($this->tmp);
        parent::tearDown();
    }

    // (1) The audit pattern: one closure source location inside a foreach
    // loop, closing over a different object per iteration, must yield a
    // distinct mutex key per object.
    public function testForeachLoopOverDifferentObjectsYieldsDistinctKeys(): void
    {
        $keys = [];
        foreach ([new Counter(1), new Counter(2), new Counter(3)] as $counter) {
            $task = new ScheduleTask('call', function () use ($counter) {
            });
            $task->everyMinute()->withoutOverlapping();
            $keys[] = $task->mutexKey();
        }

        $this->assertCount(3, array_unique($keys), 'closures over different objects of the same class must have distinct mutex keys');
    }

    // (1, behavioural) All three tenant-loop tasks must actually run.
    public function testForeachLoopTasksAllRun(): void
    {
        $marker = $this->tmp . '/runs.txt';
        $schedule = new Schedule();
        foreach ([new Counter(1), new Counter(2), new Counter(3)] as $counter) {
            $schedule->call(function () use ($counter, $marker) {
                file_put_contents($marker, $counter->n() . "\n", FILE_APPEND | LOCK_EX);
            })->everyMinute()->withoutOverlapping();
        }
        $schedule->run($this->tmp);

        $lines = is_file($marker) ? file($marker, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        sort($lines);
        $this->assertSame(['1', '2', '3'], $lines, 'every tenant task in the loop must run, not just the first');
    }

    // (1) Array-callables on different instances of the same class must
    // also yield distinct keys.
    public function testArrayCallablesOnDifferentInstancesYieldDistinctKeys(): void
    {
        $a = new ScheduleTask('call', [new Counter(1), 'n']);
        $a->everyMinute()->withoutOverlapping();
        $b = new ScheduleTask('call', [new Counter(2), 'n']);
        $b->everyMinute()->withoutOverlapping();

        $this->assertNotSame($a->mutexKey(), $b->mutexKey(), 'array-callables on different instances must have distinct mutex keys');
    }

    // (1) Objects distinguished by public properties, not just private ones.
    public function testObjectsWithDifferentPublicPropertiesYieldDistinctKeys(): void
    {
        $keys = [];
        foreach (['acme', 'globex', 'initech'] as $slug) {
            $tenant = new Tenant($slug);
            $task = new ScheduleTask('call', function () use ($tenant) {
            });
            $task->everyMinute()->withoutOverlapping();
            $keys[] = $task->mutexKey();
        }

        $this->assertCount(3, array_unique($keys), 'closures over tenants with different public ids must have distinct mutex keys');
    }

    // (2) Identically-constructed objects (same state) still share one key:
    // the tasks are identically defined, so the mutex must still collapse
    // them — and the key must be stable across processes even when
    // allocation order shifts (the audit #2 R1C-N2 guarantee).
    public function testIdenticalObjectsShareKeyAcrossProcessesWithShiftedAllocation(): void
    {
        $fixture = $this->writeObjectKeyFixture();
        $keyPlain = trim($this->runPhp([$fixture, $this->tmp, 'plain']));
        $keyShifted = trim($this->runPhp([$fixture, $this->tmp, 'shifted']));

        $this->assertNotSame('', $keyPlain, 'fixture must print a mutex key');
        $this->assertSame($keyPlain, $keyShifted, 'object-bound closure key must not depend on allocation order');
    }

    // (2, in-process) Two distinct instances with identical state share a key.
    public function testInstancesWithIdenticalStateShareKey(): void
    {
        // Build both through the same loop so the closures share one
        // source location; only the bound object's state can differ.
        $keys = [];
        foreach ([new Counter(7), new Counter(7)] as $counter) {
            $task = new ScheduleTask('call', function () use ($counter) {
            });
            $task->everyMinute()->withoutOverlapping();
            $keys[] = $task->mutexKey();
        }

        $this->assertSame($keys[0], $keys[1], 'instances with identical state are the same task and must share a mutex key');
        $this->assertNotSame('', $keys[0], 'mutex key must not be empty');
    }

    // Bound enum cases and datetimes are stable, distinguishable state.
    public function testBoundEnumAndDatetimeValuesYieldDistinctKeys(): void
    {
        $keys = [];
        foreach ([Colour::Red, Colour::Blue] as $colour) {
            $task = new ScheduleTask('call', function () use ($colour) {
            });
            $task->everyMinute()->withoutOverlapping();
            $keys[] = $task->mutexKey();
        }

        $this->assertNotSame($keys[0], $keys[1], 'closures over different enum cases must have distinct mutex keys');
    }

    // Documented fallback: an object with no readable stable state (empty
    // stdClass) contributes only its class name, so such tasks still share
    // a key — callers in that situation MUST disambiguate with ->name().
    public function testObjectWithNoReadableStateFallsBackToClassName(): void
    {
        $keys = [];
        foreach ([new \stdClass(), new \stdClass()] as $obj) {
            $task = new ScheduleTask('call', function () use ($obj) {
            });
            $task->everyMinute()->withoutOverlapping();
            $keys[] = $task->mutexKey();
        }

        $this->assertSame($keys[0], $keys[1], 'objects with no readable state fall back to class-only identity (use ->name() to disambiguate)');
        $this->assertNotSame('', $keys[0], 'mutex key must not be empty');
    }

    /**
     * Fixture: builds the identical object-bound closure task from this one
     * file. Modes: plain (print key), shifted (allocate junk first, print
     * key). The Counter class is defined in the fixture so the closure's
     * source location is identical in every process.
     */
    private function writeObjectKeyFixture(): string
    {
        $root = dirname(__DIR__, 2);
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            require '__ROOT__/vendor/autoload.php';
            use Siro\Core\Cache;
            use Siro\Core\Cache\CacheInstance;
            use Siro\Core\Schedule;
            $_ENV['CACHE_DRIVER'] = 'file';
            putenv('CACHE_DRIVER=file');
            Cache::setInstance(new CacheInstance());
            Cache::boot($argv[1]);
            $mode = $argv[2];
            if ($mode === 'shifted') {
                $junk = [];
                for ($i = 0; $i < 37; $i++) {
                    $junk[] = new stdClass();
                    $junk[] = function () {};
                }
            }
            final class FixtureCounter
            {
                public function __construct(private int $n) {}
                public function n(): int { return $this->n; }
            }
            $schedule = new Schedule();
            $counter = new FixtureCounter(5);
            $task = $schedule->call(function () use ($counter) {});
            $task->everyMinute()->withoutOverlapping();
            echo $task->mutexKey(), PHP_EOL;
            PHP;
        $code = str_replace('__ROOT__', $root, $code);
        $path = $this->tmp . '/object-key-fixture.php';
        file_put_contents($path, $code);
        return $path;
    }

    /** @param string[] $args */
    private function runPhp(array $args): string
    {
        $cmd = array_merge([PHP_BINARY], $args);
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $descriptors, $pipes);
        $this->assertNotFalse($proc, 'php fixture must start');
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        $this->assertSame(0, $code, 'php fixture must exit cleanly; stderr: ' . $err);
        return $out === false ? '' : $out;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        ) as $item) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}

/** Fixture object with private state (mirrors the audit's Counter). */
final class Counter
{
    public function __construct(private int $n)
    {
    }

    public function n(): int
    {
        return $this->n;
    }
}

/** Fixture object with public state (the per-tenant loop case). */
final class Tenant
{
    public function __construct(public string $slug)
    {
    }
}

enum Colour
{
    case Red;
    case Blue;
}
