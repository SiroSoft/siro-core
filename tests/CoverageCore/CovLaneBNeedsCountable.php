<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

final class CovLaneBNeedsCountable
{
    public function __construct(public \Countable $c)
    {
    }
}
