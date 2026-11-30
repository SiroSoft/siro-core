<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

use Siro\Core\App;

final class MakePostmanCommand implements \Siro\Core\Commands\CommandInterface
{
    use CommandSupport;

    public function __construct(private readonly string $basePath)
    {
    }

    /**
 * Generate Postman collection v2.1.
 *
 * Creates a Postman collection with endpoints, auto-login
 * pre-request script, body examples from validation rules,
 * and bearer token variable.
 *
 * @package Siro\Core\Commands
 * @param array<int, string> $args
 */
    public function run(array $args): int
    {
        // The output directory is created just before writing (after
        // --output resolution), not eagerly here — an outside-root or
        // refused --output must not create directories as a side effect.
        $postmanDir = $this->basePath . DIRECTORY_SEPARATOR . 'docs' . DIRECTORY_SEPARATOR . 'postman';
        $output = $postmanDir . DIRECTORY_SEPARATOR . 'collection.json';
        $publicOutput = $this
            ->basePath . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'postman_collection.json';
        $host = 'localhost:8080';
        $hostScheme = 'http';
        $filterTag = null;
        $filterMethod = null;
        $filterPath = null;
        $filterFlow = null;
        $force = false;

        foreach ($args as $arg) {
            if (str_starts_with($arg, '--output=')) {
                $output = substr($arg, 9);
            } elseif ($arg === '--force') {
                $force = true;
            } elseif (str_starts_with($arg, '--host=')) {
                $host = substr($arg, 7);
            } elseif (str_starts_with($arg, '--tag=')) {
                $filterTag = substr($arg, 6);
            } elseif (str_starts_with($arg, '--method=')) {
                $filterMethod = strtoupper(substr($arg, 9));
            } elseif (str_starts_with($arg, '--path=')) {
                $filterPath = substr($arg, 7);
            } elseif (str_starts_with($arg, '--flow=')) {
                $filterFlow = strtolower(substr($arg, 7));
            }
        }

        // Strip a leading http(s):// from --host= so base_url never
        // doubles the scheme (http://https://…); keep the scheme given.
        $host = trim($host);
        $lowerHost = strtolower($host);
        if (str_starts_with($lowerHost, 'https://')) {
            $hostScheme = 'https';
            $host = substr($host, 8);
        } elseif (str_starts_with($lowerHost, 'http://')) {
            $host = substr($host, 7);
        }
        $host = rtrim($host, '/');

        // Unknown --flow values used to be silently ignored and behave
        // exactly like the default — fail fast instead, before writing
        // a collection the user did not ask for.
        if ($filterFlow !== null && !in_array($filterFlow, ['auth', 'crud'], true)) {
            $this->write("  Error: Invalid --flow value '{$filterFlow}'. Valid values: auth, crud.");
            return 1;
        }

        // A relative --output= resolves against the project root, not
        // the shell's working directory, so the collection never
        // escapes the project.
        if (!$this->isAbsolutePath($output)) {
            $output = $this->basePath . DIRECTORY_SEPARATOR . $output;
        }

        // R1C-N7: refuse writes outside the project root and refuse
        // overwriting an existing file, unless --force is passed. A
        // typo'd --output must never silently clobber an unrelated file.
        $resolved = $this->resolveGeneratorOutput($output, $this->basePath, $force);
        if ($resolved === null) {
            return 1;
        }
        $output = $resolved;

        $app = new App($this->basePath);
        $app->boot();
        $app->loadRoutes($this->basePath . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'api.php');

        $routes = $app->router->getRoutes();

        $items = [];
        $folders = [];  // Group by tag
        $hasAuth = false;
        $authEndpoint = null;
        $registerEndpoint = null;

        foreach ($routes as $route) {
            $method = strtoupper($route['method']);
            $path = $route['path'];
            $handler = $route['handler'];
            $middlewareStr = $route['middleware'];
            $middlewares = $middlewareStr !== '' ? explode(', ', $middlewareStr) : [];
            $hasAuthMiddleware = in_array('auth', $middlewares, true);
            $tag = $this->handlerToTag($handler, $path);

            // Apply filters (tag uses substring match, same as make:openapi,
            // so --tag=products matches the "Products" tag instead of silently
            // producing an empty collection on exact-match).
            if ($filterTag !== null && !str_contains(strtolower($tag), strtolower($filterTag))) {
                continue;
            }
            if ($filterMethod !== null && strcasecmp($method, $filterMethod) !== 0) {
                continue;
            }
            if ($filterPath !== null && !str_starts_with($path, (string) $filterPath)) {
                continue;
            }
            if ($filterFlow === 'auth' && !$this->isAuthPath($path)) {
                continue;
            }
            if ($filterFlow === 'crud' && $this->isAuthPath($path)) {
                continue;
            }

            if ($hasAuthMiddleware) {
                $hasAuth = true;
            }

            // Track auth endpoints
            if (str_contains($path, '/auth/login')) {
                $authEndpoint = ['method' => $method, 'path' => $path];
            }
            if (str_contains($path, '/auth/register')) {
                $registerEndpoint = ['method' => $method, 'path' => $path];
            }

            // Build request body example from handler
            $body = $this->buildRequestBody($handler, $method);

            $request = [
                'method' => $method,
                'header' => [
                    ['key' => 'Content-Type', 'value' => 'application/json', 'type' => 'text'],
                    ['key' => 'Accept', 'value' => 'application/json', 'type' => 'text'],
                ],
                'url' => [
                    'raw' => '{{base_url}}' . $path,
                    'host' => ['{{base_url}}'],
                    'path' => explode('/', trim($path, '/')),
                    'variable' => [],
                ],
            ];

            // Parse path params
            preg_match_all('/\{(\w+)\}/', $path, $pathParams);
            foreach ($pathParams[1] as $param) {
                $request['url']['variable'][] = [
                    'key' => $param,
                    'value' => '1',
                    'description' => $param,
                ];
                // Replace {param} with {{param}} in raw URL for Postman
                $request['url']['raw'] = '{{base_url}}' . ((string) preg_replace('/\{(\w+)\}/', '{{\$1}}', $path));
            }

            if ($body !== null) {
                $request['body'] = [
                    'mode' => 'raw',
                    'raw' => json_encode($body, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
                    'options' => ['raw' => ['language' => 'json']],
                ];
            }

            $tag = $this->handlerToTag($handler, $path);

            // Build response example from handler
            $responseExample = $this->buildResponseExample($handler, $method, $path);

            $item = [
                'name' => $method . ' ' . $path,
                'request' => $request,
                'response' => $responseExample !== null ? [$responseExample] : [],
            ];

            // Group by tag into folders
            if (!isset($folders[$tag])) {
                $folders[$tag] = ['name' => $tag, 'item' => []];
            }
            $folders[$tag]['item'][] = $item;
        }

        $collection = [
            'info' => [
                'name' => 'Siro API',
                'description' => 'Auto-generated Postman collection for Siro API',
                'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
            ],
            'variable' => [
                ['key' => 'base_url', 'value' => $hostScheme . '://' . $host, 'type' => 'string'],
                ['key' => 'token', 'value' => '', 'type' => 'string'],
            ],
            'item' => array_values($folders),
        ];

        // Add auth pre-request script if auth endpoints exist
        if ($hasAuth) {
            $loginPath = $authEndpoint['path'] ?? '/api/auth/login';
            $loginMethod = $authEndpoint['method'] ?? 'POST';

            $collection['auth'] = [
                'type' => 'bearer',
                'bearer' => [
                    ['key' => 'token', 'value' => '{{token}}', 'type' => 'string'],
                ],
            ];

            // Add pre-request script to auto-login
            $collection['event'] = [
                [
                    'listen' => 'prerequest',
                    'script' => [
                        'type' => 'text/javascript',
                        'exec' => [
                            '// Auto-login to get bearer token',
                            'if (!pm.variables.get("token") && pm.request.url.toString().includes("/auth/")) {',
                            '    return; // Skip auth for auth endpoints',
                            '}',
                            '',
                            'const loginUrl = pm.variables.get("base_url") + "' . ((string) ($authEndpoint['path'] ??
                                '/api/auth/login')) . '";',
                            'const loginData = {',
                            '    email: "admin@example.com",',
                            '    password: "password",',
                            '};',
                            '',
                            'pm.sendRequest({',
                            '    url: loginUrl,',
                            '    method: "' . ((string) ($authEndpoint['method'] ?? 'POST')) . '",',
                            '    header: { "Content-Type": "application/json" },',
                            '    body: { mode: "raw", raw: JSON.stringify(loginData) }',
                            '}, function (err, res) {',
                            '    if (!err) {',
                            '        const json = res.json();',
                            '        if (json.data && json.data.token) {',
                            '            pm.variables.set("token", json.data.token);',
                            '        }',
                            '    }',
                            '});',
                        ],
                    ],
                ],
            ];
        }

        $json = json_encode($collection, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
        if (!is_dir(dirname($output))) {
            mkdir(dirname($output), 0775, true);
        }
        if (@file_put_contents($output, $json) === false) {
            $this->write('  Error: could not write Postman collection to ' . $output);
            return 1;
        }

        $publicOutput = $this
            ->basePath . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'postman_collection.json';
        if (!is_dir(dirname($publicOutput))) {
            mkdir(dirname($publicOutput), 0775, true);
        }
        if (@copy($output, $publicOutput) === false) {
            $this->write('  Warning: could not copy to public/postman_collection.json');
        }

        $this->write('Postman collection generated:');
        $this->write('  ' . str_replace($this->basePath . DIRECTORY_SEPARATOR, '', $output));
        $this->write('  public/postman_collection.json');
        if ($hasAuth) {
            $this->write('  - Auth: Bearer token auto-fetched via pre-request script');
            $this->write('  - Auth endpoint: ' . ((string) ($authEndpoint['method'] ?? 'POST')) . ' '
                . ((string) ($authEndpoint['path'] ?? '/api/auth/login')));
        }

        return 0;
    }

    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || (bool) preg_match('/^[A-Za-z]:[\\\\\\/]/', $path);
    }

    /**
     * True for auth paths, including the bare collection path
     * (/api/auth) — not just nested ones (/api/auth/login).
     */
    private function isAuthPath(string $path): bool
    {
        return str_contains($path, '/auth/') || str_ends_with($path, '/auth');
    }

    private function handlerToTag(string $handler, string $path): string
    {
        // Same tag taxonomy as MakeOpenApiCommand::deriveTag(): auth paths
        // are 'Auth' (not 'Auths'), health/root are 'System'.
        if ($this->isAuthPath($path)) {
            return 'Auth';
        }
        if (str_contains($path, '/health') || $path === '/') {
            return 'System';
        }
        if (str_contains($handler, '@')) {
            $parts = explode('@', $handler);
            $controller = basename(str_replace('\\', '/', $parts[0]));
            $tag = str_replace('Controller', '', $controller);
            // Pluralize exactly like MakeOpenApiCommand::deriveTag() so both
            // generators use the same tag taxonomy ("Products", not "Product").
            $last = substr($tag, -1);
            return match (true) {
                str_ends_with($tag, 'y') => substr($tag, 0, -1) . 'ies',
                $last === 's' || $last === 'x' || $last === 'z' || str_ends_with($tag, 'sh') ||
                    str_ends_with($tag, 'ch') => $tag . 'es',
                default => $tag . 's',
            };
        }

        return 'General';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildRequestBody(string $handler, string $method): ?array
    {
        if (!in_array(strtoupper($method), ['POST', 'PUT', 'PATCH'], true)) {
            return null;
        }

        // Try to extract validation rules from controller
        $controllerFile = $this->findControllerFile($handler);
        if ($controllerFile === null) {
            return null;
        }

        $source = file_get_contents($controllerFile);
        if ($source === false) {
            return null;
        }

        if (str_contains($handler, '@')) {
            $parts = explode('@', $handler);
            $methodName = $parts[1] ?? '';
        } else {
            return null;
        }

        $pattern = '/function\s+' . preg_quote($methodName, '/') .
            '\s*\([^)]*\)\s*:\s*Response\s*\{.*?\$request->validate\(\s*\[(.*?)\]\s*\)/s';
        preg_match($pattern, $source, $matches);

        if (!isset($matches[1])) {
            return ['example' => 'field', 'value' => 'value'];
        }

        $rulesBlock = $matches[1];
        $example = [];

        preg_match_all("/'(\w+)'\s*=>\s*'([^']+)'/", $rulesBlock, $ruleMatches);

        foreach ($ruleMatches[1] as $i => $field) {
            $ruleStr = $ruleMatches[2][$i];
            $rules = explode('|', $ruleStr);

            $example[$field] = $this->ruleToExample($field, $rules);
        }

        return $example !== [] ? $example : ['example' => 'field', 'value' => 'value'];
    }

    private function findControllerFile(string $handler): ?string
    {
        if (!str_contains($handler, '@')) {
            return null;
        }

        $parts = explode('@', $handler);
        $controllerClass = str_replace('\\', DIRECTORY_SEPARATOR, $parts[0]);
        $path = $this
            ->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Controllers' . DIRECTORY_SEPARATOR .
            basename($controllerClass) . '.php';

        if (is_file($path)) {
            return $path;
        }

        return null;
    }

    /**
     * @param array<int, string> $rules
     */
    private function ruleToExample(string $field, array $rules): mixed
    {
        if (in_array('email', $rules, true)) {
            return $field === 'email' ? 'user@example.com' : 'email@example.com';
        }
        if (in_array('integer', $rules, true) || in_array('numeric', $rules, true)) {
            return 1;
        }
        if (in_array('confirmed', $rules, true)) {
            return 'password123';
        }
        if (str_contains($field, 'name')) {
            return 'John Doe';
        }
        if (str_contains($field, 'phone')) {
            return '0123456789';
        }
        if (str_contains($field, 'password')) {
            return 'secret123';
        }

        return 'string';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function buildResponseExample(string $handler, string $method, string $path): ?array
    {
        if ($method === 'delete') {
            return [
                'name' => 'Success (204)',
                'code' => 204,
                'body' => '',
            ];
        }

        // Try to find resource file for example data
        $resourceName = null;
        if (preg_match('/(\w+)Controller@(\w+)/', $handler, $m)) {
            $resourceName = $m[1];
        }

        if ($resourceName === null) {
            return null;
        }

        $resourceFile = $this->basePath . '/app/Resources/' . $resourceName . 'Resource.php';
        if (!file_exists($resourceFile)) {
            return null;
        }

        $content = (string) file_get_contents($resourceFile);
        $properties = [];

        if (preg_match('/function\s+toArray\s*\(\)\s*:\s*array\s*\{([^}]+)\}/s', $content, $rm)) {
            preg_match_all('/\'(\w+)\'\s*=>/', $rm[1], $keys);
            foreach ($keys[1] as $key) {
                if (str_contains($key, 'password') || str_contains($key, 'token') || $key === 'secret') {
                    continue;
                }
                $properties[$key] = $this->ruleToExample($key, []);
            }
        }

        $isList = $method === 'get' && !str_contains($path, '{');
        $data = $isList ? [$properties] : $properties;

        return [
            'name' => 'Success (' . ($method === 'post' ? '201' : '200') . ')',
            'code' => (int) ($method === 'post' ? 201 : 200),
            'body' => json_encode([
                'success' => true,
                'message' => ($method === 'post' ? 'Created' : ($method === 'get' ? ($isList ? 'Fetched' : 'Found') :
                    'Updated')),
                'data' => $data,
                'meta' => $isList ? ['page' => 1, 'per_page' => 20, 'total' => 50, 'last_page' => 3] : null,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE),
        ];
    }
}
