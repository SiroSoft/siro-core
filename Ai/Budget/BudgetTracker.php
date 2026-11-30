<?php

declare(strict_types=1);

namespace Siro\Core\Ai\Budget;

use Siro\Core\Ai\AiException;

/**
 * Daily token budget, persisted in a JSON store file.
 *
 * Enforcement model (H3 fix):
 * - Usage is clamped at zero everywhere it enters the counter — a
 *   negative `total_tokens` (from a provider, a job payload, or a
 *   tampered store file) can never reduce `usedToday`.
 * - Admission is atomic: {@see reserve()} checks the estimate against
 *   the limit AND records it under one exclusive lock, so two parallel
 *   callers cannot both pass the check and overspend. {@see check()} is
 *   only an advisory pre-flight probe — it must never be used as the
 *   gate for a call that is then recorded separately.
 * - After the provider call, {@see settle()} reconciles the reservation
 *   with the provider-reported actual usage. A successful call is
 *   charged at least its reservation: when the provider reports no
 *   usage (or less than the reservation — Gemini embeddings always
 *   report zero, and some OpenAI-compatible vendors omit `usage`
 *   entirely), the reservation stands instead of being refunded, so
 *   a zero-usage call can never be free. Usage above the reservation
 *   is charged in full. A failed provider call never reaches
 *   {@see settle()} at all, so its reservation stands as well.
 * - Reads (usedToday/check/remaining) take a shared lock, so they can
 *   never observe a half-written store file as zero.
 *
 * The counter lives in the store file, not in the instance: any number
 * of BudgetTracker instances (or processes) built on the same path share
 * one counter. Callers that hold the exclusive lock (inside updateState)
 * must never call the public read methods — a second handle on the same
 * file would block on its own lock.
 */
final class BudgetTracker
{
    private int $dailyLimit;

    private string $storePath;

    /** @var callable(): \DateTimeImmutable */
    private $clock;

