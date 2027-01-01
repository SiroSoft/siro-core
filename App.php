<?php

/**
 * Siro Framework — a zero-dependency PHP API framework.
 *
 * Security defaults are documented in SECURITY.md; performance
 * numbers are measured and dated in BENCHMARK.md (no absolute
 * fastest/most-secure claim).
 *
 * @package Siro\Core
 */

declare(strict_types=1);

namespace Siro\Core;

use RuntimeException;
use Siro\Core\Queue;
use Throwable;
use Siro\Core\Debug\TraceData;
use Siro\Core\Debug\TraceSampler;

final class App
{
    private const BOOT_THRESHOLD_MS = 1.0;

    private readonly string $basePath;
    public readonly Router $router;
    private bool $debug;
    private bool $traceEnabled;
    private float $traceSampleRate = 1.0;
    private bool $traceActive = false;
    private bool $queryCaptureExplicitOn = false;
    private bool $showDebugTrace;
    private float $startedAt;
    private bool $booted = false;

    public function __construct(string $basePath)
    {
        $this->basePath = rtrim($basePath, DIRECTORY_SEPARATOR);
        $this->router = new Router();
        $this->debug = false;
        $this->traceEnabled = false;
        $this->showDebugTrace = false;
        $this->startedAt = microtime(true);
    }

