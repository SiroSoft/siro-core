<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use Siro\Core\Gate;
use Siro\Core\Tests\TestCase;

/**
 * Major v2.0.0 — L11: Gate before() hooks receive the ability name first.
 *
 * Old (v1.x) signature:  $hook($user, ...$args)   — ability never passed.
 * New (v2.0.0) signature: $hook($ability, $user, ...$args).
 *
 * This test FAILS on base 06e115d0 (the hook receives the user array as its
 * first argument, so a string-typed $ability fatals with TypeError, and a
 * 2-arg Laravel-style hook fatals with ArgumentCountError) and PASSES after
 * the fix.
 */
final class MajorV2L11Test extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Gate::reset();
    }

    protected function tearDown(): void
    {
        Gate::reset();
        parent::tearDown();
    }

    public function testBeforeHookReceivesAbilityAsFirstArgAndUserAsSecond(): void
    {
        $seen = null;
        Gate::before(static function (string $ability, mixed $user, mixed ...$args) use (&$seen): ?bool {
            $seen = [$ability, $user, $args];
            return null;
        });
        Gate::define('products.delete', fn (): bool => true);

        $this->assertTrue(Gate::allows('products.delete', ['role' => 'viewer']));

        $this->assertSame('products.delete', $seen[0]);
        $this->assertSame(['role' => 'viewer'], $seen[1]);
        $this->assertSame([], $seen[2]);
    }

    public function testBeforeHookReceivesExtraArgsAfterUser(): void
    {
        $seen = null;
        Gate::before(static function (string $ability, mixed $user, mixed ...$args) use (&$seen): ?bool {
            $seen = [$ability, $user, $args];
            return null;
        });
        Gate::define('orders.view', fn (): bool => true);

        $order = ['id' => 7, 'user_id' => 7];
        $this->assertTrue(Gate::allows('orders.view', ['id' => 7], $order));

        $this->assertSame('orders.view', $seen[0]);
        $this->assertSame(['id' => 7], $seen[1]);
        $this->assertSame([$order], $seen[2]);
    }

    public function testTwoArgLaravelStyleHookNoLongerFatals(): void
    {
        // Laravel-style hook: ($ability, $user). On the old invocation
        // ($user, ...$args) this fatals with ArgumentCountError when no
        // extra args are passed, because only one argument is supplied.
        Gate::before(static fn (string $ability, mixed $user): ?bool => $ability === 'products.view' && ($user['role'] ?? '') === 'admin' ? true : null);
        Gate::define('products.view', fn (): bool => false);

        $this->assertTrue(Gate::allows('products.view', ['role' => 'admin']));
        $this->assertFalse(Gate::allows('products.view', ['role' => 'viewer']));
    }

    public function testUntypedTwoArgHookGetsArgumentCountErrorOnOldInvocation(): void
    {
        // Untyped 2-arg hook: on the old ($user, ...$args) invocation with
        // no extra args this fatals with ArgumentCountError (only 1 argument
        // supplied for 2 required parameters).
        Gate::before(static fn ($ability, $user): ?bool => $ability === 'products.view' ? true : null);
        Gate::define('products.view', fn (): bool => false);

        $this->assertTrue(Gate::allows('products.view', ['role' => 'viewer']));
    }

    public function testBeforeHookCanGrantBasedOnAbilityName(): void
    {
        // The whole point of passing the ability: a hook can now decide
        // per-ability instead of only per-user.
        Gate::before(static fn (string $ability, mixed $user): ?bool => $ability === 'admin.panel' ? true : null);
        Gate::define('admin.panel', fn (): bool => false);
        Gate::define('products.view', fn (): bool => false);

        $this->assertTrue(Gate::allows('admin.panel', ['role' => 'viewer']));
        $this->assertFalse(Gate::allows('products.view', ['role' => 'viewer']));
    }
}
