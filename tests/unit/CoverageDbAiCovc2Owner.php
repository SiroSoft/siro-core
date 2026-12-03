<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Model;

final class Covc2Owner extends Model
{
    protected string $table = 'covc2_users';

    /** @var array<int, string> */
    protected array $fillable = ['id', 'name'];

    /** @return array<int, string> */
    public function getIdAttribute(mixed $value): array
    {
        return ['x'];
    }
}
