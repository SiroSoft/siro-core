<?php

declare(strict_types=1);

namespace Siro\Core;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Siro\Core\DB\ApiQueryFilter;
use Siro\Core\Middleware\JsonMiddleware;
use Siro\Core\Middleware\MiddlewareInterface;

final class Router
{
    private RouteMatcher $matcher;
    private string $groupPrefix = '';
    /** @var array<int, callable|string> */
    private array $groupMiddleware = [];
    private bool $routesLoadedFromCache = false;
    private bool $matcherDirty = false;

    public function __construct()
    {
        $this->matcher = new RouteMatcher([], [], []);
    }

    /**
     * @param callable|array{0:class-string,1:string}|string $handler
     * @param array<int, callable|string> $middleware
     */
    public function get(string $path, callable|array|string $handler, array $middleware = []): Route
    {
        return $this->add(Method::GET->value, $path, $handler, $middleware);
    }

    /**
     * @param callable|array{0:class-string,1:string}|string $handler
     * @param array<int, callable|string> $middleware
     */
    public function post(string $path, callable|array|string $handler, array $middleware = []): Route
    {
        return $this->add(Method::POST->value, $path, $handler, $middleware);
    }

    /**
     * @param callable|array{0:class-string,1:string}|string $handler
     * @param array<int, callable|string> $middleware
     */
    public function put(string $path, callable|array|string $handler, array $middleware = []): Route
    {
        return $this->add(Method::PUT->value, $path, $handler, $middleware);
    }

    /**
     * @param callable|array{0:class-string,1:string}|string $handler
     * @param array<int, callable|string> $middleware
     */
    public function delete(string $path, callable|array|string $handler, array $middleware = []): Route
    {
        return $this->add(Method::DELETE->value, $path, $handler, $middleware);
    }

    /**
     * @param callable|array{0:class-string,1:string}|string $handler
     * @param array<int, callable|string> $middleware
     */
    public function patch(string $path, callable|array|string $handler, array $middleware = []): Route
    {
        return $this->add(Method::PATCH->value, $path, $handler, $middleware);
    }

    /**
     * @param callable|array{0:class-string,1:string}|string $handler
     * @param array<int, callable|string> $middleware
     */
    public function options(string $path, callable|array|string $handler, array $middleware = []): Route
    {
        return $this->add(Method::OPTIONS->value, $path, $handler, $middleware);
    }

    public function version(int $version, callable $callback): void
    {
        $prefix = "/api/v{$version}";
        $this->group($prefix, [], $callback);
    }

    /**
     * @param callable|array<int, callable|string> $arg2
     * @param callable|array<int, callable|string>|null $arg3
     */
    public function group(string $prefix, callable|array $arg2, callable|array|null $arg3 = null): void
    {
        $callback = null;
        /** @var array<int, callable|string> $middleware */
        $middleware = [];

        if (is_callable($arg2)) {
            $callback = $arg2;
            $middleware = is_array($arg3) ? $arg3 : [];
        } else {
            $middleware = $arg2;
            $callback = is_callable($arg3) ? $arg3 : null;
        }

        if ($callback === null) {
            throw new RuntimeException('Group callback is required.');
        }

        $previousPrefix = $this->groupPrefix;
        $previousMiddleware = $this->groupMiddleware;

        $this->groupPrefix = RouteMatcher::normalizePath($previousPrefix . '/' . trim($prefix, '/'));
        /** @var array<int, callable|string> $middleware */
        $this->groupMiddleware = [...$previousMiddleware, ...$middleware];

        $callback($this);

        $this->groupPrefix = $previousPrefix;
        $this->groupMiddleware = $previousMiddleware;
    }

    /** @var array<string, array<string, array{path:string,handler:callable|array{0:class-string,1:string}|string,middleware:array<int, callable|string>,cache_ttl:int}>> */
    private array $staticRoutes = [];
    /** @var array<string, array<int, array{path:string,segments:array<int,string>,handler:callable|array{0:class-string,1:string}|string,middleware:array<int, callable|string>,cache_ttl:int}>> */
    private array $dynamicRoutes = [];
    /** @var array<string, array<string, string>> */
    private array $whereConstraints = [];

    private function rebuildMatcher(): void
    {
        $this->matcher = new RouteMatcher($this->dynamicRoutes, $this->staticRoutes, $this->whereConstraints);
        $this->matcherDirty = false;
    }

