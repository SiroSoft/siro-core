<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

final class CovLaneBNeedsUnion
{
    public string|int|null $v;

    public function __construct(string|int|null $v = null)
    {
        $this->v = $v;
    }
}
