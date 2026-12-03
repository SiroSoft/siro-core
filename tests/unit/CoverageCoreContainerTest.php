<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Container;
use Siro\Core\Inject;
use Siro\Core\Tests\CoverageCore\CovLaneBCircularA;
use Siro\Core\Tests\CoverageCore\CovLaneBCircularB;
use Siro\Core\Tests\CoverageCore\CovLaneBDep;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectArray;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectBool;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectDefaultString;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectDep;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectDottedBool;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectDottedBoolBad;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectDottedFloat;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectDottedInt;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectFloat;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectInt;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectMissingBuiltin;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectMissingWithDefault;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectMixed;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectNullableInt;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectNullableIntDefault;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectNullableString;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectObject;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectRawKey;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectRequiredString;
use Siro\Core\Tests\CoverageCore\CovLaneBInjectString;
use Siro\Core\Tests\CoverageCore\CovLaneBNeedsBuiltin;
use Siro\Core\Tests\CoverageCore\CovLaneBNeedsBuiltinDefault;
use Siro\Core\Tests\CoverageCore\CovLaneBNeedsBuiltinNoDefault;
use Siro\Core\Tests\CoverageCore\CovLaneBNeedsContainer;
use Siro\Core\Tests\CoverageCore\CovLaneBNeedsCountable;
use Siro\Core\Tests\CoverageCore\CovLaneBNeedsDep;
use Siro\Core\Tests\CoverageCore\CovLaneBNeedsNullableCountable;
use Siro\Core\Tests\CoverageCore\CovLaneBNeedsNullableCountableDefault;
use Siro\Core\Tests\CoverageCore\CovLaneBNeedsUnion;
use Siro\Core\Tests\CoverageCore\CovLaneBNeedsUnionDefault;
use Siro\Core\Tests\CoverageCore\CovLaneBNeedsUntyped;
use Siro\Core\Tests\CoverageCore\CovLaneBNeedsUntypedDefault;

/**
 * Lane B coverage: Container contextual bindings, tags, rebound,
 * #[Inject] resolution (values, bindings, Env coercion, null and
 * incompatible handling) and resolve() depth/circular/union paths.
 */
final class CoverageCoreContainerTest extends TestCase
{
    private Container $c;

    protected function setUp(): void
    {
        parent::setUp();
        $this->c = new Container();
    }

    protected function tearDown(): void
    {
        unset($_ENV['COVB_INT'], $_ENV['COVB_FLOAT'], $_ENV['COVB_BOOL'], $_ENV['COVB_BOOL_BAD']);
        unset($_ENV['covb.raw']);
        putenv('COVB_INT');
        putenv('COVB_FLOAT');
        putenv('COVB_BOOL');
        putenv('COVB_BOOL_BAD');
        putenv('covb.raw');
        parent::tearDown();
    }

    public function testMakeContextualClosureReturningObject(): void
    {
        $dep = new CovLaneBDep();
        $this->c->when(CovLaneBNeedsDep::class, [CovLaneBDep::class => static fn () => $dep]);
        $made = $this->c->make(CovLaneBDep::class, CovLaneBNeedsDep::class);
        $this->assertSame($dep, $made);
    }

    public function testMakeContextualClosureReturningNonObjectFallsThrough(): void
    {
        $this->c->when(CovLaneBNeedsDep::class, [CovLaneBDep::class => static fn () => 'not-an-object']);
        $made = $this->c->make(CovLaneBDep::class, CovLaneBNeedsDep::class);
        $this->assertInstanceOf(CovLaneBDep::class, $made);
    }

