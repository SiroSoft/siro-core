<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

/**
 * Test double for ThrottleMiddleware's Redis path: overrides only eval(),
 * everything else is the real phpredis client.
 */
final class CovLaneDFakeEvalRedis extends \Redis
{
    /** @var array<int, int|string> */
    public array $evalResult = [0, 0];

    public ?\Throwable $evalThrowable = null;

    /** @param array<int, mixed> $args */
    public function eval($script, $args = [], $numKeys = 0): mixed
    {
        if ($this->evalThrowable !== null) {
            throw $this->evalThrowable;
        }
        return $this->evalResult;
    }
}
