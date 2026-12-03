<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

use Siro\Core\QueueInterface;

final class CovLaneBRedisFailJob implements QueueInterface
{
    /** @param array<string, mixed> $data */
    public function handle(array $data = []): void
    {
        throw new \RuntimeException('covb boom');
    }
}
