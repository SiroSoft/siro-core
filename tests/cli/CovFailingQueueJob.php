<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Cli;

use Siro\Core\QueueInterface;

/**
 * Test queue job for CoverageCommandsQueueTinkerTest: always fails so the
 * test can assert retry/dead-letter behaviour.
 */
final class CovFailingQueueJob implements QueueInterface
{
    public function handle(array $data = []): void
    {
        throw new \RuntimeException('cov job boom');
    }
}
