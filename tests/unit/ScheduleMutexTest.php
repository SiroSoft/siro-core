<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Cache;
use Siro\Core\Cache\CacheInstance;
use Siro\Core\Schedule;
use Siro\Core\ScheduleTask;

/**
 * Regression tests for audit #2 R1C N2 (closure mutex key derived from
 * spl_object_id — allocation-order dependent) and M17 (check-then-mark
 * TOCTOU in Schedule::run()).
 *
 * The cross-process tests run a small fixture script in two separate PHP
 * processes: the fixture builds the schedule from the same file, so the
 * closure's source location is identical, while the "shifted" variant
 * allocates extra objects first so spl_object_id() differs — exactly the
 * situation of two schedule:run invocations that bootstrap differently.
 */
final class ScheduleMutexTest extends TestCase
{
    private string $tmp = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/audit2-sched-n2/mutex-' . uniqid('', true);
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

    // (a) Two separately-built identical closure tasks in different
    // processes/bootstraps produce the SAME mutex key.
    public function testClosureMutexKeyStableAcrossProcessesWithShiftedAllocation(): void
    {
        $fixture = $this->writeKeyFixture();
        $keyPlain = trim($this->runPhp([$fixture, $this->tmp, 'plain']));
        $keyShifted = trim($this->runPhp([$fixture, $this->tmp, 'shifted']));

        $this->assertNotSame('', $keyPlain, 'fixture must print a mutex key');
        $this->assertSame($keyPlain, $keyShifted, 'closure mutex key must not depend on allocation order');
    }

    // (a, behavioural) A lock taken by one bootstrap is visible to another
    // bootstrap that built the schedule differently.
    public function testClosureLockVisibleAcrossDifferentlyBuiltBootstraps(): void
    {
        $fixture = $this->writeKeyFixture();
        $this->runPhp([$fixture, $this->tmp, 'mark']);
        $seen = trim($this->runPhp([$fixture, $this->tmp, 'check-shifted']));

        $this->assertSame('locked', $seen, 'second bootstrap must see the first bootstrap\'s mutex');
    }

    // (a, named) A caller-supplied name is a stable key even when the
    // closure sits at a different source location; different names differ.
    public function testNamedClosureMutexKeyStableAndDistinct(): void
    {
        $a = new ScheduleTask('call', function () {
        });
        $a->everyMinute()->name('nightly-report')->withoutOverlapping();
        $b = new ScheduleTask('call', function () {
        });
        $b->everyMinute()->name('nightly-report')->withoutOverlapping();
        $c = new ScheduleTask('call', function () {
        });
        $c->everyMinute()->name('other-report')->withoutOverlapping();

        $this->assertSame($a->mutexKey(), $b->mutexKey(), 'same name must give the same mutex key');
        $this->assertNotSame($a->mutexKey(), $c->mutexKey(), 'different names must give different mutex keys');
    }

