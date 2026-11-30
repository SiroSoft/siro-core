<?php

declare(strict_types=1);

namespace Siro\Core;

final class ScheduleTask
{
    public string $type;
    public mixed $task;
    private string $expression = '* * * * *';
    /** @phpstan-ignore property.onlyWritten */
    private int $lastRun = 0;
    private bool $withoutOverlapping = false;
    private int $mutexExpires = 1440;
    private ?string $name = null;
    private bool $mutexAcquired = false;

    public function __construct(string $type, mixed $task)
    {
        $this->type = $type;
        $this->task = $task;
    }

    public function cron(string $expression): self
    {
        $this->expression = $expression;
        return $this;
    }

    public function everyMinute(): self
    {
        return $this->cron('* * * * *');
    }
    public function hourly(): self
    {
        return $this->cron('0 * * * *');
    }
    public function daily(): self
    {
        return $this->cron('0 0 * * *');
    }
    public function weekly(): self
    {
        return $this->cron('0 0 * * 0');
    }
    public function monthly(): self
    {
        return $this->cron('0 0 1 * *');
    }

    public function dailyAt(string $time): self
    {
        [$hour, $minute] = explode(':', $time) + [0, 0];
        return $this->cron(sprintf('%d %d * * *', (int) $minute, (int) $hour));
    }

    public function isDue(int $now): bool
    {
        return $this->matchesCron($now);
    }

    public function expression(): string
    {
        return $this->expression;
    }

    public function describe(): string
    {
        if (is_string($this->task)) {
            return $this->task;
        }
        if ($this->task instanceof \Closure) {
            return 'Closure';
        }
        if (is_array($this->task) && isset($this->task[0], $this->task[1])) {
            $target = is_object($this->task[0]) ? get_class($this->task[0]) : $this->stringify($this->task[0]);
            return $target . '::' . $this->stringify($this->task[1]);
        }
        if (is_object($this->task)) {
            return get_class($this->task);
        }
        return 'callable';
    }

