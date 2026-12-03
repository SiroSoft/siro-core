<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

use Siro\Core\Inject;

final class CovLaneBInjectMissingBuiltin
{
    public function __construct(#[Inject('covb.definitely.missing')] public ?string $v = null)
    {
    }
}
