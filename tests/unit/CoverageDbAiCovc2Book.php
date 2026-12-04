<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Model;

final class Covc2Book extends Model
{
    protected string $table = 'covc2_books';

    /** @var array<int, string> */
    protected array $fillable = ['id', 'author_id', 'title'];

    /** @return array<int, string> */
    public function getAuthorIdAttribute(mixed $value): array
    {
        return ['x'];
    }
}
