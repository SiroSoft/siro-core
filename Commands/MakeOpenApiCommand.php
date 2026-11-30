<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

use Siro\Core\App;

/**
 * @phpstan-type AttributeFields array{
 *     body: array<string, array{
 *         rules: array<int, string>,
 *         type: string,
 *         description: string,
 *         required: bool,
 *     }>,
 *     query: array<string, array{
 *         type: string,
 *         description: string,
 *         required: bool,
 *     }>,
 * }
 */
final class MakeOpenApiCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport;

    private string $basePath;
    private string $host = 'localhost:8080';
    private string $hostScheme = 'http';
    private string $title = 'Siro API';
    private string $apiVersion = '1.0.0';
    private string $outputFile = '';
    private bool $withSwagger = false;
    private bool $force = false;
    private ?string $tagFilter = null;
    private ?string $methodFilter = null;
    private ?string $pathFilter = null;
    private ?string $flowFilter = null;
    private ?string $routesDir = null;

    /** @var array<string, array<string, mixed>> */
    private array $schemas = [];
    /** @var array<string, string> */
    private array $tags = [];

    public function __construct(string $basePath)
    {
        $this->basePath = $basePath;
    }

    /** @param array<int, string> $args */
    public function run(array $args): int
    {
        $this->parseArgs($args);

        // Unknown --flow values used to be silently ignored and behave
        // exactly like the default — fail fast instead, before writing
        // a spec the user did not ask for.
        if ($this->flowFilter !== null && !in_array(strtolower($this->flowFilter), ['auth', 'crud'], true)) {
            $this->write("  Error: Invalid --flow value '{$this->flowFilter}'. Valid values: auth, crud.");
            return 1;
        }

        // R1C-N7: refuse writes outside the project root and refuse
        // overwriting an existing file, unless --force is passed. A
        // typo'd --output must never silently clobber an unrelated file.
        $outputArg = $this->outputFile !== ''
            ? $this->outputFile
            : 'docs' . DIRECTORY_SEPARATOR . 'openapi' . DIRECTORY_SEPARATOR . 'openapi.json';
        $resolved = $this->resolveGeneratorOutput($outputArg, $this->basePath, $this->force);
        if ($resolved === null) {
            return 1;
        }
        $this->outputFile = $resolved;

        // Fix 1: Production safety - disabled by default
        $envFile = $this->basePath . '/.env';
        $env = strtolower((string) getenv('APP_ENV'));
        if ($env === '' && file_exists($envFile)) {
            $content = file_get_contents($envFile);
            if (preg_match('/^APP_ENV\s*=\s*(\w+)/m', (string) $content, $m)) {
                $env = strtolower($m[1]);
            }
        }

        $openApiEnabled = (bool) getenv('SIRO_OPENAPI_ENABLED');
        if (!$openApiEnabled && file_exists($envFile)) {
            $content = (string) file_get_contents($envFile);
            if (preg_match('/^SIRO_OPENAPI_ENABLED\s*=\s*(true|1)/mi', $content)) {
                $openApiEnabled = true;
            }
        }
        $openApiEnabled = $openApiEnabled ?: ($env !== 'production' && $env !== 'prod');
        if (!$openApiEnabled && !$this->force) {
            $this->write('  ⚠ OpenAPI spec generation is disabled in production.');
            $this->write('  Set SIRO_OPENAPI_ENABLED=true in .env to enable.');
            $this->write('  Or use with explicit --force flag if you know what you are doing.');
            return 1;
        }

        $routes = $this->loadRoutes();

        // O3: routes files exist but nothing could be read (broken routes
        // file, failed boot, empty static fallback) — a 0-endpoint spec is
        // not a success. Fail loudly and write nothing instead of exiting 0
        // with an empty spec the operator may not notice.
        if ($routes === [] && $this->routesFilesExist()) {
            $this->write('  Error: Could not read any routes — route files exist but');
            $this->write('  the app could not be booted to read them and the static');
            $this->write('  fallback found nothing. Fix the routes/bootstrap issue');
            $this->write('  and re-run; no spec was written.');
            return 1;
        }

        $this->buildCoreSchemas();

        $paths = [];
        foreach ($routes as $route) {
            if (!$this->passesFilter($route)) {
                continue;
            }
            $this->addRouteToPaths($paths, $route);
        }

        $spec = [
            'openapi' => '3.0.3',
            'info' => [
                'title' => $this->title,
                'version' => $this->apiVersion,
                'description' => 'Siro API Framework',
                'contact' => ['name' => 'SiroSoft Team', 'url' => 'https://github.com/SiroSoft/SiroPHP'],
                'license' => ['name' => 'MIT', 'url' => 'https://opensource.org/licenses/MIT'],
            ],
            'servers' => [
                ['url' => $this->hostScheme . '://' . $this->host, 'description' => 'Development'],
            ],
            'tags' => $this->buildTagsList(),
            'paths' => $paths,
            'components' => [
                'securitySchemes' => [
                    'bearerAuth' => [
                        'type' => 'http',
                        'scheme' => 'bearer',
                        'bearerFormat' => 'JWT',
                        'description' => 'JWT token from /api/auth/login or /api/auth/register',
                    ],
                    'apiKey' => [
                        'type' => 'apiKey',
                        'in' => 'header',
                        'name' => 'X-API-Key',
                        'description' => 'API key for machine-to-machine communication',
                    ],
                ],
                'schemas' => $this->schemas,
            ],
        ];

        // Only require auth on routes that need it (heuristic: CRUD methods on non-auth paths)
        $hasProtectedRoutes = false;
        foreach ($routes as $r) {
            $routePath = $this->safeStr($r['path'] ?? '');
            $routeMethod = $this->safeStr($r['method'] ?? '');
            if (!str_contains($routePath, '/auth/') && in_array($routeMethod, ['POST', 'PUT', 'DELETE'], true)) {
                $hasProtectedRoutes = true;
                break;
            }
        }
        if ($hasProtectedRoutes) {
            $spec['security'] = [['bearerAuth' => []]];
        }

        $json = json_encode($spec, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        // Honor --output=<full path>; fall back to docs/openapi/openapi.json
        $outputFile = $this->outputFile !== ''
            ? $this->outputFile
            : $this
                ->basePath . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'openapi' . DIRECTORY_SEPARATOR .
                'openapi.json';
        $outputDir = dirname($outputFile);
        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0775, true);
        }
        if (@file_put_contents($outputFile, $json) === false) {
            $this->write('  Error: could not write OpenAPI spec to ' . $outputFile);
            return 1;
        }
        $this->write('Generated: ' . $outputFile . ' (' . count($paths) . ' endpoints)');

        // Generate the Swagger UI BEFORE copying to public: copyToPublic
        // reads docs/openapi/swagger/index.html, and before this fix it
        // ran first — so the UI was never copied on a fresh run (only on
        // a second run, when the file from the previous run already
        // existed).
        if ($this->withSwagger) {
            $this->generateSwaggerUi($outputDir);
        }

        // Always copy to public for Swagger UI access
        $this->copyToPublic($outputFile);
        return 0;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadRoutes(): array
    {
        $routes = [];
        try {
            $app = new App($this->basePath);
            if (defined('SIRO_BASE_PATH') || defined('BASE_PATH')) {
                $app->boot();
            }
            $routesDir = $this->routesDir !== null
                ? $this->routesDir
                : $this->basePath . DIRECTORY_SEPARATOR . 'routes';
            $routeFiles = glob($routesDir . DIRECTORY_SEPARATOR . '*.php') ?: [];
            sort($routeFiles);
            foreach ($routeFiles as $routesFile) {
                $app->loadRoutes($routesFile);
            }
            $router = $app->router();
            $ref = new \ReflectionClass($router);
            if ($ref->hasMethod('getRoutes')) {
                /** @var list<array<string, mixed>> $registered */
                $registered = $router->getRoutes();
            } elseif ($ref->hasProperty('staticRoutes')) {
                $prop = $ref->getProperty('staticRoutes');
                $prop->setAccessible(true);
                /** @var list<array<string, mixed>> $registered */
                $registered = $prop->getValue($router);
            } else {
                return $this->buildFallbackRoutes();
            }

            foreach ($registered as $r) {
                if (isset($r['method'], $r['path'])) {
                    $r['handler'] = $this->resolveHandler($r['handler'] ?? '');
                    $r['middleware'] = $r['middleware'] ?? [];
                    $r['where'] = $r['where'] ?? [];
                    $routes[] = $r;
                }
            }
        } catch (\Throwable $e) {
            $this->write('⚠ Warning: Could not read routes from app (' . $e->getMessage() . ')');
            return $this->buildFallbackRoutes();
        }

        return $routes !== [] ? $routes : $this->buildFallbackRoutes();
    }

    /**
     * True when at least one route file exists in the routes directory
     * (honours --routes-dir). Distinguishes "the app has no routes" from
     * "routes exist but could not be read" (O3).
     */
    private function routesFilesExist(): bool
    {
        $routesDir = $this->routesDir !== null
            ? $this->routesDir
            : $this->basePath . DIRECTORY_SEPARATOR . 'routes';
        return (glob($routesDir . DIRECTORY_SEPARATOR . '*.php') ?: []) !== [];
    }

    private function resolveHandler(mixed $handler): string
    {
        if (is_string($handler)) {
            return $handler;
        }
        if (is_array($handler) && count($handler) >= 2) {
            $first = $handler[0];
            $second = $handler[1];
            if (is_object($first)) {
                return get_class($first) . '@' . $this->safeStr($second);
            }
            return $this->safeStr($first) . '@' . $this->safeStr($second);
        }
        if ($handler instanceof \Closure) {
            return 'Closure';
        }
        return 'unknown';
    }

    /**
     * @param array<mixed> $paths
     * @param array<string, mixed> $route
     */
    private function addRouteToPaths(array &$paths, array $route): void
    {
        $method = strtolower($this->safeStr($route['method'] ?? 'get'));
        $path = $this->safeStr($route['path'] ?? '/');
        $handler = $this->safeStr($route['handler'] ?? '');
        $middleware = $route['middleware'] ?? [];
        /** @var array<string, string> $where */
        $where = isset($route['where']) && is_array($route['where']) ? $route['where'] : [];

        // Derive tag from controller class or path
        $tag = $this->deriveTag($handler, $path);

        // Normalize middleware to array
        /** @var array<int, string> $middlewareArr */
        $middlewareArr = is_array($middleware) ? $middleware : (is_string($middleware) ? [$middleware] : []);
        $hasAuth = $this->hasAuthMiddleware($middlewareArr);

        // Build operation
        $operation = [
            'tags' => [$tag],
            'operationId' => $this->deriveOperationId($handler, $method, $path),
            'summary' => $this->deriveSummary($method, $path),
            'security' => $hasAuth ? [['bearerAuth' => []]] : [],
        ];

        // Extract path params like {id} with where constraints
        $parameters = $this->extractPathParams($path, $where);
        // Add query params for GET list endpoints
        if ($method === 'get' && !str_contains($path, '{')) {
            $parameters[] = ['name' => 'page', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 1]];
            $parameters[] = ['name' => 'per_page', 'in' => 'query', 'schema' => ['type' => 'integer', 'default' => 20]];
        }
        // #[QueryParam] attributes declare explicit query parameters.
        $existingNames = [];
        foreach ($parameters as $existing) {
            $name = $existing['name'] ?? null;
            if (is_string($name)) {
                $existingNames[] = $name;
            }
        }
        foreach ($this->extractAttributeFields($handler)['query'] as $key => $queryMeta) {
            if (in_array($key, $existingNames, true)) {
                continue;
            }
            $entry = [
                'name' => $key,
                'in' => 'query',
                'required' => $queryMeta['required'],
                'schema' => ['type' => $this->openApiType($queryMeta['type'])],
            ];
            if ($queryMeta['description'] !== '') {
                $entry['description'] = $queryMeta['description'];
            }
            $parameters[] = $entry;
        }
        if ($parameters !== []) {
            $operation['parameters'] = $parameters;
        }

        // Extract request body for POST/PUT/PATCH
        if (in_array($method, ['post', 'put', 'patch'])) {
            $schemaName = $this->buildRequestSchema($handler, $method);
            if ($schemaName !== null) {
                $operation['requestBody'] = [
                    'required' => true,
                    'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' .
                        $schemaName]]],
                ];
            }
        }

        // Build response schemas
        $responseSchema = $this->buildResponseSchema($handler, $method, $path);
        $operation['responses'] = $this->buildResponses($responseSchema, $method, $path);

        if (!isset($paths[$path]) || !is_array($paths[$path])) {
            $paths[$path] = [];
        }
        $paths[$path][$method] = $operation;
    }

    private function deriveTag(string $handler, string $path): string
    {
        if ($this->isAuthPath($path)) {
            return 'Auth';
        }
        if (str_contains($path, '/health') || $path === '/') {
            return 'System';
        }

        // Closure / anonymous handlers
        if ($handler === 'Closure' || $handler === 'unknown') {
            // Derive from path
            $parts = array_values(array_filter(explode('/', $path)));
            foreach ($parts as $p) {
                if ($p !== 'api' && !str_starts_with($p, '{')) {
                    $tag = ucfirst(rtrim($p, 's') . 's');
                    $this->tags[$tag] = $tag;
                    return $tag;
                }
            }
            return 'API';
        }

        // Extract from controller class name
        if (preg_match('/\\\\(\w+)Controller/', $handler, $m)) {
            $tag = $m[1];
            // Smart pluralization
            $last = substr($tag, -1);
            $tag = match (true) {
                str_ends_with($tag, 'y') => substr($tag, 0, -1) . 'ies',
                $last === 's' || $last === 'x' || $last === 'z' || str_ends_with($tag, 'sh') ||
                    str_ends_with($tag, 'ch') => $tag . 'es',
                default => $tag . 's',
            };
            $this->tags[$tag] = $tag;
            return $tag;
        }

        // Extract from path segment
        $parts = array_values(array_filter(explode('/', $path)));
        foreach ($parts as $p) {
            if ($p !== 'api' && !str_starts_with($p, '{')) {
                $tag = ucfirst(rtrim($p, 's') . 's');
                $this->tags[$tag] = $tag;
                return $tag;
            }
        }
        return 'API';
    }

    private function deriveSummary(string $method, string $path): string
    {
        $action = match ($method) {
            'get' => str_contains($path, '{') ? 'Get' : 'List all',
            'post' => 'Create',
            'put' => 'Update',
            'patch' => 'Partial update',
            'delete' => 'Delete',
            default => strtoupper($method),
        };
        $parts = array_values(array_filter(explode('/', $path)));
        $resource = end($parts);
        if ($resource !== false) {
            $resource = str_replace(['{', '}'], '', $resource);
            // Check if next-to-last part is the real resource (for /api/resource/{id})
            $prev = prev($parts);
            if ($prev !== false && $prev !== 'api' && str_contains($path, '{')) {
                $resource = $prev;
            }
            // Handle auth paths
            if (str_contains($path, '/auth/')) {
                $action = match ($resource) {
                    'login' => 'Log in',
                    'register' => 'Register',
                    'logout' => 'Log out',
                    'refresh' => 'Refresh token',
                    'me' => 'Get current user',
                    'forgot-password' => 'Forgot password',
                    'reset-password' => 'Reset password',
                    'verify-email' => 'Verify email',
                    default => $action,
                };
            }
            // Handle health
            if ($path === '/health' || $path === '/health/ready') {
                $action = 'Health check';
                $resource = 'system';
            }
            if ($path === '/') {
                $action = 'Welcome';
                $resource = 'API info';
            }
        }
        return $action . ' ' . ($resource !== false ? $resource : 'resource');
    }

    private function deriveOperationId(string $handler, string $method, string $path): string
    {
        if (preg_match('/(\w+)Controller@(\w+)/', $handler, $m)) {
            return lcfirst($m[1]) . ucfirst($m[2]);
        }
        $parts = array_values(array_filter(explode('/', $path)));
        $resource = end($parts);
        $resource = str_replace(['{', '}'], '', $resource ?: 'resource');
        return $method . ucfirst($resource);
    }

    /**
     * @param array<string, string> $where
     * @return list<array<string, mixed>>
     */
    private function extractPathParams(string $path, array $where = []): array
    {
        $params = [];
        if (preg_match_all('/\{(\w+)\}/', $path, $matches)) {
            foreach ($matches[1] as $name) {
                $schema = $this->inferTypeFromWhere($name, $where);
                $params[] = [
                    'name' => $name,
                    'in' => 'path',
                    'required' => true,
                    'description' => ucfirst($name) . ' ID',
                    'schema' => $schema,
                ];
            }
        }
        return $params;
    }

    /**
     * @param array<string, string> $where
     * @return array<string, mixed>
     */
    private function inferTypeFromWhere(string $name, array $where): array
    {
        $pattern = $where[$name] ?? '';
        if ($pattern === '') {
            return ['type' => 'integer'];
        }
        $clean = trim($pattern, '/^$');
        if (preg_match('/^\\\d\+$/', $clean) || preg_match('/^[0-9]+$/', $clean)) {
            return ['type' => 'integer'];
        }
        if (preg_match('/^[a-zA-Z0-9_-]+$/', $clean)) {
            return ['type' => 'string', 'pattern' => $pattern];
        }
        if (preg_match('/^[a-fA-F0-9-]+$/', $clean)) {
            return ['type' => 'string', 'format' => 'uuid'];
        }
        return ['type' => 'string', 'pattern' => $pattern];
    }

    /**
     * @param array<int, string> $middleware
     */
    private function hasAuthMiddleware(array $middleware): bool
    {
        foreach ($middleware as $m) {
            $mStr = $m;
            // Fix 4: Normalize auth detection - handle auth:api, auth:sanctum, custom auth middleware
            if (preg_match('/\bauth\b/i', $mStr)) {
                return true;
            }
            if (str_contains($mStr, 'AuthMiddleware') || str_contains($mStr, 'Auth:')) {
                return true;
            }
        }
        return false;
    }

    private function buildRequestSchema(string $handler, string $method): ?string
    {
        $schemaName = $this->schemaName($handler, $method, 'Request');
        if (isset($this->schemas[$schemaName])) {
            return $schemaName;
        }

        $rules = $this->extractValidationRules($handler);
        // Attribute declarations win over scanned patterns. Explicit
        // #[Body] fields bypass sensitive-field filtering by design.
        $attrFields = $this->extractAttributeFields($handler);
        foreach ($attrFields['body'] as $field => $meta) {
            $rules[$field] = $meta['rules'];
        }
        if ($rules === []) {
            return null;
        }

        $properties = [];
        $required = [];
        foreach ($rules as $field => $fieldRules) {
            /** @var array<int, string> $fieldRules */
            $properties[$field] = $this->ruleToProperty($field, $fieldRules);
            $attrMeta = $attrFields['body'][$field] ?? null;
            if ($attrMeta !== null) {
                $properties[$field]['type'] = $this->openApiType($attrMeta['type']);
                if ($attrMeta['description'] !== '') {
                    $properties[$field]['description'] = $attrMeta['description'];
                }
            }
            if ($this->isRequired($fieldRules)) {
                $required[] = $field;
            }
        }

        $this->schemas[$schemaName] = [
            'type' => 'object',
            'properties' => $properties,
        ];
        // PATCH — all fields optional
        if ($method !== 'patch' && $required !== []) {
            $this->schemas[$schemaName]['required'] = $required;
        }
        return $schemaName;
    }

    private function buildResponseSchema(string $handler, string $method, string $path): string
    {
        // Singular for show/update/delete, plural for index
        $isList = $method === 'get' && !str_contains($path, '{');
        $suffix = $isList ? 'ListResponse' : 'Response';
        $schemaName = $this->schemaName($handler, $method, $suffix);

        if (isset($this->schemas[$schemaName])) {
            return $schemaName;
        }

        // Auth 'me' endpoint uses User schema
        if (str_contains($path, '/auth/me')) {
            $this->schemas[$schemaName] = [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean'],
                    'message' => ['type' => 'string'],
                    'data' => ['$ref' => '#/components/schemas/User'],
                    'meta' => [
                        'type' => 'object',
                        'properties' => [
                            'timestamp' => ['type' => 'string', 'format' => 'date-time'],
                        ],
                    ],
                ],
            ];
            return $schemaName;
        }

        // Try to extract data schema from resource/model
        $dataSchema = $this->extractDataSchema($handler);

        if ($isList) {
            $itemSchema = $dataSchema ?? ['type' => 'object'];
            $this->schemas[$schemaName] = [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean'],
                    'message' => ['type' => 'string'],
                    'data' => ['type' => 'array', 'items' => $itemSchema],
                    'meta' => ['$ref' => '#/components/schemas/PaginationMeta'],
                ],
            ];
        } else {
            $this->schemas[$schemaName] = [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean'],
                    'message' => ['type' => 'string'],
                    'data' => $dataSchema ?? ['type' => 'object'],
                    'meta' => [
                        'type' => 'object',
                        'properties' => [
                            'timestamp' => ['type' => 'string', 'format' => 'date-time'],
                        ],
                    ],
                ],
            ];
        }
        return $schemaName;
    }

    /** @var array<int, string> Internal model fields that should never appear in API docs */
    private array $internalModelFields = ['password', 'token_version', 'verification_token',
        'password_reset_token', 'password_reset_expires_at', 'email_verified_at', 'deleted_at', 'remember_token'];

    /**
     * @return array<string, mixed>|null
     */
    private function extractDataSchema(string $handler): ?array
    {
        if (!preg_match('/(\w+)Controller@(\w+)/', $handler, $m)) {
            return null;
        }

        // Fix 3: Prefer Resource::toArray() over Model
        $resourceName = $m[1] . 'Resource';
        $resourceFile = $this->basePath . '/app/Resources/' . $resourceName . '.php';
        if (file_exists($resourceFile)) {
            return $this->parseResourceFile($resourceFile);
        }

        // Fallback to Model only if Resource doesn't exist — strip internal fields
        $modelFile = $this->basePath . '/app/Models/' . $m[1] . '.php';
        if (file_exists($modelFile)) {
            $schema = $this->parseModelFile($modelFile);
            if (isset($schema['properties']) && is_array($schema['properties'])) {
                foreach ($schema['properties'] as $field => $prop) {
                    if (in_array(strtolower($this->safeStr($field)), $this->internalModelFields, true)) {
                        unset($schema['properties'][$field]);
                    }
                }
            }
            return $schema;
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function parseResourceFile(string $file): array
    {
        $content = (string) file_get_contents($file);
        $properties = [];

        // Extract return array keys from toArray()
        if (preg_match('/function\s+toArray\s*\(\)\s*:\s*array\s*\{([^}]+)\}/s', $content, $m)) {
            $body = $m[1];
            preg_match_all('/\'(\w+)\'\s*=>/', $body, $keys);
            foreach ($keys[1] as $key) {
                $inferred = $this->inferPropertyType($key, $content);
                $properties[$key] = $inferred;
                // Add example values
                $propType = is_string($inferred['type'] ?? null) ? $inferred['type'] : 'string';
                $properties[$key]['example'] = $this->propertyExample($key, $propType);
            }
        }

        return ['type' => 'object', 'properties' => $properties];
    }

    private function propertyExample(string $key, string $type): mixed
    {
        return match (true) {
            str_contains($key, 'email') => 'user@example.com',
            str_contains($key, 'name') => 'John Doe',
            str_contains($key, 'phone') => '+1-555-0123',
            str_contains($key, 'address') => '123 Main St',
            str_contains($key, 'city') => 'New York',
            str_contains($key, 'country') => 'US',
            str_contains($key, 'status') => 'active',
            str_contains($key, 'role') => 'user',
            str_contains($key, 'total') || str_contains($key, 'price') => 9.99,
            str_contains($key, 'stock') || str_contains($key, 'count') => 42,
            $type === 'integer' || $key === 'id' => 1,
            $type === 'number' => 9.99,
            $type === 'boolean' => true,
            default => 'string',
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function parseModelFile(string $file): array
    {
        $content = (string) file_get_contents($file);
        $properties = [];

        // Extract $casts property
        if (preg_match('/\$casts\s*=\s*\[([^\]]+)\]/s', $content, $m)) {
            preg_match_all('/\'(\w+)\'\s*=>\s*\'(\w+)\'/', $m[1], $casts);
            foreach ($casts[1] as $i => $field) {
                $properties[$field] = ['type' => $this->castToType($casts[2][$i] ?? 'string')];
            }
        }

        // Extract $fillable for required fields
        if (preg_match('/\$fillable\s*=\s*\[([^\]]+)\]/s', $content, $m)) {
            preg_match_all('/\'(\w+)\'/', $m[1], $fields);
        }

        // Add common fields
        if (!isset($properties['id'])) {
            $properties['id'] = ['type' => 'integer'];
        }
        if (!isset($properties['created_at'])) {
            $properties['created_at'] = ['type' => 'string', 'format' => 'date-time'];
        }

        return ['type' => 'object', 'properties' => $properties];
    }

    /** @var array<int, string> Sensitive fields that should not be exposed in OpenAPI */
    private array $sensitiveFields = ['is_admin', 'role', 'permissions', 'balance', 'credit', 'token_version',
        'verification_token', 'password_reset_token', 'password_reset_expires_at', 'email_verified_at', 'deleted_at'];

    /** @var array<int, string> Internal validation rules that should not be exposed */
    private array $internalRules = ['unique:', 'exists:', 'confirmed', 'required_if:', 'prohibited_if:', 'prohibited:'];

    /**
     * Read #[Body] / #[QueryParam] attributes from a controller method.
     *
     * Attribute declarations win over source-scanning patterns; the patterns
     * below remain as fallback for undecorated handlers.
     *
     * @return AttributeFields
     */
    private function extractAttributeFields(string $handler): array
    {
        $result = ['body' => [], 'query' => []];
        if (!preg_match('/([\w\\\\]+)@(\w+)/', $handler, $m)) {
            return $result;
        }
        $class = $m[1];
        $method = $m[2];
        try {
            if (!class_exists($class) || !method_exists($class, $method)) {
                return $result;
            }
            $ref = new \ReflectionMethod($class, $method);
        } catch (\Throwable) {
            return $result;
        }

        foreach ($ref->getAttributes(\Siro\Core\Attributes\Body::class) as $attr) {
            try {
                /** @var \Siro\Core\Attributes\Body $body */
                $body = $attr->newInstance();
            } catch (\Throwable) {
                continue;
            }
            $rules = $body->rules !== '' ? explode('|', $body->rules) : [$this->attributeTypeToRule($body->type)];
            $rules = array_values(array_filter($rules, static fn ($r): bool => $r !== ''));
            if (
                $body
                ->required && !in_array('required', $rules, true) && !in_array('nullable', $rules, true) && !in_array(
                    'sometimes',
                    $rules,
                    true
                )
            ) {
                array_unshift($rules, 'required');
            }
            $result['body'][$body->key] = [
                'rules' => $rules,
                'type' => $body->type,
                'description' => $body->description,
                'required' => $body->required,
            ];
        }

        foreach ($ref->getAttributes(\Siro\Core\Attributes\QueryParam::class) as $attr) {
            try {
                /** @var \Siro\Core\Attributes\QueryParam $param */
                $param = $attr->newInstance();
            } catch (\Throwable) {
                continue;
            }
            $result['query'][$param->key] = [
                'type' => $param->type,
                'description' => $param->description,
                'required' => $param->required,
            ];
        }

        return $result;
    }

    private function openApiType(string $type): string
    {
        return match (strtolower($type)) {
            'integer', 'int' => 'integer',
            'number', 'float', 'double' => 'number',
            'boolean', 'bool' => 'boolean',
            'array' => 'array',
            'object', 'json' => 'object',
            default => 'string',
        };
    }

    private function attributeTypeToRule(string $type): string
    {
        return match (strtolower($type)) {
            'integer', 'int' => 'integer',
            'number', 'float', 'double' => 'numeric',
            'boolean', 'bool' => 'boolean',
            'array' => 'array',
            'object' => 'json',
            default => 'string',
        };
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function extractValidationRules(string $handler): array
    {
        if (!preg_match('/(\w+)Controller@(\w+)/', $handler, $m)) {
            return [];
        }

        $controllerFile = $this->basePath . '/app/Controllers/' . $m[1] . 'Controller.php';
        if (!file_exists($controllerFile)) {
            return [];
        }

        $content = (string) file_get_contents($controllerFile);

        $method = $m[2];
        if (
            !preg_match(
                '/function\s+' . preg_quote($method, '/') . '\s*\([^)]*\)\s*(?::\s*[^{]+)?\{/',
                $content,
                $methodMatch,
                PREG_OFFSET_CAPTURE
            )
        ) {
            return [];
        }
        $startPos = $methodMatch[0][1];
        $body = $this->extractMethodBody($content, $startPos);
        if ($body === '') {
            return [];
        }

        $rules = [];

        // Pattern 1: validate() with nested arrays (e.g., 'items' => [1,2])
        if (preg_match('/\->validate\s*\(\s*\[([^\]]*\[[^\]]*\]\s*,*\s*)+\s*\)/s', $body, $vMatch)) {
            preg_match_all('/\'(\w+)\'\s*=>\s*\'([^\']+)\'/', $vMatch[0], $pairs);
            foreach ($pairs[1] as $i => $field) {
                $rules[$field] = explode('|', $pairs[2][$i]);
            }
        }

        // Pattern 2: validate() with simple flat array (most common)
        if ($rules === [] && preg_match('/\->validate\s*\((\s*\[[^]]+\])\s*\)/s', $body, $vMatch)) {
            preg_match_all('/\'(\w+)\'\s*=>\s*\'([^\']+)\'/', $vMatch[1], $pairs);
            foreach ($pairs[1] as $i => $field) {
                $rules[$field] = explode('|', $pairs[2][$i]);
            }
        }

        // Pattern 2b: $this->validate() with simple flat array
        if ($rules === [] && preg_match('/\$this\s*->validate\s*\((\s*\[[^]]+\])\s*\)/s', $body, $vMatch)) {
            preg_match_all('/\'(\w+)\'\s*=>\s*\'([^\']+)\'/', $vMatch[1], $pairs);
            foreach ($pairs[1] as $i => $field) {
                $rules[$field] = explode('|', $pairs[2][$i]);
            }
        }

        // Pattern 3: Validator::make() with flat array
        if ($rules === [] && preg_match('/Validator::make\s*\([^,]+,\s*\[([^\]]+)\]/s', $body, $vMatch)) {
            preg_match_all('/\'(\w+)\'\s*=>\s*\'([^\']+)\'/', $vMatch[1], $pairs);
            foreach ($pairs[1] as $i => $field) {
                $rules[$field] = explode('|', $pairs[2][$i]);
            }
        }

        // Pattern 4: inline $this->validate([...]) or $this->service->foo($this->validate([...]))
        if (
            $rules === [] && preg_match(
                '/\$this\s*->\w+\s*\(\s*\$this\s*->validate\s*\((\[[^]]+\])\s*\)\s*\)/s',
                $body,
                $vMatch
            )
        ) {
            preg_match_all('/\'(\w+)\'\s*=>\s*\'([^\']+)\'/', $vMatch[1], $pairs);
            foreach ($pairs[1] as $i => $field) {
                $rules[$field] = explode('|', $pairs[2][$i]);
            }
        }

        // Pattern 5: validate() assigned to variable: $validated = $this->validate([...])
        if ($rules === [] && preg_match('/\w+\s*=\s*\$this\s*->validate\s*\((\[[^]]+\])\s*\)/s', $body, $vMatch)) {
            preg_match_all('/\'(\w+)\'\s*=>\s*\'([^\']+)\'/', $vMatch[1], $pairs);
            foreach ($pairs[1] as $i => $field) {
                $rules[$field] = explode('|', $pairs[2][$i]);
            }
        }

        // Pattern 6: raw body reads via ->input('key') for array payloads
        // (items, payments, serials...). These bypass validate() but are part
        // of the request contract and should appear in the spec.
        if (preg_match_all('/->input\s*\(\s*[\'"](\w+)[\'"]\s*\)/', $body, $inMatch)) {
            foreach (array_unique($inMatch[1]) as $inputField) {
                $rules[$inputField] ??= ['array', 'required'];
            }
        }

        // Fix 2: Remove sensitive fields and internal rules from OpenAPI exposure
        foreach ($rules as $field => $fieldRules) {
            if (in_array(strtolower($field), $this->sensitiveFields, true)) {
                unset($rules[$field]);
                continue;
            }
            // Strip internal-only validation rules (don't expose logic through OpenAPI)
            $rules[$field] = array_values(array_filter($fieldRules, function ($rule) {
                foreach ($this->internalRules as $internal) {
                    if (str_starts_with($rule, $internal)) {
                        return false;
                    }
                }
                return true;
            }));
        }

        // Pattern 7: FormRequest type-hinting (read rules() from FormRequest class)
        if (preg_match('/function\s+' . preg_quote($method, '/') . '\s*\(([^)]*)\)/s', $content, $sigMatch)) {
            if (preg_match('/(\w+Request)\s+\$\w+/', $sigMatch[1], $reqMatch)) {
                $requestClass = $reqMatch[1];
                $requestFile = $this->basePath . '/app/Http/Requests/' . $requestClass . '.php';
                if (file_exists($requestFile)) {
                    $reqContent = (string) file_get_contents($requestFile);
                    if (
                        preg_match(
                            '/public\s+function\s+rules\s*\(\s*\)\s*(?::\s*array\s*)?\{/',
                            $reqContent,
                            $rulesMatch,
                            PREG_OFFSET_CAPTURE
                        )
                    ) {
                        $body = $this->extractMethodBody($reqContent, (int) $rulesMatch[0][1]);
                        if (preg_match('/return\s*\[([^]]+)\]\s*;/s', $body, $returnMatch)) {
                            preg_match_all('/\'(\w+)\'\s*=>\s*\'([^\']+)\'/', $returnMatch[1], $pairs);
                            foreach ($pairs[1] as $i => $field) {
                                $rules[$field] = explode('|', $pairs[2][$i]);
                            }
                        }
                    }
                }
            }
        }

        return $rules;
    }

    private function extractMethodBody(string $content, int $startPos): string
    {
        $depth = 0;
        $entered = false;
        $len = strlen($content);
        $body = '';
        for ($i = $startPos; $i < $len; $i++) {
            $ch = $content[$i];
            $body .= $ch;
            if ($ch === '{') {
                $depth++;
                $entered = true;
            }
            if ($ch === '}') {
                $depth--;
            }
            if ($entered && $depth === 0) {
                break;
            }
        }
        return $body;
    }

    /**
     * @param array<int, string> $rules
     * @return array<string, mixed>
     */
    private function ruleToProperty(string $field, array $rules): array
    {
        $type = 'string';
        $nullable = false;
        $enumValues = [];

        foreach ($rules as $rule) {
            $ruleName = explode(':', $rule)[0];
            $type = match ($ruleName) {
                'integer', 'int' => 'integer',
                'numeric', 'float', 'double', 'price' => 'number',
                'boolean', 'bool' => 'boolean',
                'email', 'url' => 'string',
                'array' => 'array',
                'json' => 'object',
                default => $type,
            };
            if ($ruleName === 'nullable' || $ruleName === 'sometimes') {
                $nullable = true;
            }
        }

        $prop = ['type' => $type];

        // Extract enum values from 'in:' rule
        foreach ($rules as $rule) {
            if (str_starts_with($rule, 'in:')) {
                $enumValues = explode(',', substr($rule, 3));
                $prop['enum'] = $enumValues;
            }
        }

        // Extract min/max for strings
        if ($type === 'string') {
            foreach ($rules as $rule) {
                if (str_starts_with($rule, 'min:')) {
                    $prop['minLength'] = (int) substr($rule, 4);
                }
                if (str_starts_with($rule, 'max:')) {
                    $prop['maxLength'] = (int) substr($rule, 4);
                }
            }
        }
        if ($type === 'number' || $type === 'integer') {
            foreach ($rules as $rule) {
                if (str_starts_with($rule, 'min:')) {
                    $prop['minimum'] = (float) substr($rule, 4);
                }
                if (str_starts_with($rule, 'max:')) {
                    $prop['maximum'] = (float) substr($rule, 4);
                }
            }
        }

        // Formats
        if (in_array('email', $rules, true)) {
            $prop['format'] = 'email';
        }
        if (in_array('url', $rules, true)) {
            $prop['format'] = 'uri';
        }

        if ($nullable) {
            $prop['nullable'] = true;
        }

        // Example value
        if (isset($prop['enum'])) {
            $prop['example'] = $prop['enum'][0];
        } else {
            $prop['example'] = match ($type) {
                'integer' => 1,
                'number' => 0.0,
                'boolean' => true,
                default => 'string',
            };
        }

        return $prop;
    }

    /**
     * @param array<int, string> $rules
     */
    private function isRequired(array $rules): bool
    {
        return in_array('required', $rules, true);
    }

    private function schemaName(string $handler, string $method, string $suffix): string
    {
        // Extract base name from handler
        if (preg_match('/(\w+)Controller@(\w+)/', $handler, $m)) {
            $action = match ($method) {
                'post' => 'Create',
                'put', 'patch' => 'Update',
                'delete' => 'Delete',
                default => ucfirst($m[2]),
            };
            return $m[1] . $action . $suffix;
        }
        return ucfirst($method) . 'Request';
    }

    /** @return array<int|string, array<string, mixed>> */
    private function buildResponses(?string $responseSchema, string $method, string $path): array
    {
        $successCode = $method === 'post' ? '201' : ($method === 'delete' ? '204' : '200');
        $responses = [];
        $resource = $this->deriveResourceName($path);

        if ($method === 'delete') {
            $responses[$successCode] = ['description' => $resource . ' deleted successfully'];
        } elseif ($responseSchema && isset($this->schemas[$responseSchema])) {
            $desc = match ($method) {
                'post' => $resource . ' created successfully',
                'put', 'patch' => $resource . ' updated successfully',
                default => ($method === 'get' && str_contains($path, '{') ? $resource . ' details' : 'List of ' .
                    $resource),
            };
            $responses[$successCode] = ['description' => $desc,
                'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/' .
                    $responseSchema]]]];
        } else {
            $responses[$successCode] = ['description' => 'Successful operation'];
        }

        if (str_contains($path, '{')) {
            $responses['404'] = ['description' => $resource . ' not found'];
        }
        if (in_array($method, ['post', 'put', 'patch'])) {
            $responses['422'] = ['description' => 'Validation error',
                'content' => ['application/json' => ['schema' => ['$ref' =>
                    '#/components/schemas/ValidationErrorResponse']]]];
        }
        $responses['401'] = ['description' => 'Unauthorized — missing or invalid JWT token'];
        $responses['403'] = ['description' => 'Forbidden — insufficient permissions'];
        $responses['500'] = ['description' => 'Internal server error'];
        return $responses;
    }

    private function deriveResourceName(string $path): string
    {
        // Auth paths — use action-specific names
        if (str_contains($path, '/auth/')) {
            return match (true) {
                str_contains($path, 'login') => 'Login',
                str_contains($path, 'register') => 'User',
                str_contains($path, 'logout') => 'Logout',
                str_contains($path, 'refresh') => 'Token',
                str_contains($path, 'me') => 'Current user',
                str_contains($path, 'forgot-password') => 'Password reset',
                str_contains($path, 'reset-password') => 'Password reset',
                str_contains($path, 'verify-email') => 'Email verification',
                default => 'Auth',
            };
        }

        // Health paths
        if (str_contains($path, '/health')) {
            return 'System';
        }

        $parts = array_values(array_filter(explode('/', $path)));
        // Find the resource segment (skip 'api', path params)
        foreach ($parts as $i => $p) {
            if (!str_starts_with($p, '{') && $p !== 'api' && $p !== 'v1' && $p !== 'v2') {
                if (isset($parts[$i + 1]) && str_starts_with($parts[$i + 1], '{')) {
                    return ucfirst(rtrim($p, 's'));
                }
                return ucfirst(rtrim($p, 's'));
            }
        }
        return 'Resource';
    }

    /**
     * @return array<string, mixed>
     */
    private function inferPropertyType(string $key, string $content): array
    {
        $type = match (true) {
            str_contains($key, 'id') || str_contains($key, 'count') || str_contains($key, 'stock') => 'integer',
            str_contains($key, 'price') || str_contains($key, 'amount') || str_contains($key, 'total') => 'number',
            str_contains($key, 'email') => ['type' => 'string', 'format' => 'email', 'example' => 'user@example.com'],
            str_contains($key, 'created_at') || str_contains($key, 'updated_at') || str_contains($key, 'deleted_at')
                => ['type' => 'string', 'format' => 'date-time'],
            str_contains($key, 'status') || str_contains($key, 'name') || str_contains($key, 'slug') => 'string',
            default => 'string',
        };
        return is_string($type) ? ['type' => $type] : $type;
    }

    private function castToType(string $cast): string
    {
        return match ($cast) {
            'int', 'integer' => 'integer',
            'float', 'double', 'decimal' => 'number',
            'bool', 'boolean' => 'boolean',
            'json', 'array' => 'object',
            default => 'string',
        };
    }

    private function buildCoreSchemas(): void
    {
        $this->schemas = [
            'SuccessResponse' => [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean', 'example' => true],
                    'message' => ['type' => 'string', 'example' => 'Operation successful'],
                    'data' => ['nullable' => true],
                    'meta' => [
                        'type' => 'object',
                        'properties' => [
                            'timestamp' => [
                                'type' => 'string',
                                'format' => 'date-time',
                                'example' => '2026-05-29T12:00:00+00:00'
                            ],
                        ],
                    ],
                ],
            ],
            'ErrorResponse' => [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean', 'example' => false],
                    'message' => ['type' => 'string', 'example' => 'Not found'],
                ],
            ],
            'ValidationErrorResponse' => [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean', 'example' => false],
                    'message' => ['type' => 'string', 'example' => 'Validation failed'],
                    'errors' => [
                        'type' => 'object',
                        'additionalProperties' => ['type' => 'array', 'items' => ['type' => 'string']],
                        'example' => ['email' => ['The email field is required.']],
                    ],
                ],
            ],
            'PaginationMeta' => [
                'type' => 'object',
                'properties' => [
                    'page' => ['type' => 'integer', 'example' => 1],
                    'per_page' => ['type' => 'integer', 'example' => 20],
                    'total' => ['type' => 'integer', 'example' => 100],
                    'last_page' => ['type' => 'integer', 'example' => 5],
                    'timestamp' => [
                        'type' => 'string',
                        'format' => 'date-time',
                        'example' => '2026-05-29T12:00:00+00:00'
                    ],
                ],
            ],
            'AuthTokenResponse' => [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean', 'example' => true],
                    'message' => ['type' => 'string', 'example' => 'Login successful'],
                    'data' => [
                        'type' => 'object',
                        'properties' => [
                            'token' => ['type' => 'string', 'example' => 'eyJ...'],
                            'refresh_token' => ['type' => 'string', 'example' => 'eyJ...'],
                            'token_type' => ['type' => 'string', 'example' => 'Bearer'],
                            'expires_in' => ['type' => 'integer', 'example' => 3600],
                            'user' => ['$ref' => '#/components/schemas/User'],
                        ],
                    ],
                ],
            ],
            'UploadResponse' => [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean', 'example' => true],
                    'message' => ['type' => 'string', 'example' => 'File uploaded'],
                    'data' => [
                        'type' => 'object',
                        'properties' => [
                            'path' => ['type' => 'string', 'example' => 'avatars/abc123.jpg'],
                            'url' => ['type' => 'string', 'example' => 'avatars/abc123.jpg'],
                            'original_name' => ['type' => 'string', 'example' => 'profile.jpg'],
                            'size' => ['type' => 'integer', 'example' => 204800],
                            'mime' => ['type' => 'string', 'example' => 'image/jpeg'],
                        ],
                    ],
                ],
            ],
            'User' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'example' => 1],
                    'name' => ['type' => 'string', 'example' => 'John Doe'],
                    'email' => ['type' => 'string', 'format' => 'email', 'example' => 'user@example.com'],
                    'role' => ['type' => 'string', 'example' => 'user'],
                    'status' => ['type' => 'integer', 'example' => 1],
                    'created_at' => ['type' => 'string', 'format' => 'date-time'],
                    'updated_at' => ['type' => 'string', 'format' => 'date-time'],
                ],
            ],
            'HealthResponse' => [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean', 'example' => true],
                    'message' => ['type' => 'string', 'example' => 'OK'],
                    'data' => [
                        'type' => 'object',
                        'properties' => [
                            'status' => ['type' => 'string', 'example' => 'healthy'],
                            'version' => ['type' => 'string', 'example' => '1.0.0'],
                            'database' => ['type' => 'string', 'example' => 'connected'],
                            'time' => ['type' => 'string', 'format' => 'date-time'],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildTagsList(): array
    {
        $tagList = [];
        $defined = ['Auth' => 'Authentication', 'System' => 'System endpoints'];
        foreach (['Auth', 'System'] as $t) {
            if (isset($this->tags[$t])) {
                $tagList[] = ['name' => $t, 'description' => $defined[$t]];
            }
        }
        foreach ($this->tags as $tag => $desc) {
            if ($tag !== 'Auth' && $tag !== 'System') {
                $tagList[] = ['name' => $tag, 'description' => $tag . ' management'];
            }
        }
        return $tagList;
    }

    /**
     * True for auth paths, including the bare collection path
     * (/api/auth) — not just nested ones (/api/auth/login).
     * A plain str_contains($path, '/auth/') misses the bare path,
     * which dropped GET/POST /api/auth from --flow=auth.
     */
    private function isAuthPath(string $path): bool
    {
        return str_contains($path, '/auth/') || str_ends_with($path, '/auth');
    }

    /**
     * @param array<string, mixed> $route
     */
    private function passesFilter(array $route): bool
    {
        $path = $this->safeStr($route['path'] ?? '/');
        $method = $this->safeStr($route['method'] ?? 'GET');
        $tag = $this->deriveTag($this->safeStr($route['handler'] ?? ''), $path);

        if ($method === 'OPTIONS') {
            return false;
        }
        if ($this->tagFilter !== null && !str_contains(strtolower($tag), strtolower($this->tagFilter))) {
            return false;
        }
        if ($this->methodFilter !== null && strtoupper($method) !== strtoupper($this->methodFilter)) {
            return false;
        }
        if ($this->pathFilter !== null && !str_contains($path, $this->pathFilter)) {
            return false;
        }
        if ($this->flowFilter !== null) {
            $flow = strtolower($this->flowFilter);
            if ($flow === 'auth' && !$this->isAuthPath($path)) {
                return false;
            }
            if ($flow === 'crud' && !str_contains($path, '/api/')) {
                return false;
            }
        }
        return true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildFallbackRoutes(): array
    {
        // Fix 5: Explicit warning about fallback mode
        $this->write('');
        $this->write('  ⚠ WARNING: Running in fallback mode (static file parsing)');
        $this->write('  ⚠ Could not boot application to read actual routes.');
        $this->write('  ⚠ Generated spec may be incomplete or inaccurate.');
        $this->write('  ⚠ Consider fixing the app bootstrap issue for accurate specs.');
        $this->write('');
        $routes = [];
        $controllerDir = $this->basePath . '/app/Controllers';
        if (!is_dir($controllerDir)) {
            return $routes;
        }

        $httpMethods = [
            'index' => 'GET', 'show' => 'GET', 'store' => 'POST',
            'update' => 'PUT', 'delete' => 'DELETE',
        ];
        foreach (glob($controllerDir . '/*Controller.php') ?: [] as $file) {
            $base = basename($file, 'Controller.php');
            $resource = strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $base));

            $routes[] = [
                'method' => 'GET',
                'path' => '/api/' . $resource,
                'handler' => "App\\Controllers\\{$base}Controller@index"
            ];
            $routes[] = [
                'method' => 'GET',
                'path' => "/api/{$resource}/{id}",
                'handler' => "App\\Controllers\\{$base}Controller@show"
            ];
            $routes[] = [
                'method' => 'POST',
                'path' => '/api/' . $resource,
                'handler' => "App\\Controllers\\{$base}Controller@store"
            ];
            $routes[] = [
                'method' => 'PUT',
                'path' => "/api/{$resource}/{id}",
                'handler' => "App\\Controllers\\{$base}Controller@update"
            ];
            $routes[] = [
                'method' => 'DELETE',
                'path' => "/api/{$resource}/{id}",
                'handler' => "App\\Controllers\\{$base}Controller@delete"
            ];
        }
        return $routes;
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || (bool) preg_match('/^[A-Za-z]:[\\\\\\/]/', $path);
    }

    /**
     * Accept `--host=` with or without a scheme. A leading http(s)://
     * is stripped and remembered so the servers URL keeps the scheme
     * the user asked for instead of doubling it (http://https://…).
     */
    private function setHost(string $host): void
    {
        $host = trim($host);
        $lower = strtolower($host);
        if (str_starts_with($lower, 'https://')) {
            $this->hostScheme = 'https';
            $host = substr($host, 8);
        } elseif (str_starts_with($lower, 'http://')) {
            $this->hostScheme = 'http';
            $host = substr($host, 7);
        }
        $this->host = rtrim($host, '/');
    }

    /**
     * @param array<int, string> $args
     */
    private function parseArgs(array $args): void
    {
        foreach ($args as $arg) {
            if ($arg === '--with-swagger') {
                $this->withSwagger = true;
            } elseif ($arg === '--force') {
                $this->force = true;
            } elseif (str_starts_with($arg, '--output=')) {
                $this->outputFile = substr($arg, 9);
            } elseif (str_starts_with($arg, '--title=')) {
                $this->title = substr($arg, 8);
            } elseif (str_starts_with($arg, '--version=')) {
                $this->apiVersion = substr($arg, 10);
            } elseif (str_starts_with($arg, '--host=')) {
                $this->setHost(substr($arg, 7));
            } elseif (str_starts_with($arg, '--tag=')) {
                $this->tagFilter = substr($arg, 6);
            } elseif (str_starts_with($arg, '--method=')) {
                $this->methodFilter = strtoupper(substr($arg, 9));
            } elseif (str_starts_with($arg, '--path=')) {
                $this->pathFilter = substr($arg, 7);
            } elseif (str_starts_with($arg, '--flow=')) {
                $this->flowFilter = substr($arg, 7);
            } elseif (str_starts_with($arg, '--routes-dir=')) {
                $this->routesDir = substr($arg, 13);
            }
        }
    }

    private function generateSwaggerUi(string $outputDir): void
    {
        $swaggerDir = $outputDir . DIRECTORY_SEPARATOR . 'swagger';
        if (!is_dir($swaggerDir)) {
            mkdir($swaggerDir, 0775, true);
        }

        $swaggerHtml = '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">' .
            '<meta name="viewport" content="width=device-width,initial-scale=1"><title>Siro API Docs</title>' .
            '<link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5/swagger-ui.css"></head>' .
            '<body><div id="swagger-ui"></div><script ' .
                'src="https://cdn.jsdelivr.net/npm/swagger-ui-dist@5/swagger-ui-bundle.js"></script>' .
            '<script>SwaggerUIBundle({url:"/openapi.json",dom_id:"#swagger-ui",deepLinking:true,' .
            'presets:[SwaggerUIBundle.presets.apis,SwaggerUIBundle.SwaggerUIStandalonePreset],' .
            'layout:"BaseLayout",docExpansion:"list"})</script></body></html>';
        file_put_contents($swaggerDir . DIRECTORY_SEPARATOR . 'index.html', $swaggerHtml);
        $this->write('Generated: ' . $swaggerDir . DIRECTORY_SEPARATOR . 'index.html');
    }

    private function copyToPublic(string $outputFile): void
    {
        $publicDir = $this->basePath . DIRECTORY_SEPARATOR . 'public';
        if (!is_dir($publicDir)) {
            mkdir($publicDir, 0775, true);
        }
        if (is_file($outputFile)) {
            copy($outputFile, $publicDir . DIRECTORY_SEPARATOR . 'openapi.json');
        }
        $swaggerUi = dirname($outputFile) . DIRECTORY_SEPARATOR . 'swagger' . DIRECTORY_SEPARATOR . 'index.html';
        if (is_file($swaggerUi)) {
            copy($swaggerUi, $publicDir . DIRECTORY_SEPARATOR . 'docs.html');
            // Serve the same UI at /docs as well (php -S -t public serves
            // public/docs/index.html by default) — docs.html stays for
            // backwards compatibility.
            $docsDir = $publicDir . DIRECTORY_SEPARATOR . 'docs';
            if (!is_dir($docsDir)) {
                mkdir($docsDir, 0775, true);
            }
            copy($swaggerUi, $docsDir . DIRECTORY_SEPARATOR . 'index.html');
        }
        $isProd = in_array(strtolower((string) getenv('APP_ENV')), ['production', 'prod', 'staging'], true);
        if ($isProd) {
            $this->write('  ⚠ Files copied to public/ — accessible to anyone!');
            $this->write('  ⚠ Add route middleware to protect /openapi.json and /docs.html');
            $this->write('  ⚠ Or remove files after review: rm public/openapi.json public/docs.html');
        } else {
            $this->write('  API Docs ready!');
        }

        $host = $this->host;
        $scheme = $this->hostScheme;
        $this->write("  Swagger UI: {$scheme}://{$host}/docs.html");
        $this->write("  Swagger UI: {$scheme}://{$host}/docs");
        $this->write("  OpenAPI:    {$scheme}://{$host}/openapi.json");
    }
}
