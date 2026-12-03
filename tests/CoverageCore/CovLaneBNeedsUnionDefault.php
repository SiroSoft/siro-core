<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

final class CovLaneBNeedsUnionDefault
{
    public string|int|null $v;

    public function __construct(string|int|null $v = 'u')
    {
        $this->v = $v;
    }
}
