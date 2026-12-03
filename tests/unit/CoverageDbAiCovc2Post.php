<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Model;

final class Covc2Post extends Model
{
    protected string $table = 'covc2_posts';

    /** @var array<int, string> */
    protected array $fillable = ['id', 'user_id', 'title'];

    public function owner(): \Siro\Core\DB\Relations\BelongsTo
    {
        return $this->belongsTo(Covc2Owner::class, 'user_id');
    }
}
