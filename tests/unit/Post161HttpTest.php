<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Siro\Core\Ai\Mcp\McpClient;
use Siro\Core\Ai\OpenAiCompatibleProvider;
use Siro\Core\Commands\WebhookTestCommand;
use Siro\Core\Env;
use Siro\Core\Http;
use Siro\Core\RuntimeManager;
use Siro\Core\Storage;
use Siro\Core\Tests\TestCase;
use Siro\Core\UploadedFile;
use Siro\Core\Webhook\WebhookDeliveryJob;

/**
 * Post-v1.6.1 HTTP lane (branch fix/post161-http, base af26606f):
 * M1, M2 (+R3A-N4), M3, M6, M7, M8, R1A-N1, R1A-N2, R3A-N3, L1, L7,
 * R1A-note-1.
 *
 * Every test here FAILS on base af26606f and PASSES after the fix
 * (verified by running this file against a pristine base worktree).
 * Live tests run against local php -S mock servers only — never the
 * public internet (tests/fixtures/ssrf-mock-server.php on ports 18906
 * and 18907, tests/fixtures/s3-header-log-server.php on port 18908).
 */
final class Post161HttpTest extends TestCase
{
    private const PORT = 18906;
    private const PORT2 = 18907;
    private const S3_PORT = 18908;

    /** @var array<int, int> */
    /** @var array<int, resource> port => proc_open handle for the mock server. */
    private array $serverProcesses = [];

    /** @var array<int, array<string, string|false>> port => env var => previous value (false = was unset). */
    private array $savedServerEnv = [];

    private string $s3LogFile = '';

