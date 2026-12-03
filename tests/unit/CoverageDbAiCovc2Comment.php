<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Model;

final class Covc2Comment extends Model
{
    protected string $table = 'covc2_comments';

    /** @var array<int, string> */
    protected array $fillable = ['id', 'commentable_type', 'commentable_id', 'body'];

    /** @return array<int, string> */
    public function getCommentableIdAttribute(mixed $value): array
    {
        return ['x'];
    }
}
