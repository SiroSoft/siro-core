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
        $state = $this->readState();
        $state['used'] = $state['used'] + (int) ($usage['total_tokens'] ?? 0);
        $this->writeState($state);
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
        $this->writeState(['date' => $this->today(), 'used' => 0]);
    }

    private function today(): string
    {
        return ($this->clock)()->format('Y-m-d');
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

    /** @param array{date: string, used: int} $state */
    private function writeState(array $state): void
    {
        file_put_contents($this->storePath, json_encode($state));
    }
}