    /**
     * Stringify one half of an array callable ([target, method]).
     * Strings and scalars keep their old (string)-cast rendering;
     * anything else (array, null, resource) is not a printable
     * callable part and renders as 'callable'.
     */
    private function stringify(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_scalar($value)) {
            return (string) $value;
        }
        return 'callable';
    }

    /**
     * Next minute (strictly after $from) at which this task is due,
     * scanning at most 366 days ahead. Null when no match in range.
     */
    public function nextRun(int $from): ?int
    {
        $t = (int) (floor($from / 60) + 1) * 60;
        $limit = $from + 366 * 24 * 60 * 60;
        while ($t <= $limit) {
            if ($this->isDue($t)) {
                return $t;
            }
            $t += 60;
        }
        return null;
    }

    /**
     * Give the task a stable name. The name (when set) is the mutex
     * identity for withoutOverlapping(), so two bootstraps that build
     * the same named task always share one mutex key.
     */
    public function name(string $name): self
    {
        $this->name = $name;
        return $this;
    }

    /**
     * Prevent overlapping runs of this task.
     *
     * The mutex key is derived from something stable across processes —
     * never from spl_object_id(), which depends on allocation order:
     * a caller-supplied name when set, otherwise the closure's source
     * location (file + start/end line + bound variables), otherwise the
     * command string / callable identity. The key is computed lazily
     * (see mutexKey()) so name()/cron() may be called in any order.
     *
     * Acquisition is atomic: markRun() stores a per-process random
     * token with a single Cache::remember() call (itself lock-protected
     * in the cache drivers), and only the process whose token was stored
     * wins. There is no separate isLocked() check before marking —
     * that check-then-mark gap is the M17 TOCTOU.
     *
     * The mutex is NOT released when the task finishes (it lives for
     * $expires, as before); releasing it is follow-up work (audit N3).
     * The $expires value keeps its existing interpretation (passed
     * straight through to Cache::remember() as before).
     */
    public function withoutOverlapping(int $expires = 1440): self
    {
        $this->withoutOverlapping = true;
        $this->mutexExpires = $expires;
        return $this;
    }

    /**
     * The mutex key for this task, or '' when withoutOverlapping()
     * was not called. Computed from the current name/expression/task,
     * so it is identical for identically-defined tasks built in
     * different processes.
     */
    public function mutexKey(): string
    {
        if (!$this->withoutOverlapping) {
            return '';
        }
        return 'schedule:' . sha1($this->expression . '_' . $this->taskIdentity());
    }

    /**
     * Stable identity of the task for the mutex key. String (command)
     * tasks keep their historical identity (the command string itself),
     * so their keys are unchanged.
     */
    private function taskIdentity(): string
    {
        if ($this->name !== null && $this->name !== '') {
            return 'name:' . $this->name;
        }
        if ($this->task instanceof \Closure) {
            $ref = new \ReflectionFunction($this->task);
            $file = $ref->getFileName() ?: '';
            $location = $file . ':' . (int) $ref->getStartLine() . '-' . (int) $ref->getEndLine();
            /** @var array<string, mixed> $staticVars */
            $staticVars = $ref->getStaticVariables();
            $vars = $this->stableStaticVars($staticVars);
            return 'closure:' . $location . ($vars !== '' ? ':' . $vars : '');
        }
        if (is_string($this->task)) {
            return $this->task;
        }
        if (is_array($this->task) && isset($this->task[0], $this->task[1])) {
            $target = is_object($this->task[0]) ? get_class($this->task[0]) : $this->stringify($this->task[0]);
            return $target . '::' . $this->stringify($this->task[1]);
        }
        if (is_object($this->task)) {
            return get_class($this->task);
        }
        return '';
    }

    /**
     * Deterministic rendering of a closure's bound (`use`) variables,
     * so two closures defined at the same source location but closing
     * over different values do not share a mutex. Only scalar/array
     * content is rendered; objects contribute their class name (never
     * an object id, which would be allocation-order dependent).
     *
     * @param array<string, mixed> $vars
     */
    private function stableStaticVars(array $vars): string
    {
        if ($vars === []) {
            return '';
        }
        ksort($vars);
        $parts = [];
        foreach ($vars as $key => $value) {
            $parts[] = $key . '=' . $this->stableValue($value, 0);
        }
        return implode(',', $parts);
    }

    private function stableValue(mixed $value, int $depth): string
    {
        if ($value === null) {
            return 'null';
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_string($value)) {
            return (string) json_encode($value);
        }
        if (is_array($value)) {
            if ($depth >= 3) {
                return 'array';
            }
            ksort($value);
            $parts = [];
            foreach ($value as $key => $item) {
                $parts[] = (string) $key . '=' . $this->stableValue($item, $depth + 1);
            }
            return '[' . implode(',', $parts) . ']';
        }
        if (is_object($value)) {
            return 'object:' . get_class($value);
        }
        return gettype($value);
    }

    /**
     * Atomically acquire the mutex. Returns true only when this process
     * won the mutex; false when another process already holds it. A
     * single Cache::remember() call stores a per-process random token:
     * the winner's token is stored, a loser gets the winner's token
     * back instead of its own. Safe to call repeatedly on the same
     * instance — an already-acquired mutex reports success.
     */
    public function acquireMutex(): bool
    {
        if (!$this->withoutOverlapping) {
            return true;
        }
        if ($this->mutexAcquired) {
            return true;
        }
        $key = $this->mutexKey();
        if ($key === '') {
            return false;
        }
        $token = bin2hex(random_bytes(16));
        $stored = Cache::remember($key, $this->mutexExpires, fn() => $token);
        $this->mutexAcquired = $stored === $token;
        return $this->mutexAcquired;
    }

    public function isLocked(): bool
    {
        if (!$this->withoutOverlapping) {
            return false;
        }
        return Cache::has($this->mutexKey());
    }

    public function unlock(): void
    {
        $key = $this->mutexKey();
        if ($key !== '') {
            Cache::forget($key);
        }
        $this->mutexAcquired = false;
    }

    /**
     * Record a run. For withoutOverlapping() tasks this atomically
     * acquires the mutex first and returns false when another process
     * already holds it (the caller must then skip the task); lastRun
     * is only recorded when the run may proceed.
     */
    public function markRun(int $now): bool
    {
        if ($this->withoutOverlapping && $this->mutexKey() !== '') {
            if (!$this->acquireMutex()) {
                return false;
            }
        }
        $this->lastRun = $now;
        return true;
    }

    private function matchesCron(int $now): bool
    {
        $parts = explode(' ', $this->expression);
        if (count($parts) !== 5) {
            return false;
        }

        return $this->cronMatch((int) date('i', $now), $parts[0])
            && $this->cronMatch((int) date('G', $now), $parts[1])
            && $this->cronMatch((int) date('j', $now), $parts[2])
            && $this->cronMatch((int) date('n', $now), $parts[3])
            && $this->cronMatch((int) date('w', $now), $parts[4]);
    }

    private function cronMatch(int $value, string $pattern): bool
    {
        if ($pattern === '*') {
            return true;
        }

        if (str_contains($pattern, ',')) {
            $parts = explode(',', $pattern);
            foreach ($parts as $part) {
                if ($this->cronMatchSingle($value, trim($part))) {
                    return true;
                }
            }
            return false;
        }

        return $this->cronMatchSingle($value, $pattern);
    }

    private function cronMatchSingle(int $value, string $pattern): bool
    {
        $step = 1;
        if (str_contains($pattern, '/')) {
            [$rangePart, $stepPart] = explode('/', $pattern, 2);
            $step = (int) $stepPart;
            if ($step <= 0) {
                return false;
            }
            $pattern = $rangePart;
        }

        if ($pattern === '*') {
            return $value % $step === 0;
        }

        if (str_contains($pattern, '-')) {
            [$start, $end] = explode('-', $pattern, 2);
            $start = (int) trim($start);
            $end = (int) trim($end);
            if ($value < $start || $value > $end) {
                return false;
            }
            if ($step > 1) {
                return ($value - $start) % $step === 0;
            }
            return true;
        }

        if ($step > 1) {
            return $value === (int) $pattern || ($value > (int) $pattern && ($value - (int) $pattern) % $step === 0);
        }

        return (int) $pattern === $value;
    }
}
