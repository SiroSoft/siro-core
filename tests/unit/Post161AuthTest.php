<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use Siro\Core\Auth\JWT;
use Siro\Core\Auth\OAuth2\ClientRepository;
use Siro\Core\Auth\OAuth2\OAuthClient;
use Siro\Core\Encrypter;
use Siro\Core\Env;
use Siro\Core\Middleware\CsrfMiddleware;
use Siro\Core\Request;
use Siro\Core\Session;
use Siro\Core\Tests\OAuth2TestTrait;
use Siro\Core\Tests\TestCase;

/**
 * Post-v1.6.1 backlog fix round — AUTH lane regression tests.
 *
 * Covers M21 (JWT aud opt-in), L10 (exp == now, iss validation),
 * R1B-N10 (signature verified before type check), L14-4 (Encrypter
 * minimum key length), R1C-N1 (scheme-based Secure cookie), L5
 * (stateless double-submit CSRF fallback) and L6 (public OAuth2
 * client revocation behaviour, pinned as documented).
 *
 * Every test in this file FAILS on base af26606f and PASSES after the
 * fix — except the L6 tests, which pin intentionally-unchanged
 * (doc-only) behaviour and therefore pass on base too.
 */
final class Post161AuthTest extends TestCase
{
    use OAuth2TestTrait;

    private const TEST_SECRET = 'test_jwt_secret_key_for_unit_tests_32_chars_long!!';

    /** @var array<string, mixed> */
    private array $savedServer = [];

    /** @var array<string, string> */
    private array $savedCookie = [];

    private string $savedAppKey = '';

    public static function setUpBeforeClass(): void
    {
        self::setUpOAuth2Class();
    }

    public static function tearDownAfterClass(): void
    {
        self::tearDownOAuth2Class();
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOAuth2();
        $_ENV['JWT_SECRET'] = self::TEST_SECRET;
        putenv('JWT_SECRET=' . self::TEST_SECRET);
        unset($_ENV['JWT_ISSUER']);
        putenv('JWT_ISSUER');
        $this->savedAppKey = (string) ($_ENV['APP_KEY'] ?? '');
        Env::reset();
        JWT::reset();
        $this->savedServer = [];
        foreach (['HTTPS', 'SERVER_PORT', 'HTTP_X_FORWARDED_PROTO'] as $key) {
            if (array_key_exists($key, $_SERVER)) {
                $this->savedServer[$key] = $_SERVER[$key];
            }
            unset($_SERVER[$key]);
        }
        $this->savedCookie = $_COOKIE;
        Session::setInstance(null);
    }

    protected function tearDown(): void
    {
        foreach (['HTTPS', 'SERVER_PORT', 'HTTP_X_FORWARDED_PROTO'] as $key) {
            unset($_SERVER[$key]);
        }
        foreach ($this->savedServer as $key => $value) {
            $_SERVER[$key] = $value;
        }
        $_COOKIE = $this->savedCookie;
        unset($_ENV['JWT_ISSUER']);
        putenv('JWT_ISSUER');
        $_ENV['APP_KEY'] = $this->savedAppKey;
        putenv('APP_KEY=' . $this->savedAppKey);
        Env::reset();
        JWT::reset();
        Session::setInstance(null);
        parent::tearDown();
    }

    // ---- helpers ----

