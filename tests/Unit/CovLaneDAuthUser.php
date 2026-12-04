<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Model;

final class CovLaneDAuthUser extends Model
{
    protected string $table = 'cov_lane_d_users';

    /** @var array<int, string> */
    protected array $fillable = ['id', 'name', 'email', 'role', 'status', 'token_version', 'created_at', 'avatar'];

    /** @var array<int, string> */
    protected array $hidden = ['status'];
}