    public function dispatch(Request $request): Response
    {
        $this->detectLocale($request);

        if ($this->matcherDirty) {
            $this->rebuildMatcher();
        }
        $method = $request->method();
        $path = $request->path();

        if ($method === 'OPTIONS') {
            return $this->handleOptionsRequest($path, $request);
        }

        $route = $this->matcher->match($method, $path);

        if ($route === null) {
            $errors = [];
            $debug = Env::bool('APP_DEBUG', false);
            if ($debug) {
                $suggestion = $this->findSimilarRoute($path);
                $errors['route'] = $suggestion !== null
                    ? ["Route not found: {$path}. Did you mean {$suggestion}?"]
                    : ["Route not found: {$path}"];
            }
            return Response::error('Route not found', 404, $errors);
        }

        if (isset($route['params'])) {
            $request->setParams($route['params']);
        }

        $cacheTtl = $route['cache_ttl'];
        $canUseCache = $method === 'GET' && $cacheTtl > 0;
        $cacheKey = '';
        if ($canUseCache) {
            $cacheKey = 'route:' . $request->cacheKey();
            $cached = Cache::get($cacheKey);

            if (is_array($cached) && isset($cached['payload'], $cached['status'], $cached['headers'])) {
                /** @var int $status */
                $status = $cached['status'];
                /** @var array<string, mixed> $payload */
                $payload = is_array($cached['payload']) ? $cached['payload'] : [];
                $response = Response::json(
                    $payload,
                    $status
                );
                if (is_array($cached['headers'])) {
                    /** @var array<string, string> $headers */
                    $headers = $cached['headers'];
                    foreach ($headers as $name => $value) {
                        $response->header($name, $value);
                    }
                }
                return $response;
            }
        }

        $response = $this->dispatchWithMiddleware($route['middleware'], $route['handler'], $request);

        if ($canUseCache) {
            Cache::set($cacheKey, [
                'payload' => $response->payload(),
                'status' => $response->statusCode(),
                'headers' => $response->headers(),
            ], $cacheTtl);
        }

        return $response;
    }

    /**
     * @return array<int, array{method:string,path:string,handler:string,middleware:string,cache_ttl:int}>
     */
    public function getRoutes(): array
    {
        if ($this->matcherDirty) {
            $this->rebuildMatcher();
        }
        return $this->matcher->getRoutes();
    }

    public function clearRoutes(): void
    {
        $this->staticRoutes = [];
        $this->dynamicRoutes = [];
        $this->whereConstraints = [];
        $this->groupPrefix = '';
        $this->groupMiddleware = [];
        $this->rebuildMatcher();
    }

    /**
     * @return array{static:array<string,array<string,array{path:string,handler:string,handler_raw:callable|array{0:class-string,1:string}|string,middleware:array<int,callable|string>,cache_ttl:int}>>,dynamic:array<string,array<int,array{path:string,segments:array<int,string>,handler:string,handler_raw:callable|array{0:class-string,1:string}|string,middleware:array<int,callable|string>,cache_ttl:int}>>}
     */
    public function exportRoutes(): array
    {
        if ($this->matcherDirty) {
            $this->rebuildMatcher();
        }
        return $this->matcher->export();
    }

    /**
     * Export the where() constraints, keyed by "METHOD:/path".
     *
     * @return array<string, array<string, string>>
     */
    public function exportWhereConstraints(): array
    {
        return $this->whereConstraints;
    }

    /**
     * Import routes previously produced by exportRoutes() into this router.
     *
     * Merge, not overwrite: a route already present on this router (same
     * method + path) is kept as-is, so importing the same export twice —
     * or migrating routes onto a router that already defines the path —
     * never duplicates a route. Where constraints merge the same way: an
     * existing constraint for a route wins over an imported one.
     *
     * Used by Route::setRouter() to MOVE pre-boot routes from the previous
     * router onto the new one (post-v1.6.1 H8).
     *
     * @param array{static:array<string, array<string, array{path:string, handler:string,
     *     handler_raw:callable|array{0:class-string, 1:string}|string,
     *     middleware:array<int, callable|string>, cache_ttl:int}>>,
     *     dynamic:array<string, array<int, array{path:string, segments:array<int, string>,
     *     handler:string, handler_raw:callable|array{0:class-string, 1:string}|string,
     *     middleware:array<int, callable|string>, cache_ttl:int}>>} $exported
     * @param array<string, array<string, string>> $whereConstraints
     */
    public function importRoutes(array $exported, array $whereConstraints = []): void
    {
        foreach ($exported['static'] as $method => $paths) {
            foreach ($paths as $path => $route) {
                if (isset($this->staticRoutes[$method][$path])) {
                    continue;
                }
                $this->staticRoutes[$method][$path] = [
                    'path' => $route['path'],
                    'handler' => $route['handler_raw'],
                    'middleware' => $route['middleware'],
                    'cache_ttl' => $route['cache_ttl'],
                ];
            }
        }

        foreach ($exported['dynamic'] as $method => $routeList) {
            foreach ($routeList as $route) {
                $exists = false;
                foreach ($this->dynamicRoutes[$method] ?? [] as $existing) {
                    if ($existing['path'] === $route['path']) {
                        $exists = true;
                        break;
                    }
                }
                if ($exists) {
                    continue;
                }
                $this->dynamicRoutes[$method][] = [
                    'path' => $route['path'],
                    'segments' => $route['segments'],
                    'handler' => $route['handler_raw'],
                    'middleware' => $route['middleware'],
                    'cache_ttl' => $route['cache_ttl'],
                ];
            }
        }

        foreach ($whereConstraints as $key => $constraints) {
            if (!isset($this->whereConstraints[$key])) {
                $this->whereConstraints[$key] = $constraints;
            }
        }

        $this->matcherDirty = true;
        $this->rebuildMatcher();
    }

