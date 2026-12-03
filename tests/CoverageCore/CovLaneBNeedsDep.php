<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

final class CovLaneBNeedsDep
{
    public function __construct(public CovLaneBDep $dep)
    {
    }
}
