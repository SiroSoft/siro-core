<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

final class CovLaneBNeedsUntypedDefault
{
    public mixed $x;

    /** @param mixed $x */
    public function __construct($x = 'dflt')
    {
        $this->x = $x;
    }
}