    public function loadFromCache(string $cacheFile): bool
    {
        if (!is_file($cacheFile)) {
            return false;
        }

        $content = (string) file_get_contents($cacheFile);
        $prefix = '<?php exit; ?>';
        if (!str_starts_with($content, $prefix)) {
            return false;
        }
        $json = ltrim(substr($content, strlen($prefix)));
        /** @var mixed $data */
        $data = json_decode($json, true);
        if (!is_array($data)) {
            return false;
        }
        $staticData = is_array($data['static'] ?? null) ? $data['static'] : [];
        $dynamicData = is_array($data['dynamic'] ?? null) ? $data['dynamic'] : [];
        $storedHmac = is_string($data['hmac'] ?? null) ? $data['hmac'] : '';
        if ($storedHmac === '') {
            return false;
        }

        $secret = (string) Env::get('APP_KEY', '');
        $hmacCheck = hash_hmac('sha256', json_encode($staticData) . json_encode($dynamicData), $secret);
        if ($secret !== '' && !hash_equals($hmacCheck, $storedHmac)) {
            return false;
        }

        /** @var array{static:array<string,array<string,array{path:string,handler:callable|array{0:class-string,1:string}|string,middleware:array<int,callable|string>,cache_ttl:int}>>,dynamic:array<string,array<int,array{path:string,segments:array<int,string>,handler:callable|array{0:class-string,1:string}|string,middleware:array<int,callable|string>,cache_ttl:int}>>} $data */
        $this->staticRoutes = $data['static'];
        $this->dynamicRoutes = $data['dynamic'];
        $this->rebuildMatcher();
        $this->routesLoadedFromCache = true;
        return true;
    }

