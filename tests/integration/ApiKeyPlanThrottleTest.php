<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Siro\Core\Auth\ApiKey;
use Siro\Core\Config;
use Siro\Core\Database;
use Siro\Core\Env;
use Siro\Core\Middleware\ApiKeyMiddleware;
use Siro\Core\Middleware\ThrottleMiddleware;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\Route;
use Siro\Core\Router;

/**
 * P0-6 (O4): plan tiering must persist in the database and ThrottleMiddleware
 * must read the plan from a real ApiKey row — not only from an in-memory
 * `definePlan()` mapping or a hand-built request user.
 *
 * The request flows through the real stack: ApiKeyMiddleware validates the
 * X-Api-Key header against SQLite, forwards the stored `plan` onto the
 * request, and ThrottleMiddleware (file fallback, no Redis) maps it to its
 * limiter.
 */
final class ApiKeyPlanThrottleTest extends TestCase
{
    private Router $router;
    private string $rateDir;

    protected function setUp(): void
    {
        parent::setUp();
        Config::reset();
        Env::reset();
        $_ENV['THROTTLE_FALLBACK'] = 'file';
        putenv('THROTTLE_FALLBACK=file');
        $_ENV['REDIS_PORT'] = '1';
        putenv('REDIS_PORT=1');
        // Drop any cached shared connection (see ThrottleMiddlewareMutationTest):
        // the dead port only takes effect if no earlier test cached a live one.
        $ref = new \ReflectionClass(\Siro\Core\Cache\CacheInstance::class);
        $prop = $ref->getProperty('sharedRedis');
        $prop->setAccessible(true);
        $prop->setValue(null, null);
        ThrottleMiddleware::reset();
        Router::resetStatic();
        Router::registerMiddlewareAlias('throttle', ThrottleMiddleware::class);
        Router::registerMiddlewareAlias('apikey', ApiKeyMiddleware::class);
        $this->router = new Router();
        Route::setRouter($this->router);
        Route::clearRoutes();

        Database::purgeAll();
        Database::configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'slow_query_threshold' => 500,
        ]);
        ApiKey::createTable();

        // Route limiter: 600/min. Partner-plan limiter: 2/min.
        ThrottleMiddleware::define('api', 600, 1);
        ThrottleMiddleware::define('partner', 2, 1);
        ThrottleMiddleware::definePlan('partner', 'partner');

        $this->router->get(
            '/api/data',
            fn () => Response::success(['ok' => true]),
            ['apikey', 'throttle:api']
        );

        $this->rateDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'rate_limit';
        $this->cleanRateFiles();
    }

    protected function tearDown(): void
    {
        putenv('REDIS_PORT');
        putenv('THROTTLE_FALLBACK');
        unset($_ENV['REDIS_PORT'], $_ENV['THROTTLE_FALLBACK']);
        $this->cleanRateFiles();
        ThrottleMiddleware::reset();
        Router::resetStatic();
        Database::purgeAll();
        parent::tearDown();
    }

    private function cleanRateFiles(): void
    {
        if (is_dir($this->rateDir)) {
            foreach (glob($this->rateDir . DIRECTORY_SEPARATOR . '*.json') as $f) {
                @unlink($f);
            }
        }
    }

    private function dispatch(?string $token, string $ip): Response
    {
        $headers = $token !== null ? ['X-Api-Key' => $token] : [];
        $request = new Request('GET', '/api/data', [], $headers, [], $ip);
        $response = $this->router->dispatch($request);
        $this->assertInstanceOf(Response::class, $response);
        return $response;
    }

    public function testPartnerPlanFromDatabaseUsesPartnerLimiter(): void
    {
        $key = ApiKey::create('Partner', 'read', 1, 0, 'partner');

        // Partner tier from the DB row: 2 requests/min, then 429.
        $this->assertSame(200, $this->dispatch($key['token'], '10.0.0.1')->statusCode());
        $this->assertSame(200, $this->dispatch($key['token'], '10.0.0.1')->statusCode());
        $blocked = $this->dispatch($key['token'], '10.0.0.1');
        $this->assertSame(429, $blocked->statusCode());
        // The 429 carries the partner limiter (2), not the route limiter (600).
        $this->assertSame('2', $blocked->getHeader('X-RateLimit-Limit'));
    }

    public function testFreePlanUsesRouteLimiter(): void
    {
        $key = ApiKey::create('Free', 'read', 1);

        $first = $this->dispatch($key['token'], '10.0.0.2');
        $this->assertSame(200, $first->statusCode());
        $this->assertSame('600', $first->getHeader('X-RateLimit-Limit'));
        // Well past the partner tier's 2/min — still 200 on the route limiter.
        $this->assertSame(200, $this->dispatch($key['token'], '10.0.0.2')->statusCode());
        $this->assertSame(200, $this->dispatch($key['token'], '10.0.0.2')->statusCode());
        $this->assertSame(200, $this->dispatch($key['token'], '10.0.0.2')->statusCode());
    }

    public function testSetPlanFlipsTierLive(): void
    {
        $key = ApiKey::create('Flip', 'read', 1);

        // Free: on the 600/min route limiter.
        $this->assertSame(200, $this->dispatch($key['token'], '10.0.0.3')->statusCode());
        $this->assertSame(200, $this->dispatch($key['token'], '10.0.0.3')->statusCode());

        // Flip the stored plan — the next requests must use the partner tier.
        $this->assertTrue(ApiKey::setPlan($key['token'], 'partner'));
        $this->assertSame(200, $this->dispatch($key['token'], '10.0.0.3')->statusCode());
        $this->assertSame(200, $this->dispatch($key['token'], '10.0.0.3')->statusCode());
        $blocked = $this->dispatch($key['token'], '10.0.0.3');
        $this->assertSame(429, $blocked->statusCode());
        $this->assertSame('2', $blocked->getHeader('X-RateLimit-Limit'));
    }

    public function testMissingOrInvalidKeyIs401(): void
    {
        $this->assertSame(401, $this->dispatch(null, '10.0.0.4')->statusCode());
        $this->assertSame(401, $this->dispatch('not-a-real-key', '10.0.0.4')->statusCode());
    }
}
