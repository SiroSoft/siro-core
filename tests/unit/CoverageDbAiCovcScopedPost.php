<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\DB\ModelQueryBuilder;
use Siro\Core\Model;

/** Local model with a query scope, for ModelQueryBuilder::__call coverage. */
final class CovcScopedPost extends Model
{
    protected string $table = 'covc_posts';

    /** @var array<int, string> */
    protected array $fillable = ['title', 'status'];

    public function scopePublished(ModelQueryBuilder $query): void
    {
        $query->where('status', 'published');
    }
}
