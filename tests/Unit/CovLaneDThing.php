<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Model;

final class CovLaneDThing extends Model
{
    protected string $table = 'cov_lane_d_things';

    protected array $fillable = ['name', 'note'];
}
