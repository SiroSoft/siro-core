<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Siro\Core\Auth\AuthGuard;
use Siro\Core\Auth\JWT;
use Siro\Core\Auth\UserProvider;
use Siro\Core\Container;
use Siro\Core\Env;
use Siro\Core\Request;

/**
 * Regression tests for audit finding H5: AuthGuard accepted REFRESH tokens
 * as access tokens (resolve() checked only the token version, never the
 * token type). A refresh token must never authenticate a request via
 * AuthGuard / Request::user().
 */
final class AuthGuardRefreshTokenTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Env::reset();
        Container::setInstance(new Container());
        AuthGuard::setInstance(null);
        $_ENV['JWT_SECRET'] = 'test_jwt_secret_key_for_unit_tests_32_chars_long!!';
        putenv('JWT_SECRET=test_jwt_secret_key_for_unit_tests_32_chars_long!!');
        putenv('JWT_KEY_VERSION=1');
        putenv('JWT_ALGORITHM=HS256');
        JWT::reset();
    }

    protected function tearDown(): void
    {
        Container::setInstance(null);
        AuthGuard::setInstance(null);
        JWT::reset();
        putenv('JWT_SECRET');
        putenv('JWT_KEY_VERSION');
        putenv('JWT_ALGORITHM');
        Env::reset();
        parent::tearDown();
    }

    /** Stub provider returning a user whose token_version matches the token. */
    private function bindStubProvider(int $tokenVersion = 1): void
    {
        $provider = new class ($tokenVersion) implements UserProvider {
            public function __construct(private readonly int $version)
            {
            }

            public function retrieveById(int $id): ?array
            {
                return ['id' => $id, 'token_version' => $this->version, 'role' => 'user'];
            }

            public function retrieveByCredentials(array $credentials): ?array
            {
                return null;
            }

            public function validateCredentials(array $user, string $password): bool
            {
                return true;
            }
        };
        Container::getInstance()->instance('auth.provider', $provider);
    }

    private function requestWithToken(string $token): Request
    {
        return new Request('GET', '/', [], ['authorization' => 'Bearer ' . $token]);
    }

    public function testResolveRejectsRefreshToken(): void
    {
        $this->bindStubProvider(1);

        // Audit reproduction: encodeRefresh(7, 1) + stub provider.
        $refreshToken = JWT::encodeRefresh(7, 1);
        $guard = new AuthGuard();
        $user = $guard->resolve($this->requestWithToken($refreshToken));

        $this->assertNull($user, 'A refresh token must not authenticate via AuthGuard.');
        $this->assertFalse($guard->check());
        $this->assertNull($guard->user());
    }

    public function testResolveAcceptsAccessToken(): void
    {
        $this->bindStubProvider(1);

        $accessToken = JWT::encodeAccess(7, 1);
        $guard = new AuthGuard();
        $user = $guard->resolve($this->requestWithToken($accessToken));

        $this->assertNotNull($user);
        $this->assertSame(7, $user['id']);
        $this->assertSame('access', $user['claims']['type']);
        $this->assertTrue($guard->check());
    }

    public function testResolveRejectsTokenWithoutTypeClaim(): void
    {
        $this->bindStubProvider(1);

        // No 'type' claim at all. JWT::decode() already rejects such tokens
        // (type must be 'access' or 'refresh'); this test locks that in at
        // the AuthGuard level. The codebase issues no typeless tokens:
        // encodeAccess()/encodeRefresh() always set 'type'.
        $token = JWT::encode([
            'sub' => 7, 'ver' => 1,
            'iat' => time(), 'exp' => time() + 3600,
            'jti' => 'typeless-guard',
        ]);
        $guard = new AuthGuard();

        $this->assertNull($guard->resolve($this->requestWithToken($token)));
    }

    public function testDecodeRejectsWrongExpectedType(): void
    {
        $refreshToken = JWT::encodeRefresh(7, 1);
        $this->expectException(RuntimeException::class);
        JWT::decode($refreshToken, JWT::TYPE_ACCESS);
    }

    public function testDecodeAcceptsMatchingExpectedType(): void
    {
        $accessToken = JWT::encodeAccess(7, 1);
        $claims = JWT::decode($accessToken, JWT::TYPE_ACCESS);
        $this->assertSame('access', $claims['type']);

        $refreshToken = JWT::encodeRefresh(7, 1);
        $claims = JWT::decode($refreshToken, JWT::TYPE_REFRESH);
        $this->assertSame('refresh', $claims['type']);
    }

    public function testDecodeWithoutExpectedTypeKeepsExistingBehaviour(): void
    {
        $accessToken = JWT::encodeAccess(7, 1);
        $this->assertSame('access', JWT::decode($accessToken)['type']);

        $refreshToken = JWT::encodeRefresh(7, 1);
        $this->assertSame('refresh', JWT::decode($refreshToken)['type']);
    }
}
