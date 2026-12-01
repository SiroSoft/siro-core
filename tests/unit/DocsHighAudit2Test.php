<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Auth\JWT;
use Siro\Core\Env;
use Siro\Core\Logger;
use Siro\Core\Session;

/**
 * Regression tests for audit #2 round 2 HIGH docs claims D-01–D-07.
 *
 * Each code fix FAILs on base 757f6691 and PASSes after the fix (verified
 * by restoring the base files and re-running). Doc re-scopings are pinned
 * by asserting the false claim is gone from the doc file. Log assertions
 * use integer substr_count on the files on disk — never eyeballed output
 * (the tool-output layer masks secrets in displayed text).
 */
final class DocsHighAudit2Test extends TestCase
{
    private string $basePath;
    private string $logDir;
    /**
     * Original JWT env values, saved in setUp(). `null` means the
     * variable was UNSET — tearDown() must unset it again, never
     * restore it as an empty string: writing `$_ENV['JWT_ALGORITHM']`
     * `= ''` poisoned every later JWT test in the same process
     * (`Env::get()` checks `$_ENV` first, so `JWT::algorithm()`
     * returned `''` instead of the `HS256` default — audit #3 R1B C6).
     */
    private ?string $origJwtSecret = null;
    private ?string $origJwtKeyVersion = null;
    private ?string $origJwtPreviousSecret = null;
    private ?string $origJwtAlgorithm = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->basePath = sys_get_temp_dir() . '/siro_docs_high_' . uniqid();
        $this->logDir = $this->basePath . '/storage/logs';
        mkdir($this->logDir, 0777, true);
        putenv('LOG_RETENTION_DAYS=30');
        putenv('LOG_LEVEL=debug');
        Logger::boot($this->basePath);

