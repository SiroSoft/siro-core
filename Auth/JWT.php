<?php

declare(strict_types=1);

namespace Siro\Core\Auth;

use RuntimeException;
use Siro\Core\Cache;
use Siro\Core\Env;
use Siro\Core\Logger;

final class JWT
{
    public const TYPE_ACCESS = 'access';
    public const TYPE_REFRESH = 'refresh';
    public const ALG_HS256 = 'HS256';
    public const ALG_RS256 = 'RS256';

    private static ?string $keyVersion = null;
    private static ?string $algorithm = null;
    private static int $lastBlacklistCleanup = 0;
    private const BLACKLIST_CLEANUP_INTERVAL = 300;

    private static function cleanupBlacklist(): void
    {
        if (time() - self::$lastBlacklistCleanup > self::BLACKLIST_CLEANUP_INTERVAL) {
            self::$lastBlacklistCleanup = time();
            // Actual cleanup happens lazily via Cache TTL expiration
        }
    }

    public static function reset(): void
    {
        self::$keyVersion = null;
        self::$algorithm = null;
        self::$lastBlacklistCleanup = 0;
    }

    private const ALLOWED_ALGORITHMS = [self::ALG_HS256, self::ALG_RS256];

    private static function algorithm(): string
    {
        if (self::$algorithm !== null) {
            return self::$algorithm;
        }
        $alg = strtoupper((string) Env::get('JWT_ALGORITHM', self::ALG_HS256));
        if (!in_array($alg, self::ALLOWED_ALGORITHMS, true)) {
            throw new RuntimeException('Unsupported JWT algorithm: ' . $alg . '. Supported: ' .
                implode(', ', self::ALLOWED_ALGORITHMS) . '.');
        }
        self::$algorithm = $alg;
        return $alg;
    }

