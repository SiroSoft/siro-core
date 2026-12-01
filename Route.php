<?php

declare(strict_types=1);

namespace Siro\Core;

/**
 * Fluent route configurator AND static facade for route registration.
 *
 * As a facade, provides Laravel-style static methods:
 *   Route::get('/path', $handler)
 *   Route::post('/path', $handler)
 *   etc.
 *
 * As a configurator, allows chaining:
 *   Route::get('/path', $handler)->middleware([...])->cache(60)
 *
 * Limitation (post-v1.6.1 H8): a configurator returned by a pre-boot
 * Route::get()/post()/… call holds the throwaway router (readonly), so
 * ->middleware()/->where()/->cache() chained onto it AFTER boot apply to
 * the cleared throwaway and are lost — only ->name() still works (it
 * writes the static registry). Chain attributes immediately when
 * registering; do not hold a configurator across App::boot().
 *
 * @package Siro\Core
 */
final class Route
{
    /** @var Router|null */
    private static ?Router $routerInstance = null;

    /**
     * Whether $routerInstance was auto-created by the facade (registerRoute/
     * resource/registerAttributes) rather than set explicitly via setRouter().
     * Only an auto-created ("throwaway") router's routes migrate on the next
     * setRouter() call (post-v1.6.1 H8): an explicitly-set router is owned
     * by whoever set it, and re-binding must never silently move its routes
     * — test setUps/tearDowns rely on setRouter() being a plain rebind.
     */
    private static bool $routerInstanceIsThrowaway = false;

    /** @var array<string, array{method:string, path:string}> */
    private static array $namedRoutes = [];

    public function __construct(
        private readonly Router $router,
        private readonly string $method,
        private readonly string $path
    ) {
    }

    /**
     * Set the router instance for the facade.
     *
     * If the previous router was auto-created by the facade (a "throwaway"
     * router from a pre-boot Route::get()/resource()/registerAttributes()
     * call), its routes MOVE to the new router (move, not copy): a route
     * registered before App::boot() lands on the App's real router instead
     * of being silently dropped (post-v1.6.1 H8). Re-binding the same
     * instance is a no-op, and a route already present on the new router
     * (same method + path) wins over the migrated one, so repeated binds
     * can never duplicate a route. A previous router set explicitly via
     * setRouter() is never migrated — it is owned by whoever set it.
     */
    public static function setRouter(Router $router): void
    {
        $previous = self::$routerInstance;
        if ($previous === $router) {
            return;
        }
        if ($previous !== null && self::$routerInstanceIsThrowaway) {
            $router->importRoutes($previous->exportRoutes(), $previous->exportWhereConstraints());
            $previous->clearRoutes();
        }
        self::$routerInstance = $router;
        self::$routerInstanceIsThrowaway = false;
    }

    /**
     * Get the current router instance
     */
    public static function getRouter(): ?Router
    {
        return self::$routerInstance;
    }

    /**
     * Unbind the facade router (test isolation). The next facade call
     * auto-creates a fresh throwaway router, as in a fresh process.
     */
    public static function resetRouter(): void
    {
        self::$routerInstance = null;
        self::$routerInstanceIsThrowaway = false;
    }

    /**
     * Register a GET route (facade method)
     *
     * @param callable|array{0:class-string,1:string}|string $handler
     * @return self
     */
    public static function get(string $path, callable|array|string $handler): self
    {
        return self::registerRoute('GET', $path, $handler);
    }

    /**
     * Register a POST route (facade method)
     *
     * @param callable|array{0:class-string,1:string}|string $handler
     * @return self
     */
    public static function post(string $path, callable|array|string $handler): self
    {
        return self::registerRoute('POST', $path, $handler);
    }

    /**
     * Register a PUT route (facade method)
     *
     * @param callable|array{0:class-string,1:string}|string $handler
     * @return self
     */
    public static function put(string $path, callable|array|string $handler): self
    {
        return self::registerRoute('PUT', $path, $handler);
    }

    /**
     * Register a DELETE route (facade method)
     *
     * @param callable|array{0:class-string,1:string}|string $handler
     * @return self
     */
    public static function delete(string $path, callable|array|string $handler): self
    {
        return self::registerRoute('DELETE', $path, $handler);
    }

    /**
     * Register a PATCH route (facade method)
     *
     * @param callable|array{0:class-string,1:string}|string $handler
     * @return self
     */
    public static function patch(string $path, callable|array|string $handler): self
    {
        return self::registerRoute('PATCH', $path, $handler);
    }

