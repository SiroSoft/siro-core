<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Model;

final class Covc2Profile extends Model
{
    protected string $table = 'covc2_profiles';

    /** @var array<int, string> */
    protected array $fillable = ['id', 'user_id', 'bio'];

    /** @return array<int, string> */
    public function getUserIdAttribute(mixed $value): array
    {
        return ['x'];
    }
}
