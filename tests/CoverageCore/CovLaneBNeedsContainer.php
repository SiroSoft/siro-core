<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

use Siro\Core\Container;

final class CovLaneBNeedsContainer
{
    public function __construct(public Container $container)
    {
    }
}