    /**
     * Clear all registered routes on the router instance (useful for testing).
     */
    public static function clearRoutes(): void
    {
        if (self::$routerInstance !== null) {
            self::$routerInstance->clearRoutes();
        }
    }

    /**
     * Clear the named-route registry. Required for test isolation when
     * tests register named routes.
     */
    public static function resetNamedRoutes(): void
    {
        self::$namedRoutes = [];
    }

    /**
     * @param array<int, callable|string>|callable|string $middleware
     */
    public function middleware(array|callable|string $middleware): self
    {
        if (!is_array($middleware)) {
            $middleware = [$middleware];
        }

        /** @var array<int, callable|string> $middleware */
        $this->router->setRouteMiddleware($this->method, $this->path, $middleware);
        return $this;
    }

    public function cache(int $ttl = 60): self
    {
        $this->router->setRouteCacheTTL($this->method, $this->path, $ttl);
        return $this;
    }

    /**
     * Add regex constraint to route parameter.
     *
     * Usage: Route::get('/users/{id}', ...)->where('id', '[0-9]+')
     *
     * @param array<string, string>|string $name
     */
    public function where(array|string $name, ?string $pattern = null): self
    {
        if (is_array($name)) {
            $this->router->setRouteWhereConstraints($this->method, $this->path, $name);
        } elseif ($pattern !== null) {
            $this->router->setRouteWhereConstraints($this->method, $this->path, [$name => $pattern]);
        }
        return $this;
    }

    public function name(string $name): self
    {
        if ($name !== '') {
            self::$namedRoutes[$name] = [
                'method' => $this->method,
                'path' => $this->path,
            ];
        }
        return $this;
    }

    /**
     * @param array<string, string> $params
     */
    public static function url(string $name, array $params = []): ?string
    {
        $route = self::$namedRoutes[$name] ?? null;
        if ($route === null) {
            return null;
        }
        $path = $route['path'];
        foreach ($params as $key => $value) {
            $path = str_replace('{' . $key . '}', (string) $value, $path);
        }
        return $path;
    }

    /**
     * Add rate limiting to route
     *
     * @param int $maxAttempts Maximum number of attempts
     * @param int $decayMinutes Decay period in minutes
     */
    public function throttle(int $maxAttempts = 60, int $decayMinutes = 1): self
    {
        $this->router->setRouteMiddleware($this->method, $this
            ->path, ['throttle:' . $maxAttempts . ',' . $decayMinutes]);
        return $this;
    }

    /**
     * Register a route with the static router instance
     *
     * @param callable|array{0:class-string,1:string}|string $handler
     * @return self
     */
    private static function registerRoute(string $method, string $path, callable|array|string $handler): self
    {
        $router = self::$routerInstance;

        if ($router === null) {
            // Auto-create a router if none is set
            $router = new Router();
            self::$routerInstance = $router;
            self::$routerInstanceIsThrowaway = true;
        }

        $lowerMethod = strtolower($method);
        /** @var Route $route */
        $route = $router->{$lowerMethod}($path, $handler);

        return $route;
    }

    /**
     * Register RESTful routes for a controller (facade).
     *
     * @param array<int, callable|string> $middleware
     * @param array<int, string> $only Register only these actions (empty = all).
     * @param array<int, string> $except Skip these actions.
     * @return array<string, self> Registered routes keyed by action name.
     */
    public static function resource(
        string $name,
        string $controller,
        array $middleware = [],
        int $cacheTtl = 0,
        array $only = [],
        array $except = []
    ): array {
        $router = self::$routerInstance;
        if ($router === null) {
            $router = new Router();
            self::$routerInstance = $router;
            self::$routerInstanceIsThrowaway = true;
        }
        return $router->resource($name, $controller, $middleware, $cacheTtl, $only, $except);
    }

