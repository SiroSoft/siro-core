<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

use Siro\Core\Inject;

final class CovLaneBInjectRawKey
{
    public function __construct(#[Inject('covb.raw')] public string $v)
    {
    }
}
