<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

use Siro\Core\Inject;

final class CovLaneBInjectDottedInt
{
    public function __construct(#[Inject('covb.int')] public int $v)
    {
    }
}
