<?php

declare(strict_types=1);

namespace Siro\Core\Ai\Mcp;

use Siro\Core\App;
use Siro\Core\Model;
use Siro\Core\Router;

/**
 * Versioned introspection contracts for the external MCP server.
 *
 * The `siro-mcp-server` package stays separate from core; it consumes
 * these three snapshots (`routes`, `models`, `traces`) instead of reading
 * core internals directly. The `VERSION` constant is bumped whenever a
 * snapshot shape changes, so the external server can refuse (rather than
 * misread) a core version it does not understand.
 *
 * Shapes are stable by design: every method returns an envelope
 * `['version' => VERSION, 'count' => int, '<items>' => list<...>]` with
 * plain scalar values only. Trace summaries never include request or
 * response bodies, so no secret material can leak through this surface.
 *
 * Data sources (read-only — nothing here modifies the app):
 * - routes: the live `Router` when one is injected via `configure()`,
 *   otherwise the app's `routes/api.php` booted exactly the way
 *   `RouteListCommand` does it; an app with no routes file yields an
 *   empty list.
 * - models: `app/Models/<name>.php` files under the configured base path (recursive).
 *   Class names are recovered by tokenising the file (the file is never
 *   executed); when the class is loadable and is a `Model` subclass, its
 *   table (via `getTable()`) and `$fillable` are reflected, otherwise the
 *   entry keeps `table: null` and `fillable: []`.
 * - traces: `storage/logs/traces/<id>.json` files under the configured base
 *   path (same layout `LogReplayCommand` / `ApiWhyCommand` read), newest
 *   first, capped at 50 entries.
 *
 * The base path defaults to the current working directory; tests and the
 * MCP server process point it at the app root with `configure()`.
 * `configure()` / `reset()` are extra methods — the three frozen snapshot
 * methods keep their exact signatures.
 *
 * @package Siro\Core\Ai
 */
final class IntrospectionContract
{
    public const VERSION = '1.0';

    private const TRACE_LIMIT = 50;

    private static ?string $basePath = null;

    private static ?Router $router = null;

    /**
     * Point the contract at an app root and/or a live router.
     * Either argument may be omitted to leave that part unchanged.
     */
    public static function configure(?string $basePath = null, ?Router $router = null): void
    {
        if ($basePath !== null) {
            self::$basePath = rtrim($basePath, DIRECTORY_SEPARATOR);
        }
        if ($router !== null) {
            self::$router = $router;
        }
    }

    /** Clear all configured state (test seam). */
    public static function reset(): void
    {
        self::$basePath = null;
        self::$router = null;
    }

    /**
     * @return array{version: string, count: int, routes: list<array{method: string, path: string,
     *     handler: string, middleware: string, cache_ttl: int}>}
     */
    public static function routes(): array
    {
        $routes = [];
        $router = self::$router;
        if ($router === null) {
            $routesFile = self::basePath() . DIRECTORY_SEPARATOR . 'routes' . DIRECTORY_SEPARATOR . 'api.php';
            if (is_file($routesFile)) {
                $app = new App(self::basePath());
                $app->boot();
                $app->loadRoutes($routesFile);
                $router = $app->router;
            }
        }
        if ($router !== null) {
            // getRoutes() guarantees this shape (see Router::getRoutes()),
            // so the fields are read directly with no defensive fallback.
            foreach ($router->getRoutes() as $route) {
                $routes[] = [
                    'method' => $route['method'],
                    'path' => $route['path'],
                    'handler' => $route['handler'],
                    'middleware' => $route['middleware'],
                    'cache_ttl' => $route['cache_ttl'],
                ];
            }
        }
        return ['version' => self::VERSION, 'count' => count($routes), 'routes' => $routes];
    }

    /**
     * @return array{version: string, count: int, models: list<array{class: string, table: string|null,
     *     fillable: list<string>}>}
     */
    public static function models(): array
    {
        $models = [];
        $dir = self::basePath() . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Models';
        if (is_dir($dir)) {
            $files = self::phpFilesRecursive($dir);
            sort($files);
            foreach ($files as $file) {
                $class = self::classNameFromFile($file);
                if ($class === null) {
                    continue;
                }
                /** @var array{class: string, table: string|null, fillable: list<string>} $entry */
                $entry = ['class' => $class, 'table' => null, 'fillable' => []];
                if (class_exists($class) && is_subclass_of($class, Model::class)) {
                    try {
                        /** @var Model $instance */
                        $instance = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
                        $entry['table'] = $instance->getTable();
                        $ref = new \ReflectionClass($class);
                        if ($ref->hasProperty('fillable')) {
                            $prop = $ref->getProperty('fillable');
                            $prop->setAccessible(true);
                            $fillable = $prop->getValue($instance);
                            if (is_array($fillable)) {
                                $list = [];
                                foreach ($fillable as $field) {
                                    if (is_string($field)) {
                                        $list[] = $field;
                                    }
                                }
                                $entry['fillable'] = $list;
                            }
                        }
                    } catch (\Throwable) {
                        // Keep the class entry with unknown table/fillable.
                    }
                }
                $models[] = $entry;
            }
            usort(
                $models,
                static fn (array $a, array $b): int => strcmp((string) $a['class'], (string) $b['class'])
            );
        }
        return ['version' => self::VERSION, 'count' => count($models), 'models' => $models];
    }

