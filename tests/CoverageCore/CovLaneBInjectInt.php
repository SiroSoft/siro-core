<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

use Siro\Core\Inject;

final class CovLaneBInjectInt
{
    public function __construct(#[Inject('k')] public int $v)
    {
    }
}
