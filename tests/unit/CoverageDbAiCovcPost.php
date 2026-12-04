<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Model;

/** Local post model whose $fillable includes the withCount key. */
final class CovcPost extends Model
{
    protected string $table = 'posts';

    /** @var array<int, string> */
    protected array $fillable = ['user_id', 'title', 'created_at', 'owner_count'];

    public function owner(): \Siro\Core\DB\Relations\BelongsTo
    {
        return $this->belongsTo(CovcUser::class, 'user_id');
    }
}