    // (b) Paired simultaneous runs of an overlapping closure task do not
    // both execute. The two runners share a Cache decorator that barriers
    // inside remember() (the path markRun() actually takes): neither
    // process may store its token until BOTH have entered remember().
    // That forces the exact TOCTOU interleaving — both observe "unlocked"
    // before either marks — so on the base code both execute (2 lines),
    // while atomic acquisition lets exactly one through. (Post-N3 the
    // mutex is released after the run, so without the barrier a late
    // loser arriving after the winner released would legitimately run
    // too — the barrier is what makes this a simultaneity test.)
    public function testPairedSimultaneousRunsExecuteClosureOnlyOnce(): void
    {
        $marker = $this->tmp . '/runs.txt';
        $runner = $this->writeRunnerFixture($marker, true);
        $procs = [];
        for ($i = 0; $i < 2; $i++) {
            $procs[] = proc_open(
                [PHP_BINARY, $runner, $this->tmp],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
        }
        foreach ($procs as $proc) {
            $this->assertNotFalse($proc, 'runner process must start');
            $this->assertSame(0, proc_close($proc), 'runner process must exit cleanly');
        }

        $lines = is_file($marker) ? file($marker, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        $this->assertCount(1, $lines, 'exactly one of the two simultaneous runs may execute the task');
    }

    // (b, in-process) A second acquisition attempt for the same key fails.
    public function testSecondAcquireOfSameMutexFails(): void
    {
        $first = new ScheduleTask('call', function () {
        });
        $first->everyMinute()->withoutOverlapping();
        $second = new ScheduleTask('call', function () {
        });
        $second->everyMinute()->withoutOverlapping();

        // Same source location (adjacent lines in this method differ, so
        // use the same closure identity via name to force the same key).
        $first->name('shared');
        $second->name('shared');

        $this->assertTrue($first->markRun(time()), 'first markRun must acquire the mutex');
        $this->assertTrue($first->isLocked(), 'mutex must be held after first markRun');
        $this->assertFalse($second->markRun(time()), 'second markRun for the same key must not acquire');
        $first->unlock();
    }

    // (c) String/command tasks keep their existing stable keys.
    public function testCommandTaskMutexKeyUnchanged(): void
    {
        $a = new ScheduleTask('command', 'test:cmd');
        $a->everyMinute()->withoutOverlapping();
        $b = new ScheduleTask('command', 'test:cmd');
        $b->everyMinute()->withoutOverlapping();
        $c = new ScheduleTask('command', 'other:cmd');
        $c->everyMinute()->withoutOverlapping();

        $this->assertSame($a->mutexKey(), $b->mutexKey(), 'same command must give the same mutex key');
        $this->assertNotSame($a->mutexKey(), $c->mutexKey(), 'different commands must give different mutex keys');
        $this->assertSame(
            'schedule:' . sha1('* * * * *_test:cmd'),
            $a->mutexKey(),
            'command mutex key must keep its pre-fix value',
        );
    }

    // (c, behavioural) A command-task lock is visible to a separately
    // built identical command task.
    public function testCommandTaskLockVisibleToIdenticalTask(): void
    {
        $a = new ScheduleTask('command', 'test:cmd');
        $a->everyMinute()->withoutOverlapping();
        $a->markRun(time());
        $b = new ScheduleTask('command', 'test:cmd');
        $b->everyMinute()->withoutOverlapping();

        $this->assertTrue($b->isLocked(), 'identical command task must see the mutex');
        $a->unlock();
    }

    /**
     * Fixture: builds the identical closure task from this one file.
     * Modes: plain (print key), shifted (allocate junk first, print key),
     * mark (acquire the mutex), check-shifted (allocate junk first, print
     * locked/unlocked).
     */
    private function writeKeyFixture(): string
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
            if ($mode === 'shifted' || $mode === 'check-shifted') {
                $junk = [];
                for ($i = 0; $i < 7; $i++) {
                    $junk[] = new stdClass();
                    $junk[] = function () {};
                }
            }
            $schedule = new Schedule();
            $task = $schedule->call(function () {});
            $task->everyMinute()->withoutOverlapping();
            if ($mode === 'plain' || $mode === 'shifted') {
                echo $task->mutexKey(), PHP_EOL;
            } elseif ($mode === 'mark') {
                $task->markRun(time());
                echo "marked\n";
            } else {
                echo $task->isLocked() ? "locked\n" : "unlocked\n";
            }
            PHP;
        $code = str_replace('__ROOT__', $root, $code);
        $path = $this->tmp . '/key-fixture.php';
        file_put_contents($path, $code);
        return $path;
    }

    /** Fixture: runs a 200 ms closure task once through Schedule::run(). */
    private function writeRunnerFixture(string $marker, bool $barrier = false): string
    {
        $root = dirname(__DIR__, 2);
        $barrierRequire = '';
        $barrierSetup = 'Cache::setInstance(new CacheInstance());';
        if ($barrier) {
            $barrierFile = $this->writeBarrierFixture();
            $barrierRequire = "require '{$barrierFile}';";
            $barrierSetup = 'Cache::setInstance(new BarrierCache(new CacheInstance(), $argv[1]));';
        }
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            require '__ROOT__/vendor/autoload.php';
            __BARRIER_REQUIRE__
            use Siro\Core\Cache;
            use Siro\Core\Cache\CacheInstance;
            use Siro\Core\Schedule;
            $_ENV['CACHE_DRIVER'] = 'file';
            putenv('CACHE_DRIVER=file');
            __BARRIER_SETUP__
            Cache::boot($argv[1]);
            $marker = '__MARKER__';
            $schedule = new Schedule();
            $schedule->call(function () use ($marker) {
                usleep(200000);
                file_put_contents($marker, "ran\n", FILE_APPEND | LOCK_EX);
            })->everyMinute()->withoutOverlapping();
            $schedule->run($argv[1]);
            PHP;
        $code = str_replace(
            ['__ROOT__', '__MARKER__', '__BARRIER_REQUIRE__', '__BARRIER_SETUP__'],
            [$root, $marker, $barrierRequire, $barrierSetup],
            $code,
        );
        $path = $this->tmp . '/runner-fixture.php';
        file_put_contents($path, $code);
        return $path;
    }

    /**
     * Cache decorator that barriers inside has(): it counts has() calls in
     * a shared file and does not return until both runner processes have
     * checked (or 10 s pass). Only used by the paired-run fixture.
     */
    private function writeBarrierFixture(): string
    {
        $code = <<<'PHP'
            <?php
            declare(strict_types=1);
            use Siro\Core\Cache\CacheInterface;
            final class BarrierCache implements CacheInterface
            {
                public function __construct(
                    private readonly CacheInterface $inner,
                    private readonly string $base,
                ) {}
                public function boot(string $basePath): void { $this->inner->boot($basePath); }
                public function reset(): void { $this->inner->reset(); }
                public function resetRequestState(): void { $this->inner->resetRequestState(); }
                public function requestStatus(): array { return $this->inner->requestStatus(); }
                public function get(string $key): mixed { return $this->inner->get($key); }
                public function set(string $key, mixed $value, int $ttl = 60): bool
                {
                    return $this->inner->set($key, $value, $ttl);
                }
                public function remember(string $key, int $ttl, callable $callback): mixed
                {
                    // Barrier on the path markRun() actually takes (acquireMutex()
                    // -> Cache::remember()). Both runners must have ENTERED
                    // remember() before either stores its token, so the loser
                    // cannot arrive after the winner has already run and
                    // released the mutex (post-N3 the mutex is released in
                    // `finally`, so a late arrival legitimately wins and runs
                    // — that is de-overlap, not a TOCTOU failure). Without
                    // this barrier the test only passed because the mutex was
                    // never released: any arrival order gave one line.
                    $this->arriveAndWait($this->base . '/barrier-remember.count');
                    return $this->inner->remember($key, $ttl, $callback);
                }
                public function forget(string $key): bool { return $this->inner->forget($key); }
                public function has(string $key): bool
                {
                    // Evaluate FIRST, then barrier: both runners must have
                    // observed the (unlocked) state before either returns,
                    // so neither can mark before the other has checked.
                    // (No current acquire path calls has() — markRun() goes
                    // through remember() — so the remember() barrier above
                    // is the one that enforces simultaneity; this one is
                    // kept for any future has()-based check.)
                    $result = $this->inner->has($key);
                    $this->arriveAndWait($this->base . '/barrier.count');
                    return $result;
                }
                private function arriveAndWait(string $counter): void
                {
                    $fp = fopen($counter, 'c+');
                    if ($fp !== false) {
                        flock($fp, LOCK_EX);
                        $n = (int) stream_get_contents($fp);
                        ftruncate($fp, 0);
                        rewind($fp);
                        fwrite($fp, (string) ($n + 1));
                        flock($fp, LOCK_UN);
                        fclose($fp);
                    }
                    $deadline = microtime(true) + 10.0;
                    while (microtime(true) < $deadline) {
                        $n = (int) @file_get_contents($counter);
                        if ($n >= 2) {
                            break;
                        }
                        usleep(5000);
                    }
                }
                public function flush(string $prefix = ''): int { return $this->inner->flush($prefix); }
                public function flushQueryBuilderTable(string $table): int
                {
                    return $this->inner->flushQueryBuilderTable($table);
                }
            }
            PHP;
        $path = $this->tmp . '/barrier-cache.php';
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
        foreach (
            new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            ) as $item
        ) {
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
