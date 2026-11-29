<?php

declare(strict_types=1);

namespace Siro\Core\Ai\Budget;

use Siro\Core\Ai\AiException;

final class BudgetTracker
{
    private int $dailyLimit;

    private string $storePath;

    /** @var callable(): \DateTimeImmutable */
    private $clock;

    public function __construct(int $dailyLimit = 100000, ?string $storePath = null, ?callable $clock = null)
    {
        $this->dailyLimit = $dailyLimit;
        $this->storePath = $storePath ?? (sys_get_temp_dir() . '/siro-ai-budget.json');
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable('now');
    }

    /** Throws AiException when used-today + estimate exceeds the daily limit. */
    public function check(int $estimatedTokens): void
    {
        if ($this->usedToday() + $estimatedTokens > $this->dailyLimit) {
            throw new AiException('AI daily token budget exhausted (' . $this->dailyLimit . ' tokens/day).');
        }
    }

    /** @param array{total_tokens?: int} $usage */
    public function record(array $usage): void
    {
        $tokens = (int) ($usage['total_tokens'] ?? 0);
        $this->updateState(static function (array $state) use ($tokens): array {
            $state['used'] = $state['used'] + $tokens;
            return $state;
        });
    }

    public function usedToday(): int
    {
        return $this->readState()['used'];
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
     * on first use ('c+' mode). Plain reads (usedToday/check) stay
     * lock-free: a single read can only observe a committed state.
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
        return ['date' => $this->today(), 'used' => is_numeric($used) ? (int) $used : 0];
    }

    /**
     * Same date/used normalisation as readState(), but from the already
     * locked handle (the caller holds LOCK_EX). The handle is positioned
     * at the start first: 'c+' opens at offset 0, but be explicit.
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
        return ['date' => $this->today(), 'used' => is_numeric($used) ? (int) $used : 0];
    }
}