    /**
     * @return array{version: string, count: int, traces: list<array{id: string, method: string, path: string,
     *     status: int, time_ms: float, timestamp: string|null}>}
     */
    public static function traces(): array
    {
        $traces = [];
        $dir = self::basePath() . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs' .
            DIRECTORY_SEPARATOR . 'traces';
        if (is_dir($dir)) {
            $files = self::jsonFilesRecursive($dir);
            usort($files, static fn (string $a, string $b): int => (int) filemtime($b) <=> (int) filemtime($a));
            foreach (array_slice($files, 0, self::TRACE_LIMIT) as $file) {
                $raw = file_get_contents($file);
                if ($raw === false) {
                    continue;
                }
                $data = json_decode($raw, true);
                if (!is_array($data)) {
                    continue;
                }
                $timestamp = $data['timestamp'] ?? null;
                $method = $data['method'] ?? '';
                $path = $data['path'] ?? '';
                $status = $data['status'] ?? 0;
                $traces[] = [
                    'id' => basename($file, '.json'),
                    'method' => strtoupper(is_string($method) ? $method : ''),
                    'path' => is_string($path) ? $path : '',
                    'status' => is_numeric($status) ? (int) $status : 0,
                    'time_ms' => is_numeric($data['time_ms'] ?? null) ? (float) $data['time_ms'] : 0.0,
                    'timestamp' => is_string($timestamp) ? $timestamp : null,
                ];
            }
        }
        return ['version' => self::VERSION, 'count' => count($traces), 'traces' => $traces];
    }

    private static function basePath(): string
    {
        if (self::$basePath !== null) {
            return self::$basePath;
        }
        $cwd = getcwd();
        return $cwd !== false ? $cwd : '';
    }

    /** @return list<string> */
    private static function phpFilesRecursive(string $dir): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                $files[] = $file->getPathname();
            }
        }
        return $files;
    }

    /** @return list<string> */
    private static function jsonFilesRecursive(string $dir): array
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file instanceof \SplFileInfo && $file->isFile() && str_ends_with($file->getFilename(), '.json')) {
                $files[] = $file->getPathname();
            }
        }
        return $files;
    }

    /**
     * Recover the fully-qualified class name declared in a PHP file by
     * tokenising it. The file is never executed. Returns null when the
     * file declares no named class.
     */
    private static function classNameFromFile(string $file): ?string
    {
        $content = file_get_contents($file);
        if ($content === false) {
            return null;
        }
        $tokens = token_get_all($content);
        $namespace = '';
        $class = null;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_NAMESPACE) {
                $parts = '';
                for ($j = $i + 1; $j < $count; $j++) {
                    $t = $tokens[$j];
                    if (is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED], true)) {
                        $parts .= $t[1];
                    } elseif ($t === ';' || $t === '{') {
                        break;
                    }
                }
                $namespace = $parts;
                continue;
            }
            if ($token[0] !== T_CLASS) {
                continue;
            }
            // Skip `Foo::class` and anonymous `new class (...)`.
            $prev = null;
            for ($k = $i - 1; $k >= 0; $k--) {
                $t = $tokens[$k];
                if (is_array($t) && $t[0] === T_WHITESPACE) {
                    continue;
                }
                $prev = $t;
                break;
            }
            if (is_array($prev) && in_array($prev[0], [T_DOUBLE_COLON, T_NEW], true)) {
                continue;
            }
            for ($j = $i + 1; $j < $count; $j++) {
                $t = $tokens[$j];
                if (is_array($t) && $t[0] === T_WHITESPACE) {
                    continue;
                }
                if (is_array($t) && $t[0] === T_STRING) {
                    $class = $t[1];
                }
                break;
            }
            if ($class !== null) {
                break;
            }
        }
        if ($class === null) {
            return null;
        }
        return $namespace !== '' ? $namespace . '\\' . $class : $class;
    }
}