    /** @var array<string, string|false> proxy env values to restore in tearDown */
    private array $savedProxyEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->s3LogFile = sys_get_temp_dir() . '/post161-s3-headers.log';
        @unlink($this->s3LogFile);
        // The sandbox routes egress through a proxy (http_proxy, …);
        // tests below overwrite those vars, so snapshot them here and
        // restore them in tearDown instead of unsetting them.
        foreach (['http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY', 'no_proxy', 'NO_PROXY'] as $name) {
            $this->savedProxyEnv[$name] = getenv($name);
        }
    }

    protected function tearDown(): void
    {
        $this->stopServers();
        // Restore every Http default this file may have changed, so no
        // other test file observes a leaked timeout / cap / proxy.
        // The maxResponseSize/proxy guards keep this file runnable
        // against base af26606f (where those setters do not exist yet),
        // so the fail-before run fails in the test bodies, not here.
        Http::allowPrivateIp(false);
        Http::timeout(30);
        Http::verify(true);
        if (method_exists(Http::class, 'maxResponseSize')) {
            Http::maxResponseSize(10 * 1024 * 1024);
        }
        if (method_exists(Http::class, 'proxy')) {
            Http::proxy(null);
        }
        foreach ($this->savedProxyEnv as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        putenv('WEBHOOK_ALLOW_PRIVATE_IP');
        putenv('S3_LOG_FILE');
        Env::reset();
        putenv('STORAGE_DRIVER');
        putenv('STORAGE_S3_KEY');
        putenv('STORAGE_S3_SECRET');
        putenv('STORAGE_S3_REGION');
        putenv('STORAGE_S3_BUCKET');
        putenv('STORAGE_S3_ENDPOINT');
        Storage::reset();
        Storage::boot(dirname(__DIR__, 2));
        @unlink($this->s3LogFile);
        parent::tearDown();
    }

    private function baseUrl(int $port = self::PORT): string
    {
        return 'http://127.0.0.1:' . $port;
    }

    // ── M1: AAAA-blind validation + missing private ranges ──────────

    public function testIsPrivateIpCoversNewRanges(): void
    {
        $method = new ReflectionMethod(Http::class, 'isPrivateIp');
        // Link-local IPv6 fe80::/10 (new).
        $this->assertTrue($method->invoke(null, 'fe80::1'));
        $this->assertTrue($method->invoke(null, 'fe80::ffff'));
        $this->assertTrue($method->invoke(null, 'febf::1'));
        // IPv6 unspecified ::/128 (new).
        $this->assertTrue($method->invoke(null, '::'));
        // IPv4 multicast 224.0.0.0/4 (new).
        $this->assertTrue($method->invoke(null, '224.0.0.1'));
        $this->assertTrue($method->invoke(null, '239.255.255.255'));
        // IPv6 multicast ff00::/8 (new).
        $this->assertTrue($method->invoke(null, 'ff02::1'));
        $this->assertTrue($method->invoke(null, 'ff00::1'));
        // Pre-existing ranges still covered; public still passes.
        $this->assertTrue($method->invoke(null, '::1'));
        $this->assertTrue($method->invoke(null, '100.64.0.1'));
        $this->assertFalse($method->invoke(null, '2001:db8::1'));
        $this->assertFalse($method->invoke(null, '8.8.8.8'));
        $this->assertFalse($method->invoke(null, '223.255.255.255'));
    }

    public function testValidateUrlRejectsIpv6PrivateLiterals(): void
    {
        foreach (['http://[fe80::1]/x', 'http://[::]/x', 'http://[ff02::1]/x', 'http://[::1]/x'] as $url) {
            try {
                Http::validateUrl($url);
                $this->fail("Expected SSRF block for {$url}");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('SSRF blocked', $e->getMessage(), $url);
            }
        }
    }

    public function testValidateUrlRejectsMulticastLiterals(): void
    {
        foreach (['http://224.0.0.1/x', 'http://239.1.2.3/x'] as $url) {
            try {
                Http::validateUrl($url);
                $this->fail("Expected SSRF block for {$url}");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('SSRF blocked', $e->getMessage(), $url);
            }
        }
    }

    public function testResolveHostIpsReturnsBothFamilies(): void
    {
        $method = new ReflectionMethod(Http::class, 'resolveHostIps');
        $ips = $method->invoke(null, 'localhost');
        $this->assertContains('127.0.0.1', $ips);
        foreach ($ips as $ip) {
            $this->assertNotFalse(filter_var($ip, FILTER_VALIDATE_IP), "Not an IP: {$ip}");
        }
        // IP literals resolve to themselves without DNS.
        $this->assertSame(['8.8.8.8'], $method->invoke(null, '8.8.8.8'));
        $this->assertSame(['127.0.0.1'], $method->invoke(null, '0x7f000001'));
    }

    // ── M2: credential headers on ANY origin change ─────────────────

    public function testStripAuthOnPortOnlyChange(): void
    {
        $ref = new ReflectionMethod(Http::class, 'stripAuthOnOriginChange');
        $headers = [
            'Authorization' => 'Bearer secret',
            'Cookie' => 'session=abc',
            'X-Api-Key' => 'key-123',
            'Proxy-Authorization' => 'Basic cHJveHk6cGFzcw==',
            'X-Test' => 'keep',
        ];
        // Port-only change IS an origin change now: every credential
        // header is stripped. On base, a port change stripped nothing.
        $this->assertSame(
            ['X-Test' => 'keep'],
            $ref->invoke(null, $headers, 'http://a.test:8080/x', 'http://a.test:9090/y')
        );
        // Same origin (explicit default port == implicit default port):
        // everything is kept.
        $this->assertSame(
            $headers,
            $ref->invoke(null, $headers, 'https://a.test/x', 'https://a.test:443/y')
        );
        // Scheme change strips, even on the same host + port.
        $this->assertSame(
            ['X-Test' => 'keep'],
            $ref->invoke(null, $headers, 'https://a.test:8443/x', 'http://a.test:8443/y')
        );
        // Cross-host strips all credential headers, not just Authorization.
        $this->assertSame(
            ['X-Test' => 'keep'],
            $ref->invoke(null, $headers, 'https://a.test/x', 'https://b.test/y')
        );
    }

    public function testStripAuthOnOriginChangeBareListForm(): void
    {
        $ref = new ReflectionMethod(Http::class, 'stripAuthOnOriginChange');
        $headers = [0 => 'Authorization: Bearer secret', 1 => 'Cookie: session=abc', 2 => 'X-Keep: yes'];
        $this->assertSame(
            [2 => 'X-Keep: yes'],
            $ref->invoke(null, $headers, 'http://a.test:8080/x', 'http://a.test:9090/y')
        );
    }

    public function testRedirectPortChangeStripsCredentialHeadersLive(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        $this->startServer(self::PORT2);
        $response = Http::get($this->baseUrl() . '/redir-301-cross-port?to=' . self::PORT2, [], [
            'Authorization' => 'Bearer app-secret',
            'Cookie' => 'session=abc',
            'X-Api-Key' => 'key-123',
            'Proxy-Authorization' => 'Basic cHJveHk6cGFzcw==',
        ]);
        $this->assertSame(200, $response->status());
        $seen = $response->json();
        $this->assertSame('', $seen['authorization']);
        $this->assertSame('', $seen['cookie']);
        $this->assertSame('', $seen['x-api-key']);
        $this->assertSame('', $seen['proxy-authorization']);
    }

    // ── R3A-N4: userinfo in redirect Locations ──────────────────────

    public function testResolveRedirectUrlStripsUserinfo(): void
    {
        $ref = new ReflectionMethod(Http::class, 'resolveRedirectUrl');
        $this->assertSame(
            'http://b.test/y',
            $ref->invoke(null, 'http://a.test/x', 'http://evil:pass@b.test/y')
        );
        $this->assertSame(
            'http://b.test/y',
            $ref->invoke(null, 'http://a.test/x', '//evil:pass@b.test/y')
        );
        // A relative redirect must not inherit the base URL's userinfo.
        $this->assertSame(
            'http://a.test/x/z',
            $ref->invoke(null, 'http://user:pass@a.test/x/y', 'z')
        );
        // Plain redirects are unaffected.
        $this->assertSame(
            'http://b.test/y',
            $ref->invoke(null, 'http://a.test/x', 'http://b.test/y')
        );
    }

    public function testRedirectUserinfoDoesNotReplaceAuthorizationLive(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        // No app Authorization header is sent: on base, curl turned the
        // redirect Location's userinfo into a Basic Authorization header
        // for the target (R3A-N4 auth confusion) — /echo-headers saw
        // 'Basic ZXZpbHVzZXI6ZXZpbHBhc3M='. After the fix the userinfo is
        // stripped from the redirect target, so no Authorization arrives.
        $response = Http::get($this->baseUrl() . '/redir-userinfo');
        $this->assertSame(200, $response->status());
        $seen = $response->json();
        $this->assertSame('', $seen['authorization']);
    }

    // ── M3: response-size limit ─────────────────────────────────────

    public function testMaxResponseSizeGetterSetter(): void
    {
        $this->assertSame(10 * 1024 * 1024, Http::getMaxResponseSize());
        Http::maxResponseSize(12345);
        $this->assertSame(12345, Http::getMaxResponseSize());
        Http::maxResponseSize(null);
        $this->assertNull(Http::getMaxResponseSize());
        Http::maxResponseSize(0);
        $this->assertNull(Http::getMaxResponseSize());
    }

    public function testGetSizeCapEnforced(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        Http::maxResponseSize(1024);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/maximum size/');
        Http::get($this->baseUrl() . '/big');
    }

    public function testGetSizeCapOptOutViaSetter(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        Http::maxResponseSize(null);
        $response = Http::get($this->baseUrl() . '/big');
        $this->assertSame(200, $response->status());
        $this->assertSame(11 * 1024 * 1024, strlen($response->body()));
    }

    public function testGetPerRequestSizeOverride(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        // Per-request 0 = unlimited for this request only.
        $response = Http::get($this->baseUrl() . '/big', [], [], 0);
        $this->assertSame(200, $response->status());
        $this->assertSame(11 * 1024 * 1024, strlen($response->body()));
        // Per-request cap below the body size throws, default untouched.
        try {
            Http::get($this->baseUrl() . '/big', [], [], 1024);
            $this->fail('Expected size exception for per-request cap');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('maximum size', $e->getMessage());
        }
        $this->assertSame(10 * 1024 * 1024, Http::getMaxResponseSize());
    }

    public function testStreamSizeCapEnforced(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        Http::maxResponseSize(1024);
        $chunks = [];
        try {
            Http::stream(
                'GET',
                $this->baseUrl() . '/big',
                null,
                [],
                static function (string $chunk) use (&$chunks): void {
                    $chunks[] = $chunk;
                }
            );
            $this->fail('Expected size exception for streamed body');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('maximum size', $e->getMessage());
        }
        $this->assertLessThan(11 * 1024 * 1024, strlen(implode('', $chunks)));
    }

    // ── M6: verify() latch removed ──────────────────────────────────

    public function testVerifyAppliesEveryCall(): void
    {
        $this->assertTrue(Http::isSslVerificationEnabled());
        Http::verify(false);
        $this->assertFalse(Http::isSslVerificationEnabled());
        // On base, this second call was a no-op (first-call-wins latch).
        Http::verify(true);
        $this->assertTrue(Http::isSslVerificationEnabled());
        Http::verify(false);
        $this->assertFalse(Http::isSslVerificationEnabled());
    }

    // ── M7: timeout getter + save/restore ───────────────────────────

    public function testGetTimeout(): void
    {
        $this->assertSame(30, Http::getTimeout());
        Http::timeout(7);
        $this->assertSame(7, Http::getTimeout());
    }

    public function testWebhookDeliveryJobRestoresTimeout(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        Http::timeout(42);
        $job = new WebhookDeliveryJob();
        $job->handle([
            'url' => $this->baseUrl() . '/echo-method',
            'event' => 'test.event',
            'secret' => 's3cr3t',
            'payload' => ['order_id' => 1],
            'timeout' => 5,
        ]);
        // On base, the timeout stayed at 5 after the job.
        $this->assertSame(42, Http::getTimeout());
    }

    public function testWebhookDeliveryJobRestoresTimeoutOnFailure(): void
    {
        Http::allowPrivateIp(true);
        Http::timeout(42);
        $job = new WebhookDeliveryJob();
        try {
            $job->handle([
                'url' => 'http://127.0.0.1:9/hook',
                'event' => 'test.event',
                'secret' => 's3cr3t',
                'payload' => [],
                'timeout' => 5,
            ]);
            $this->fail('Expected delivery failure for closed port');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('HTTP request failed', $e->getMessage());
        }
        $this->assertSame(42, Http::getTimeout());
    }

    public function testAbstractProviderRestoresPreviousTimeout(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        Http::timeout(42);
        // timeout=5 provider, no transport: request() goes through Http.
        // The mock server 404s /chat/completions, so chat() throws —
        // the restore in finally must still run.
        $provider = new OpenAiCompatibleProvider($this->baseUrl(), 'test-key', 'gpt-test', 5);
        try {
            $provider->chat([['role' => 'user', 'content' => 'hi']]);
            $this->fail('Expected provider failure for mock 404');
        } catch (\Throwable $e) {
            $this->assertNotEmpty($e->getMessage());
        }
        // On base, the provider restored to the hardcoded 30, not 42.
        $this->assertSame(42, Http::getTimeout());
    }

    public function testMcpClientRestoresPreviousTimeout(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        Http::timeout(42);
        $client = new McpClient($this->baseUrl(), [], 5);
        try {
            $client->listTools();
        } catch (\Throwable $e) {
            $this->assertNotEmpty($e->getMessage());
        }
        $this->assertSame(42, Http::getTimeout());
    }

    // ── R1A-N1: ambient proxy env vars ignored ──────────────────────

    public function testAmbientProxyEnvIgnored(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        // The sandbox sets no_proxy for loopback, which would let even
        // base libcurl bypass the proxy for 127.0.0.1 — clear it so the
        // dead proxy below is actually consulted on base, and restore
        // it afterwards.
        $savedNoProxy = getenv('no_proxy');
        $savedNoProxyUpper = getenv('NO_PROXY');
        putenv('no_proxy');
        putenv('NO_PROXY');
        try {
            // A dead proxy in the environment must not affect the request:
            // on base, libcurl honoured http_proxy and the request failed.
            putenv('http_proxy=http://127.0.0.1:1');
            putenv('https_proxy=http://127.0.0.1:1');
            putenv('HTTP_PROXY=http://127.0.0.1:1');
            putenv('HTTPS_PROXY=http://127.0.0.1:1');
            $response = Http::get($this->baseUrl() . '/ok');
            $this->assertSame(200, $response->status());
            $this->assertSame('OK-BODY', $response->body());
        } finally {
            if ($savedNoProxy !== false) {
                putenv('no_proxy=' . $savedNoProxy);
            }
            if ($savedNoProxyUpper !== false) {
                putenv('NO_PROXY=' . $savedNoProxyUpper);
            }
        }
    }

    public function testExplicitProxyIsHonoured(): void
    {
        // Loopback targets bypass even an explicit proxy by design
        // (CURLOPT_NOPROXY), so the proxy configuration is verified
        // directly instead of through a loopback request.
        $ref = new ReflectionMethod(Http::class, 'curlProxyOptions');
        $this->assertSame([CURLOPT_PROXY => ''], $ref->invoke(null));
        Http::proxy('http://127.0.0.1:8080');
        $this->assertSame('http://127.0.0.1:8080', Http::getProxy());
        $opts = $ref->invoke(null);
        $this->assertSame('http://127.0.0.1:8080', $opts[CURLOPT_PROXY]);
        $this->assertStringContainsString('localhost', (string) $opts[CURLOPT_NOPROXY]);
        $this->assertStringContainsString('127.0.0.1', (string) $opts[CURLOPT_NOPROXY]);
    }

    // ── R1A-N2: DNS pinning with CURLOPT_RESOLVE ────────────────────

    public function testResolveForCurlPinsHostname(): void
    {
        $entries = Http::resolveForCurl('http://localhost:' . self::PORT . '/ok');
        $this->assertCount(1, $entries);
        $this->assertStringContainsString('localhost:' . self::PORT . ':127.0.0.1', $entries[0]);
        // IP literals need no pinning.
        $this->assertSame([], Http::resolveForCurl('http://127.0.0.1:' . self::PORT . '/ok'));
        $this->assertSame([], Http::resolveForCurl('http://0x7f000001:' . self::PORT . '/ok'));
    }

    public function testLocalhostRequestSucceedsWithPinning(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        // Exercises the CURLOPT_RESOLVE path end to end: the hostname
        // is resolved once, pinned, and the request still succeeds
        // (TLS/SNI would still see 'localhost' for https targets).
        $response = Http::get('http://localhost:' . self::PORT . '/ok');
        $this->assertSame(200, $response->status());
        $this->assertSame('OK-BODY', $response->body());
    }

    // ── R3A-N3: get() vs stream() Location rule ─────────────────────

    public function testExtractLocationUsesLastHeader(): void
    {
        $ref = new ReflectionMethod(Http::class, 'extractLocation');
        $raw = "HTTP/1.1 301 Moved\r\nLocation: /ok\r\nLocation: /canary\r\n\r\n";
        $this->assertSame('/canary', $ref->invoke(null, $raw));
        $this->assertSame('/only', $ref->invoke(null, "HTTP/1.1 301\r\nLocation: /only\r\n\r\n"));
        $this->assertNull($ref->invoke(null, "HTTP/1.1 200 OK\r\n\r\n"));
    }

    public function testMultiLocationGetFollowsLast(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        try {
            $response = Http::get($this->baseUrl() . '/redir-multi-location');
        } catch (RuntimeException $e) {
            // libcurl >= 8.17 (curl PR #19134) rejects a response carrying
            // two differing Location headers at the transfer level, before
            // the client ever sees the headers. Failing closed is the
            // correct outcome on such transports (browsers error too) —
            // the invariant is that the FIRST Location is never followed.
            $this->assertStringContainsString('Multiple Location headers', $e->getMessage());
            return;
        }
        $this->assertSame(200, $response->status());
        // Last Location wins (like curl <= 8.5): /canary, not the first /ok.
        $this->assertSame('CANARY-SSRF-HIT', $response->body());
    }

    public function testMultiLocationStreamFollowsLast(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        try {
            $response = Http::stream('GET', $this->baseUrl() . '/redir-multi-location');
        } catch (RuntimeException $e) {
            // See testMultiLocationGetFollowsLast: libcurl >= 8.17 fails
            // the transfer before the headers reach the client.
            $this->assertStringContainsString('Multiple Location headers', $e->getMessage());
            return;
        }
        $this->assertSame(200, $response->status());
        $this->assertSame('CANARY-SSRF-HIT', $response->body());
    }

    // ── M8: RuntimeManager::download() ──────────────────────────────

    /** @return mixed */
    private function downloadViaReflection(string $url, string $dest, ?string $hash = null): mixed
    {
        $method = new ReflectionMethod(RuntimeManager::class, 'download');
        $method->setAccessible(true);
        return $method->invoke(null, $url, $dest, $hash);
    }

    public function testDownloadSucceeds(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        $dest = sys_get_temp_dir() . '/post161-download-ok.bin';
        @unlink($dest);
        try {
            $this->assertTrue($this->downloadViaReflection($this->baseUrl() . '/file', $dest));
            $this->assertSame('DOWNLOAD-OK', file_get_contents($dest));
        } finally {
            @unlink($dest);
        }
    }

    public function testDownloadFollowsRedirect(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        $dest = sys_get_temp_dir() . '/post161-download-redir.bin';
        @unlink($dest);
        try {
            $this->assertTrue($this->downloadViaReflection($this->baseUrl() . '/redir-file', $dest));
            $this->assertSame('DOWNLOAD-OK', file_get_contents($dest));
        } finally {
            @unlink($dest);
        }
    }

    public function testDownloadBlockedWithoutPrivateOptIn(): void
    {
        // No allowPrivateIp: the loopback target is SSRF-blocked before
        // any connection (and without retries — validation is instant).
        // The server must be running: otherwise the base download also
        // returns false (connection refused) and the test cannot tell
        // a validation block from a transport failure.
        $this->startServer(self::PORT);
        $dest = sys_get_temp_dir() . '/post161-download-blocked.bin';
        @unlink($dest);
        try {
            $this->assertFalse($this->downloadViaReflection($this->baseUrl() . '/file', $dest));
            $this->assertFileDoesNotExist($dest);
        } finally {
            @unlink($dest);
        }
    }

    public function testDownloadRejectsNonHttpScheme(): void
    {
        $dest = sys_get_temp_dir() . '/post161-download-ftp.bin';
        @unlink($dest);
        try {
            $this->assertFalse($this->downloadViaReflection('ftp://127.0.0.1:' . self::PORT . '/file', $dest));
        } finally {
            @unlink($dest);
        }
    }

    public function testDownloadRedirectToMetadataBlocked(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        $dest = sys_get_temp_dir() . '/post161-download-meta.bin';
        @unlink($dest);
        try {
            // Hop 2 is an encoded Alicloud metadata IP: the redirect hop
            // must be re-validated (on base, curl followed it blindly).
            $this->assertFalse($this->downloadViaReflection(
                $this->baseUrl() . '/redir-301-meta-ali-hex',
                $dest
            ));
        } finally {
            @unlink($dest);
        }
    }

    public function testDownloadHashCheck(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        $dest = sys_get_temp_dir() . '/post161-download-hash.bin';
        $goodHash = hash('sha256', 'DOWNLOAD-OK');
        @unlink($dest);
        try {
            $this->assertTrue($this->downloadViaReflection($this->baseUrl() . '/file', $dest, $goodHash));
            $this->assertSame('DOWNLOAD-OK', file_get_contents($dest));
        } finally {
            @unlink($dest);
        }
        @unlink($dest);
        try {
            $this->assertFalse($this->downloadViaReflection(
                $this->baseUrl() . '/file',
                $dest,
                str_repeat('0', 64)
            ));
            $this->assertFileDoesNotExist($dest);
        } finally {
            @unlink($dest);
        }
    }

    // ── L1: S3 transport ────────────────────────────────────────────

    private function bootS3(int $port): void
    {
        Env::reset();
        putenv('STORAGE_DRIVER=s3');
        putenv('STORAGE_S3_KEY=AKIDEXAMPLE');
        putenv('STORAGE_S3_SECRET=wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY');
        putenv('STORAGE_S3_REGION=us-east-1');
        putenv('STORAGE_S3_BUCKET=test-bucket');
        putenv('STORAGE_S3_ENDPOINT=http://127.0.0.1:' . $port);
        Env::reset();
        Storage::reset();
        Storage::boot();
    }

    /** @return array<int, array<string, mixed>> */
    private function s3LogEntries(): array
    {
        $content = @file_get_contents($this->s3LogFile);
        if ($content === false || $content === '') {
            return [];
        }
        $entries = [];
        foreach (explode(PHP_EOL, trim($content)) as $line) {
            $decoded = json_decode($line, true);
            if (is_array($decoded)) {
                $entries[] = $decoded;
            }
        }
        return $entries;
    }

    public function testS3ExistsSendsAuthorization(): void
    {
        $this->startS3LogServer();
        $this->bootS3(self::S3_PORT);
        $this->assertTrue(Storage::exists('probe.txt'));
        $entries = $this->s3LogEntries();
        $this->assertNotEmpty($entries, 'S3 log server saw no request');
        $last = $entries[count($entries) - 1];
        $this->assertSame('HEAD', $last['method']);
        $headers = $last['headers'] ?? [];
        $auth = '';
        foreach ($headers as $name => $value) {
            if (strtolower((string) $name) === 'authorization') {
                $auth = (string) $value;
            }
        }
        // On base, s3Exists() computed the signature but never sent it.
        $this->assertStringStartsWith('AWS4-HMAC-SHA256 ', $auth);
    }

    public function testS3GetSendsAuthorizationAndRespectsSizeCap(): void
    {
        $this->startS3LogServer();
        $this->bootS3(self::S3_PORT);
        $body = Storage::get('probe.txt');
        $this->assertSame('S3-LOG-OK', $body);
        $entries = $this->s3LogEntries();
        $this->assertNotEmpty($entries);
        $auth = '';
        foreach (($entries[count($entries) - 1]['headers'] ?? []) as $name => $value) {
            if (strtolower((string) $name) === 'authorization') {
                $auth = (string) $value;
            }
        }
        $this->assertStringStartsWith('AWS4-HMAC-SHA256 ', $auth);
    }

    public function testS3GetSizeCapEnforced(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer(self::PORT);
        $this->bootS3(self::PORT);
        // /big serves 11 MB; the default 10 MB cap refuses it.
        Http::maxResponseSize(10 * 1024 * 1024);
        $this->assertNull(Storage::get('big'));
        // Opted out, the object comes through.
        Http::maxResponseSize(null);
        $body = Storage::get('big');
        $this->assertSame(11 * 1024 * 1024, strlen((string) $body));
    }

    public function testS3UrlEncodesPathSegments(): void
    {
        $this->bootS3(self::S3_PORT);
        $ref = new ReflectionMethod(Storage::class, 's3Url');
        $this->assertSame('http://127.0.0.1:' . self::S3_PORT . '/my%20file.txt', $ref->invoke(null, 'my file.txt'));
        $this->assertSame('http://127.0.0.1:' . self::S3_PORT . '/test.txt', $ref->invoke(null, 'test.txt'));
    }

    public function testValidateS3UrlBlocksMetadataEndpoint(): void
    {
        $ref = new ReflectionMethod(Storage::class, 'validateS3Url');
        foreach (['http://0xA9FEA9FE/x', 'http://169.254.169.254/x', 'http://100.100.100.200/x'] as $url) {
            try {
                $ref->invoke(null, $url);
                $this->fail("Expected SSRF block for S3 endpoint {$url}");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString('SSRF blocked', $e->getMessage(), $url);
            }
        }
        // A private endpoint is legitimate for operator-configured S3.
        $ref->invoke(null, 'http://127.0.0.1:9000/bucket');
        $this->assertTrue(true);
        try {
            $ref->invoke(null, 'ftp://127.0.0.1:9000/bucket');
            $this->fail('Expected scheme rejection for S3 endpoint');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('SSRF blocked', $e->getMessage());
        }
    }

    // ── L7: SVG removed from the upload allowlist ───────────────────

    public function testSvgRemovedFromUploadAllowlist(): void
    {
        $ref = new ReflectionClass(UploadedFile::class);
        $const = $ref->getConstant('ALLOWED_EXTENSIONS');
        $this->assertIsArray($const);
        $this->assertNotContains('svg', $const);
        $this->assertContains('jpg', $const);
        $this->assertContains('png', $const);
        $this->assertContains('pdf', $const);
    }

    // ── R1A-note-1: shared private-target validator ────────────────

    /** @return list<array{string, bool}> */
    public static function privateTargetProvider(): array
    {
        return [
            ['http://100.100.100.200/', true],   // Alicloud metadata
            ['http://0x646464c8/', true],         // same, hex literal
            ['http://100.64.0.1/', true],         // CGNAT
            ['http://169.254.169.254/', true],    // AWS metadata
            ['http://127.0.0.1/', true],
            ['http://[::1]/', true],
            ['http://[fe80::1]/', true],
            ['http://localhost/', true],
            ['http://8.8.8.8/', false],
            ['http://0x08080808/', false],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateTargetProvider')]
    public function testIsPrivateTarget(string $url, bool $expected): void
    {
        $this->assertSame($expected, Http::isPrivateTarget($url), $url);
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('privateTargetProvider')]
    public function testWebhookTestCommandIsPrivateUrl(string $url, bool $expected): void
    {
        $ref = new ReflectionMethod(WebhookTestCommand::class, 'isPrivateUrl');
        // On base, the IPv4-only re-implementation returned false for
        // 100.100.100.200, 0x646464c8, 100.64.0.1 and fe80::1.
        $this->assertSame($expected, $ref->invoke(null, $url), $url);
    }

    // ── Mock server helpers ─────────────────────────────────────────

    private function startServer(int $port): void
    {
        $this->startPhpServer($port, __DIR__ . '/../fixtures/ssrf-mock-server.php', []);
    }

    private function startS3LogServer(): void
    {
        $this->startPhpServer(self::S3_PORT, __DIR__ . '/../fixtures/s3-header-log-server.php', [
            'S3_LOG_FILE=' . $this->s3LogFile,
        ]);
    }

    /** @param array<int, string> $env */
    private function startPhpServer(int $port, string $router, array $env): void
    {
        $key = $port;
        if (isset($this->serverProcesses[$key])) {
            return;
        }
        $log = sys_get_temp_dir() . '/post161-mock-server-' . $port . '.log';
        // Env vars must reach the router via the process environment.
        // proc_open inherits the parent environment, so set them with
        // putenv() (saved + restored in stopServers) instead of the old
        // shell-prefix form.
        $saved = [];
        foreach ($env as $assignment) {
            $pos = strpos($assignment, '=');
            if ($pos === false) {
                continue;
            }
            $name = substr($assignment, 0, $pos);
            $saved[$name] = getenv($name);
            putenv($assignment);
        }
        $this->savedServerEnv[$key] = $saved;
        // proc_open with PHP_BINARY, not a hardcoded `php8.4`: the
        // versioned binary exists on Ubuntu CI runners but not on
        // macOS/Windows, where the mock server never started and
        // every live-HTTP test failed. Array form: no shell, so this
        // also works under cmd.exe, where `& echo $!` backgrounding
        // does not exist. The null device is platform-specific too:
        // /dev/null does not exist on Windows, where proc_open fails
        // outright (3 Dec 2026: every mock-server test failed on
        // windows-latest until stdin used NUL).
        $nul = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [0 => ['file', $nul, 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            $this->stopServers();
            $this->fail('Mock server did not start on port ' . $port);
        }
        $this->serverProcesses[$key] = $process;
        $deadline = microtime(true) + 5.0;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if ($socket !== false) {
                fclose($socket);
                return;
            }
            usleep(100000);
        }
        $this->stopServers();
        $this->fail('Mock server did not start on port ' . $port);
    }

    private function stopServers(): void
    {
        foreach ($this->serverProcesses as $port => $process) {
            proc_terminate($process);
            $deadline = microtime(true) + 2.0;
            while (microtime(true) < $deadline) {
                $status = proc_get_status($process);
                if (!$status['running']) {
                    break;
                }
                usleep(50000);
            }
            $status = proc_get_status($process);
            if ($status['running']) {
                proc_terminate($process, 9);
            }
            proc_close($process);
            $deadline = microtime(true) + 3.0;
            while (microtime(true) < $deadline) {
                $socket = @fsockopen('127.0.0.1', (int) $port, $errno, $errstr, 0.2);
                if ($socket === false) {
                    break;
                }
                fclose($socket);
                usleep(100000);
            }
        }
        $this->serverProcesses = [];
        foreach ($this->savedServerEnv as $saved) {
            foreach ($saved as $name => $previous) {
                if ($previous === false) {
                    putenv($name);
                } else {
                    putenv($name . '=' . $previous);
                }
            }
        }
        $this->savedServerEnv = [];
    }
}