    public function testMakeWithArrayCallableBindingThrows(): void
    {
        // A valid array callable is neither a Closure nor a string, so
        // make() cannot resolve it.
        $this->c->bind('covb-x', [CovLaneBDep::class, 'create']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot resolve [covb-x]');
        $this->c->make('covb-x');
    }

    public function testReboundCallbackFiresOnSingletonMake(): void
    {
        $fired = [];
        $this->c->rebound(CovLaneBDep::class, function (Container $c, object $inst) use (&$fired): void {
            $fired[] = [$c, $inst];
        });
        $this->c->singleton(CovLaneBDep::class, static fn () => new CovLaneBDep());
        /** @var CovLaneBDep $made */
        $made = $this->c->make(CovLaneBDep::class);
        $this->assertInstanceOf(CovLaneBDep::class, $made);
        $this->assertCount(1, $fired);
        $this->assertSame($this->c, $fired[0][0]);
        $this->assertSame($made, $fired[0][1]);
        // Second make() returns the cached singleton without re-firing.
        $this->assertSame($made, $this->c->make(CovLaneBDep::class));
        $this->assertCount(1, $fired);
    }

    public function testCallBoundCallbackViaReflection(): void
    {
        $m = new \ReflectionMethod(Container::class, 'callBoundCallback');
        $m->setAccessible(true);
        $result = $m->invoke($this->c, static fn (int $a, int $b): int => $a + $b, [2, 3]);
        $this->assertSame(5, $result);
    }

    public function testTagWithoutTagsUsesAbstractAsTag(): void
    {
        $this->c->tag(CovLaneBDep::class);
        $tagged = $this->c->tagged(CovLaneBDep::class);
        $this->assertCount(1, $tagged);
        $this->assertInstanceOf(CovLaneBDep::class, $tagged[0]);
    }

    public function testTaggedResolvesUnboundClassAndSkipsUnknown(): void
    {
        $this->c->tag(CovLaneBDep::class, 'covb-tag');
        $this->c->tag('CovLaneBNoSuchClass999', 'covb-tag');
        $tagged = $this->c->tagged('covb-tag');
        $this->assertCount(1, $tagged);
        $this->assertInstanceOf(CovLaneBDep::class, $tagged[0]);
        $this->assertSame([], $this->c->tagged('covb-missing-tag'));
    }

    public function testSingletonInstanceAndHas(): void
    {
        $dep = new CovLaneBDep();
        $this->assertFalse($this->c->has(CovLaneBDep::class));
        $this->c->instance(CovLaneBDep::class, $dep);
        $this->assertTrue($this->c->has(CovLaneBDep::class));
        $this->assertSame($dep, $this->c->make(CovLaneBDep::class));
    }

    public function testClearResetsEverything(): void
    {
        $this->c->bindValue('k', 'v');
        $this->c->bind(CovLaneBDep::class, static fn () => new CovLaneBDep());
        $this->c->tag(CovLaneBDep::class, 't');
        $this->c->clear();
        $this->assertFalse($this->c->has(CovLaneBDep::class));
        $this->assertSame([], $this->c->tagged('t'));
        $this->assertInstanceOf(CovLaneBDep::class, $this->c->make(CovLaneBDep::class));
    }

    public function testGlobalInstanceSwap(): void
    {
        $original = Container::getInstance();
        $fresh = new Container();
        Container::setInstance($fresh);
        $this->assertSame($fresh, Container::getInstance());
        Container::setInstance($original);
        $this->assertSame($original, Container::getInstance());
    }

    // ── resolve() parameter shapes ────────────────────────────────

    public function testResolveClassDependency(): void
    {
        /** @var CovLaneBNeedsDep $made */
        $made = $this->c->make(CovLaneBNeedsDep::class);
        $this->assertInstanceOf(CovLaneBNeedsDep::class, $made);
        $this->assertInstanceOf(CovLaneBDep::class, $made->dep);
    }

    public function testResolveInjectsItself(): void
    {
        /** @var CovLaneBNeedsContainer $made */
        $made = $this->c->make(CovLaneBNeedsContainer::class);
        $this->assertSame($this->c, $made->container);
    }

    public function testResolveUntypedParamWithoutDefaultIsNull(): void
    {
        /** @var CovLaneBNeedsUntyped $made */
        $made = $this->c->make(CovLaneBNeedsUntyped::class);
        $this->assertNull($made->x);
    }

    public function testResolveUntypedParamWithDefault(): void
    {
        /** @var CovLaneBNeedsUntypedDefault $made */
        $made = $this->c->make(CovLaneBNeedsUntypedDefault::class);
        $this->assertSame('dflt', $made->x);
    }

    public function testResolveBuiltinParamWithAndWithoutDefault(): void
    {
        /** @var CovLaneBNeedsBuiltinDefault $withDefault */
        $withDefault = $this->c->make(CovLaneBNeedsBuiltinDefault::class);
        $this->assertSame('bob', $withDefault->name);
        /** @var CovLaneBNeedsBuiltin $withoutDefault */
        $withoutDefault = $this->c->make(CovLaneBNeedsBuiltin::class);
        $this->assertNull($withoutDefault->name);
    }

    public function testResolveBuiltinParamNoDefaultPassesNull(): void
    {
        // A required builtin with no default resolves to null, so
        // instantiation fails with a TypeError.
        $this->expectException(\TypeError::class);
        $this->c->make(CovLaneBNeedsBuiltinNoDefault::class);
    }

    public function testResolveMakeFailureUsesDefault(): void
    {
        /** @var CovLaneBNeedsNullableCountableDefault $made */
        $made = $this->c->make(CovLaneBNeedsNullableCountableDefault::class);
        $this->assertNull($made->c);
    }

    public function testResolveMakeFailureUsesNullWhenNullable(): void
    {
        /** @var CovLaneBNeedsNullableCountable $made */
        $made = $this->c->make(CovLaneBNeedsNullableCountable::class);
        $this->assertNull($made->c);
    }

    public function testResolveMakeFailureRethrowsWhenRequired(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not instantiable');
        $this->c->make(CovLaneBNeedsCountable::class);
    }

    public function testResolveUnionTypeUsesDefaultAndNull(): void
    {
        /** @var CovLaneBNeedsUnionDefault $withDefault */
        $withDefault = $this->c->make(CovLaneBNeedsUnionDefault::class);
        $this->assertSame('u', $withDefault->v);
        /** @var CovLaneBNeedsUnion $withoutDefault */
        $withoutDefault = $this->c->make(CovLaneBNeedsUnion::class);
        $this->assertNull($withoutDefault->v);
    }

    public function testResolveNonInstantiableThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not instantiable');
        $this->c->make(\Countable::class);
    }

