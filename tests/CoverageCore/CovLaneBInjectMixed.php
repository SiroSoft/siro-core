<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

use Siro\Core\Inject;

final class CovLaneBInjectMixed
{
    public function __construct(#[Inject('k')] public mixed $v)
    {
    }
}
