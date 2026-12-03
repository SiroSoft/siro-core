<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

final class CovLaneBNeedsUntyped
{
    public mixed $x;

    /** @param mixed $x */
    public function __construct($x = null)
    {
        $this->x = $x;
    }
}
