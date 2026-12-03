<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Model;

/** Local models for the EagerLoader non-scalar-key branches. */
final class Covc2User extends Model
{
    protected string $table = 'covc2_users';

    /** @var array<int, string> */
    protected array $fillable = ['id', 'name'];

    public function profile(): \Siro\Core\DB\Relations\HasOne
    {
        return $this->hasOne(Covc2Profile::class, 'user_id');
    }

    public function books(): \Siro\Core\DB\Relations\HasMany
    {
        return $this->hasMany(Covc2Book::class, 'author_id');
    }

    public function comments(): \Siro\Core\DB\Relations\MorphMany
    {
        return $this->morphMany(Covc2Comment::class, 'commentable');
    }
}