    public function saveToCache(string $cacheFile): bool
    {
        $dir = dirname($cacheFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        if ($this->matcherDirty) {
            $this->rebuildMatcher();
        }

        /** @var array<string, array<string, array<int, array<string, mixed>>>> $data */
        $data = $this->matcher->export();

        foreach (['static', 'dynamic'] as $type) {
            foreach ($data[$type] ?? [] as $method => &$routes) {
                if ($type === 'static') {
                    foreach ($routes as $path => $route) {
                        if ($route['handler'] === 'Closure') {
                            unset($routes[$path]);
                        }
                    }
                } else {
                    $routes = array_values(array_filter($routes, fn($r) => $r['handler'] !== 'Closure'));
                }
            }
        }

        $secret = (string) Env::get('APP_KEY', '');
        $staticData = $data['static'] ?? [];
        $dynamicData = $data['dynamic'] ?? [];
        $hmac = $secret !== '' ? hash_hmac(
            'sha256',
            json_encode($staticData) . json_encode($dynamicData),
            $secret
        ) : '';
        $data['hmac'] = $hmac;
        $content = '<?php exit; ?>' . PHP_EOL . json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return file_put_contents($cacheFile, $content) !== false;
    }

    public function isCached(): bool
    {
        return $this->routesLoadedFromCache;
    }

    /**
     * @param callable|array{0:class-string,1:string}|string $handler
     * @param array<int, callable|string> $middleware
     */
    private function add(string $method, string $path, callable|array|string $handler, array $middleware = []): Route
    {
        $method = strtoupper($method);
        $fullPath = RouteMatcher::normalizePath($this->groupPrefix . '/' . trim($path, '/'));
        /** @var array{path:string,handler:callable|array{0:class-string,1:string}|string,middleware:array<int,callable|string>,cache_ttl:int} $routeData */
        $routeData = [
            'path' => $fullPath,
            'handler' => $handler,
            'middleware' => [...$this->groupMiddleware, ...$middleware],
            'cache_ttl' => 0,
        ];

        if ($this->isDynamicPath($fullPath)) {
            $this->dynamicRoutes[$method][] = [
                ...$routeData,
                'segments' => $this->splitSegments($fullPath),
            ];
        } else {
            $this->staticRoutes[$method][$fullPath] = $routeData;
        }

        $this->matcherDirty = true;

        return new Route($this, $method, $fullPath);
    }

    /**
     * @param array<int, callable|string> $middleware
     */
    public function setRouteMiddleware(string $method, string $path, array $middleware): void
    {
        $method = strtoupper($method);
        $path = RouteMatcher::normalizePath($path);

        if (isset($this->staticRoutes[$method][$path])) {
            $this->staticRoutes[$method][$path]['middleware'] = [
                ...$this->staticRoutes[$method][$path]['middleware'],
                ...$middleware,
            ];
            $this->rebuildMatcher();
            return;
        }

        if (!isset($this->dynamicRoutes[$method])) {
            return;
        }

        foreach ($this->dynamicRoutes[$method] as $index => $route) {
            if ($route['path'] !== $path) {
                continue;
            }

            $this->dynamicRoutes[$method][$index]['middleware'] = [
                ...$route['middleware'],
                ...$middleware,
            ];
            $this->rebuildMatcher();
            return;
        }
    }

    /**
     * @param array<string, string> $constraints
     */
    public function setRouteWhereConstraints(string $method, string $path, array $constraints): void
    {
        $method = strtoupper($method);
        $path = RouteMatcher::normalizePath($path);
        $key = $method . ':' . $path;
        $this->whereConstraints[$key] = $constraints;
        $this->rebuildMatcher();
    }

    public function setRouteCacheTTL(string $method, string $path, int $ttl): void
    {
        $method = strtoupper($method);
        $path = RouteMatcher::normalizePath($path);
        $ttl = max(0, $ttl);

        if (isset($this->staticRoutes[$method][$path])) {
            $this->staticRoutes[$method][$path]['cache_ttl'] = $ttl;
            return;
        }

        if (!isset($this->dynamicRoutes[$method])) {
            return;
        }

        foreach ($this->dynamicRoutes[$method] as $index => $route) {
            if ($route['path'] !== $path) {
                continue;
            }

            $this->dynamicRoutes[$method][$index]['cache_ttl'] = $ttl;
            return;
        }
    }

    /** @param callable|array{0:class-string,1:string}|string $handler */
    private function runHandler(callable|array|string $handler, Request $request): Response
    {
        if (is_string($handler) && str_contains($handler, '@')) {
            [$class, $method] = explode('@', $handler, 2) + [null, null];
            if ($class === null || $method === null) {
                throw new RuntimeException('Invalid route handler format. Use Class@method.');
            }
            $handler = [$class, $method];
        }

        if (is_array($handler)) {
            /** @var string $class */
            $class = $handler[0];
            /** @var string $method */
            $method = $handler[1];

            $controller = $this->resolveController($class);
            if (!method_exists($controller, $method)) {
                throw new RuntimeException(sprintf('Method %s::%s not found.', $class, $method));
            }

            if ($controller instanceof Controller) {
                $controller->setRequest($request);
            }

            $resolved = $this->resolveMethodArgs($controller, $method, $request);
            return $this->normalizeHandlerResult($controller->{$method}(...$resolved));
        }

        if (is_callable($handler)) {
            $resolved = $this->resolveCallableArgs($handler, $request);
            return $this->normalizeHandlerResult($handler(...$resolved));
        }

        throw new RuntimeException('Invalid route handler format.');
    }

    /**
     * @return array<int, mixed>
     */
    private function resolveMethodArgs(object $controller, string $method, Request $request): array
    {
        $cacheKey = $controller::class . '@' . $method;
        if (!isset(self::$methodParamCache[$cacheKey])) {
            try {
                $ref = new \ReflectionMethod($controller, $method);
            } catch (\ReflectionException) {
                return [$request];
            }
            self::$methodParamCache[$cacheKey] = $ref->getParameters();
        }
        $params = self::$methodParamCache[$cacheKey];
        return $params === [] ? [] : $this->resolveArgsFromParams($params, $request);
    }

    /**
     * @param \ReflectionParameter[] $params
     * @return array<int, mixed>
     */
    private function resolveArgsFromParams(array $params, Request $request): array
    {
        $args = [];
        foreach ($params as $param) {
            $type = $param->getType();

            if ($type instanceof \ReflectionNamedType) {
                $typeName = $type->getName();

                if ($typeName === Request::class) {
                    $args[] = $request;
                    continue;
                }

                if ($typeName === FormRequest::class || is_subclass_of($typeName, FormRequest::class)) {
                    $instance = new $typeName($request);
                    if ($instance->fails()) {
                        throw new ValidationException($instance->errors());
                    }
                    $args[] = $instance;
                    continue;
                }

                if ($type->allowsNull() && $param->isDefaultValueAvailable()) {
                    $args[] = $param->getDefaultValue();
                    continue;
                }
            }

            if ($param->isDefaultValueAvailable()) {
                $args[] = $param->getDefaultValue();
            } elseif ($param->allowsNull()) {
                $args[] = null;
            }
        }
        return $args;
    }

    /**
     * Resolve arguments for callable handlers.
     *
     * @return array<int, mixed>
     */
    private function resolveCallableArgs(callable $handler, Request $request): array
    {
        try {
            $ref = new \ReflectionFunction(\Closure::fromCallable($handler));
        } catch (\ReflectionException) {
            return [$request];
        }

        $params = $ref->getParameters();
        return $params === [] ? [] : $this->resolveArgsFromParams($params, $request);
    }

    /** @var array<string, object> */
    private array $resolved = [];

    private function resolveController(string $class): object
    {
        if (isset($this->resolved[$class])) {
            return $this->resolved[$class];
        }

        $this->resolved[$class] = Container::getInstance()->make($class);
        return $this->resolved[$class];
    }

    private function normalizeHandlerResult(mixed $result): Response
    {
        if ($result instanceof Response) {
            return $result;
        }

        if (is_array($result)) {
            /** @var array<string, mixed> $result */
            return Response::json($result);
        }

        if ($result === null) {
            return Response::noContent();
        }

        throw new RuntimeException('Route handler result must be Response|array|null.');
    }

    /**
     * @return array<int, string>
     */
    private function splitSegments(string $path): array
    {
        $trimmed = trim($path, '/');
        return $trimmed === '' ? [] : explode('/', $trimmed);
    }

    private function isDynamicPath(string $path): bool
    {
        return str_contains($path, '{') && str_contains($path, '}');
    }

    private function detectLocale(Request $request): void
    {
        $locale = $request->header('x-locale', '');
        if ($locale === '') {
            $acceptLang = (string) $request->header('accept-language', '');
            if ($acceptLang !== '') {
                $parts = explode(',', $acceptLang);
                $first = explode(';', $parts[0])[0];
                $locale = strtolower(substr(trim($first), 0, 2));
            }
        }
        if ($locale === '') {
            $locale = Env::get('APP_LOCALE', 'en');
        }
        $validLocales = ['en', 'vi', 'de', 'zh', 'ja'];
        if (in_array($locale, $validLocales, true)) {
            Lang::setLocale($locale);
        }
    }

    /**
     * @param array<int, callable|string> $middleware
     * @param callable|array{0: class-string, 1: string}|string $handler
     */
    private function dispatchWithMiddleware(array $middleware, mixed $handler, Request $request): Response
    {
        $middleware = $this->sortMiddlewareByPriority($middleware);
        $pos = 0;
        $next = function (Request $req) use ($middleware, $handler, &$pos, &$next): Response {
            if ($pos >= count($middleware)) {
                /** @var callable|array{0: class-string, 1: string}|string $handler */
                $start = microtime(true);
                $response = $this->runHandler($handler, $req);
                $elapsed = (microtime(true) - $start) * 1000;
                if (class_exists(\Siro\Core\Debug\TraceData::class)) {
                    $handlerName = is_string($handler) ? $handler : 'handler';
                    \Siro\Core\Debug\TraceData::addMiddleware($handlerName, $response->statusCode() < 500, $elapsed);
                }
                return $response;
            }
            /** @var callable|string $mw */
            $mw = $middleware[$pos++];
            $start = microtime(true);
            $response = $this->runMiddleware($mw, $req, $next);
            $elapsed = (microtime(true) - $start) * 1000;
            if (class_exists(\Siro\Core\Debug\TraceData::class)) {
                $mwName = is_string($mw) ? $mw : 'Closure';
                \Siro\Core\Debug\TraceData::addMiddleware($mwName, $response->statusCode() < 500, $elapsed);
            }
            return $response;
        };
        return $next($request);
    }

    /**
     * @param array<int, callable|string> $middleware
     * @return array<int, callable|string>
     */
    private function sortMiddlewareByPriority(array $middleware): array
    {
        if (self::$middlewarePriority === []) {
            return $middleware;
        }

        $prioritized = [];
        $normal = [];

        foreach ($middleware as $mw) {
            $name = is_string($mw) ? strtolower(trim(explode(':', $mw)[0])) : '';
            if ($name !== '' && isset(self::$middlewarePriority[$name])) {
                $prioritized[$name] = ['priority' => self::$middlewarePriority[$name], 'mw' => $mw];
            } else {
                $normal[] = $mw;
            }
        }

        if ($prioritized === []) {
            return $middleware;
        }

        usort($prioritized, fn(array $a, array $b): int => $a['priority'] <=> $b['priority']);

        $sorted = array_map(fn(array $item): mixed => $item['mw'], $prioritized);
        return [...$sorted, ...$normal];
    }

    private function runMiddleware(callable|string $middleware, Request $request, Closure $next): Response
    {
        if (is_callable($middleware)) {
            return $this->normalizeHandlerResult($middleware($request, $next));
        }

        $params = [];
        $middlewareClass = $middleware;

        if (str_contains($middleware, ':')) {
            [$name, $paramString] = explode(':', $middleware, 2);
            $middlewareClass = $this->resolveMiddlewareAlias(trim($name));
            $rawParams = $paramString === '' ? [] : array_map('trim', explode(',', (string) $paramString));
            $params = array_map(function (string $p): mixed {
                if (is_numeric($p)) {
                    return str_contains($p, '.') ? (float) $p : (int) $p;
                }
                $lower = strtolower($p);
                if ($lower === 'true') {
                    return true;
                }
                if ($lower === 'false') {
                    return false;
                }
                if ($lower === 'null') {
                    return null;
                }
                return $p;
            }, $rawParams);
        } else {
            $middlewareClass = $this->resolveMiddlewareAlias($middleware);
        }

        if (!class_exists($middlewareClass)) {
            throw new RuntimeException(sprintf('Middleware class %s not found.', $middleware));
        }

        $this->validateMiddlewareParams($middlewareClass, $middleware, $params);

        $instance = new $middlewareClass();
        if (!$instance instanceof MiddlewareInterface) {
            throw new RuntimeException(sprintf('Middleware %s must implement MiddlewareInterface.', $middlewareClass));
        }

        if ($params === []) {
            return $this->normalizeHandlerResult($instance->handle($request, $next));
        }

        return $this->normalizeHandlerResult($instance->handle($request, $next, ...$params));
    }

    /**
     * Validate route middleware string params against the middleware's
     * handle() signature using reflection. Catches typos like
     * 'throttle:abc,1' with a clear error at dispatch instead of silent
     * runtime coercion. Middleware without extra handle() params skip this.
     *
     * @param array<int, mixed> $params
     */
    private function validateMiddlewareParams(string $class, string $raw, array $params): void
    {
        try {
            $ref = new \ReflectionMethod($class, 'handle');
        } catch (\ReflectionException) {
            return;
        }

        $declared = array_slice($ref->getParameters(), 2);
        if ($declared === [] && $params === []) {
            return;
        }

        $fail = static fn(string $why): never => throw new RuntimeException(
            sprintf('Invalid middleware parameters for %s ("%s"): %s', $class, $raw, $why)
        );

        if ($declared === []) {
            $fail('this middleware accepts no parameters.');
        }

        $isVariadic = end($declared)->isVariadic();
        $required = 0;
        foreach ($declared as $p) {
            if (!$p->isVariadic() && !$p->isDefaultValueAvailable() && !$p->allowsNull()) {
                $required++;
            }
        }

        if (!$isVariadic && count($params) > count($declared)) {
            $fail(sprintf('too many parameters (got %d, expects at most %d).', count($params), count($declared)));
        }
        if (count($params) < $required) {
            $fail(sprintf('missing required parameters (got %d, needs at least %d).', count($params), $required));
        }

        foreach ($params as $i => $value) {
            $param = $isVariadic && $i >= count($declared) - 1
                ? $declared[count($declared) - 1]
                : ($declared[$i] ?? null);
            if ($param === null) {
                continue;
            }
            $type = $param->getType();
            if (!$type instanceof \ReflectionNamedType || $type->getName() === 'mixed') {
                continue;
            }
            $expected = $type->getName();
            if ($value === null && $param->allowsNull()) {
                continue;
            }
            $ok = match ($expected) {
                'int' => is_int($value),
                'float' => is_float($value) || is_int($value),
                'string' => is_string($value),
                'bool' => is_bool($value),
                'array' => is_array($value),
                default => true, // class types resolve via DI elsewhere; skip here
            };
            if (!$ok) {
                $fail(sprintf(
                    'parameter $%s expects %s, got %s.',
                    $param->getName(),
                    $expected,
                    is_scalar($value) ? gettype($value) . " ('" . (string) $value . "')" : gettype($value)
                ));
            }
        }
    }

    /** @var array<string, string> */
    private static array $middlewareAliases = [];

    /** @var array<string, int> */
    private static array $middlewarePriority = [];

    /** @var array<string, array<int, \ReflectionParameter>> */
    private static array $methodParamCache = [];

    /**
     * @param array<string, string> $aliases
     */
    public static function setMiddlewareAliases(array $aliases): void
    {
        foreach ($aliases as $name => $class) {
            self::$middlewareAliases[strtolower(trim($name))] = $class;
        }
    }

    public static function registerMiddlewareAlias(string $name, string $class): void
    {
        self::$middlewareAliases[strtolower(trim($name))] = $class;
    }

    public static function setMiddlewarePriority(string $name, int $priority): void
    {
        self::$middlewarePriority[strtolower(trim($name))] = $priority;
    }

    /** @param array<string, int> $priorities */
    public static function setMiddlewarePriorities(array $priorities): void
    {
        foreach ($priorities as $name => $priority) {
            self::$middlewarePriority[strtolower(trim($name))] = $priority;
        }
    }

    /** @return array<string, int> */
    public static function getMiddlewarePriorities(): array
    {
        return self::$middlewarePriority;
    }

    /**
     * Clear static middleware registries (aliases, priorities, reflection
     * cache). Required for test isolation and long-running workers that
     * re-register middleware per request cycle.
     */
    public static function resetStatic(): void
    {
        self::$middlewareAliases = [];
        self::$middlewarePriority = [];
        self::$methodParamCache = [];
    }

    /** @return array<string, string> */
    public static function getMiddlewareAliases(): array
    {
        return self::$middlewareAliases;
    }

    private function resolveMiddlewareAlias(string $name): string
    {
        $normalized = strtolower(trim($name));
        return self::$middlewareAliases[$normalized] ?? $name;
    }

    /** RESTful actions registered by resource(). */
    public const RESOURCE_ACTIONS = ['index', 'show', 'store', 'update', 'delete'];

    /**
     * Register RESTful routes for a controller.
     *
     * Returns the registered routes keyed by action so callers can chain
     * per-action configuration (e.g. per-action permission middleware):
     *   $routes = $router->resource('products', ProductController::class, ['auth'], 0, except: ['delete']);
     *   $routes['store']->middleware('permission:products.create');
     *
     * @param array<int, callable|string> $middleware
     * @param array<int, string> $only Register only these actions (empty = all).
     * @param array<int, string> $except Skip these actions.
     * @return array<string, Route> Registered routes keyed by action name.
     */
    public function resource(
        string $name,
        string $controller,
        array $middleware = [],
        int $cacheTtl = 0,
        array $only = [],
        array $except = []
    ): array {
        $actions = self::RESOURCE_ACTIONS;
        if ($only !== []) {
            $actions = array_values(array_intersect($actions, $only));
        }
        if ($except !== []) {
            $actions = array_values(array_diff($actions, $except));
        }

        $routes = [];
        if (in_array('index', $actions, true)) {
            $route = $this->get("/{$name}", $controller . '@index', $middleware);
            if ($cacheTtl > 0) {
                $route->cache($cacheTtl);
            }
            $routes['index'] = $route;
        }
        if (in_array('show', $actions, true)) {
            $route = $this->get("/{$name}/{id}", $controller . '@show', $middleware);
            if ($cacheTtl > 0) {
                $route->cache($cacheTtl);
            }
            $routes['show'] = $route;
        }
        if (in_array('store', $actions, true)) {
            $routes['store'] = $this->post("/{$name}", $controller . '@store', [...$middleware, JsonMiddleware::class]);
        }
        if (in_array('update', $actions, true)) {
            $routes['update'] = $this
                ->put("/{$name}/{id}", $controller . '@update', [...$middleware, JsonMiddleware::class]);
        }
        if (in_array('delete', $actions, true)) {
            $routes['delete'] = $this->delete("/{$name}/{id}", $controller . '@delete', $middleware);
        }
        return $routes;
    }

    /**
     * Register runtime auto-CRUD routes for a model (G3, v1.5.0).
     *
     * Unlike `resource()` (hand-written controller) and `MakeCrudCommand`
     * (scaffold generator that writes static controller files), this registers
     * 5 routes pointing at the shared runtime `ApiCrudController` — no files
     * are generated. One line per model:
     *
     *   $router->apiResource(Product::class, [
     *       'filterable' => ['status', 'category_id'],
     *       'sortable'   => ['created_at', 'price'],
     *       'includable' => ['category'],
     *       'fields'     => ['id', 'name', 'price', 'status'],
     *       'resource'   => ProductResource::class, // optional
     *       'request'    => ProductRequest::class,  // optional FormRequest
     *       'abilities'  => ['index' => 'products.view'], // optional override
     *       'per_page'   => 15,
     *   ]);
     *
     * The URI defaults to the model's table name (`Product` → `/products`);
     * override with the `uri` option. Routes are plain Router routes (same
     * table as `resource()`), so they are visible to `getRoutes()`,
     * `exportRoutes()`, the route cache, `api:contract` and `make:openapi`
     * with no special-casing.
     *
     * Authorization defaults to DENY: every action checks a Gate ability
     * (`{table}.{verb}` unless `abilities` overrides it); an ability that
     * was never defined denies the request (403). See `ApiCrudController`.
     *
     * `only` / `except` limit the actions, like `resource()` — pass them
     * inside `$options` (they win over the separate parameters when both
     * are given) or as the 4th/5th parameters for parity with `resource()`.
     *
     * @param class-string<Model> $modelClass
     * @param array<string, mixed> $options
     * @param array<int, callable|string> $middleware
     * @param array<int, string> $only Register only these actions (empty = all).
     *   Overridden by `$options['only']` when that key is present.
     * @param array<int, string> $except Skip these actions.
     *   Overridden by `$options['except']` when that key is present.
     * @return array<string, Route> Registered routes keyed by action name.
     */
    public function apiResource(
        string $modelClass,
        array $options = [],
        array $middleware = [],
        array $only = [],
        array $except = []
    ): array {
        if (!class_exists($modelClass) || !is_subclass_of($modelClass, Model::class)) {
            throw new InvalidArgumentException(
                sprintf('apiResource() requires a Model class, "%s" given.', $modelClass)
            );
        }
        $ref = new \ReflectionClass($modelClass);
        if ($ref->isAbstract()) {
            throw new InvalidArgumentException(
                sprintf('apiResource() requires a concrete Model class, "%s" is abstract.', $modelClass)
            );
        }

        // 'only'/'except' may be given inside $options (the spec, REPORT §1.1)
        // or as separate params (parity with resource()); options keys win.
        $only = $this->resolveApiResourceActionList($options['only'] ?? null, $only, 'only');
        $except = $this->resolveApiResourceActionList($options['except'] ?? null, $except, 'except');

        $options = $this->normalizeApiResourceOptions($options, $only, $except);

        $name = isset($options['uri']) && is_string($options['uri'])
            ? $options['uri']
            : ApiCrudController::tableFor($modelClass);
        $basePath = RouteMatcher::normalizePath($this->groupPrefix . '/' . trim($name, '/'));
        ApiCrudController::register($basePath, $modelClass, $options);

        $actions = self::RESOURCE_ACTIONS;
        if ($only !== []) {
            $actions = array_values(array_intersect($actions, $only));
        }
        if ($except !== []) {
            $actions = array_values(array_diff($actions, $except));
        }

        $routes = [];
        if (in_array('index', $actions, true)) {
            $routes['index'] = $this->get("/{$name}", [ApiCrudController::class, 'index'], $middleware);
        }
        if (in_array('show', $actions, true)) {
            $routes['show'] = $this->get("/{$name}/{id}", [ApiCrudController::class, 'show'], $middleware);
        }
        if (in_array('store', $actions, true)) {
            $routes['store'] = $this->post(
                "/{$name}",
                [ApiCrudController::class, 'store'],
                [...$middleware, JsonMiddleware::class]
            );
        }
        if (in_array('update', $actions, true)) {
            $routes['update'] = $this->put(
                "/{$name}/{id}",
                [ApiCrudController::class, 'update'],
                [...$middleware, JsonMiddleware::class]
            );
        }
        if (in_array('delete', $actions, true)) {
            $routes['delete'] = $this->delete("/{$name}/{id}", [ApiCrudController::class, 'destroy'], $middleware);
        }
        return $routes;
    }

    /**
     * Resolve an 'only'/'except' action list for apiResource(): the options
     * key wins when present (null = absent), otherwise the separate param.
     * Validates shape fail-fast; unknown action names are rejected by
     * normalizeApiResourceOptions().
     *
     * @param mixed $value
     * @param array<int, string> $fallback
     * @return array<int, string>
     */
    private function resolveApiResourceActionList(mixed $value, array $fallback, string $key): array
    {
        if ($value === null) {
            return $fallback;
        }
        if (!is_array($value)) {
            throw new InvalidArgumentException(
                sprintf("apiResource() option '%s' must be an array of action names.", $key)
            );
        }
        $list = [];
        foreach ($value as $action) {
            if (!is_string($action)) {
                throw new InvalidArgumentException(
                    sprintf("apiResource() option '%s' must be an array of action names.", $key)
                );
            }
            $list[] = $action;
        }
        return $list;
    }

    /**
     * Validate apiResource() options fail-fast (at registration, not on the
     * first request). Unknown option keys are ignored (forward compatibility).
     *
     * @param array<string, mixed> $options
     * @param array<int, string> $only
     * @param array<int, string> $except
     * @return array<string, mixed>
     */
    private function normalizeApiResourceOptions(array $options, array $only, array $except): array
    {
        ApiQueryFilter::validateConfig($options);

        if (isset($options['uri'])) {
            if (!is_string($options['uri']) || trim($options['uri']) === '') {
                throw new InvalidArgumentException("apiResource() option 'uri' must be a non-empty string.");
            }
            foreach (explode('/', trim($options['uri'], '/')) as $segment) {
                if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]*$/', $segment)) {
                    throw new InvalidArgumentException(
                        sprintf("apiResource() option 'uri' has an invalid segment '%s'.", $segment)
                    );
                }
            }
        }