    /**
     * Super-fast boot: only essential services, everything else is lazy-loaded.
     * In-process re-boot: ~0.5 ms avg (min ~0.4 ms) on Linux + OPcache without
     * xdebug; ~6.5 ms avg with xdebug loaded. A fresh-process cold start
     * (interpreter + autoload + boot) is ~85-120 ms on this VM — the ~0.5 ms
     * figure is a warm, in-process re-boot, not a cold start.
     * Peak memory at boot: ~4 MB allocated (~1.8 MB actually used).
     * Measured 30 Nov 2026 (PHP 8.4.28) via scripts/bench-boot.php.
     * See BENCHMARK.md.
     */
    public function boot(): void
    {
        if ($this->booted) {
            return;
        }
        $this->booted = true;

        \Siro\Core\Env::reset();
        Env::load($this->basePath . DIRECTORY_SEPARATOR . '.env');
        // NOTE (M23, post-v1.6.1): the JWT secret is validated LAZILY, only
        // when JWT is actually used — Auth\JWT::secret() throws on a missing
        // or weak secret at encode/decode time. Boot must not reject a
        // read-only command (e.g. `route:list`) over a secret it never uses.

        $debug = Env::bool('APP_DEBUG', false);
        $appEnv = strtolower((string) Env::get('APP_ENV', 'production'));
        $this->debug = $debug && $appEnv !== 'production';
        $this->traceEnabled = $this->debug || Env::bool('TRACE_ENABLED', false);
        // Sampling applies to production TRACE_ENABLED only; local debug
        // always traces at full fidelity. Default 1.0 = previous behaviour.
        $this->traceSampleRate = $this->debug ? 1.0 : TraceSampler::rateFromEnv();
        $this->showDebugTrace = $this->debug;

        Logger::boot($this->basePath);
        if ($this->showDebugTrace) {
            ini_set('display_errors', '1');
            error_reporting(E_ALL);
        }

        Config::load($this->basePath . DIRECTORY_SEPARATOR . 'config');

        $container = Container::getInstance();
        $container->instance('app', $this);
        $container->instance(Router::class, $this->router);
        $container->singleton(Container::class, fn () => $container);

        // Bind the Route facade to this App's real router. Without this,
        // Route::get()/post() in a route file registered on an auto-created
        // throwaway Router and the App dispatched 0 routes (H8).
        Route::setRouter($this->router);

        // Register core services as singletons for DI
        $container->singleton(\Siro\Core\DB\DatabaseInterface::class, fn () => new \Siro\Core\DB\DatabaseInstance());
        $container->singleton(\Siro\Core\Cache\CacheInterface::class, fn () => new \Siro\Core\Cache\CacheInstance());
        $container
            ->singleton(\Siro\Core\Logger\LoggerInterface::class, fn () => new \Siro\Core\Logger\LoggerInstance());

        // Database config loaded but NO connection opened yet
        $dbConfig = Config::get('database', []);
        if (!is_array($dbConfig) || $dbConfig === []) {
            $databaseConfigPath = $this
                ->basePath . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'database.php';
            $dbConfig = is_file($databaseConfigPath) ? (array) require $databaseConfigPath : [];
        }
        /** @var array<string, mixed> $dbConfig */
        Database::configure($dbConfig);

        // Query capture must be enabled AFTER Database::configure():
        // configure() derives capture state from config, so enabling it
        // earlier was silently overwritten and traces never contained
        // queries (UAT 2026-12-13). TRACE_ENABLED in production captures
        // queries too — a prod trace without SQL cannot diagnose N+1.
        $this->queryCaptureExplicitOn = ($dbConfig['capture_queries'] ?? false) === true;
        if ($this->traceEnabled && $this->traceSampleRate > 0.0) {
            Database::enableQueryCapture(true);
        }

        // Lazy-boot Cache (only initializes config, no connection)
        Cache::boot($this->basePath);

        $this->discoverPackageProviders();

        // Auto-register application job classes so the documented
        // make:job → Queue::push → queue:work flow works out of the box.
        // Only classes physically present in <base>/app/Jobs are whitelisted;
        // unknown classes injected into the queue remain blocked.
        $jobsDir = $this->basePath . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'Jobs';
        if (is_dir($jobsDir)) {
            foreach (glob($jobsDir . DIRECTORY_SEPARATOR . '*.php') ?: [] as $jobFile) {
                $jobClass = 'App\\Jobs\\' . basename($jobFile, '.php');
                if (class_exists($jobClass)) {
                    Queue::registerJob($jobClass);
                }
            }
        }

        // Boot Storage with the explicit base path (F1): an unbooted
        // Storage must never resolve paths against the process CWD.
        // Boot only records config — no filesystem access happens here.
        Storage::boot($this->basePath);

        // Defer Lang — rarely needed on every request

        // Middleware aliases (only set if not already defined by application)
        $existingAliases = Router::getMiddlewareAliases();
        $defaultAliases = [
            'auth' => \Siro\Core\Middleware\AuthMiddleware::class,
            'throttle' => \Siro\Core\Middleware\ThrottleMiddleware::class,
            'cors' => \Siro\Core\Middleware\CorsMiddleware::class,
            'json' => \Siro\Core\Middleware\JsonMiddleware::class,
            'audit' => \Siro\Core\Middleware\AuditMiddleware::class,
            'csp' => \Siro\Core\Middleware\CspMiddleware::class,
            'version' => \Siro\Core\Middleware\VersionMiddleware::class,
            'etag' => \Siro\Core\Middleware\EtagMiddleware::class,
            'metrics' => \Siro\Core\Middleware\MetricsMiddleware::class,
        ];
        foreach ($defaultAliases as $name => $class) {
            if (!isset($existingAliases[$name])) {
                Router::registerMiddlewareAlias($name, $class);
            }
        }

        // Set default middleware priority (lower runs first)
        Router::setMiddlewarePriorities([
            'cors' => 10,
            'version' => 20,
            'json' => 30,
            'csp' => 40,
            'etag' => 50,
            'auth' => 60,
            'api_key' => 65,
            'throttle' => 70,
            'audit' => 80,
            'metrics' => 90,
            'idempotency' => 100,
            'csrf' => 110,
        ]);

        $userModelClass = (string) \Siro\Core\Env::get('USER_MODEL_CLASS', 'App\\Models\\User');
        if (class_exists($userModelClass) && is_subclass_of($userModelClass, \Siro\Core\Model::class)) {
            $container->bind('auth.provider', function () use ($userModelClass) {
                return new \Siro\Core\Auth\ModelUserProvider($userModelClass);
            });
        }
    }

