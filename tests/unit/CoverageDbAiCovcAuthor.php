<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Model;

/** Local author model whose $fillable includes the withCount key. */
final class CovcAuthor extends Model
{
    protected string $table = 'authors';

    /** @var array<int, string> */
    protected array $fillable = ['name', 'books_count'];

    public function books(): \Siro\Core\DB\Relations\HasMany
    {
        return $this->hasMany(CovcBook::class, 'author_id');
    }
}
