<?php

declare(strict_types=1);

namespace Siro\Core;

/**
 * Minimal task scheduler.
 *
 * Define tasks in routes/schedule.php, run every minute via cron:
 *   * * * * * php /path/to/siro schedule:run
 *
 * @package Siro\Core
 */
final class Schedule
{
    /** @var ScheduleTask[] */
    private array $tasks = [];

    public function command(string $command): ScheduleTask
    {
        $task = new ScheduleTask('command', $command);
        $this->tasks[] = $task;
        return $task;
    }

    public function call(callable $callback): ScheduleTask
    {
        $task = new ScheduleTask('call', $callback);
        $this->tasks[] = $task;
        return $task;
    }

    /** @return ScheduleTask[] */
    public function tasks(): array
    {
        return $this->tasks;
    }

    public function run(string $basePath): void
    {
        $now = time();

        foreach ($this->tasks as $task) {
            if (!$task->isDue($now)) {
                continue;
            }

            // Atomic mutex acquisition: markRun() returns false when
            // another process already holds the mutex. There is deliberately
            // no separate isLocked() check before it — that
            // check-then-mark gap let two simultaneous runs both execute
            // (audit M17). The mutex is released in `finally` after the
            // task runs (audit N3): withoutOverlapping() is de-overlap,
            // not a throttle — the TTL only remains as a crash safety net
            // for a process that dies mid-run without releasing.
            if (!$task->markRun($now)) {
                continue;
            }

            try {
                if ($task->type === 'command') {
                    $this->runCommand(is_scalar($task->task) ? (string) $task->task : '', $basePath);
                } else {
                    $cb = $task->task;
                    if (is_callable($cb)) {
                        $cb();
                    }
                }
            } catch (\Throwable $e) {
                Logger::error($e);
            } finally {
                $task->unlock();
            }
        }
    }

    private function runCommand(string $command, string $basePath): void
    {
        $parts = explode(' ', $command);
        $name = $parts[0];
        $args = array_slice($parts, 1);

        // Console::run() reads the command from $argv[1]; index 0 is the script name.
        $console = new Console($basePath);
        $console->run([0 => 'siro', 1 => $name, ...$args]);
    }
}
