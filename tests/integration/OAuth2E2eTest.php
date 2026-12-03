<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Integration;

use PHPUnit\Framework\TestCase;
use Siro\Core\Auth\OAuth2\AuthorizationServer;
use Siro\Core\Auth\OAuth2\OAuthClient;
use Siro\Core\Database;

/**
 * Real-HTTP end-to-end tests for the G2 OAuth2 bridge.
 *
 * Boots the fixture app (tests/fixtures/oauth2-app) with `php -S` and drives
 * all three grants over real HTTP with curl (Http:: blocks SSRF to 127.0.0.1,
 * so raw curl is used — same lesson as the C3 webhook E2E).
 */
final class OAuth2E2eTest extends TestCase
{
    /** @var resource|null */
    private static $serverProc = null;

    private static string $tmpDir = '';
    private static int $port = 0;

    /** @var array{client_id: string, client_secret: string} */
    private static array $client = [];

    /** @var array{client_id: string, client_secret: string} */
    private static array $publicClient = [];

    public static function setUpBeforeClass(): void
    {
        self::$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'siro_oauth2_e2e_' . uniqid('', true);
        $fixture = __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR .
            'oauth2-app';
        self::copyDir($fixture, self::$tmpDir);
        mkdir(self::$tmpDir . '/storage/logs', 0777, true);
        mkdir(self::$tmpDir . '/storage/framework', 0777, true);

        // RSA key pair + defuse encryption key (generated, never hard-coded).
        $res = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $priv = '';
        openssl_pkey_export($res, $priv);
        $details = openssl_pkey_get_details($res);
        $pub = is_array($details) ? (string) ($details['key'] ?? '') : '';
        file_put_contents(self::$tmpDir . '/storage/oauth-private.key', $priv);
        file_put_contents(self::$tmpDir . '/storage/oauth-public.key', $pub);
        $encryptionKey = \Defuse\Crypto\Key::createNewRandomKey()->saveToAsciiSafeString();

        $dbFile = self::$tmpDir . '/storage/oauth2.sqlite';
        $env = implode("\n", [
            'APP_ENV=testing',
            'APP_DEBUG=false',
            'OAUTH_PRIVATE_KEY_PATH=' . self::$tmpDir . '/storage/oauth-private.key',
            'OAUTH_PUBLIC_KEY_PATH=' . self::$tmpDir . '/storage/oauth-public.key',
            'OAUTH_ENCRYPTION_KEY=' . $encryptionKey,
            'OAUTH2_DB_PATH=' . $dbFile,
            'JWT_SECRET=' . bin2hex(random_bytes(16)),
            '',
        ]);
        file_put_contents(self::$tmpDir . '/.env', $env);

        // DB + the port-independent public client, once. The confidential
        // client (whose redirect URI embeds the port) is created per
        // server-start attempt below.
        Database::configure(['driver' => 'sqlite', 'database' => $dbFile]);
        AuthorizationServer::createTables();
        self::$publicClient = OAuthClient::create([
            'name' => 'E2E Mobile',
            'redirect_uris' => ['myapp://callback'],
            'grants' => ['authorization_code', 'refresh_token'],
            'scopes' => ['read'],
            'is_confidential' => false,
        ]);

        // Start the real HTTP server (array form: no sh -c, no orphan).
        // Retried up to 3 times with a fresh port each time: php -S
        // failed to listen twice on windows-latest (3 Dec 2026, ports
        // 18270 then OS-assigned 50364, both reported free beforehand),
        // so a single attempt is not robust enough on that runner.
        // The server inherits the parent environment (plus
        // SIRO_VENDOR_AUTOLOAD via putenv): the old code passed only
        // PATH + SIRO_VENDOR_AUTOLOAD, stripping Windows system vars.
        $log = self::$tmpDir . '/server.log';
        // Null device is platform-specific: /dev/null does not exist on
        // Windows, where proc_open fails outright (3 Dec 2026: the
        // OAuth2 server never started on windows-latest).
        $nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['file', $nul, 'r'],
            1 => ['file', $log, 'w'],
            2 => ['file', $log, 'w'],
        ];
        putenv('SIRO_VENDOR_AUTOLOAD=' . dirname(__DIR__, 2) . '/vendor/autoload.php');
        $lastLog = '';
        $up = false;
        for ($attempt = 0; $attempt < 3 && !$up; $attempt++) {
            self::$port = self::pickFreePort();
            self::$client = OAuthClient::create([
                'name' => 'E2E Partner',
                'redirect_uris' => ['http://127.0.0.1:' . self::$port . '/callback'],
                'grants' => ['authorization_code', 'client_credentials', 'refresh_token'],
                'scopes' => ['read'],
            ]);
            Database::purgeAll();
            $proc = proc_open(
                [PHP_BINARY, '-S', '127.0.0.1:' . self::$port, '-t', self::$tmpDir . '/public'],
                $descriptors,
                $pipes,
                self::$tmpDir
            );
            if (!is_resource($proc)) {
                $lastLog = 'proc_open failed to start php -S';
                continue;
            }
            self::$serverProc = $proc;
            $deadline = time() + 5;
            while (time() < $deadline) {
                $conn = @fsockopen('127.0.0.1', self::$port, $errno, $errstr, 1);
                if ($conn !== false) {
                    fclose($conn);
                    $up = true;
                    break;
                }
                usleep(200000);
            }
            if ($up) {
                break;
            }
            $lastLog = is_file($log) ? (string) file_get_contents($log) : '';
            proc_terminate($proc);
            proc_close($proc);
            self::$serverProc = null;
        }
        if (!$up) {
            // Diagnostic: was the last port actually busy, or did php -S
            // fail to bind a free port? Reported in the failure message
            // so the next CI run says which.
            $reprobe = @stream_socket_server('tcp://127.0.0.1:' . self::$port, $errno, $errstr);
            $busy = $reprobe === false
                ? 'port ' . self::$port . ' is busy/unbindable from this process'
                : 'port ' . self::$port . ' binds fine from this process';
            if (is_resource($reprobe)) {
                fclose($reprobe);
            }
            self::fail('OAuth2 E2E server did not come up after 3 attempts; last port '
                . self::$port . ' (' . $busy . '); last server log: ' . $lastLog);
        }
    }

    /**
     * Pick a free port atomically: the OS assigns it (bind port 0 via
     * stream_socket_server, core PHP — no ext-sockets needed). A
     * connect-probe cannot see excluded port ranges or TIME_WAIT
     * leftovers, and the OS never hands those out for port 0.
     */
    private static function pickFreePort(): int
    {
        $probe = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if ($probe === false) {
            self::fail('Could not allocate a free port for the OAuth2 server.');
        }
        $local = (string) stream_socket_get_name($probe, false);
        fclose($probe);
        $port = (int) substr($local, (int) strrpos($local, ':') + 1);
        if ($port <= 0) {
            self::fail('Could not read the allocated port for the OAuth2 server.');
        }
        return $port;
    }

    public static function tearDownAfterClass(): void
    {
        if (is_resource(self::$serverProc)) {
            proc_terminate(self::$serverProc);
            proc_close(self::$serverProc);
            self::$serverProc = null;
        }
        putenv('SIRO_VENDOR_AUTOLOAD');
        Database::purgeAll();
        if (self::$tmpDir !== '' && is_dir(self::$tmpDir)) {
            self::deleteDir(self::$tmpDir);
        }
    }

    /** @return array{status: int, headers: array<string, string>, body: string, json: array<string, mixed>|null} */
    private function http(string $method, string $path, array $data = [], array $headers = []): array
    {
        $url = 'http://127.0.0.1:' . self::$port . $path;
        $args = ['curl', '-s', '-i', '--max-time', '10', '-X', $method];
        foreach ($headers as $header) {
            $args[] = '-H';
            $args[] = $header;
        }
        if ($method === 'GET' && $data !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($data);
        } elseif ($data !== []) {
            $args[] = '--data';
            $args[] = http_build_query($data);
        }
        $args[] = $url;
        // proc_open array form, not exec()+escapeshellarg(): on Windows,
        // escapeshellarg() replaces % with spaces, which corrupts any URL
        // or body containing %XX sequences — every authorize request's
        // redirect_uri (myapp%3A%2F%2Fcallback, http%3A%2F%2F...) — so
        // curl rejects the URL and returns no response (status 0), while
        // %-free token/API requests work fine (3 Dec 2026). Array form
        // bypasses cmd.exe entirely, so % passes through verbatim.
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = proc_open($args, $descriptors, $pipes);
        if (!is_resource($process)) {
            return ['status' => 0, 'headers' => [], 'body' => 'could not start curl', 'json' => null];
        }
        fclose($pipes[0]);
        $raw = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        $parts = preg_split("/\r?\n\r?\n/", $raw, 2);
        $head = $parts[0] ?? '';
        $body = $parts[1] ?? '';
        $status = 0;
        if (preg_match('/^HTTP\/\S+\s+(\d{3})/m', $head, $m) === 1) {
            $status = (int) $m[1];
        }
        if ($status === 0 && trim($stderr) !== '') {
            // Surface curl's own error (e.g. connection refused) in the
            // assertion message instead of an empty body.
            $body = trim($stderr);
        }
        $responseHeaders = [];
        foreach (explode("\n", $head) as $line) {
            if (str_contains($line, ':')) {
                [$name, $value] = explode(':', $line, 2);
                $responseHeaders[strtolower(trim($name))] = trim($value);
            }
        }
        $json = json_decode($body, true);
        return [
            'status' => $status,
            'headers' => $responseHeaders,
            'body' => $body,
            'json' => is_array($json) ? $json : null,
        ];
    }

    private static function pkcePair(): array
    {
        $verifier = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        return [$verifier, $challenge];
    }

    private function issueClientCredentialsToken(string $scope = 'read'): string
    {
        $response = $this->http('POST', '/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => self::$client['client_id'],
            'client_secret' => self::$client['client_secret'],
            'scope' => $scope,
        ]);
        $this->assertSame(200, $response['status'], $response['body']);
        return (string) ($response['json']['access_token'] ?? '');
    }

    /** @return array{0: string, 1: string} [access_token, refresh_token] */
    private function issueAuthCodeTokens(): array
    {
        [$verifier, $challenge] = self::pkcePair();
        $auth = $this->http('GET', '/oauth/authorize', [
            'response_type' => 'code',
            'client_id' => self::$publicClient['client_id'],
            'redirect_uri' => 'myapp://callback',
            'scope' => 'read',
            'state' => 'xyz',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'auto_approve' => '1',
        ]);
        $this->assertSame(302, $auth['status'], $auth['body']);
        $location = $auth['headers']['location'] ?? '';
        $this->assertStringStartsWith('myapp://callback', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('xyz', $query['state'] ?? null);
        $code = (string) ($query['code'] ?? '');
        $this->assertNotSame('', $code);

        $token = $this->http('POST', '/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => 'myapp://callback',
            'client_id' => self::$publicClient['client_id'],
            'code_verifier' => $verifier,
        ]);
        $this->assertSame(200, $token['status'], $token['body']);
        return [
            (string) ($token['json']['access_token'] ?? ''),
            (string) ($token['json']['refresh_token'] ?? ''),
        ];
    }

    private static function copyDir(string $src, string $dst): void
    {
        mkdir($dst, 0777, true);
        foreach (scandir($src) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $s = $src . DIRECTORY_SEPARATOR . $item;
            $d = $dst . DIRECTORY_SEPARATOR . $item;
            if (is_dir($s)) {
                self::copyDir($s, $d);
            } else {
                copy($s, $d);
            }
        }
    }

    private static function deleteDir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                self::deleteDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    // ---- tests ----

    public function testClientCredentialsFlowEndToEnd(): void
    {
        $token = $this->http('POST', '/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => self::$client['client_id'],
            'client_secret' => self::$client['client_secret'],
            'scope' => 'read',
        ]);
        $this->assertSame(200, $token['status'], $token['body']);
        $this->assertSame('Bearer', $token['json']['token_type'] ?? null);
        // `expires_in` is wall-clock derived (exp − now): a second boundary
        // crossed between minting and asserting legitimately yields 3599
        // under load, so tolerate ±1 s instead of the exact value.
        $this->assertGreaterThanOrEqual(3599, $token['json']['expires_in'] ?? null);
        $this->assertLessThanOrEqual(3600, $token['json']['expires_in'] ?? null);
        $this->assertArrayNotHasKey('refresh_token', $token['json'] ?? []);
        $accessToken = (string) ($token['json']['access_token'] ?? '');
        $this->assertNotSame('', $accessToken);

        $data = $this->http('GET', '/api/partner/data', [], ['Authorization: Bearer ' . $accessToken]);
        $this->assertSame(200, $data['status'], $data['body']);
        $this->assertSame('partner-data', $data['json']['data'] ?? null);
    }

    public function testScopeEnforcementEndToEnd(): void
    {
        $token = $this->issueClientCredentialsToken('read');
        $write = $this->http('POST', '/api/partner/write', [], ['Authorization: Bearer ' . $token]);
        // The middleware returns 403 (verified in-process by AuthOAuth2Test).
        // Under `php -S`, PHP's cli-server SAPI forces the status to 401
        // whenever a WWW-Authenticate header is present — verified with a
        // hardcoded 403 + WWW-Authenticate debug route. Production SAPIs
        // (FPM/RoadRunner) preserve 403. Assert the contract (body + header)
        // and accept either status here.
        $this->assertContains($write['status'], [401, 403], $write['body']);
        $this->assertSame('insufficient_scope', $write['json']['meta']['error_code'] ?? null);
        $this->assertStringContainsString(
            'insufficient_scope',
            $write['headers']['www-authenticate'] ?? '',
        );
    }

    public function testAuthorizationCodeFlowEndToEnd(): void
    {
        [$accessToken, $refreshToken] = $this->issueAuthCodeTokens();
        $this->assertNotSame('', $accessToken);
        $this->assertNotSame('', $refreshToken);

        $data = $this->http('GET', '/api/partner/data', [], ['Authorization: Bearer ' . $accessToken]);
        $this->assertSame(200, $data['status'], $data['body']);
        $this->assertSame('partner-data', $data['json']['data'] ?? null);
    }

    public function testAuthorizationCodeFlowWithRealCallback(): void
    {
        [$verifier, $challenge] = self::pkcePair();
        $callback = 'http://127.0.0.1:' . self::$port . '/callback';
        $auth = $this->http('GET', '/oauth/authorize', [
            'response_type' => 'code',
            'client_id' => self::$client['client_id'],
            'redirect_uri' => $callback,
            'scope' => 'read',
            'state' => 'abc',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'auto_approve' => '1',
        ]);
        $this->assertSame(302, $auth['status'], $auth['body']);
        $location = $auth['headers']['location'] ?? '';
        $this->assertStringStartsWith($callback, $location);

        // Follow the redirect for real: the fixture /callback echoes the code.
        $cb = $this->http(
            'GET',
            (string) parse_url($location, PHP_URL_PATH) . '?' . (string) parse_url($location, PHP_URL_QUERY)
        );
        $this->assertSame(200, $cb['status'], $cb['body']);
        $this->assertSame('abc', $cb['json']['state'] ?? null);
        $code = (string) ($cb['json']['code'] ?? '');
        $this->assertNotSame('', $code);

        $token = $this->http('POST', '/oauth/token', [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $callback,
            'client_id' => self::$client['client_id'],
            'client_secret' => self::$client['client_secret'],
            'code_verifier' => $verifier,
        ]);
        $this->assertSame(200, $token['status'], $token['body']);
        $this->assertNotSame('', (string) ($token['json']['access_token'] ?? ''));
    }

    public function testAuthorizeWrongRedirectUriReturnsOAuthErrorNot500(): void
    {
        // O2 over real HTTP: the fixture authorize route (docs/OAUTH2.md
        // pattern) must answer 401 invalid_client — never a 500 — and never
        // redirect to the unregistered URI.
        [, $challenge] = self::pkcePair();
        $auth = $this->http('GET', '/oauth/authorize', [
            'response_type' => 'code',
            'client_id' => self::$publicClient['client_id'],
            'redirect_uri' => 'https://evil.example/cb',
            'scope' => 'read',
            'state' => 'xyz',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'auto_approve' => '1',
        ]);
        $this->assertSame(401, $auth['status'], $auth['body']);
        $this->assertSame('invalid_client', $auth['json']['error'] ?? null);
        $this->assertStringNotContainsString('evil.example', $auth['headers']['location'] ?? '');
    }

    public function testRefreshTokenFlowEndToEnd(): void
    {
        [, $refreshToken] = $this->issueAuthCodeTokens();

        $refreshed = $this->http('POST', '/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => self::$publicClient['client_id'],
        ]);
        $this->assertSame(200, $refreshed['status'], $refreshed['body']);
        $newAccess = (string) ($refreshed['json']['access_token'] ?? '');
        $this->assertNotSame('', $newAccess);

        $data = $this->http('GET', '/api/partner/data', [], ['Authorization: Bearer ' . $newAccess]);
        $this->assertSame(200, $data['status'], $data['body']);

        // Rotation: the old refresh token is dead.
        $reuse = $this->http('POST', '/oauth/token', [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => self::$publicClient['client_id'],
        ]);
        $this->assertSame(400, $reuse['status'], $reuse['body']);
        $this->assertSame('invalid_grant', $reuse['json']['error'] ?? null);
    }

    public function testRevokeFlowEndToEnd(): void
    {
        $token = $this->issueClientCredentialsToken('read');
        $before = $this->http('GET', '/api/partner/data', [], ['Authorization: Bearer ' . $token]);
        $this->assertSame(200, $before['status'], $before['body']);

        $revoke = $this->http('POST', '/oauth/revoke', [
            'token' => $token,
            'token_type_hint' => 'access_token',
            'client_id' => self::$client['client_id'],
            'client_secret' => self::$client['client_secret'],
        ]);
        $this->assertSame(200, $revoke['status'], $revoke['body']);

        $after = $this->http('GET', '/api/partner/data', [], ['Authorization: Bearer ' . $token]);
        $this->assertSame(401, $after['status'], $after['body']);
    }

    public function testMissingTokenEndToEnd(): void
    {
        $response = $this->http('GET', '/api/partner/data');
        $this->assertSame(401, $response['status'], $response['body']);
    }

    public function testWrongSecretEndToEnd(): void
    {
        $response = $this->http('POST', '/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => self::$client['client_id'],
            'client_secret' => 'wrong',
            'scope' => 'read',
        ]);
        $this->assertSame(401, $response['status'], $response['body']);
        $this->assertSame('invalid_client', $response['json']['error'] ?? null);
    }

    public function testPublicClientCannotUseClientCredentials(): void
    {
        $response = $this->http('POST', '/oauth/token', [
            'grant_type' => 'client_credentials',
            'client_id' => self::$publicClient['client_id'],
            'scope' => 'read',
        ]);
        $this->assertSame(401, $response['status'], $response['body']);
        $this->assertSame('invalid_client', $response['json']['error'] ?? null);
    }
}