    public function __construct(int $dailyLimit = 100000, ?string $storePath = null, ?callable $clock = null)
    {
        $this->dailyLimit = max(0, $dailyLimit);
        $this->storePath = $storePath ?? (sys_get_temp_dir() . '/siro-ai-budget.json');
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    /**
     * Advisory pre-flight probe: throws AiException when used-today +
     * estimate exceeds the daily limit. This is NOT an admission — a
     * caller that checks and then records separately can still race
     * with a parallel caller. Use {@see reserve()} when the check must
     * hold through the call.
     */
    public function check(int $estimatedTokens): void
    {
        if ($this->usedToday() + max(0, $estimatedTokens) > $this->dailyLimit) {
            throw new AiException('AI daily token budget exhausted (' . $this->dailyLimit . ' tokens/day).');
        }
    }

    /**
     * Atomically check an estimated call against the budget and record
     * it, under one exclusive lock. Throws AiException (and records
     * nothing) when used-today + estimate would exceed the daily limit,
     * so parallel callers cannot both pass. A negative estimate is
     * clamped to 0 and admits nothing.
     */
    public function reserve(int $estimatedTokens): void
    {
        $tokens = max(0, $estimatedTokens);
        $limit = $this->dailyLimit;
        $this->updateState(static function (array $state) use ($tokens, $limit): array {
            if ($state['used'] + $tokens > $limit) {
                throw new AiException('AI daily token budget exhausted (' . $limit . ' tokens/day).');
            }
            $state['used'] = $state['used'] + $tokens;
            return $state;
        });
    }

    /**
     * Reconcile a prior {@see reserve()} with the provider-reported
     * actual usage: used = max(0, used + actual - reserved), where
     * actual is floored at the reservation. Actual usage is clamped
     * at zero first, and a missing/zero usage is treated as
     * `actual = reserved` — a successful call is charged at least its
     * estimate, never refunded below it. (Audit #2 R1B N1: providers
     * that omit `usage` — Gemini embeddings always report zero —
     * used to settle every call back to zero, making the daily
     * budget unenforceable.) Tokens already spent cannot be
     * un-spent: when the actual usage exceeds the reservation, the
     * excess is recorded and the next reserve() will block. A failed
     * provider call never reaches settle(), so its reservation stands.
     *
     * @param array{total_tokens?: int} $usage
     */
    public function settle(int $reservedTokens, array $usage): void
    {
        $reserved = max(0, $reservedTokens);
        $actual = max($reserved, max(0, (int) ($usage['total_tokens'] ?? 0)));
        $this->updateState(static function (array $state) use ($reserved, $actual): array {
            $state['used'] = max(0, $state['used'] + $actual - $reserved);
            return $state;
        });
    }

    /** @param array{total_tokens?: int} $usage */
    public function record(array $usage): void
    {
        // Negative usage must never reduce the counter (audit H3: a
        // record(-50) moved usedToday 80 -> 30).
        $tokens = max(0, (int) ($usage['total_tokens'] ?? 0));
        $this->updateState(static function (array $state) use ($tokens): array {
            $state['used'] = $state['used'] + $tokens;
            return $state;
        });
    }

    public function usedToday(): int
    {
        return $this->readStateLocked()['used'];
    }

    public function remaining(): int
    {
        return max(0, $this->dailyLimit - $this->usedToday());
    }

    public function reset(): void
    {
        $today = $this->today();
        $this->updateState(static fn (array $state): array => ['date' => $today, 'used' => 0]);
    }

    private function today(): string
    {
        return ($this->clock)()->format('Y-m-d');
    }

    /**
     * Read-modify-write under an exclusive file lock, so concurrent
     * queue workers cannot lose token counts between the read and the
     * write. The lock is held on an open handle for the whole update
     * (a separate file_put_contents would race); the file is created
     * on first use ('c+' mode). The $mutate callback runs inside the
     * lock and must not call the public read methods (usedToday/check/
     * remaining) — they take a second lock on the same file and would
     * deadlock the process.
     *
     * @param callable(array{date: string, used: int}): array{date: string, used: int} $mutate
     */
    private function updateState(callable $mutate): void
    {
        $handle = fopen($this->storePath, 'c+');
        if ($handle === false) {
            throw new AiException('AI budget store is not writable: ' . $this->storePath . '.');
        }
        try {
            if (!flock($handle, LOCK_EX)) {
                throw new AiException('AI budget store could not be locked: ' . $this->storePath . '.');
            }
            $state = $this->readStateFromHandle($handle);
            $state = $mutate($state);
            rewind($handle);
            if (ftruncate($handle, 0) === false) {
                throw new AiException('AI budget store could not be written: ' . $this->storePath . '.');
            }
            $encoded = json_encode($state);
            if ($encoded === false || fwrite($handle, $encoded) === false) {
                throw new AiException('AI budget store could not be written: ' . $this->storePath . '.');
            }
            fflush($handle);
            flock($handle, LOCK_UN);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Consistent read under a shared lock: a concurrent updateState()
     * holds LOCK_EX across its truncate + rewrite, so a lock-free read
     * could observe a half-written (empty) file and report 0. The
     * shared lock waits for the writer to finish, then reads the
     * committed state. Falls back to the lock-free read when the store
     * cannot be opened (e.g. missing directory), which reports 0 for a
     * missing file.
     *
     * @return array{date: string, used: int}
     */
    private function readStateLocked(): array
    {
        $handle = @fopen($this->storePath, 'c+');
        if ($handle === false) {
            return $this->readState();
        }
        try {
            if (!flock($handle, LOCK_SH)) {
                return $this->readState();
            }
            $state = $this->readStateFromHandle($handle);
            flock($handle, LOCK_UN);
            return $state;
        } finally {
            fclose($handle);
        }
    }

    /** @return array{date: string, used: int} */
    private function readState(): array
    {
        if (!is_file($this->storePath)) {
            return ['date' => $this->today(), 'used' => 0];
        }
        $data = json_decode((string) file_get_contents($this->storePath), true);
        if (!is_array($data) || ($data['date'] ?? null) !== $this->today()) {
            return ['date' => $this->today(), 'used' => 0];
        }
        $used = $data['used'] ?? 0;
        return ['date' => $this->today(), 'used' => max(0, is_numeric($used) ? (int) $used : 0)];
    }

    /**
     * Same date/used normalisation as readState(), but from the already
     * locked handle (the caller holds LOCK_EX or LOCK_SH). The handle is
     * positioned at the start first: 'c+' opens at offset 0, but be
     * explicit. A negative stored value (tampered file) is clamped to 0.
     *
     * @param resource $handle
     * @return array{date: string, used: int}
     */
    private function readStateFromHandle($handle): array
    {
        rewind($handle);
        $contents = stream_get_contents($handle);
        if ($contents === false || trim($contents) === '') {
            return ['date' => $this->today(), 'used' => 0];
        }
        $data = json_decode($contents, true);
        if (!is_array($data) || ($data['date'] ?? null) !== $this->today()) {
            return ['date' => $this->today(), 'used' => 0];
        }
        $used = $data['used'] ?? 0;
        return ['date' => $this->today(), 'used' => max(0, is_numeric($used) ? (int) $used : 0)];
    }
}
