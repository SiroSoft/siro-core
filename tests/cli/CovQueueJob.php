<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Cli;

use Siro\Core\QueueInterface;

/**
 * Test queue job for CoverageCommandsQueueTinkerTest: records its payload
 * as JSON in the marker file so the test can assert it ran.
 */
final class CovQueueJob implements QueueInterface
{
    public static string $marker = '';

    public function handle(array $data = []): void
    {
        file_put_contents((string) self::$marker, (string) json_encode($data));
    }
}