        if (isset($options['resource'])) {
            $resource = $options['resource'];
            if (!is_string($resource) || !class_exists($resource) || !is_subclass_of($resource, Resource::class)) {
                throw new InvalidArgumentException("apiResource() option 'resource' must be a Resource class.");
            }
        }

        if (isset($options['request'])) {
            $request = $options['request'];
            if (!is_string($request) || !class_exists($request) || !is_subclass_of($request, FormRequest::class)) {
                throw new InvalidArgumentException("apiResource() option 'request' must be a FormRequest class.");
            }
        }

        if (isset($options['abilities'])) {
            if (!is_array($options['abilities'])) {
                throw new InvalidArgumentException(
                    "apiResource() option 'abilities' must be an array keyed by action."
                );
            }
            foreach ($options['abilities'] as $action => $ability) {
                if (!in_array($action, self::RESOURCE_ACTIONS, true) || !is_string($ability) || $ability === '') {
                    throw new InvalidArgumentException(
                        sprintf(
                            "apiResource() option 'abilities' has an invalid entry for action '%s'.",
                            (string) $action
                        )
                    );
                }
            }
        }

        foreach (['only' => $only, 'except' => $except] as $key => $list) {
            foreach ($list as $action) {
                if (!in_array($action, self::RESOURCE_ACTIONS, true)) {
                    throw new InvalidArgumentException(
                        sprintf("apiResource() '%s' has an unknown action '%s'.", $key, (string) $action)
                    );
                }
            }
        }

