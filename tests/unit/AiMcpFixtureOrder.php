<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Model;

/**
 * Fixture model for AiMcpClientTest (introspection tests): the class is
 * autoloadable here, while the scanned file under the temp app root
 * declares the same fully-qualified name.
 */
final class AiMcpFixtureOrder extends Model
{
    protected string $table = 'orders';

    /** @var list<string> */
    protected array $fillable = ['total', 'status'];
}
