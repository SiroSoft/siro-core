<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\App;
use Siro\Core\Config;
use Siro\Core\Env;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\Route;
use Siro\Core\Router;

/**
 * Post-v1.6.1 H8: pre-boot route orphaning.
 *
 * A route registered BEFORE App::boot() was silently dropped: the facade
 * auto-created a throwaway Router, and boot()/loadRoutes() then called
 * Route::setRouter($appRouter), discarding the throwaway router — and every
 * route on it — without warning. Same hole for Route::resource() and
 * Route::registerAttributes().
 *
 * The fix migrates routes in Route::setRouter(): routes registered on the
 * previous router MOVE to the new router (move, not copy), so repeated
 * setRouter() calls cannot duplicate them. Every test below FAILS on base
 * commit af26606f and PASSES after the fix — except
 * testStandaloneFacadeWithoutAppStillWorks, which guards the intentional
 * throwaway fallback (standalone snippets must keep working) and passes
 * before and after.
 */
final class Post161H8Test extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        Env::reset();
        Config::reset();

        $this->tempDir = sys_get_temp_dir() . '/siro_post161_h8_' . bin2hex(random_bytes(4));
        foreach (['storage/framework', 'storage/logs/traces', 'routes', 'config'] as $dir) {
            @mkdir($this->tempDir . '/' . $dir, 0777, true);
        }

        file_put_contents(
            $this->tempDir . '/.env',
            'APP_NAME="SiroH8Test"' . "\n"
            . 'APP_ENV=testing' . "\n"
            . 'APP_DEBUG=true' . "\n"
            . 'APP_KEY=testing_app_key_for_hmac_32chars!!' . "\n"
            . 'JWT_SECRET=' . str_repeat('k', 40) . "\n"
            . 'DB_CONNECTION=sqlite' . "\n"
            . 'DB_DATABASE=:memory:' . "\n"
        );
        file_put_contents(
            $this->tempDir . '/config/database.php',
            '<?php return ["driver" => "sqlite", "database" => ":memory:"];'
        );
        file_put_contents(
            $this->tempDir . '/config/app.php',
            '<?php return ["name" => "SiroH8Test", "env" => "testing"];'
        );

        // Leave the facade unbound, as in a fresh process: clearRoutes()
        // wipes any routes left on the current router, then resetRouter()
        // drops the binding so the next facade call auto-creates a fresh
        // throwaway router. (setRouter(new Router()) would NOT do: the new
        // router is explicitly set, so pre-boot routes on it would not
        // migrate at boot — exactly what these tests exercise.)
        Route::clearRoutes();
        Route::resetRouter();
        Route::resetNamedRoutes();
    }

    protected function tearDown(): void
    {
        // Same reset as setUp: wipe routes, then unbind the facade.
        Route::clearRoutes();
        Route::resetRouter();
        Route::resetNamedRoutes();
        $this->rrmdir($this->tempDir);
        Env::reset();
        Config::reset();
    }

    private function rrmdir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff((array) scandir($dir), ['.', '..']) as $item) {
            $path = $dir . '/' . $item;
            is_dir($path) ? $this->rrmdir($path) : unlink($path);
        }
        rmdir($dir);
    }

    /**
     * Core case: a route registered before boot() must dispatch 200 on the
     * App router after boot. On base it 404s (orphaned on the throwaway).
     */
    public function testPreBootRouteDispatchesAfterBoot(): void
    {
        Route::get('/pre-boot', fn () => Response::json(['pre' => true]));

        $app = new App($this->tempDir);
        $app->boot();

        $this->assertSame($app->router, Route::getRouter());
        $this->assertCount(1, $app->router->getRoutes(), 'pre-boot route must land on the App router');

        $response = $app->router->dispatch(new Request('GET', '/pre-boot'));
        $this->assertSame(200, $response->statusCode());
        $this->assertSame(['pre' => true], $response->payload());
    }

    /**
     * Pre-boot Route::resource() routes must survive boot.
     */
    public function testPreBootResourceRouteSurvivesBoot(): void
    {
        Route::resource('widgets', Post161H8WidgetController::class, [], 0, ['index', 'show']);

        $app = new App($this->tempDir);
        $app->boot();

        $this->assertCount(2, $app->router->getRoutes(), 'resource routes must land on the App router');

        $index = $app->router->dispatch(new Request('GET', '/widgets'));
        $this->assertSame(200, $index->statusCode());
        $this->assertSame(['widgets' => []], $index->payload());

        $show = $app->router->dispatch(new Request('GET', '/widgets/7'));
        $this->assertSame(200, $show->statusCode());
        $this->assertSame(['widget' => true], $show->payload());
    }

    /**
     * Double setRouter() with different routers must not duplicate routes:
     * the pre-boot route moves from the throwaway onto the first router at
     * the first bind, and the second bind leaves it there (an explicitly
     * set router is never migrated) — exactly one copy exists in total.
     */
    public function testDoubleSetRouterDoesNotDuplicateRoutes(): void
    {
        Route::get('/moved', fn () => Response::json(['ok' => true]));

        $first = new Router();
        Route::setRouter($first);
        $this->assertCount(1, $first->getRoutes(), 'route must move to the first router');

        $second = new Router();
        Route::setRouter($second);

        $this->assertCount(1, $first->getRoutes(), 'explicitly-set router keeps its routes on re-bind');
        $this->assertCount(0, $second->getRoutes(), 'second router must not gain a copy');
        $this->assertSame(
            1,
            count($first->getRoutes()) + count($second->getRoutes()),
            'route must exist exactly once in total'
        );

        $this->assertSame(200, $first->dispatch(new Request('GET', '/moved'))->statusCode());
        $this->assertSame(404, $second->dispatch(new Request('GET', '/moved'))->statusCode());
    }

    /**
     * Standalone facade use with no App at all must keep working exactly as
     * before (the throwaway fallback is intentional). Passes before and
     * after the fix.
     */
    public function testStandaloneFacadeWithoutAppStillWorks(): void
    {
        Route::get('/solo', fn () => Response::json(['solo' => true]));

        $router = Route::getRouter();
        $this->assertNotNull($router, 'facade router must exist without any App');

        $response = $router->dispatch(new Request('GET', '/solo'));
        $this->assertSame(200, $response->statusCode());
        $this->assertSame(['solo' => true], $response->payload());
    }

    /**
     * Pre-boot chaining (->where / ->name) must survive boot too, including
     * the where() constraint (stored separately from the route table).
     */
    public function testPreBootChainedRouteWithWhereConstraintSurvivesBoot(): void
    {
        Route::get('/users/{id}', fn () => Response::json(['user' => true]))
            ->where('id', '/^[0-9]+$/')
            ->name('pre.user');

        $app = new App($this->tempDir);
        $app->boot();

        $this->assertSame('/users/42', Route::url('pre.user', ['id' => '42']));

        $ok = $app->router->dispatch(new Request('GET', '/users/42'));
        $this->assertSame(200, $ok->statusCode());

        $nope = $app->router->dispatch(new Request('GET', '/users/abc'));
        $this->assertSame(404, $nope->statusCode(), 'migrated where() constraint must still reject non-digits');
    }

    /**
     * Pre-boot Route::registerAttributes() routes must survive boot. On base
     * registerAttributes() silently did nothing with no router set; it now
     * auto-creates the throwaway router like registerRoute()/resource().
     */
    public function testPreBootAttributeRoutesSurviveBoot(): void
    {
        $controllerDir = $this->tempDir . '/controllers';
        @mkdir($controllerDir, 0777, true);
        file_put_contents($controllerDir . '/H8AttrController.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Controllers;

use Siro\Core\RouteAttribute;

class H8AttrController
{
    #[RouteAttribute('/h8-attr', method: ['GET'])]
    public function index(): array
    {
        return ['attr' => true];
    }
}
PHP
        );
        spl_autoload_register(static function (string $class) use ($controllerDir): void {
            if (str_starts_with($class, 'App\\Controllers\\')) {
                $file = $controllerDir . '/' . substr($class, strlen('App\\Controllers\\')) . '.php';
                if (is_file($file)) {
                    require $file;
                }
            }
        });

        Route::registerAttributes($controllerDir);

        $app = new App($this->tempDir);
        $app->boot();

        $this->assertCount(1, $app->router->getRoutes(), 'attribute route must land on the App router');

        $response = $app->router->dispatch(new Request('GET', '/h8-attr'));
        $this->assertSame(200, $response->statusCode());
        $this->assertSame(['attr' => true], $response->payload());
    }

    /**
     * No regression of the original H8 fix: a facade route registered AFTER
     * boot must keep working.
     */
    public function testPostBootFacadeRouteStillWorks(): void
    {
        $app = new App($this->tempDir);
        $app->boot();

        Route::get('/after-boot', fn () => Response::json(['ok' => true]));

        $response = $app->router->dispatch(new Request('GET', '/after-boot'));
        $this->assertSame(200, $response->statusCode());
    }
}
