<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Siro\Core\Cache\CacheInstance;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\Middleware\ThrottleMiddleware;

/**
 * Coverage for Middleware/ThrottleMiddleware: the Redis path (real Redis),
 * degenerate counter state (fake Redis client), and the file fallback
 * (disabled / fail-open / fail-closed / storage failures).
 */
final class CoverageLaneDThrottleTest extends TestCase
{
    private string $rateDir = '';

    private string $prefix = '';

    /** @var array<string, string|false|null> */
    private array $savedEnv = [];

    /** @var array<string, string|false|null> */
    private array $savedServerEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedEnv = [];
        $this->savedServerEnv = [];
        foreach (
            [
            'THROTTLE_FALLBACK',
            'REDIS_PORT',
            'REDIS_PREFIX',
            'REDIS_HOST',
            'REDIS_DB',
            'REDIS_PASSWORD',
            ] as $key
        ) {
            $this->savedEnv[$key] = $_ENV[$key] ?? null;
            $this->savedServerEnv[$key] = getenv($key);
        }
        $this->prefix = 'siro:cov-lane-d:' . uniqid('', true) . ':';
        $_ENV['REDIS_PREFIX'] = $this->prefix;
        putenv('REDIS_PREFIX=' . $this->prefix);
        $this->rateDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'rate_limit';
        $this->cleanRateFiles();
        self::resetSharedRedis();
        ThrottleMiddleware::reset();
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            if ($value === null) {
                unset($_ENV[$key]);
            } else {
                $_ENV[$key] = $value;
            }
        }
        foreach ($this->savedServerEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
        $this->cleanRateFiles();
        self::resetSharedRedis();
        ThrottleMiddleware::reset();
        parent::tearDown();
    }

    private static function resetSharedRedis(): void
    {
        $ref = new \ReflectionClass(CacheInstance::class);
        $prop = $ref->getProperty('sharedRedis');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        $pidProp = $ref->getProperty('sharedRedisPid');
        $pidProp->setAccessible(true);
        $pidProp->setValue(null, null);
    }

    private function cleanRateFiles(): void
    {
        if (is_dir($this->rateDir)) {
            foreach (glob($this->rateDir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $f) {
                @unlink($f);
            }
        }
    }

    private function makeRequest(string $ip = '127.0.0.1', string $path = '/api/test', ?array $user = null): Request
    {
        $request = new Request('GET', $path, [], ['X-Forwarded-For' => $ip], [], $ip);
        if ($user !== null) {
            $request->setUser($user);
        }
        return $request;
    }

    private function redisAvailable(): bool
    {
        try {
            $r = new \Redis();
            return (bool) $r->connect('127.0.0.1', 6379, 1);
        } catch (\Throwable) {
            return false;
        }
    }

    /** Point the middleware at the live local Redis. */
    private function useLiveRedis(): void
    {
        unset($_ENV['REDIS_PORT']);
        putenv('REDIS_PORT');
        self::resetSharedRedis();
    }

    /** Point the middleware at a dead port so it falls back. */
    private function useDeadRedis(): void
    {
        $_ENV['REDIS_PORT'] = '1';
        putenv('REDIS_PORT=1');
        self::resetSharedRedis();
    }

    public function testDefineValidationAndSuccess(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ThrottleMiddleware::define('', 10);
        $this->fail('Empty limiter name must throw');
    }

    public function testDefineRejectsBadLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ThrottleMiddleware::define('x', 0);
    }

    public function testDefineRejectsBadWindow(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ThrottleMiddleware::define('x', 10, 0);
    }

    public function testDefineRejectsBadKeyStrategy(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ThrottleMiddleware::define('x', 10, 1, 'bogus');
    }

    public function testDefineStoresLimiterAndPlanMapping(): void
    {
        ThrottleMiddleware::define('cov-api', 10, 2, 'user');
        ThrottleMiddleware::definePlan('gold', 'cov-api');
        $this->assertSame(10, ThrottleMiddleware::getLimiter('cov-api')['limit']);
        $this->assertSame(2, ThrottleMiddleware::getLimiter('cov-api')['minutes']);
        $this->assertSame('user', ThrottleMiddleware::getLimiter('cov-api')['key']);
        $this->assertSame(['gold' => 'cov-api'], ThrottleMiddleware::planLimiters());
        $this->assertArrayHasKey('cov-api', ThrottleMiddleware::limiters());
    }

    public function testDefinePlanRejectsEmptyNames(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ThrottleMiddleware::definePlan('', 'x');
    }

    public function testUndefinedNamedLimiterThrows(): void
    {
        $this->useDeadRedis();
        $mw = new ThrottleMiddleware();
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/not defined/');
        $mw->handle($this->makeRequest(), fn () => Response::success(), 'no-such-limiter');
    }

    public function testRedisUnderLimitPassesWithHeaders(): void
    {
        if (!$this->redisAvailable()) {
            $this->markTestSkipped('Redis not available');
        }
        $this->useLiveRedis();
        $mw = new ThrottleMiddleware();
        $called = false;
        $response = $mw->handle($this->makeRequest('10.9.0.1'), function () use (&$called) {
            $called = true;
            return Response::success();
        }, 100, 1);
        $this->assertTrue($called);
        $this->assertSame(200, $response->statusCode());
        $headers = $response->headers();
        $this->assertSame('100', $headers['X-RateLimit-Limit']);
        $this->assertSame('99', $headers['X-RateLimit-Remaining']);
        $this->assertArrayHasKey('X-RateLimit-Reset', $headers);
        $this->assertArrayHasKey('Retry-After', $headers);
    }

    public function testRedisBlocksOverLimit(): void
    {
        if (!$this->redisAvailable()) {
            $this->markTestSkipped('Redis not available');
        }
        $this->useLiveRedis();
        ThrottleMiddleware::define('cov-small', 2, 1, 'ip');
        $mw = new ThrottleMiddleware();
        $next = fn () => Response::success();
        $this->assertSame(200, $mw->handle($this->makeRequest('10.9.0.2'), $next, 'cov-small')->statusCode());
        $this->assertSame(200, $mw->handle($this->makeRequest('10.9.0.2'), $next, 'cov-small')->statusCode());
        $blocked = $mw->handle($this->makeRequest('10.9.0.2'), $next, 'cov-small');
        $this->assertSame(429, $blocked->statusCode());
        $this->assertSame('0', $blocked->headers()['X-RateLimit-Remaining']);
        $this->assertStringContainsString('Max 2 requests', (string) json_encode($blocked->payload()));
    }

    public function testRedisUserKeyStrategyIsolatesUsers(): void
    {
        if (!$this->redisAvailable()) {
            $this->markTestSkipped('Redis not available');
        }
        $this->useLiveRedis();
        ThrottleMiddleware::define('cov-user', 1, 1, 'user');
        $mw = new ThrottleMiddleware();
        $next = fn () => Response::success();
        $first = $mw->handle($this->makeRequest('10.9.0.3', '/api/u', ['id' => 42]), $next, 'cov-user');
        $this->assertSame(200, $first->statusCode());
        $second = $mw->handle($this->makeRequest('10.9.0.3', '/api/u', ['id' => 42]), $next, 'cov-user');
        $this->assertSame(429, $second->statusCode());
        // A different user id has its own counter.
        $other = $mw->handle($this->makeRequest('10.9.0.3', '/api/u', ['id' => 43]), $next, 'cov-user');
        $this->assertSame(200, $other->statusCode());
    }

    public function testRedisCallableKeyStrategyAndFallbackToIp(): void
    {
        if (!$this->redisAvailable()) {
            $this->markTestSkipped('Redis not available');
        }
        $this->useLiveRedis();
        ThrottleMiddleware::define('cov-tenant', 1, 1, static fn (Request $r): string => 'tenant-x');
        $mw = new ThrottleMiddleware();
        $next = fn () => Response::success();
        $this->assertSame(200, $mw->handle($this->makeRequest('10.9.0.4'), $next, 'cov-tenant')->statusCode());
        // Same tenant key from a different IP is still blocked.
        $this->assertSame(429, $mw->handle($this->makeRequest('10.9.0.5'), $next, 'cov-tenant')->statusCode());

        // A resolver returning a non-string falls back to the client IP.
        ThrottleMiddleware::define('cov-badkey', 1, 1, static fn (Request $r): mixed => null);
        $this->assertSame(200, $mw->handle($this->makeRequest('10.9.0.6'), $next, 'cov-badkey')->statusCode());
        $this->assertSame(200, $mw->handle($this->makeRequest('10.9.0.7'), $next, 'cov-badkey')->statusCode());
    }

    public function testRedisPlanMappingSelectsMappedLimiter(): void
    {
        if (!$this->redisAvailable()) {
            $this->markTestSkipped('Redis not available');
        }
        $this->useLiveRedis();
        ThrottleMiddleware::define('cov-base', 100, 1, 'ip');
        ThrottleMiddleware::define('cov-gold', 1, 1, 'ip');
        ThrottleMiddleware::definePlan('gold', 'cov-gold');
        $mw = new ThrottleMiddleware();
        $next = fn () => Response::success();
        $goldUser = ['id' => 7, 'plan' => 'gold'];
        $this->assertSame(200, $mw->handle($this->makeRequest('10.9.0.8', '/api/p', $goldUser), $next, 'cov-base')
            ->statusCode());
        $this->assertSame(429, $mw->handle($this->makeRequest('10.9.0.8', '/api/p', $goldUser), $next, 'cov-base')
            ->statusCode());
        // A user without the mapped plan still uses the base limiter.
        $plainUser = ['id' => 8, 'plan' => 'free'];
        $this->assertSame(200, $mw->handle($this->makeRequest('10.9.0.9', '/api/p', $plainUser), $next, 'cov-base')
            ->statusCode());
    }

    public function testRedisDegenerateCounterFallsBackToFile(): void
    {
        $_ENV['THROTTLE_FALLBACK'] = 'file';
        putenv('THROTTLE_FALLBACK=file');
        $fake = new CovLaneDFakeEvalRedis();
        $fake->evalResult = [0, 0];
        $this->injectSharedRedis($fake);

        $mw = new ThrottleMiddleware();
        $called = false;
        $response = $mw->handle($this->makeRequest('10.9.1.1'), function () use (&$called) {
            $called = true;
            return Response::success();
        }, 5, 1);
        $this->assertTrue($called);
        $this->assertSame(200, $response->statusCode());
        $this->assertNotEmpty(glob($this->rateDir . DIRECTORY_SEPARATOR . '*.json'));
    }

    public function testRedisEvalThrowableIsRethrown(): void
    {
        $fake = new CovLaneDFakeEvalRedis();
        $fake->evalThrowable = new RuntimeException('boom');
        $this->injectSharedRedis($fake);

        $mw = new ThrottleMiddleware();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('boom');
        $mw->handle($this->makeRequest('10.9.1.2'), fn () => Response::success(), 5, 1);
    }

    private function injectSharedRedis(\Redis $redis): void
    {
        $ref = new \ReflectionClass(CacheInstance::class);
        $prop = $ref->getProperty('sharedRedis');
        $prop->setAccessible(true);
        $prop->setValue(null, $redis);
        $pidProp = $ref->getProperty('sharedRedisPid');
        $pidProp->setAccessible(true);
        $pidProp->setValue(null, getmypid());
    }

    public function testFallbackDisabledPassesThrough(): void
    {
        $this->useDeadRedis();
        $_ENV['THROTTLE_FALLBACK'] = 'disabled';
        putenv('THROTTLE_FALLBACK=disabled');
        $mw = new ThrottleMiddleware();
        $called = false;
        $response = $mw->handle($this->makeRequest('10.9.2.1'), function () use (&$called) {
            $called = true;
            return Response::success();
        }, 1, 1);
        $this->assertTrue($called);
        $this->assertSame(200, $response->statusCode());
    }

    public function testFallbackFailOpenPassesThrough(): void
    {
        $this->useDeadRedis();
        $_ENV['THROTTLE_FALLBACK'] = 'fail_open';
        putenv('THROTTLE_FALLBACK=fail_open');
        $mw = new ThrottleMiddleware();
        $response = $mw->handle($this->makeRequest('10.9.2.2'), fn () => Response::success(), 1, 1);
        $this->assertSame(200, $response->statusCode());
    }

    public function testFallbackFailClosedReturns503(): void
    {
        $this->useDeadRedis();
        $_ENV['THROTTLE_FALLBACK'] = 'fail_closed';
        putenv('THROTTLE_FALLBACK=fail_closed');
        $mw = new ThrottleMiddleware();
        $response = $mw->handle($this->makeRequest('10.9.2.3'), fn () => Response::success(), 1, 1);
        $this->assertSame(503, $response->statusCode());
        $this->assertSame('unavailable', $response->headers()['X-RateLimit-Backend']);
        $this->assertSame('30', $response->headers()['Retry-After']);
        $this->assertSame('throttle_backend_unavailable', $response->payload()['meta']['error_code']);
    }

    public function testFileFallbackBlocksOverLimit(): void
    {
        $this->useDeadRedis();
        $_ENV['THROTTLE_FALLBACK'] = 'file';
        putenv('THROTTLE_FALLBACK=file');
        $mw = new ThrottleMiddleware();
        $next = fn () => Response::success();
        for ($i = 0; $i < 3; $i++) {
            $this->assertSame(200, $mw->handle($this->makeRequest('10.9.2.4'), $next, 3, 1)->statusCode());
        }
        $blocked = $mw->handle($this->makeRequest('10.9.2.4'), $next, 3, 1);
        $this->assertSame(429, $blocked->statusCode());
        $this->assertSame('0', $blocked->headers()['X-RateLimit-Remaining']);
        $this->assertArrayHasKey('Retry-After', $blocked->headers());
    }

    public function testFileFallbackNumericIdsShareOneCounter(): void
    {
        $this->useDeadRedis();
        $_ENV['THROTTLE_FALLBACK'] = 'file';
        putenv('THROTTLE_FALLBACK=file');
        $mw = new ThrottleMiddleware();
        $next = fn () => Response::success();
        for ($i = 0; $i < 2; $i++) {
            $this->assertSame(200, $mw->handle($this->makeRequest('10.9.2.5', '/api/users/111'), $next, 2, 1)
                ->statusCode());
        }
        // /api/users/222 normalizes to the same route, so it is blocked too.
        $this->assertSame(429, $mw->handle($this->makeRequest('10.9.2.5', '/api/users/222'), $next, 2, 1)
            ->statusCode());
    }

    public function testFileFallbackExpiredWindowResetsCounter(): void
    {
        $this->useDeadRedis();
        $_ENV['THROTTLE_FALLBACK'] = 'file';
        putenv('THROTTLE_FALLBACK=file');
        $key = sprintf('rate:%s:%s:%s', 'default', '10.9.2.6', rawurlencode('GET:/api/test'));
        $file = $this->rateDir . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
        if (!is_dir($this->rateDir)) {
            mkdir($this->rateDir, 0775, true);
        }
        file_put_contents($file, (string) json_encode([
            'count' => 99,
            'expires_at' => time() - 10,
            'limiter' => 'default',
            'limit' => 5,
        ]));
        $mw = new ThrottleMiddleware();
        $response = $mw->handle($this->makeRequest('10.9.2.6'), fn () => Response::success(), 5, 1);
        $this->assertSame(200, $response->statusCode());
        $this->assertSame('4', $response->headers()['X-RateLimit-Remaining']);
    }

    public function testFileFallbackCorruptStateFileIsIgnored(): void
    {
        $this->useDeadRedis();
        $_ENV['THROTTLE_FALLBACK'] = 'file';
        putenv('THROTTLE_FALLBACK=file');
        $key = sprintf('rate:%s:%s:%s', 'default', '10.9.2.7', rawurlencode('GET:/api/test'));
        $file = $this->rateDir . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
        if (!is_dir($this->rateDir)) {
            mkdir($this->rateDir, 0775, true);
        }
        file_put_contents($file, 'this is not json {{{');
        $mw = new ThrottleMiddleware();
        $response = $mw->handle($this->makeRequest('10.9.2.7'), fn () => Response::success(), 5, 1);
        $this->assertSame(200, $response->statusCode());
        $this->assertSame('4', $response->headers()['X-RateLimit-Remaining']);
    }

    public function testFileFallbackOwnStateErrorInNextReturns429(): void
    {
        $this->useDeadRedis();
        $_ENV['THROTTLE_FALLBACK'] = 'file';
        putenv('THROTTLE_FALLBACK=file');
        $mw = new ThrottleMiddleware();
        $response = $mw->handle($this->makeRequest('10.9.2.8'), static function (): never {
            throw new RuntimeException('Invalid rate limiter counter state.');
        }, 5, 1);
        $this->assertSame(429, $response->statusCode());
        $this->assertStringContainsString(
            'fallback processing failed',
            (string) json_encode($response->payload())
        );
    }

    public function testFileFallbackOtherErrorInNextIsRethrown(): void
    {
        $this->useDeadRedis();
        $_ENV['THROTTLE_FALLBACK'] = 'file';
        putenv('THROTTLE_FALLBACK=file');
        $mw = new ThrottleMiddleware();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('downstream boom');
        $mw->handle($this->makeRequest('10.9.2.9'), static function (): never {
            throw new RuntimeException('downstream boom');
        }, 5, 1);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSiroBasePathFallbackUsesSiroBasePath(): void
    {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_cov_lane_d_base_' . uniqid('', true);
        mkdir($tmp, 0777, true);
        define('SIRO_BASE_PATH', $tmp);
        $_ENV['THROTTLE_FALLBACK'] = 'file';
        putenv('THROTTLE_FALLBACK=file');
        $_ENV['REDIS_PORT'] = '1';
        putenv('REDIS_PORT=1');
        self::resetSharedRedis();
        ThrottleMiddleware::reset();

        $mw = new ThrottleMiddleware();
        $request = new Request('GET', '/api/test', [], [], [], '10.9.3.1');
        $response = $mw->handle($request, fn () => Response::success(), 5, 1);
        $this->assertSame(200, $response->statusCode());
        $rateDir = $tmp . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'rate_limit';
        $this->assertNotEmpty(glob($rateDir . DIRECTORY_SEPARATOR . '*.json'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testMkdirFailureReturns429(): void
    {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_cov_lane_d_mkdir_' . uniqid('', true);
        mkdir($tmp, 0777, true);
        // 'storage' is a file, so mkdir(storage/rate_limit) cannot succeed.
        file_put_contents($tmp . DIRECTORY_SEPARATOR . 'storage', 'not a directory');
        define('BASE_PATH', $tmp);
        $_ENV['THROTTLE_FALLBACK'] = 'file';
        putenv('THROTTLE_FALLBACK=file');
        $_ENV['REDIS_PORT'] = '1';
        putenv('REDIS_PORT=1');
        self::resetSharedRedis();
        ThrottleMiddleware::reset();

        $mw = new ThrottleMiddleware();
        $request = new Request('GET', '/api/test', [], [], [], '10.9.3.2');
        $response = $mw->handle($request, fn () => Response::success(), 5, 1);
        $this->assertSame(429, $response->statusCode());
        $this->assertStringContainsString(
            'Rate limiter storage unavailable',
            (string) json_encode($response->payload())
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testFopenFailureReturns429(): void
    {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_cov_lane_d_fopen_' . uniqid('', true);
        mkdir($tmp . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'rate_limit', 0777, true);
        define('BASE_PATH', $tmp);
        $_ENV['THROTTLE_FALLBACK'] = 'file';
        putenv('THROTTLE_FALLBACK=file');
        $_ENV['REDIS_PORT'] = '1';
        putenv('REDIS_PORT=1');
        self::resetSharedRedis();
        ThrottleMiddleware::reset();

        // Pre-create the exact counter file as a directory: fopen('c+') fails.
        $key = sprintf('rate:%s:%s:%s', 'default', '10.9.3.3', rawurlencode('GET:/api/test'));
        $rateFile = $tmp . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'rate_limit'
            . DIRECTORY_SEPARATOR . hash('sha256', $key) . '.json';
        mkdir($rateFile, 0777, true);

        $mw = new ThrottleMiddleware();
        $request = new Request('GET', '/api/test', [], [], [], '10.9.3.3');
        $response = $mw->handle($request, fn () => Response::success(), 5, 1);
        $this->assertSame(429, $response->statusCode());
        $this->assertStringContainsString(
            'fallback storage unavailable',
            (string) json_encode($response->payload())
        );
    }
}