    private static function b64url(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    /** @param array<string, mixed> $claims */
    private static function forgeToken(array $claims): string
    {
        $header = self::b64url((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $payload = self::b64url((string) json_encode($claims));
        $data = $header . '.' . $payload;
        $sig = self::b64url(hash_hmac('sha256', $data, self::TEST_SECRET, true));
        return $data . '.' . $sig;
    }

    /** @param array<string, mixed> $claims */
    private static function baseClaims(array $claims = []): array
    {
        return array_merge([
            'sub' => 1,
            'ver' => 1,
            'iat' => time(),
            'exp' => time() + 3600,
            'type' => 'access',
            'jti' => bin2hex(random_bytes(8)),
            'iss' => 'https://app.example',
        ], $claims);
    }

    /**
     * Take a valid token and swap payload claims WITHOUT re-signing,
     * so the signature is invalid for the new payload.
     *
     * @param array<string, mixed> $overrides
     */
    private static function tamperPayload(string $token, array $overrides): string
    {
        $parts = explode('.', $token);
        $payload = json_decode((string) base64_decode(strtr($parts[1], '-_', '+/')), true);
        $payload = array_merge(is_array($payload) ? $payload : [], $overrides);
        $parts[1] = self::b64url((string) json_encode($payload));
        return implode('.', $parts);
    }

    // ---- M21: JWT aud opt-in enforcement ----

    public function testDecodeAcceptsMatchingAudience(): void
    {
        $token = JWT::encodeAccess(1, 1, 3600, 'my-api');
        $claims = JWT::decode($token, null, ['aud' => 'my-api']);
        $this->assertSame('my-api', $claims['aud']);
    }

    public function testDecodeRejectsWrongAudience(): void
    {
        $token = JWT::encodeAccess(1, 1, 3600, 'my-api');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid token audience');
        JWT::decode($token, null, ['aud' => 'other-api']);
    }

    public function testDecodeWithoutAudienceOptionIgnoresAud(): void
    {
        $token = JWT::encodeAccess(1, 1, 3600, 'my-api');
        $claims = JWT::decode($token);
        $this->assertSame('my-api', $claims['aud']);
    }

    public function testDecodeRejectsTokenWithoutAudWhenAudienceRequired(): void
    {
        $token = JWT::encodeAccess(1, 1, 3600, null);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid token audience');
        JWT::decode($token, null, ['aud' => 'my-api']);
    }

    public function testDecodeAcceptsArrayAudienceContainingExpected(): void
    {
        $token = self::forgeToken(self::baseClaims(['aud' => ['api-a', 'api-b']]));
        $claims = JWT::decode($token, null, ['aud' => 'api-b']);
        $this->assertSame(['api-a', 'api-b'], $claims['aud']);
    }

    public function testDecodeRejectsArrayAudienceMissingExpected(): void
    {
        $token = self::forgeToken(self::baseClaims(['aud' => ['api-a', 'api-b']]));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid token audience');
        JWT::decode($token, null, ['aud' => 'api-c']);
    }

    public function testValidateAudienceKeepsExistingSemantics(): void
    {
        // No aud claim on the token: validateAudience() still returns true.
        $this->assertTrue(JWT::validateAudience(['sub' => 1], 'my-api'));
        $this->assertTrue(JWT::validateAudience(['aud' => 'my-api'], 'my-api'));
        $this->assertFalse(JWT::validateAudience(['aud' => 'my-api'], 'other'));
    }

    // ---- L10: exp == now rejected; iss validated when configured ----

    public function testDecodeRejectsExpEqualToNow(): void
    {
        $now = time();
        $token = self::forgeToken(self::baseClaims(['exp' => $now]));
        // Re-forge if the second rolled over while building the token, so
        // the token under test really has exp == now at decode time.
        while (time() !== $now) {
            $now = time();
            $token = self::forgeToken(self::baseClaims(['exp' => $now]));
        }
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Token expired');
        JWT::decode($token);
    }

    public function testDecodeRejectsExpInPast(): void
    {
        $token = self::forgeToken(self::baseClaims(['exp' => time() - 10]));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Token expired');
        JWT::decode($token);
    }

    public function testDecodeAcceptsMatchingIssuerOption(): void
    {
        $token = self::forgeToken(self::baseClaims());
        $claims = JWT::decode($token, null, ['iss' => 'https://app.example']);
        $this->assertSame('https://app.example', $claims['iss']);
    }

    public function testDecodeRejectsWrongIssuerOption(): void
    {
        $token = self::forgeToken(self::baseClaims());
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid token issuer');
        JWT::decode($token, null, ['iss' => 'https://evil.example']);
    }

    public function testDecodeRejectsMissingIssWhenIssuerConfigured(): void
    {
        $claims = self::baseClaims();
        unset($claims['iss']);
        $token = self::forgeToken($claims);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid token issuer');
        JWT::decode($token, null, ['iss' => 'https://app.example']);
    }

    public function testDecodeIgnoresIssWhenNoIssuerConfigured(): void
    {
        $token = self::forgeToken(self::baseClaims(['iss' => 'https://anything.example']));
        $claims = JWT::decode($token);
        $this->assertSame('https://anything.example', $claims['iss']);
    }

    public function testDecodeEnforcesIssuerFromEnv(): void
    {
        $_ENV['JWT_ISSUER'] = 'https://app.example';
        putenv('JWT_ISSUER=https://app.example');
        Env::reset();
        $token = self::forgeToken(self::baseClaims(['iss' => 'https://other.example']));
        try {
            JWT::decode($token);
            $this->fail('Expected RuntimeException was not thrown');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Invalid token issuer', $e->getMessage());
        }
        $ok = self::forgeToken(self::baseClaims());
        $claims = JWT::decode($ok);
        $this->assertSame('https://app.example', $claims['iss']);
    }

    public function testMissingIatStillRejected(): void
    {
        // PR #116 D-03 fix must not regress: a token without iat is rejected.
        $claims = self::baseClaims();
        unset($claims['iat']);
        $token = self::forgeToken($claims);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('missing required "iat"');
        JWT::decode($token);
    }

    // ---- R1B-N10: signature verified before type check ----

    public function testDecodeVerifiesSignatureBeforeTypeCheck(): void
    {
        $valid = JWT::encodeAccess(1, 1);
        // Wrong type AND a signature that no longer matches the payload:
        // the signature error must win (no type oracle).
        $tampered = self::tamperPayload($valid, ['type' => 'bogus']);
        try {
            JWT::decode($tampered);
            $this->fail('Expected RuntimeException was not thrown');
        } catch (\RuntimeException $e) {
            $this->assertSame('Invalid token signature.', $e->getMessage());
        }
    }

    public function testDecodeStillRejectsInvalidTypeWithValidSignature(): void
    {
        $token = self::forgeToken(self::baseClaims(['type' => 'bogus']));
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid token type');
        JWT::decode($token);
    }

    public function testDecodeStillRejectsBadSignatureOnValidType(): void
    {
        $valid = JWT::encodeAccess(1, 1);
        $tampered = self::tamperPayload($valid, ['sub' => 999]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid token signature');
        JWT::decode($tampered);
    }

    // ---- L14-4: Encrypter minimum key length ----

    public function testEncrypterRejectsOneCharKey(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('too short');
        Encrypter::encrypt('secret', 'x');
    }

    public function testEncrypterRejectsFifteenCharKey(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('too short');
        Encrypter::encrypt('secret', '123456789012345');
    }

    public function testEncrypterAcceptsSixteenCharKey(): void
    {
        $encrypted = Encrypter::encrypt('secret', '1234567890123456');
        $this->assertSame('secret', Encrypter::decrypt($encrypted, '1234567890123456'));
    }

    public function testEncrypterDecryptRejectsShortKey(): void
    {
        $encrypted = Encrypter::encrypt('secret', '1234567890123456');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('too short');
        Encrypter::decrypt($encrypted, 'short');
    }

    public function testEncrypterRejectsShortAppKeyFromEnv(): void
    {
        $_ENV['APP_KEY'] = 'short';
        putenv('APP_KEY=short');
        Env::reset();
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('too short');
        Encrypter::encrypt('secret');
    }

    // ---- R1C-N1: scheme-based Secure cookie ----

    /** @return array<string, array{server: array<string, mixed>, secure: bool}> */
    public static function httpsDetectionProvider(): array
    {
        return [
            'plain http, no markers' => ['server' => [], 'secure' => false],
            'https on' => ['server' => ['HTTPS' => 'on'], 'secure' => true],
            'https 1' => ['server' => ['HTTPS' => '1'], 'secure' => true],
            'https ON uppercase' => ['server' => ['HTTPS' => 'ON'], 'secure' => true],
            'https off' => ['server' => ['HTTPS' => 'off'], 'secure' => false],
            'port 443' => ['server' => ['SERVER_PORT' => '443'], 'secure' => true],
            'port 443 int' => ['server' => ['SERVER_PORT' => 443], 'secure' => true],
            'port 80' => ['server' => ['SERVER_PORT' => '80'], 'secure' => false],
            'forwarded proto https' => ['server' => ['HTTP_X_FORWARDED_PROTO' => 'https'], 'secure' => true],
            'forwarded proto http' => ['server' => ['HTTP_X_FORWARDED_PROTO' => 'http'], 'secure' => false],
            'forwarded proto list, https first' => [
                'server' => ['HTTP_X_FORWARDED_PROTO' => 'https, http'], 'secure' => true,
            ],
            'forwarded proto list, http first' => [
                'server' => ['HTTP_X_FORWARDED_PROTO' => 'http, https'], 'secure' => false,
            ],
        ];
    }

    /** @param array<string, mixed> $server */
    #[DataProvider('httpsDetectionProvider')]
    public function testSessionSecureCookieFollowsScheme(array $server, bool $secure): void
    {
        foreach ($server as $key => $value) {
            $_SERVER[$key] = $value;
        }
        $this->assertSame($secure, Session::isSecureRequest());
    }

    // ---- L5: stateless double-submit CSRF fallback ----

    public function testStatelessFallbackIssuesCookieWhenMissing(): void
    {
        $response = CsrfMiddleware::handleStatelessFallback(new Request('POST', '/form'));
        $this->assertNotNull($response);
        $this->assertSame(419, $response->statusCode());
    }

    public function testStatelessFallbackRejectsMissingHeader(): void
    {
        $_COOKIE['csrf_token'] = bin2hex(random_bytes(32));
        $response = CsrfMiddleware::handleStatelessFallback(new Request('POST', '/form'));
        $this->assertNotNull($response);
        $this->assertSame(419, $response->statusCode());
    }

    public function testStatelessFallbackRejectsMismatchedHeader(): void
    {
        $_COOKIE['csrf_token'] = bin2hex(random_bytes(32));
        $request = new Request('POST', '/form', [], ['X-CSRF-TOKEN' => bin2hex(random_bytes(32))]);
        $response = CsrfMiddleware::handleStatelessFallback($request);
        $this->assertNotNull($response);
        $this->assertSame(419, $response->statusCode());
    }

    public function testStatelessFallbackAcceptsMatchingHeader(): void
    {
        $token = bin2hex(random_bytes(32));
        $_COOKIE['csrf_token'] = $token;
        $request = new Request('POST', '/form', [], ['X-CSRF-TOKEN' => $token]);
        $this->assertNull(CsrfMiddleware::handleStatelessFallback($request));
    }

    public function testStatelessFallbackAcceptsXsrfHeader(): void
    {
        $token = bin2hex(random_bytes(32));
        $_COOKIE['csrf_token'] = $token;
        $request = new Request('POST', '/form', [], ['X-XSRF-TOKEN' => $token]);
        $this->assertNull(CsrfMiddleware::handleStatelessFallback($request));
    }

    public function testStatelessFallbackRejectsMalformedCookie(): void
    {
        $_COOKIE['csrf_token'] = 'not-a-real-token';
        $request = new Request('POST', '/form', [], ['X-CSRF-TOKEN' => 'not-a-real-token']);
        $response = CsrfMiddleware::handleStatelessFallback($request);
        $this->assertNotNull($response);
        $this->assertSame(419, $response->statusCode());
    }

    // ---- L6: public OAuth2 client revocation (documented behaviour, pinned) ----

    public function testPublicClientValidatesWithoutSecret(): void
    {
        $repo = new ClientRepository();
        $id = $this->oauthPublicClient['client_id'];
        $this->assertTrue($repo->validateClient($id, null, null));
        $this->assertTrue($repo->validateClient($id, '', null));
        // Even a wrong secret validates: a public client has no secret to check.
        $this->assertTrue($repo->validateClient($id, 'wrong-secret', null));
    }

    public function testConfidentialClientRequiresCorrectSecret(): void
    {
        $repo = new ClientRepository();
        $id = $this->oauthClient['client_id'];
        $this->assertFalse($repo->validateClient($id, null, null));
        $this->assertFalse($repo->validateClient($id, '', null));
        $this->assertFalse($repo->validateClient($id, 'wrong-secret', null));
        $this->assertTrue($repo->validateClient($id, $this->oauthClient['client_secret'], null));
    }

    public function testRevokedPublicClientFailsValidation(): void
    {
        $client = OAuthClient::create([
            'name' => 'Temp Public',
            'redirect_uris' => ['myapp://callback'],
            'grants' => ['authorization_code'],
            'scopes' => ['read'],
            'is_confidential' => false,
        ]);
        $repo = new ClientRepository();
        $this->assertTrue($repo->validateClient($client['client_id'], null, null));
        $this->assertTrue(OAuthClient::revoke($client['client_id']));
        $this->assertFalse($repo->validateClient($client['client_id'], null, null));
    }
}
