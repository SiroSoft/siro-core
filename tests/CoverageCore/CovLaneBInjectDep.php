<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

use Siro\Core\Inject;

final class CovLaneBInjectDep
{
    public function __construct(#[Inject('k')] public CovLaneBDep $v)
    {
    }
}