        return $options;
    }

    private function handleOptionsRequest(string $path, Request $request): Response
    {
        if (!$this->matcher->pathExists($path)) {
            return Response::error('Route not found', 404);
        }

        $finalHandler = function (Request $req): Response {
            return Response::noContent()
                ->header('Access-Control-Max-Age', '86400');
        };

        $pipeline = array_reverse($this->groupMiddleware);
        foreach ($pipeline as $middleware) {
            $next = $finalHandler;
            $finalHandler = function (Request $req) use ($middleware, $next): Response {
                return $this->runMiddleware($middleware, $req, $next);
            };
        }

        // Reuse the already-built request (headers intact) instead of
        // rebuilding from globals — rebuilding loses headers on runtimes
        // like FrankenPHP workers, breaking CORS preflight (no ACAO).
        return $finalHandler($request);
    }

    private function findSimilarRoute(string $path): ?string
    {
        $allRoutes = $this->getAllPaths();
        $bestMatch = null;
        $bestDistance = PHP_INT_MAX;

        foreach ($allRoutes as $existingPath) {
            $dist = levenshtein($path, $existingPath);
            if ($dist < $bestDistance && $dist <= 5) {
                $bestDistance = $dist;
                $bestMatch = $existingPath;
            }
        }

        return $bestMatch;
    }

    /** @return list<string> */
    private function getAllPaths(): array
    {
        $routes = $this->getRoutes();
        $paths = [];
        foreach ($routes as $route) {
            $paths[] = $route['path'];
        }
        return array_values(array_unique($paths));
    }
}
