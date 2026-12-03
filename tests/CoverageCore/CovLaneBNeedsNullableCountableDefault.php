<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

final class CovLaneBNeedsNullableCountableDefault
{
    public function __construct(public ?\Countable $c = null)
    {
    }
}