    /**
     * Auto-register routes from PHP 8 attributes on controllers.
     * Scans all files in the given directory and registers #[Route] attributes.
     *
     * Usage in routes/api.php:
     *   Route::registerAttributes(__DIR__ . '/../app/Controllers');
     *
     * @param string $controllerDir Directory containing controller files
     * @param array<int, string> $globalMiddleware Middleware applied to all attribute routes
     * @param string $prefix URL prefix for all routes
     */
    public static function registerAttributes(
        string $controllerDir,
        array $globalMiddleware = [],
        string $prefix = ''
    ): void {
        $router = self::$routerInstance;
        if ($router === null) {
            // Auto-create a router if none is set, like registerRoute() and
            // resource(): pre-boot attribute routes then migrate to the
            // App router at boot() instead of being silently dropped (H8).
            $router = new Router();
            self::$routerInstance = $router;
            self::$routerInstanceIsThrowaway = true;
        }

        if (!is_dir($controllerDir)) {
            return;
        }

        $files = glob(rtrim($controllerDir, '/') . '/*Controller.php');
        if ($files === false) {
            return;
        }

        foreach ($files as $file) {
            $className = self::pathToClassName($file);
            if ($className === null) {
                continue;
            }

            $refClass = new \ReflectionClass($className);
            $classAttrs = self::controllerAttributes($refClass);

            foreach ($refClass->getMethods() as $refMethod) {
                $attributes = $refMethod->getAttributes(RouteAttribute::class);
                foreach ($attributes as $attr) {
                    /** @var RouteAttribute $route */
                    $route = $attr->newInstance();

                    $fullPath = $prefix . $route->path;
                    $handler = [$className, $refMethod->getName()];
                    $methodAttrs = self::controllerAttributes($refMethod);

                    foreach ($route->methods as $method) {
                        $lowerMethod = strtolower($method);
                        /** @var Route $routeObj */
                        $routeObj = $router->{$lowerMethod}($fullPath, $handler);
                        if ($route->middleware !== []) {
                            $routeObj->middleware([...$globalMiddleware, ...$route->middleware]);
                        }
                        $extraMiddleware = [
                            ...$classAttrs['middleware'],
                            ...$methodAttrs['middleware'],
                            ...$classAttrs['authorize'],
                            ...$methodAttrs['authorize'],
                        ];
                        $throttle = $methodAttrs['throttle'] ?? $classAttrs['throttle'] ?? null;
                        if ($throttle !== null) {
                            $extraMiddleware[] = $throttle;
                        }
                        if ($extraMiddleware !== []) {
                            $routeObj->middleware($extraMiddleware);
                        }
                        $cacheTtl = $methodAttrs['cache'] ?? $classAttrs['cache'] ?? $route->cacheTtl;
                        if ($cacheTtl > 0) {
                            $routeObj->cache($cacheTtl);
                        }
                    }
                }
            }
        }
    }

    /**
     * Collect Siro controller attributes from a class or method reflection.
     *
     * @param \ReflectionClass<object>|\ReflectionMethod $ref
     * @return array{middleware: array<int, callable|string>, authorize: array<int, string>, throttle: string|null,
     * cache: int|null}
     */
    private static function controllerAttributes(\ReflectionClass|\ReflectionMethod $ref): array
    {
        $collected = ['middleware' => [], 'authorize' => [], 'throttle' => null, 'cache' => null];

        foreach ($ref->getAttributes(Attributes\Middleware::class) as $attr) {
            /** @var Attributes\Middleware $instance */
            $instance = $attr->newInstance();
            foreach ($instance->middleware as $entry) {
                $collected['middleware'][] = $entry;
            }
        }

        foreach ($ref->getAttributes(Attributes\Authorize::class) as $attr) {
            /** @var Attributes\Authorize $instance */
            $instance = $attr->newInstance();
            $collected['authorize'][] = Middleware\AuthorizeMiddleware::class . ':' . $instance->ability;
        }

        $throttles = $ref->getAttributes(Attributes\Throttle::class);
        if ($throttles !== []) {
            /** @var Attributes\Throttle $instance */
            $instance = $throttles[0]->newInstance();
            $collected['throttle'] = Middleware\ThrottleMiddleware::class . ':' . $instance->max . ',' . $instance
                ->minutes;
        }

        $caches = $ref->getAttributes(Attributes\CacheResponse::class);
        if ($caches !== []) {
            /** @var Attributes\CacheResponse $instance */
            $instance = $caches[0]->newInstance();
            $collected['cache'] = max(0, $instance->ttl);
        }

        return $collected;
    }

    /** @return class-string|null */
    private static function pathToClassName(string $file): ?string
    {
        // Extract namespace from file content
        $content = (string) file_get_contents($file);
        $namespace = '';

        if (preg_match('/^namespace\s+([^;]+);/m', $content, $m)) {
            $namespace = $m[1];
        }

        $basename = basename($file, '.php');
        if ($basename === '') {
            return null;
        }

        $fqcn = $namespace !== '' ? $namespace . '\\' . $basename : $basename;

        if (!class_exists($fqcn)) {
            return null;
        }

        return $fqcn;
    }
}
