<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Siro\Core\Auth\JWT;
use Siro\Core\Container;
use Siro\Core\Database;
use Siro\Core\Env;
use Siro\Core\Metrics;
use Siro\Core\Middleware\AuthMiddleware;
use Siro\Core\Middleware\CsrfMiddleware;
use Siro\Core\Middleware\EtagMiddleware;
use Siro\Core\Middleware\MetricsMiddleware;
use Siro\Core\Request;
use Siro\Core\Response;
use Siro\Core\Session;

/**
 * Coverage for Middleware/AuthMiddleware (scalar user attributes, container
 * user model), CsrfMiddleware (stateless fallback wiring), EtagMiddleware
 * (non-2xx / file responses) and MetricsMiddleware (empty path segments).
 */
final class CoverageLaneDMiddlewareTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Env::reset();
        $jwtSecret = 'test_jwt_secret_key_32_chars_long_for_tests_ok';
        $_ENV['JWT_SECRET'] = $jwtSecret;
        putenv('JWT_SECRET=' . $jwtSecret);
        Database::purgeAll();
        Database::configure([
            'driver' => 'sqlite',
            'database' => ':memory:',
            'slow_query_threshold' => 500,
        ]);
        Database::execute('CREATE TABLE cov_lane_d_users (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name INTEGER,
            email TEXT,
            role TEXT DEFAULT "user",
            status INTEGER DEFAULT 1,
            token_version INTEGER DEFAULT 1,
            created_at INTEGER,
            avatar TEXT
        )');
        Database::table('cov_lane_d_users')->insert([
            'id' => 1,
            'name' => 123,
            'email' => 'a@test.com',
            'role' => 'admin',
            'status' => 1,
            'token_version' => 1,
            'created_at' => 20240101,
            'avatar' => 'a.png',
        ]);
        putenv('AUTH_USER_MODEL=' . CovLaneDAuthUser::class);
        $_ENV['AUTH_USER_MODEL'] = CovLaneDAuthUser::class;
        Session::setInstance(null);
        Metrics::reset();
    }

    protected function tearDown(): void
    {
        Database::purgeAll();
        putenv('JWT_SECRET');
        putenv('AUTH_USER_MODEL');
        unset($_ENV['JWT_SECRET'], $_ENV['AUTH_USER_MODEL']);
        Container::setInstance(null);
        Session::setInstance(null);
        unset($_COOKIE['csrf_token']);
        Metrics::reset();
        parent::tearDown();
    }

    private function authRequest(string $token): Request
    {
        return new Request('GET', '/api/protected', [], ['Authorization' => 'Bearer ' . $token]);
    }

    public function testZeroSubjectReturns401(): void
    {
        $now = time();
        $token = JWT::encode([
            'sub' => 0, 'ver' => 1, 'iat' => $now, 'exp' => $now + 3600,
            'type' => 'access', 'jti' => bin2hex(random_bytes(16)),
        ]);
        $mw = new AuthMiddleware();
        $response = $mw->handle($this->authRequest($token), fn () => Response::success());
        $this->assertSame(401, $response->statusCode());
    }

    public function testZeroTokenVersionReturns401(): void
    {
        $now = time();
        $token = JWT::encode([
            'sub' => 1, 'ver' => 0, 'iat' => $now, 'exp' => $now + 3600,
            'type' => 'access', 'jti' => bin2hex(random_bytes(16)),
        ]);
        $mw = new AuthMiddleware();
        $response = $mw->handle($this->authRequest($token), fn () => Response::success());
        $this->assertSame(401, $response->statusCode());
    }

    public function testNonStringScalarAttributesAreCoerced(): void
    {
        $token = JWT::encodeAccess(1, 1);
        $mw = new AuthMiddleware();
        $seenUser = null;
        $response = $mw->handle($this->authRequest($token), function (Request $req) use (&$seenUser) {
            $seenUser = $req->user();
            return Response::success();
        });
        $this->assertSame(200, $response->statusCode());
        $this->assertIsArray($seenUser);
        // name is an INTEGER in the row: coerced to string.
        $this->assertSame('123', $seenUser['name']);
        // status is hidden from toArray(): the middleware defaults it to 0.
        $this->assertSame(0, $seenUser['status']);
        // created_at is an INTEGER in the row: coerced to string.
        $this->assertSame('20240101', $seenUser['created_at']);
        $this->assertSame('a@test.com', $seenUser['email']);
        $this->assertSame('admin', $seenUser['role']);
        $this->assertSame(1, $seenUser['token_version']);
    }

    public function testContainerBoundUserModelIsUsed(): void
    {
        putenv('AUTH_USER_MODEL');
        unset($_ENV['AUTH_USER_MODEL']);
        Container::getInstance()->instance('user.model', new CovLaneDAuthUser());

        $token = JWT::encodeAccess(1, 1);
        $mw = new AuthMiddleware();
        $called = false;
        $response = $mw->handle($this->authRequest($token), function () use (&$called) {
            $called = true;
            return Response::success();
        });
        $this->assertTrue($called);
        $this->assertSame(200, $response->statusCode());
    }

    public function testEtagSkippedForNon2xxResponses(): void
    {
        $mw = new EtagMiddleware();
        $response = $mw->handle(
            new Request('GET', '/api/missing'),
            fn () => Response::error('Not Found', 404)
        );
        $this->assertSame(404, $response->statusCode());
        $this->assertNull($response->getHeader('ETag'));
    }

    public function testEtagSkippedForFileResponses(): void
    {
        // Response::file() only serves files inside the project directory.
        $file = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'cov-lane-d-etag.txt';
        file_put_contents($file, 'file-body');
        try {
            $mw = new EtagMiddleware();
            $response = $mw->handle(
                new Request('GET', '/dl'),
                fn () => Response::file($file, 'text/plain')
            );
            $this->assertTrue($response->isFileResponse());
            $this->assertNull($response->getHeader('ETag'));
        } finally {
            @unlink($file);
        }
    }

    public function testEtagMatchesReturn304(): void
    {
        $mw = new EtagMiddleware();
        $first = $mw->handle(new Request('GET', '/api/x'), fn () => Response::success(['a' => 1]));
        $etag = $first->getHeader('ETag');
        $this->assertNotNull($etag);
        $second = $mw->handle(
            new Request('GET', '/api/x', [], ['if-none-match' => $etag]),
            fn () => Response::success(['a' => 1])
        );
        $this->assertSame(304, $second->statusCode());
    }

    public function testMetricsRootPathNormalizesEmptySegments(): void
    {
        $mw = new MetricsMiddleware();
        $response = $mw->handle(new Request('GET', '/'), fn () => Response::success());
        $this->assertSame(200, $response->statusCode());
        $export = Metrics::export();
        $this->assertStringContainsString('path="/"', $export);
        $this->assertStringContainsString('http_requests_total', $export);
    }

    public function testMetricsNormalizesUuidAndHashSegments(): void
    {
        $mw = new MetricsMiddleware();
        $mw->handle(
            new Request('GET', '/users/123e4567-e89b-12d3-a456-426614174000'),
            fn () => Response::success()
        );
        $mw->handle(
            new Request('GET', '/files/0123456789abcdef0123456789abcdef'),
            fn () => Response::success()
        );
        $export = Metrics::export();
        $this->assertStringContainsString('path="/users/{uuid}"', $export);
        $this->assertStringContainsString('path="/files/{hash}"', $export);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCsrfStatelessFallbackRejectsWithoutCookie(): void
    {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_cov_lane_d_csrf_' . uniqid('', true);
        mkdir($tmp, 0777, true);
        // 'storage' is a file, so the session cannot start: the middleware
        // must fall through to the double-submit-cookie fallback.
        file_put_contents($tmp . DIRECTORY_SEPARATOR . 'storage', 'not a directory');
        define('BASE_PATH', $tmp);
        unset($_COOKIE['csrf_token']);
        // Mirror the HTTP runtime (public/index.php): warnings become
        // exceptions, so the session's failed mkdir throws and the
        // middleware falls through to the stateless double-submit path.
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        $mw = new CsrfMiddleware();
        $request = new Request('POST', '/api/x', [], [], ['x' => '1']);
        $response = $mw->handle($request, fn () => Response::success());
        restore_error_handler();
        $this->assertSame(419, $response->statusCode());
        $this->assertStringContainsString('CSRF token missing', (string) json_encode($response->payload()));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCsrfStatelessFallbackPassesWithMatchingCookieAndHeader(): void
    {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_cov_lane_d_csrf_' . uniqid('', true);
        mkdir($tmp, 0777, true);
        file_put_contents($tmp . DIRECTORY_SEPARATOR . 'storage', 'not a directory');
        define('BASE_PATH', $tmp);
        $token = bin2hex(random_bytes(32));
        $_COOKIE['csrf_token'] = $token;
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        $mw = new CsrfMiddleware();
        $request = new Request('POST', '/api/x', [], ['X-CSRF-TOKEN' => $token], ['x' => '1']);
        $called = false;
        $response = $mw->handle($request, function () use (&$called) {
            $called = true;
            return Response::success();
        });
        restore_error_handler();
        $this->assertTrue($called);
        $this->assertSame(200, $response->statusCode());
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCsrfStatelessFallbackRejectsMismatchedHeader(): void
    {
        $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_cov_lane_d_csrf_' . uniqid('', true);
        mkdir($tmp, 0777, true);
        file_put_contents($tmp . DIRECTORY_SEPARATOR . 'storage', 'not a directory');
        define('BASE_PATH', $tmp);
        $_COOKIE['csrf_token'] = bin2hex(random_bytes(32));
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });

        $mw = new CsrfMiddleware();
        $request = new Request('POST', '/api/x', [], ['X-CSRF-TOKEN' => bin2hex(random_bytes(32))], ['x' => '1']);
        $response = $mw->handle($request, fn () => Response::success());
        restore_error_handler();
        $this->assertSame(419, $response->statusCode());
        $this->assertStringContainsString('CSRF token mismatch', (string) json_encode($response->payload()));
    }
}
