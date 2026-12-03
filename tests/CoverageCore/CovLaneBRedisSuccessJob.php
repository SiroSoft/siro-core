<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

use Siro\Core\QueueInterface;

final class CovLaneBRedisSuccessJob implements QueueInterface
{
    /** @var array<int, array<string, mixed>> */
    public static array $handled = [];

    /** @param array<string, mixed> $data */
    public function handle(array $data = []): void
    {
        self::$handled[] = $data;
    }
}
