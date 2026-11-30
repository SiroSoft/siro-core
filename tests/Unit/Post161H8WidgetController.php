<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

/**
 * Minimal controller for Post161H8Test::testPreBootResourceRouteSurvivesBoot.
 * Kept in its own file: one class per file (phpcs).
 */
final class Post161H8WidgetController
{
    public function index(): array
    {
        return ['widgets' => []];
    }

    public function show(): array
    {
        return ['widget' => true];
    }
}