    /** @param array<string, mixed> $payload */
    public static function encode(array $payload): string
    {
        $alg = self::algorithm();
        $header = ['alg' => $alg, 'typ' => 'JWT'];

        $segments = [
            self::base64UrlEncode((string) json_encode($header, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
            self::base64UrlEncode((string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
        ];

        $signature = match ($alg) {
            self::ALG_RS256 => self::signRs256(implode('.', $segments)),
            default => self::signHs256(implode('.', $segments)),
        };
        $segments[] = self::base64UrlEncode($signature);

        return implode('.', $segments);
    }

    public static function encodeAccess(
        int $userId,
        int $tokenVersion,
        int $ttl = 3600,
        ?string $audience = null,
        ?string $scope = null
    ): string {
        $now = time();
        $payload = [
            'sub' => $userId,
            'ver' => max(1, $tokenVersion),
            'iat' => $now,
            'exp' => $now + $ttl,
            'type' => self::TYPE_ACCESS,
            'jti' => bin2hex(random_bytes(16)),
        ];
        if ($audience !== null) {
            $payload['aud'] = $audience;
        }
        if ($scope !== null && trim($scope) !== '') {
            $payload['scope'] = trim($scope);
        }
        $payload['iss'] = rtrim((string) Env::get('APP_URL', ''), '/') ?: 'siro-api';
        return self::encode($payload);
    }

    public static function encodeRefresh(
        int $userId,
        int $tokenVersion,
        int $ttl = 604800,
        ?string $jti = null,
        ?string $audience = null,
        ?string $scope = null,
    ): string {
        $now = time();
        $payload = [
            'sub' => $userId,
            'ver' => max(1, $tokenVersion),
            'iat' => $now,
            'exp' => $now + $ttl,
            'type' => self::TYPE_REFRESH,
            'jti' => $jti ?? bin2hex(random_bytes(16)),
        ];
        if ($audience !== null) {
            $payload['aud'] = $audience;
        }
        if ($scope !== null && trim($scope) !== '') {
            $payload['scope'] = trim($scope);
        }
        $payload['iss'] = rtrim((string) Env::get('APP_URL', ''), '/') ?: 'siro-api';
        return self::encode($payload);
    }

    /**
     * Scopes carried by a decoded token payload.
     *
     * Accepts both the core JWT `scope` claim (space-separated string, RFC 6749
     * §3.3) and the league/oauth2-server `scopes` claim (array of strings).
     *
     * @param array<string, mixed> $payload
     * @return array<int, string>
     */
    public static function scopes(array $payload): array
    {
        $scopeClaim = $payload['scope'] ?? null;
        if (is_string($scopeClaim) && trim($scopeClaim) !== '') {
            return array_values(array_filter(array_map(
                static fn (string $s): string => strtolower(trim($s)),
                explode(' ', $scopeClaim),
            ), static fn (string $s): bool => $s !== ''));
        }
        $scopesClaim = $payload['scopes'] ?? null;
        if (is_array($scopesClaim)) {
            return array_values(array_filter(array_map(
                static fn (mixed $s): string => strtolower(trim(is_scalar($s) ? (string) $s : '')),
                $scopesClaim,
            ), static fn (string $s): bool => $s !== ''));
        }
        return [];
    }

    /** @param array<string, mixed> $payload */
    public static function hasScope(array $payload, string $scope): bool
    {
        return in_array(strtolower(trim($scope)), self::scopes($payload), true);
    }

    /** @param array<string, mixed> $payload */
    public static function validateAudience(array $payload, string $audience): bool
    {
        $tokenAudience = $payload['aud'] ?? null;
        if ($tokenAudience === null) {
            return true;
        }
        if (is_array($tokenAudience)) {
            return in_array($audience, $tokenAudience, true);
        }
        return $tokenAudience === $audience;
    }

    /**
     * @param string|null $expectedType When given, the token's `type` claim
     * must match it (e.g. JWT::TYPE_ACCESS); a refresh token presented
     * where an access token is required is rejected here, in one place,
     * instead of relying on every caller to re-check the claim.
     * @param array{aud?: string, iss?: string} $options Optional claim
     * enforcement. `aud`: when given, the token MUST carry an `aud` claim
     * containing it (a token with no `aud` is rejected); when omitted, no
     * audience check runs. `iss`: when given, the token's `iss` MUST equal
     * it; when omitted, the `JWT_ISSUER` env var is used if set, and no
     * issuer check runs when neither is configured.
     * @return array<string, mixed>
     */
    public static function decode(string $token, ?string $expectedType = null, array $options = []): array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3) {
            throw new RuntimeException('Invalid token structure.');
        }

        [$headerB64, $payloadB64, $signatureB64] = $parts;
        $headerJson = self::base64UrlDecode($headerB64);
        $payloadJson = self::base64UrlDecode($payloadB64);
        $signature = self::base64UrlDecode($signatureB64);

        /** @var array<string, mixed>|null $header */
        $header = json_decode($headerJson, true);
        /** @var array<string, mixed>|null $payload */
        $payload = json_decode($payloadJson, true);

        if (!is_array($header) || !is_array($payload)) {
            throw new RuntimeException('Invalid token payload.');
        }

        $headerAlg = is_string($header['alg'] ?? null) ? $header['alg'] : '';
        $configuredAlg = self::algorithm();
        if ($headerAlg !== $configuredAlg) {
            throw new RuntimeException('Algorithm mismatch: header declares ' . $headerAlg . ' but server expects ' .
                $configuredAlg);
        }
        if (!in_array($configuredAlg, [self::ALG_HS256, self::ALG_RS256], true)) {
            throw new RuntimeException('Unsupported token algorithm: ' . $configuredAlg);
        }

        // Verify the signature BEFORE any claim check (audit #2 R1B N10):
        // checking the token `type` first let an attacker distinguish a
        // wrong-type token from a bad signature without a valid signature.
        $data = $headerB64 . '.' . $payloadB64;
        $valid = match ($configuredAlg) {
            self::ALG_RS256 => self::verifyRs256($data, $signature),
            self::ALG_HS256 => self::verifyHs256($data, $signature),
        };

        if (!$valid) {
            throw new RuntimeException('Invalid token signature.');
        }

        // Validate token type to prevent refresh token reuse as access token
        $tokenType = is_string($payload['type'] ?? null) ? $payload['type'] : '';
        if (!in_array($tokenType, [self::TYPE_ACCESS, self::TYPE_REFRESH], true)) {
            throw new RuntimeException('Invalid token type.');
        }
        if ($expectedType !== null && $tokenType !== $expectedType) {
            throw new RuntimeException('Invalid token type: expected ' . $expectedType . ' token.');
        }

        $now = time();
        $exp = is_numeric($payload['exp'] ?? null) ? (int) $payload['exp'] : 0;
        if ($exp <= 0 || $exp <= $now) {
            throw new RuntimeException('Token expired.');
        }

        $iat = $payload['iat'] ?? null;
        if (!is_numeric($iat) || (int) $iat <= 0) {
            throw new RuntimeException('JWT token missing required "iat" claim (issued at). Token may be malformed ' .
                'or tampered.');
        }
        $iat = (int) $iat;
        if ($iat > $now + 60) {
            throw new RuntimeException('Token issued in the future.');
        }

        // Issuer check (audit #2 L10): enforced only when an expected
        // issuer is configured — per-call via $options['iss'], or via the
        // JWT_ISSUER env var. No configuration means no check.
        $expectedIssuer = null;
        $optionIssuer = (string) ($options['iss'] ?? '');
        if ($optionIssuer !== '') {
            $expectedIssuer = $optionIssuer;
        } else {
            $envIssuer = Env::get('JWT_ISSUER', '');
            if (is_string($envIssuer) && trim($envIssuer) !== '') {
                $expectedIssuer = trim($envIssuer);
            }
        }
        if ($expectedIssuer !== null) {
            $tokenIssuer = $payload['iss'] ?? null;
            if (!is_string($tokenIssuer) || $tokenIssuer !== $expectedIssuer) {
                throw new RuntimeException('Invalid token issuer.');
            }
        }

        // Audience check (audit #2 M21): enforced only when an expected
        // audience is passed via $options['aud']. A token that carries no
        // `aud` claim at all is rejected here — unlike validateAudience(),
        // which (for its standalone callers) treats a missing claim as "no
        // restriction". A caller that explicitly requires an audience must
        // not silently accept a token that was never scoped to one.
        $optionAudience = (string) ($options['aud'] ?? '');
        if ($optionAudience !== '') {
            if (!array_key_exists('aud', $payload) || $payload['aud'] === null) {
                throw new RuntimeException('Invalid token audience: token carries no "aud" claim.');
            }
            if (!self::validateAudience($payload, $optionAudience)) {
                throw new RuntimeException('Invalid token audience.');
            }
        }

        $nbf = is_numeric($payload['nbf'] ?? null) ? (int) $payload['nbf'] : 0;
        if ($nbf > 0 && $nbf > $now) {
            throw new RuntimeException('Token is not yet valid (nbf).');
        }

        $sub = is_numeric($payload['sub'] ?? null) ? (int) $payload['sub'] : 0;
        if ($sub <= 0) {
            throw new RuntimeException('JWT token missing required "sub" claim (user ID). Token may be malformed or ' .
                'tampered.');
        }

        $ver = is_numeric($payload['ver'] ?? null) ? (int) $payload['ver'] : 0;
        if ($ver <= 0) {
            throw new RuntimeException('JWT token missing required "ver" claim (token version). Token may be from an ' .
                'incompatible system.');
        }

        self::cleanupBlacklist();

        if (isset($payload['jti']) && is_string($payload['jti']) && self::isJtiBlacklisted($payload['jti'])) {
            throw new RuntimeException('Token has been revoked.');
        }

        return $payload;
    }

    private static function signHs256(string $data): string
    {
        return hash_hmac('sha256', $data, self::secret(), true);
    }

    private static function verifyHs256(string $data, string $signature): bool
    {
        return self::verifyHs256WithRotation($data, $signature);
    }

    private static function signRs256(string $data): string
    {
        $privateKey = (string) Env::get('JWT_PRIVATE_KEY', '');
        if ($privateKey === '') {
            $path = (string) Env::get('JWT_PRIVATE_KEY_PATH', '');
            if ($path !== '') {
                $realPath = realpath($path);
                if ($realPath === false || !is_file($realPath) || !is_readable($realPath)) {
                    throw new RuntimeException('JWT_PRIVATE_KEY_PATH file not found or unreadable: ' . $path);
                }
                $privateKey = (string) file_get_contents($realPath);
            }
        }
        if ($privateKey === '') {
            throw new RuntimeException('JWT_PRIVATE_KEY or JWT_PRIVATE_KEY_PATH is required for RS256.');
        }

        $key = openssl_pkey_get_private($privateKey);
        if ($key === false) {
            throw new RuntimeException('Invalid RSA private key.');
        }

        $signature = '';
        $result = openssl_sign($data, $signature, $key, OPENSSL_ALGO_SHA256);

        if (!$result || !is_string($signature)) {
            throw new RuntimeException('Failed to sign token with RS256.');
        }

        return $signature;
    }

    private static function verifyRs256(string $data, string $signature): bool
    {
        $publicKey = (string) Env::get('JWT_PUBLIC_KEY', '');
        if ($publicKey === '') {
            $path = (string) Env::get('JWT_PUBLIC_KEY_PATH', '');
            if ($path !== '') {
                $realPath = realpath($path);
                if ($realPath === false || !is_file($realPath) || !is_readable($realPath)) {
                    throw new RuntimeException('JWT_PUBLIC_KEY_PATH file not found or unreadable: ' . $path);
                }
                $publicKey = (string) file_get_contents($realPath);
            }
        }
        if ($publicKey === '') {
            throw new RuntimeException('JWT_PUBLIC_KEY or JWT_PUBLIC_KEY_PATH is required for RS256.');
        }

        $key = openssl_pkey_get_public($publicKey);
        if ($key === false) {
            throw new RuntimeException('Invalid RSA public key.');
        }

        $result = openssl_verify($data, $signature, $key, OPENSSL_ALGO_SHA256);

        return $result === 1;
    }

    private static function secret(): string
    {
        $secret = (string) Env::get('JWT_SECRET', '');
        if ($secret === '') {
            if (self::algorithm() !== self::ALG_HS256) {
                throw new RuntimeException('JWT_SECRET is required for HS256 algorithm.');
            }
            throw new RuntimeException('JWT_SECRET is not configured.');
        }

        if (self::isWeakSecret($secret)) {
            throw new RuntimeException('JWT_SECRET is too weak. Use at least 32 characters.');
        }

        return $secret;
    }

    /**
     * Shared strength rule for the current secret and the previous secret
     * (audit #2 R1B M11): at least 32 characters, and not a placeholder.
     */
    private static function isWeakSecret(string $secret): bool
    {
        $lowerSecret = strtolower($secret);
        return str_contains($lowerSecret, 'change_this')
            || str_contains($lowerSecret, 'please_set')
            || str_contains($lowerSecret, 'your_secret')
            || strlen($secret) < 32;
    }

    public static function getKeyVersion(): string
    {
        if (self::$keyVersion !== null) {
            return self::$keyVersion;
        }
        return (string) Env::get('JWT_KEY_VERSION', '1');
    }

    public static function setKeyVersion(string $version): void
    {
        self::$keyVersion = $version;
    }

    /**
     * Rotate to a new secret, effective in this process immediately.
     *
     * The new secret is validated FIRST, with the same strength rule
     * {@see isWeakSecret()} enforces for the current and previous
     * secrets (≥ 32 characters, no placeholder): a weak secret throws
     * before any state is mutated, so a bad rotation can no longer
     * bump the version and brick JWT entirely — old tokens stay valid
     * and the old secret keeps signing (audit #3 R1B C5).
     *
     * The previous implementation only called `putenv()`, but `Env::get()`
     * checks `$_ENV` first, so the rotation was a silent in-process no-op:
     * the old secret kept signing/verifying and new-secret tokens were
     * rejected (audit #2 R1B M12). This now updates `$_ENV` and `$_SERVER`
     * as well, and records the old secret as `JWT_PREVIOUS_SECRET` so
     * tokens signed with it stay valid during the rotation window. The
     * `.env` file write (when `$envPath` is given) still only updates
     * `JWT_SECRET`/`JWT_KEY_VERSION` — the previous secret is an
     * in-process grace value; for cross-process grace, set
     * `JWT_PREVIOUS_SECRET` in the environment of the next process.
     */
    public static function rotateKey(string $newSecret, string $envPath = ''): void
    {
        if (self::isWeakSecret($newSecret)) {
            throw new RuntimeException(
                'Cannot rotate JWT key: new secret is too weak. Use at least 32 characters.'
            );
        }
        $oldSecret = (string) Env::get('JWT_SECRET', '');
        $newVersion = (int) self::getKeyVersion() + 1;
        putenv("JWT_KEY_VERSION={$newVersion}");
        putenv("JWT_SECRET={$newSecret}");
        $_ENV['JWT_KEY_VERSION'] = (string) $newVersion;
        $_ENV['JWT_SECRET'] = $newSecret;
        $_SERVER['JWT_KEY_VERSION'] = (string) $newVersion;
        $_SERVER['JWT_SECRET'] = $newSecret;
        if ($oldSecret !== '') {
            putenv("JWT_PREVIOUS_SECRET={$oldSecret}");
            $_ENV['JWT_PREVIOUS_SECRET'] = $oldSecret;
            $_SERVER['JWT_PREVIOUS_SECRET'] = $oldSecret;
        }
        Env::reset();
        self::$keyVersion = (string) $newVersion;
        if ($envPath !== '' && is_file($envPath) && is_writable($envPath)) {
            $content = (string) file_get_contents($envPath);
            // Extract old values from file for str_replace
            $oldSecret = preg_match('/^JWT_SECRET=(.*)$/m', $content, $m) === 1 ? $m[1] : '';
            $oldVersion = preg_match('/^JWT_KEY_VERSION=(.*)$/m', $content, $m) === 1 ? $m[1] : '';
            $content = (string) str_replace(
                'JWT_SECRET=' . $oldSecret,
                'JWT_SECRET=' . $newSecret,
                $content
            );
            $content = (string) str_replace(
                'JWT_KEY_VERSION=' . $oldVersion,
                'JWT_KEY_VERSION=' . $newVersion,
                $content
            );
            file_put_contents($envPath, $content, LOCK_EX);
        }
    }

    private static function previousSecret(): string
    {
        $secret = (string) Env::get('JWT_PREVIOUS_SECRET', '');
        if ($secret === '') {
            return '';
        }
        // The previous secret is trusted for verification exactly when a
        // rotation has happened, so it must pass the same strength rules
        // as the current secret — a 5-char or placeholder previous secret
        // was previously accepted (audit #2 R1B M11). A weak value is
        // ignored rather than trusted.
        if (self::isWeakSecret($secret)) {
            return '';
        }
        return $secret;
    }

    private static function verifyHs256WithRotation(string $data, string $signature): bool
    {
        $currentSecret = self::secret();

        if (hash_equals(self::signHs256WithSecret($data, $currentSecret), $signature)) {
            return true;
        }

        $prevSecret = self::previousSecret();
        if ($prevSecret !== '' && hash_equals(self::signHs256WithSecret($data, $prevSecret), $signature)) {
            $prevVersion = (int) self::getKeyVersion() - 1;
            if ($prevVersion > 0) {
                return true;
            }
        }

        return false;
    }

    private static function signHs256WithSecret(string $data, string $secret): string
    {
        return hash_hmac('sha256', $data, $secret, true);
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $value): string
    {
        $remainder = strlen($value) % 4;
        if ($remainder > 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($value, '-_', '+/'), true);
        if ($decoded === false) {
            throw new RuntimeException('Invalid base64 token segment.');
        }

        return $decoded;
    }

    public static function blacklistJti(string $jti, int $expiresAt): void
    {
        Cache::set('jti_blacklist:' . $jti, $expiresAt, max(1, $expiresAt - time()));
    }

    private static function isJtiBlacklisted(string $jti): bool
    {
        $cached = Cache::get('jti_blacklist:' . $jti);
        return is_numeric($cached) && (int) $cached > time();
    }
}
