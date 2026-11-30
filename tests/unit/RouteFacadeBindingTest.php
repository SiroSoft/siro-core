<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\App;
use Siro\Core\Config;
use Siro\Core\Console;
use Siro\Core\Env;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\Route;
use Siro\Core\Router;

/**
 * H8: the Route facade silently dropped routes.
 *
 * Route::get()/post() registered on an auto-created throwaway Router because
 * no production code ever called Route::setRouter() — only tests did. A route
 * file using only the documented facade therefore left App::$router empty:
 * dispatch 404'd and route:list showed nothing.
 *
 * The fix binds the facade to the App's real router in App::boot() and in
 * App::loadRoutes() (the single place route files are loaded). Every test
 * below FAILS on the base commit and PASSES after the fix.
 */
final class RouteFacadeBindingTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        Env::reset();
        Config::reset();

        $this->tempDir = sys_get_temp_dir() . '/siro_h8_' . bin2hex(random_bytes(4));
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
    }

    protected function tearDown(): void
    {
        // Leave the static facade pointing at a fresh empty router so no
        // routes leak into other tests.
        Route::setRouter(new Router());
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

    private function writeFacadeOnlyRoutesFile(): void
    {
        // Audit reproduction: a route file using ONLY the documented facade —
        // no $router / $app variable anywhere.
        file_put_contents(
            $this->tempDir . '/routes/api.php',
            "<?php\n"
            . "use Siro\\Core\\Route;\n"
            . "use Siro\\Core\\Response;\n\n"
            . "Route::get('/facade-only', function () {\n"
            . "    return Response::json(['facade' => true]);\n"
            . "});\n"
            . "Route::post('/facade-post', function () {\n"
            . "    return Response::json(['created' => true]);\n"
            . "});\n"
        );
    }

    /**
     * Audit reproduction: boot + load a facade-only route file, then dispatch.
     * Before the fix the App router has 0 routes and this 404s.
     */
    public function testFacadeOnlyRouteFileDispatches(): void
    {
        $this->writeFacadeOnlyRoutesFile();

        $app = new App($this->tempDir);
        $app->boot();
        $app->loadRoutes($this->tempDir . '/routes/api.php');

        $routes = $app->router->getRoutes();
        $this->assertCount(2, $routes, 'facade routes must land on the App router');

        $response = $app->router->dispatch(new Request('GET', '/facade-only'));
        $this->assertSame(200, $response->statusCode());
        $this->assertSame(['facade' => true], $response->payload());

        $post = $app->router->dispatch(new Request('POST', '/facade-post'));
        $this->assertSame(200, $post->statusCode());
    }

    /**
     * Same reproduction via route:list: the facade-only route must be listed.
     */
    public function testFacadeOnlyRouteAppearsInRouteList(): void
    {
        $this->writeFacadeOnlyRoutesFile();

        $console = new Console($this->tempDir);
        ob_start();
        $exit = $console->run(['siro', 'route:list']);
        $output = (string) ob_get_clean();

        $this->assertSame(0, $exit);
        $this->assertStringContainsString('/facade-only', $output);
        $this->assertStringContainsString('/facade-post', $output);
        $this->assertStringNotContainsString('No routes defined.', $output);
    }

    /**
     * After boot, the facade must delegate to the App's real router instance.
     */
    public function testBootBindsFacadeToAppRouter(): void
    {
        $app = new App($this->tempDir);
        $app->boot();

        $this->assertSame($app->router, Route::getRouter());

        Route::get('/after-boot', fn () => Response::json(['ok' => true]));
        $response = $app->router->dispatch(new Request('GET', '/after-boot'));
        $this->assertSame(200, $response->statusCode());
    }

    /**
     * loadRoutes() alone (no boot) must bind the facade too: it is the single
     * place route files are loaded, and callers must not depend on boot order.
     */
    public function testLoadRoutesBindsFacadeWithoutBoot(): void
    {
        $this->writeFacadeOnlyRoutesFile();

        $app = new App($this->tempDir);
        $app->loadRoutes($this->tempDir . '/routes/api.php');

        $this->assertSame($app->router, Route::getRouter());
        $response = $app->router->dispatch(new Request('GET', '/facade-only'));
        $this->assertSame(200, $response->statusCode());
    }

    /**
     * Facade chaining (->middleware / ->name) must also land on the App router.
     */
    public function testFacadeChainingLandsOnAppRouter(): void
    {
        $app = new App($this->tempDir);
        $app->boot();

        Route::get('/named', fn () => Response::json(['ok' => true]))
            ->middleware(['json'])
            ->name('facade.named');

        $routes = $app->router->getRoutes();
        $this->assertCount(1, $routes);
        $this->assertSame('/named', $routes[0]['path']);
        $this->assertSame('/named', Route::url('facade.named'));

        $response = $app->router->dispatch(new Request('GET', '/named'));
        $this->assertSame(200, $response->statusCode());
    }
}