        $this->origJwtSecret = self::origEnvValue('JWT_SECRET');
        $this->origJwtKeyVersion = self::origEnvValue('JWT_KEY_VERSION');
        $this->origJwtPreviousSecret = self::origEnvValue('JWT_PREVIOUS_SECRET');
        $this->origJwtAlgorithm = self::origEnvValue('JWT_ALGORITHM');
    }

    /** Read an env var's current value, or null when it is unset. */
    private static function origEnvValue(string $key): ?string
    {
        if (array_key_exists($key, $_ENV)) {
            $value = $_ENV[$key];
            return is_scalar($value) ? (string) $value : null;
        }
        $value = getenv($key);
        return $value === false ? null : $value;
    }

    /** Restore an env var to its saved value, unsetting it when it was unset. */
    private static function restoreEnvValue(string $key, ?string $value): void
    {
        if ($value === null) {
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($key);
            return;
        }
        $_ENV[$key] = $value;
        $_SERVER[$key] = $value;
        putenv($key . '=' . $value);
    }

    protected function tearDown(): void
    {
        Logger::reset();
        $this->removeDir($this->basePath);
        putenv('LOG_RETENTION_DAYS');
        putenv('LOG_LEVEL');

        self::restoreEnvValue('JWT_SECRET', $this->origJwtSecret);
        self::restoreEnvValue('JWT_KEY_VERSION', $this->origJwtKeyVersion);
        self::restoreEnvValue('JWT_PREVIOUS_SECRET', $this->origJwtPreviousSecret);
        self::restoreEnvValue('JWT_ALGORITHM', $this->origJwtAlgorithm);
        JWT::reset();
        JWT::setKeyVersion($this->origJwtKeyVersion ?? '1');
        Session::setInstance(null);
        unset($_COOKIE['siro_session']);
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->removeDir($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function allLogText(): string
    {
        $text = '';
        foreach (glob($this->logDir . '/daily/*/*.log') ?: [] as $f) {
            $text .= (string) file_get_contents($f);
        }
        foreach (glob($this->logDir . '/main/*.log') ?: [] as $f) {
            $text .= (string) file_get_contents($f);
        }
        return $text;
    }

    private function setJwtEnv(string $secret, string $keyVersion = '1', string $previousSecret = ''): void
    {
        $_ENV['JWT_SECRET'] = $secret;
        putenv('JWT_SECRET=' . $secret);
        $_ENV['JWT_KEY_VERSION'] = $keyVersion;
        putenv('JWT_KEY_VERSION=' . $keyVersion);
        $_ENV['JWT_PREVIOUS_SECRET'] = $previousSecret;
        putenv('JWT_PREVIOUS_SECRET=' . $previousSecret);
        $_ENV['JWT_ALGORITHM'] = 'HS256';
        putenv('JWT_ALGORITHM=HS256');
        JWT::reset();
        JWT::setKeyVersion($keyVersion);
    }

    private static function b64u(string $s): string
    {
        return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    }

    /** Craft an HS256 token with an arbitrary payload (may omit claims). */
    private static function craftToken(array $payload, string $secret): string
    {
        $h = self::b64u((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT']));
        $p = self::b64u((string) json_encode($payload));
        return $h . '.' . $p . '.' . self::b64u(hash_hmac('sha256', $h . '.' . $p, $secret, true));
    }

    private function repoFile(string $rel): string
    {
        return (string) file_get_contents(dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . $rel);
    }

    // =========================================================================
    // D-01 — CHANGELOG no longer claims a "redacted JSONL audit log"
    // =========================================================================

    public function testChangelogNoLongerClaimsJsonlAuditLogForAgent(): void
    {
        $changelog = $this->repoFile('CHANGELOG.md');
        $this->assertStringNotContainsString('redacted JSONL audit log', $changelog);
        $this->assertStringContainsString('[SECURITY]', $changelog);
        $this->assertStringContainsString('ai.tool.executed', $changelog);
    }

    // =========================================================================
    // D-02 — CSRF stateless fallback: IMPLEMENTED (post-v1.6.1 backlog,
    // audit #2 L5) — the doc used to say no working fallback exists; it now
    // describes the double-submit-cookie fallback
    // =========================================================================

    public function testSecurityDocDescribesStatelessFallback(): void
    {
        $doc = $this->repoFile('docs/SECURITY.md');
        $this->assertStringNotContainsString('Double-Submit Cookie (Stateless API)', $doc);
        $this->assertStringNotContainsString('falls back to comparing a `csrf_token` cookie', $doc);
        $this->assertStringNotContainsString('No stateless (double-submit-cookie) fallback', $doc);
        $this->assertStringNotContainsString('no working stateless fallback', $doc);
        $this->assertStringNotContainsString('treat it as dead code', $doc);
        $this->assertStringContainsString('### Stateless (double-submit-cookie) fallback', $doc);
        $this->assertStringContainsString('handleStatelessFallback', $doc);
    }

    public function testCsrfMiddlewareHasNoDeadOriginRefererReads(): void
    {
        $code = $this->repoFile('Middleware/CsrfMiddleware.php');
        $this->assertStringNotContainsString("header('origin'", $code);
        $this->assertStringNotContainsString("header('referer'", $code);
        $this->assertStringNotContainsString('validate origin/referer header', $code);
    }

    // =========================================================================
    // D-03 — missing iat is rejected (code fix); exp == now is now REJECTED
    // too (post-v1.6.1 backlog, audit #2 L10 — the old leniency is tightened)
    // =========================================================================

    public function testDecodeRejectsTokenWithMissingIat(): void
    {
        $secret = 'd03_secret_32_chars_long_for_testing!!';
        $this->setJwtEnv($secret, '1');
        $token = self::craftToken(
            ['sub' => 7, 'ver' => 1, 'exp' => time() + 3600, 'type' => 'access'],
            $secret
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('missing required "iat"');
        JWT::decode($token);
    }

    public function testDecodeRejectsTokenWithZeroIat(): void
    {
        $secret = 'd03_secret_32_chars_long_for_testing!!';
        $this->setJwtEnv($secret, '1');
        $token = self::craftToken(
            ['sub' => 7, 'ver' => 1, 'iat' => 0, 'exp' => time() + 3600, 'type' => 'access'],
            $secret
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('missing required "iat"');
        JWT::decode($token);
    }

    public function testDecodeRejectsExpEqualsNow(): void
    {
        $secret = 'd03_secret_32_chars_long_for_testing!!';
        $this->setJwtEnv($secret, '1');
        $claims = JWT::decode(JWT::encodeAccess(7, 1));
        $this->assertSame(7, $claims['sub']);

        // Post-v1.6.1 backlog (audit #2 L10): the old documented leniency
        // (exp == now accepted, only exp < now rejected) is tightened —
        // a token whose exp is exactly now is expired.
        $now = time();
        $token = self::craftToken(
            ['sub' => 7, 'ver' => 1, 'iat' => $now, 'exp' => $now, 'type' => 'access'],
            $secret
        );
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Token expired');
        JWT::decode($token);
    }

    // =========================================================================
    // D-04 — rotateKey() works in-process; previous secret is strength-checked
    // =========================================================================

    public function testRotateKeyTakesEffectInProcessAndPreservesOldTokens(): void
    {
        $old = 'd04_old_secret_32_chars_long_for_test!';
        $new = 'd04_new_secret_32_chars_long_for_test!';
        $this->setJwtEnv($old, '1');
        $oldToken = JWT::encodeAccess(42, 1);

        JWT::rotateKey($new);

        $this->assertSame('2', JWT::getKeyVersion());
        $this->assertSame($new, Env::get('JWT_SECRET'));
        // New-secret tokens verify…
        $this->assertSame(43, JWT::decode(JWT::encodeAccess(43, 1))['sub']);
        // …and old tokens still verify via the recorded previous secret.
        $this->assertSame(42, JWT::decode($oldToken)['sub']);
    }

    public function testRotateKeyRejectsWeakNewSecretWithoutMutatingState(): void
    {
        // Audit #3 R1B C5: rotateKey() validates the new secret with
        // the same strength rule as JWT::secret() (≥ 32 chars, no
        // placeholder) BEFORE mutating anything. Previously it
        // accepted 'short', bumped the version to 2, and bricked JWT
        // entirely — old and new tokens alike were then rejected by
        // JWT::secret() as too weak.
        $old = 'd04_old_secret_32_chars_long_for_test!';
        $this->setJwtEnv($old, '1');
        $oldToken = JWT::encodeAccess(42, 1);

        foreach (['short', 'tiny', 'change_this_please_set_a_secret'] as $weak) {
            try {
                JWT::rotateKey($weak);
                $this->fail("rotateKey('{$weak}') must throw");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('too weak', $e->getMessage());
            }
            // No state moved: version still 1, old secret still in
            // force, old tokens still verify, new tokens still mint.
            $this->assertSame('1', JWT::getKeyVersion());
            $this->assertSame($old, Env::get('JWT_SECRET'));
            $this->assertSame(42, JWT::decode($oldToken)['sub']);
            $this->assertSame(43, JWT::decode(JWT::encodeAccess(43, 1))['sub']);
        }
    }

    public function testWeakPreviousSecretIsNotTrusted(): void
    {
        $secret = 'd04_cur_secret_32_chars_long_for_test!';
        $now = time();
        foreach (['short', 'change_this_please_set_a_secret'] as $weakPrev) {
            $this->setJwtEnv($secret, '2', $weakPrev);
            $token = self::craftToken(
                ['sub' => 9, 'ver' => 1, 'iat' => $now, 'exp' => $now + 3600, 'type' => 'access'],
                $weakPrev
            );
            try {
                JWT::decode($token);
                $this->fail("previous secret '{$weakPrev}' must not be trusted");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Invalid token signature', $e->getMessage());
            }
        }
    }

    public function testStrongPreviousSecretStillAcceptedAfterRotation(): void
    {
        $secret = 'd04_cur_secret_32_chars_long_for_test!';
        $prev = 'd04_prev_secret_32_chars_long_for_test!';
        $now = time();
        $this->setJwtEnv($secret, '2', $prev);
        $token = self::craftToken(
            ['sub' => 9, 'ver' => 1, 'iat' => $now, 'exp' => $now + 3600, 'type' => 'access'],
            $prev
        );
        $this->assertSame(9, JWT::decode($token)['sub']);
    }

    // =========================================================================
    // D-05 / N5 — request()/slowRequest() redact query secrets
    // =========================================================================

    public function testRequestLogRedactsQuerySecretsButKeepsOtherPairs(): void
    {
        $marker = 'MARKERN5Q7Z9X2';
        Logger::request('GET', "/api/data?foo=bar&api_key={$marker}&secret={$marker}", 200, 1.5);

        $text = $this->allLogText();
        $this->assertSame(0, substr_count($text, $marker), 'query secret leaked into request log');
        $this->assertStringContainsString('foo=bar', $text);
        $this->assertStringContainsString('api_key=[REDACTED]', $text);
        $this->assertStringContainsString('secret=[REDACTED]', $text);
    }

    public function testSlowRequestLogRedactsQuerySecrets(): void
    {
        $marker = 'MARKERN5S7Z9X2';
        Logger::slowRequest('GET', "/api/slow?token={$marker}&page=2", 200, 99999);

        $text = $this->allLogText();
        $this->assertSame(0, substr_count($text, $marker), 'query secret leaked into slow log');
        $this->assertStringContainsString('token=[REDACTED]', $text);
        $this->assertStringContainsString('page=2', $text);
    }

    // =========================================================================
    // D-05 / N6 — free-text "Authorization: Bearer <secret>" is redacted
    // =========================================================================

    public function testDebugRedactsBearerTokenAsOneValue(): void
    {
        $marker = 'MARKERN6B7Z9X2Q';
        Logger::debug("free text api_key={$marker} and Authorization: Bearer {$marker}");

        $text = $this->allLogText();
        $this->assertSame(0, substr_count($text, $marker), 'Bearer secret leaked into debug log');
        $this->assertStringContainsString('Authorization: Bearer [REDACTED]', $text);
    }

    public function testSanitizeRedactsBareBearerAndPlainAuthorization(): void
    {
        $instance = new \Siro\Core\Logger\LoggerInstance();
        $this->assertSame(
            'Bearer [REDACTED]',
            $instance->sanitize('Bearer abcdefgh12345678')
        );
        $this->assertSame(
            'Authorization: [REDACTED]',
            $instance->sanitize('Authorization: xyz98765')
        );
    }

    // =========================================================================
    // D-06 — regenerate() deletes the old session on the Redis driver
    // =========================================================================

    public function testRegenerateDeletesOldSessionOnRedis(): void
    {
        if (!class_exists(\Redis::class)) {
            $this->markTestSkipped('Redis extension not available');
        }
        $redis = new \Redis();
        try {
            $connected = $redis->connect('127.0.0.1', 6379, 0.5);
        } catch (\Throwable) {
            $this->markTestSkipped('Redis not reachable on 127.0.0.1:6379');
        }
        if (!$connected) {
            $this->markTestSkipped('Redis not reachable on 127.0.0.1:6379');
        }

        $session = new Session('redis');
        Session::setInstance($session);
        $session->start();
        $session->set('user_id', 42);
        $session->save();
        $oldId = $session->getId();

        $session->regenerate();
        $newId = $session->getId();
        $this->assertNotSame($oldId, $newId);

        $this->assertSame(0, $redis->exists('session:' . $oldId), 'old Redis session id still exists');
        $this->assertSame(1, $redis->exists('session:' . $newId));

        // A fresh session presenting the old id must not see the old data.
        $stale = new Session('redis');
        $stale->setId($oldId);
        $stale->start();
        $this->assertNull($stale->get('user_id'));

        $redis->del('session:' . $oldId, 'session:' . $newId);
    }

    // =========================================================================
    // D-07 — threat model no longer claims "HTTPS enforced"
    // =========================================================================

    public function testThreatModelNoLongerClaimsHttpsEnforced(): void
    {
        $doc = $this->repoFile('docs/THREAT_MODEL.md');
        $this->assertStringNotContainsString('HTTPS enforced', $doc);
        $this->assertStringContainsString("deployer's responsibility", $doc);
        $this->assertStringContainsString('`Secure` flag', $doc);
    }
}