    public function router(): Router
    {
        return $this->router;
    }

    private function discoverPackageProviders(): void
    {
        $installedFile = $this
            ->basePath . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'composer' . DIRECTORY_SEPARATOR .
            'installed.json';

        if (!file_exists($installedFile)) {
            return;
        }

        $contents = file_get_contents($installedFile);
        if ($contents === false) {
            return;
        }

        // Fast path (boot F-B): composer serializes provider metadata as
        // "extra": {"siro": {"providers": [...]}}. If the literal key
        // "siro" never appears, no package can declare a provider, so
        // parsing the whole installed.json (300+ KB) on every boot is pure
        // waste. A false positive only costs one full parse, as before;
        // a false negative cannot happen — composer always writes the key
        // exactly as "siro" (a package *name* containing "siro" does not
        // match, because the check requires the surrounding quotes).
        if (!str_contains($contents, '"siro"')) {
            return;
        }

        $data = json_decode($contents, true);
        if (!is_array($data) || !isset($data['packages']) || !is_array($data['packages'])) {
            return;
        }

        foreach ($data['packages'] as $package) {
            if (!is_array($package)) {
                continue;
            }
            $extra = $package['extra'] ?? null;
            if (!is_array($extra)) {
                continue;
            }
            $siro = $extra['siro'] ?? null;
            if (!is_array($siro)) {
                continue;
            }
            $providers = $siro['providers'] ?? null;
            if (!is_array($providers)) {
                continue;
            }

            foreach ($providers as $providerClass) {
                if (!is_string($providerClass) || $providerClass === '' || !class_exists($providerClass)) {
                    continue;
                }
                $provider = new $providerClass();
                if (method_exists($provider, 'register')) {
                    $provider->register($this);
                }
            }
        }
    }

    public function loadRoutes(string $routesFile): void
    {
        $app = $this;
        $router = $this->router;
        // Bind the Route facade to this App's router before the file is
        // required: route files using only Route::get()/post() (the
        // documented style) must land on the router this App dispatches
        // (H8). loadRoutes() is the single place route files are loaded,
        // so this also covers callers that load routes without boot().
        Route::setRouter($this->router);
        // Route files may use any of the three context variables the
        // framework documents: $app / $router (HTTP routes) and
        // $schedule (routes/schedule.php, see ScheduleRunCommand).
        // loadRoutes() is called with EVERY file in routes/*.php by
        // MakeOpenApiCommand / ApiContractCommand, so a schedule file
        // that calls $schedule->command(...) must not fatal here with
        // "Call to a member function command() on null" (S-07).
        $schedule = new Schedule();

        $cacheFile = $this->basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR
            . 'framework' . DIRECTORY_SEPARATOR . 'routes.php';
        if (is_file($cacheFile) && $router->loadFromCache($cacheFile)) {
            $routes = $router->getRoutes();
            if ($routes !== []) {
                if ($this->debug) {
                    Logger::debug('Routes loaded from cache');
                }
                return;
            }
        }

        require $routesFile;
    }

