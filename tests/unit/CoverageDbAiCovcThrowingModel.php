<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Model;

/** Model whose getTable() throws, for the IntrospectionContract catch. */
final class CovcThrowingModel extends Model
{
    public function getTable(): string
    {
        throw new \RuntimeException('boom');
    }
}
