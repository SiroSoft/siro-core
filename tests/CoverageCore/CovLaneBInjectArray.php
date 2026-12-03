<?php

declare(strict_types=1);

namespace Siro\Core\Tests\CoverageCore;

use Siro\Core\Inject;

final class CovLaneBInjectArray
{
    /** @param array<int, mixed> $v */
    public function __construct(#[Inject('k')] public array $v)
    {
    }
}