    /** @return array<string, mixed>|null */
    public static function isDown(): ?array
    {
        $basePath = '';
        if (defined('SIRO_BASE_PATH') && is_string(SIRO_BASE_PATH)) {
            $basePath = SIRO_BASE_PATH;
        } elseif (defined('BASE_PATH') && is_string(BASE_PATH)) {
            $basePath = BASE_PATH;
        } else {
            $basePath = (string) dirname(__DIR__);
        }
        $file = $basePath . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'framework' . DIRECTORY_SEPARATOR .
            'down';
        if (!file_exists($file)) {
            return null;
        }
        $contents = file_get_contents($file);
        $data = is_string($contents) ? json_decode($contents, true) : null;
        /** @var array<string, mixed>|null $data */
        $result = is_array($data) ? $data : null;
        if ($result !== null && isset($result['message']) && is_string($result['message'])) {
            $result['message'] = htmlspecialchars($result['message'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        return $result;
    }

    /**
     * Sub-millisecond request dispatch with automatic profiling in debug mode.
     */
    public function run(): void
    {
        Response::enableDebug($this->debug);
        // Per-request sampling decision (boot is once per worker under
        // FrankenPHP/RoadRunner, so this cannot live in boot()).
        $this->traceActive = $this->traceEnabled
            && TraceSampler::shouldSample($this->traceSampleRate);
        if ($this->traceEnabled && !$this->queryCaptureExplicitOn) {
            Database::enableQueryCapture($this->traceActive);
        }
        Cache::resetRequestState();
        $requestStartedAt = microtime(true);
        $method = 'GET';
        $path = '/';
        $status = 500;
        $request = null;
        // W3C Trace Context: accept incoming, propagate outgoing
        $incomingTraceparent = isset($_SERVER['HTTP_TRACEPARENT']) && is_string($_SERVER['HTTP_TRACEPARENT']) ?
            $_SERVER['HTTP_TRACEPARENT'] : '';
        $traceIdRaw = bin2hex(random_bytes(16));
        $traceId = 'siro_' . $traceIdRaw;
        $spanId = bin2hex(random_bytes(8));

        if (preg_match('/^[0-9a-f]{2}-([0-9a-f]{32})-[0-9a-f]{16}-[0-9a-f]{2}$/', $incomingTraceparent, $m) === 1) {
            $traceIdRaw = $m[1];
            $traceId = 'siro_' . $traceIdRaw;
            $traceparent = sprintf('00-%s-%s-01', $traceIdRaw, $spanId);
        } else {
            $traceparent = sprintf('00-%s-%s-01', $traceIdRaw, $spanId);
        }

        Response::setRequestMeta($traceId, $requestStartedAt);

        // Reset per-request state (required for long-running workers where
        // statics survive across requests: FrankenPHP, FPM workers, RoadRunner)
        TraceData::reset();
        // Captured queries are process-static: without a per-request reset
        // a long-running worker (php -S workers, FrankenPHP) leaks the
        // previous request's queries into this request's trace.
        Database::resetCapturedQueries();
        Request::resetCache();
        Http::clearCapturedCalls();
        Http::setCaptureEnabled(true);
        if ($this->traceActive) {
            $allHeaders = function_exists('getallheaders') ? getallheaders() : [];
            /** @var array<string, string> $allHeaders */
            TraceData::setRequestHeaders($allHeaders);
        }

        try {
            $request = Request::fromGlobals();
            $method = $request->method();
            $path = $request->path();

            // Capture request body for debug AFTER Request::fromGlobals().
            // The body stream is read-once, so it must only be consumed
            // through Request::rawBody(), never file_get_contents() directly.
            if ($this->traceActive) {
                TraceData::setRequestBody(Request::rawBody());
            }

            $maintenance = self::isDown();
            if ($maintenance !== null) {
                $allowedArr = $maintenance['allow'] ?? [];
                $allowed = is_array($allowedArr) ? $allowedArr : [];
                if (!in_array($request->ip(), $allowed, true)) {
                    $retryVal = $maintenance['retry'] ?? 60;
                    $retry = max(0, is_numeric($retryVal) ? (int) $retryVal : 60);
                    $msgVal = $maintenance['message'] ?? 'Under maintenance';
                    $resp = Response::error(is_string($msgVal) ? $msgVal : 'Under maintenance', 503);
                    $resp->header('Retry-After', (string) $retry)->header('X-Siro-Trace-Id', $traceId);
                    $resp->send();
                    $status = 503;
                    return;
                }
            }

            $this->detectLocale($request);

            $response = $this->router->dispatch($request);
            $status = $response->statusCode();
            $this->attachDebugMeta();
            if ($this->traceActive) {
                TraceData::setResponseBody((string) json_encode($response
                    ->payload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }

            // Always add security and trace headers
            $response->header('X-Siro-Trace-Id', $traceId)
                     ->header('X-Response-Time', (string) round((microtime(true) - $requestStartedAt) * 1000, 2))
                     ->header('traceparent', $traceparent);
            $response->send();
        } catch (ValidationException $e) {
            $this->attachDebugMeta();
            $errorResponse = ($request !== null && Response::wantsProblemDetails($request))
                ? Response::fromException($e, $request)
                : $e->toResponse();
            $status = $errorResponse->statusCode();
            if ($this->traceActive) {
                TraceData::setResponseBody((string) json_encode($errorResponse
                    ->payload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                TraceData::setException($e::class, $e->getMessage());
            }
            $errorResponse->header('X-Siro-Trace-Id', $traceId)->send();
        } catch (MalformedBodyException $e) {
            $this->attachDebugMeta();
            $errorResponse = ($request !== null && Response::wantsProblemDetails($request))
                ? Response::fromException($e, $request)
                : $e->toResponse();
            $status = $errorResponse->statusCode();
            if ($this->traceActive) {
                TraceData::setResponseBody((string) json_encode($errorResponse
                    ->payload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                TraceData::setException($e::class, $e->getMessage());
            }
            $errorResponse->header('X-Siro-Trace-Id', $traceId)->send();
        } catch (AuthorizationException $e) {
            $this->attachDebugMeta();
            $errorResponse = ($request !== null && Response::wantsProblemDetails($request))
                ? Response::fromException($e, $request)
                : $e->toResponse();
            $status = $errorResponse->statusCode();
            if ($this->traceActive) {
                TraceData::setResponseBody((string) json_encode($errorResponse
                    ->payload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                TraceData::setException($e::class, $e->getMessage());
            }
            $errorResponse->header('X-Siro-Trace-Id', $traceId)->send();
        } catch (ModelNotFoundException $e) {
            $this->attachDebugMeta();
            $status = 404;
            $errorResponse = ($request !== null && Response::wantsProblemDetails($request))
                ? Response::fromException($e, $request)
                : Response::error($e->getMessage(), 404);
            if ($this->traceActive) {
                TraceData::setResponseBody((string) json_encode($errorResponse
                    ->payload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                TraceData::setException($e::class, $e->getMessage());
            }
            $errorResponse->header('X-Siro-Trace-Id', $traceId)->send();
        } catch (Throwable $e) {
            Logger::error($e);
            $errors = [];
            if ($this->showDebugTrace) {
                $errors = ['error_id' => $traceId];
            }
            if (
                $request !== null
                && class_exists(\App\Exceptions\Handler::class)
                && is_subclass_of(\App\Exceptions\Handler::class, \Siro\Core\ExceptionHandlerInterface::class)
            ) {
                /** @var Response $errorResponse */
                $errorResponse = \App\Exceptions\Handler::handle($e, $request);
            } elseif ($request !== null && Response::wantsProblemDetails($request)) {
                $this->attachDebugMeta();
                $errorResponse = Response::fromException($e, $request);
            } else {
                $this->attachDebugMeta();
                $errorResponse = Response::error('Internal Server Error', 500, $errors);
            }
            $status = $errorResponse->statusCode();
            if ($this->traceActive) {
                TraceData::setResponseBody((string) json_encode($errorResponse
                    ->payload(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
                TraceData::setException($e::class, $e->getMessage());
            }
            $errorResponse->header('X-Siro-Trace-Id', $traceId)->send();
        } finally {
            $timeMs = (microtime(true) - $requestStartedAt) * 1000;
            $remoteAddr = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ?
                $_SERVER['REMOTE_ADDR'] : '';
            $userAgent = isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT']) ?
                $_SERVER['HTTP_USER_AGENT'] : '';
            Logger::request($method, $path, $status, $timeMs, $remoteAddr, $traceId, $userAgent);
            if ($timeMs > 100) {
                Logger::slowRequest($method, $path, $status, $timeMs);
            }

            // Write trace file for why/replay commands. Sampled-out
            // requests still write a basic trace on 5xx so errors are
            // never invisible just because sampling skipped the request.
            if ($this->traceActive || ($this->traceEnabled && $status >= 500)) {
                $host = isset($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] :
                    'localhost:8080';
                $traceData = [
                    'method' => $method,
                    'path' => $path,
                    'status' => $status,
                    'time_ms' => round($timeMs, 2),
                    'trace_id' => $traceId,
                    'ip' => $remoteAddr,
                    'user_agent' => $userAgent,
                    'host' => $host,
                    'timestamp' => date('c'),
                    // Microsecond request start: filemtime/timestamp have
                    // 1-second resolution, so "latest trace" was arbitrary
                    // when several requests landed in the same second.
                    'timestamp_us' => (int) round($requestStartedAt * 1000000),
                ];

                // Merge enriched trace data (middleware, queries, body, exception)
                foreach (TraceData::getAll() as $key => $value) {
                    $traceData[$key] = $value;
                }

                // Redact PII from trace data
                if (
                    isset($traceData['request_headers']) && is_array($traceData['request_headers']) &&
                    isset($traceData['request_headers']['authorization'])
                ) {
                    $traceData['request_headers']['authorization'] = '***REDACTED***';
                }
                if (isset($traceData['auth_header'])) {
                    $traceData['auth_header'] = '***REDACTED***';
                }
                if (isset($traceData['cookie'])) {
                    $traceData['cookie'] = '***REDACTED***';
                }
                if (isset($traceData['request_body']) && is_string($traceData['request_body'])) {
                    $sensitiveKeys = ['password', 'token', 'secret', 'key', 'otp', 'code', 'authorization',
                        'access_token', 'refresh_token', 'api_key', 'session_id'];
                    $body = json_decode($traceData['request_body'], true);
                    if (is_array($body)) {
                        $body = self::redactSensitiveKeys($body, $sensitiveKeys);
                        $traceData['request_body'] = (string) json_encode($body, JSON_UNESCAPED_UNICODE);
                    } else {
                        $redacted = preg_replace(
                            '/(password|token|secret|key|otp|code|access_token|refresh_token|api_key|session_id)=([^&' .
                                '\s]+)/i',
                            '$1=***REDACTED***',
                            $traceData['request_body']
                        );
                        // Also redact XML sensitive fields
                        $traceData['request_body'] = (string) preg_replace(
                            '/<(\/?)(' . implode('|', $sensitiveKeys) . ')([^>]*)>(.*?)<\/\2>/i',
                            '<$1$2$3>***REDACTED***</$2>',
                            $redacted ?? $traceData['request_body']
                        );
                    }
                }

                // Merge captured SQL queries from Database
                if (class_exists(Database::class)) {
                    $captured = Database::getCapturedQueries();
                    if ($captured !== []) {
                        $traceData['queries'] = array_map(function (array $q): array {
                            return [
                                'sql' => $q['sql'],
                                'bindings' => self::summarizeBindings($q['bindings']),
                                'time_ms' => $q['time_ms'],
                                'rows' => $q['rows'],
                            ];
                        }, $captured);
                    }
                }

                // Merge captured outbound HTTP calls
                $httpCalls = Http::getCapturedCalls();
                if ($httpCalls !== []) {
                    $traceData['outbound_http'] = $httpCalls;
                }

                Logger::trace($traceId, $traceData);
            }

            // Always reset HTTP capture state — outside debug check
            Http::clearCapturedCalls();
            Http::setCaptureEnabled(false);

            Model::clearIdentityMap();
            $bootTimeMs = ($this->startedAt > 0) ? (microtime(true) - $this->startedAt) * 1000 : 0;
            if ($this->debug && $bootTimeMs > self::BOOT_THRESHOLD_MS) {
                Logger::debug("Boot time exceeded threshold: " . round($bootTimeMs, 2) . "ms");
            }
        }
    }

    /**
     * Binding summary safe to store in a trace: numbers/bools/null keep
     * their value (ids are the useful debugging signal), strings are
     * reduced to type+length so a secret bound as a parameter can never
     * land in the trace file.
     *
     * @param array<int|string, mixed> $bindings
     * @return array<int|string, mixed>
     */
    public static function summarizeBindings(array $bindings): array
    {
        $out = [];
        foreach ($bindings as $key => $value) {
            $out[$key] = match (true) {
                is_int($value), is_float($value), is_bool($value), $value === null => $value,
                is_string($value) => '[REDACTED string len=' . strlen($value) . ']',
                is_array($value) => '[array count=' . count($value) . ']',
                default => '[' . get_debug_type($value) . ']',
            };
        }
        return $out;
    }

    /**
     * @param array<mixed, mixed> $data
     * @param array<int, string> $sensitiveKeys
     * @return array<mixed, mixed>
     */
    private static function redactSensitiveKeys(array $data, array $sensitiveKeys): array
    {
        foreach ($data as $key => $value) {
            if (in_array(strtolower((string) $key), $sensitiveKeys, true)) {
                $data[$key] = '***REDACTED***';
            } elseif (is_array($value)) {
                $data[$key] = self::redactSensitiveKeys($value, $sensitiveKeys);
            }
        }
        return $data;
    }

    private function detectLocale(Request $request): void
    {
        $xLocale = (string) $request->header('x-locale', '');
        if ($xLocale !== '' && preg_match('/^[a-z]{2}([_-][a-z]{2})?$/i', $xLocale)) {
            Lang::setLocale(strtolower(substr($xLocale, 0, 2)));
            return;
        }
        $acceptLang = (string) $request->header('accept-language', '');
        if ($acceptLang !== '' && preg_match('/^([a-z]+)/i', $acceptLang, $matches)) {
            $locale = strtolower($matches[1]);
            if (is_dir(Lang::basePath() . DIRECTORY_SEPARATOR . $locale)) {
                Lang::setLocale($locale);
            }
        }
    }

    private function attachDebugMeta(): void
    {
        if (!$this->debug) {
            return;
        }
        $executionTimeMs = (microtime(true) - $this->startedAt) * 1000;
        $memoryUsageMb = memory_get_peak_usage(true) / 1024 / 1024;
        Response::setDebugMeta([
            'execution_time_ms' => round($executionTimeMs, 2),
            'memory_usage_mb' => round($memoryUsageMb, 2),
            'cache' => Cache::requestStatus(),
        ]);
    }

    /**
     * Kept for explicit validation (and its unit test). No longer called at
     * boot: JWT secrets are validated lazily at actual JWT use by
     * Auth\JWT::secret() (M23), so read-only commands work without a secret.
     *
     * @phpstan-ignore method.unused (invoked by ArchitectureFixesTest via reflection)
     */
    private function validateSecurityConfig(): void
    {
        $jwtSecret = (string) Env::get('JWT_SECRET', '');
        $lower = strtolower($jwtSecret);
        $looksLikePlaceholder = str_contains($lower, 'change_this')
            || str_contains($lower, 'please_set')
            || str_contains($lower, 'your_secret');

        if ($jwtSecret === '' || strlen($jwtSecret) < 32 || $looksLikePlaceholder) {
            throw new RuntimeException(
                'JWT_SECRET is missing or too weak. Must be at least 32 characters.'
            );
        }
    }

    /**
     * Graceful shutdown handler.
     * Flushes session, persists metrics, releases queue locks.
     * Call on SIGTERM/SIGINT for clean container/process termination.
     */
    public static function shutdown(): void
    {
        if (class_exists(Session::class)) {
            try {
                $session = Session::instance();
                if ($session->isStarted()) {
                    $session->save();
                }
            } catch (\Throwable) {
            }
        }

        if (class_exists(Cache::class)) {
            try {
                Cache::resetRequestState();
            } catch (\Throwable) {
            }
        }

        if (class_exists(\Siro\Core\Metrics::class)) {
            try {
                \Siro\Core\Metrics::persistNow();
            } catch (\Throwable) {
            }
        }
    }
}