    public function testResolveCircularDependencyThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Circular dependency detected');
        $this->c->make(CovLaneBCircularA::class);
    }

    public function testResolveMaxDepthThrows(): void
    {
        // Build a 65-class chain CovLaneBChain0 -> ... -> CovLaneBChain64
        // so resolution exceeds MAX_RESOLVE_DEPTH (64) without any cycle.
        $code = '';
        for ($i = 64; $i >= 0; $i--) {
            $next = $i === 64
                ? ''
                : 'public function __construct(public \\Siro\\Core\\Tests\\CoverageCore\\CovLaneBChain'
                . ($i + 1) . ' $next) {}';
            $code .= 'final class CovLaneBChain' . $i . ' { ' . $next . ' } ';
        }
        eval('namespace Siro\\Core\\Tests\\CoverageCore; ' . $code);
        $this->expectException(\RuntimeException::class);
        // NOTE: the framework message literally contains the uninterpolated
        // '{self::MAX_RESOLVE_DEPTH}' placeholder (class constants are not
        // interpolated inside double-quoted strings) — asserted as-is.
        $this->expectExceptionMessage('Maximum resolution depth ({self::MAX_RESOLVE_DEPTH}) exceeded');
        $this->c->make('Siro\\Core\\Tests\\CoverageCore\\CovLaneBChain0');
    }

    // ── #[Inject] via bindValue ────────────────────────────────────

    public function testInjectMixedReturnsValueAsIs(): void
    {
        $this->c->bindValue('k', ['a' => 1]);
        /** @var CovLaneBInjectMixed $made */
        $made = $this->c->make(CovLaneBInjectMixed::class);
        $this->assertSame(['a' => 1], $made->v);
    }

    public function testInjectScalarTypes(): void
    {
        $this->c->bindValue('k', 'hello');
        /** @var CovLaneBInjectString $made */
        $made = $this->c->make(CovLaneBInjectString::class);
        $this->assertSame('hello', $made->v);

        $this->c->bindValue('k', 7);
        /** @var CovLaneBInjectInt $made */
        $made = $this->c->make(CovLaneBInjectInt::class);
        $this->assertSame(7, $made->v);

        $this->c->bindValue('k', 3);
        /** @var CovLaneBInjectFloat $made */
        $made = $this->c->make(CovLaneBInjectFloat::class);
        $this->assertSame(3.0, $made->v);

        $this->c->bindValue('k', true);
        /** @var CovLaneBInjectBool $made */
        $made = $this->c->make(CovLaneBInjectBool::class);
        $this->assertTrue($made->v);

        $this->c->bindValue('k', [1, 2]);
        /** @var CovLaneBInjectArray $made */
        $made = $this->c->make(CovLaneBInjectArray::class);
        $this->assertSame([1, 2], $made->v);
    }

    public function testInjectObjectType(): void
    {
        $obj = new \stdClass();
        $this->c->bindValue('k', $obj);
        /** @var CovLaneBInjectObject $made */
        $made = $this->c->make(CovLaneBInjectObject::class);
        $this->assertSame($obj, $made->v);
    }

    public function testInjectObjectInstanceofType(): void
    {
        $dep = new CovLaneBDep();
        $this->c->bindValue('k', $dep);
        /** @var CovLaneBInjectDep $made */
        $made = $this->c->make(CovLaneBInjectDep::class);
        $this->assertSame($dep, $made->v);
    }

    public function testInjectNullValuePaths(): void
    {
        $this->c->bindValue('k', null);
        /** @var CovLaneBInjectNullableString $made */
        $made = $this->c->make(CovLaneBInjectNullableString::class);
        $this->assertNull($made->v);
        /** @var CovLaneBInjectDefaultString $made */
        $made = $this->c->make(CovLaneBInjectDefaultString::class);
        $this->assertSame('dflt', $made->v);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('null given for non-nullable parameter');
        $this->c->make(CovLaneBInjectRequiredString::class);
    }

    public function testInjectIncompatibleValuePaths(): void
    {
        $this->c->bindValue('k', 'abc');
        /** @var CovLaneBInjectNullableIntDefault $made */
        $made = $this->c->make(CovLaneBInjectNullableIntDefault::class);
        $this->assertSame(5, $made->v);
        /** @var CovLaneBInjectNullableInt $made */
        $made = $this->c->make(CovLaneBInjectNullableInt::class);
        $this->assertNull($made->v);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('expected int, got string');
        $this->c->make(CovLaneBInjectInt::class);
    }

    // ── #[Inject] via contextual / global bindings ─────────────────

    public function testInjectViaContextualClosure(): void
    {
        $dep = new CovLaneBDep();
        $this->c->when(CovLaneBInjectDep::class, ['k' => static fn () => $dep]);
        /** @var CovLaneBInjectDep $made */
        $made = $this->c->make(CovLaneBInjectDep::class);
        $this->assertSame($dep, $made->v);
    }

    public function testInjectViaStringBinding(): void
    {
        $this->c->bind('k', CovLaneBDep::class);
        /** @var CovLaneBInjectDep $made */
        $made = $this->c->make(CovLaneBInjectDep::class);
        $this->assertInstanceOf(CovLaneBDep::class, $made->v);
    }

    // ── #[Inject] via Env ──────────────────────────────────────────

    public function testInjectEnvStringCoercion(): void
    {
        // Dotted keys map to UPPER_SNAKE env names: covb.int -> COVB_INT.
        $_ENV['COVB_INT'] = '42';
        putenv('COVB_INT=42');
        /** @var CovLaneBInjectDottedInt $made */
        $made = $this->c->make(CovLaneBInjectDottedInt::class);
        $this->assertSame(42, $made->v);

        $_ENV['COVB_FLOAT'] = '1.5';
        putenv('COVB_FLOAT=1.5');
        /** @var CovLaneBInjectDottedFloat $made */
        $made = $this->c->make(CovLaneBInjectDottedFloat::class);
        $this->assertSame(1.5, $made->v);

        $_ENV['COVB_BOOL'] = 'yes';
        putenv('COVB_BOOL=yes');
        /** @var CovLaneBInjectDottedBool $made */
        $made = $this->c->make(CovLaneBInjectDottedBool::class);
        $this->assertTrue($made->v);
    }

    public function testInjectEnvBoolUncoercibleThrows(): void
    {
        $_ENV['COVB_BOOL_BAD'] = 'maybe';
        putenv('COVB_BOOL_BAD=maybe');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('expected bool, got string');
        $this->c->make(CovLaneBInjectDottedBoolBad::class);
    }

    public function testInjectEnvFallsBackToRawKey(): void
    {
        $_ENV['covb.raw'] = 'rawval';
        putenv('covb.raw=rawval');
        /** @var CovLaneBInjectRawKey $made */
        $made = $this->c->make(CovLaneBInjectRawKey::class);
        $this->assertSame('rawval', $made->v);
    }

    public function testInjectMissingKeyFallsBackToDefault(): void
    {
        /** @var CovLaneBInjectMissingWithDefault $made */
        $made = $this->c->make(CovLaneBInjectMissingWithDefault::class);
        $this->assertSame('fallback', $made->v);
    }

    public function testInjectMissingKeyWithoutDefaultIsNull(): void
    {
        /** @var CovLaneBInjectMissingBuiltin $made */
        $made = $this->c->make(CovLaneBInjectMissingBuiltin::class);
        $this->assertNull($made->v);
    }
}
