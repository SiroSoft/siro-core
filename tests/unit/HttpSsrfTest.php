<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use RuntimeException;
use Siro\Core\Http;
use Siro\Core\HttpResponse;
use Siro\Core\Tests\TestCase;

/**
 * Regression tests for the SSRF redirect + numeric-literal hole fixed on
 * branch fix/ssrf-redirect-revalidation (verifier verdict NO-GO, 30 Nov 2026):
 *
 *  - Http::request()/stream() used CURLOPT_FOLLOWLOCATION while validateUrl()
 *    ran only once on the initial URL, so a public URL 301-redirecting to
 *    127.0.0.1 returned the loopback body.
 *  - The hex IP literal 0x7f000001 passed validateUrl() (gethostbynamel()
 *    wildcard-resolved it to a public IP) while curl parsed it as 127.0.0.1.
 *
 * The fix follows redirects manually and re-validates EVERY hop, and parses
 * inet_aton-style numeric IP literals before DNS. Redirect follow tests run
 * against a local php -S mock server (tests/fixtures/ssrf-mock-server.php);
 * the loopback-block tests need a public redirector, so they use tinyurl.com
 * / postman-echo.com and are skipped when there is no internet or the
 * redirector stops behaving as expected.
 *
 * C1 (audit round 3, 30 Nov 2026): the Alicloud metadata IP 100.100.100.200
 * was reachable via encoded IP literals. Two root causes: (1) 100.64.0.0/10
 * (CGNAT, RFC 6598) was missing from the private ranges and isPrivateIp()
 * never consulted PRIVATE_CIDR for IPv4 at all (it relied on filter_var's
 * NO_PRIV_RANGE / NO_RES_RANGE flags, which do not cover CGNAT); (2)
 * validateUrl() compared BLOCKED_HOSTS against the RAW host string before
 * numeric-literal parsing, so 0x646464c8 / 1684301000 / octal forms never
 * matched '100.100.100.200' — and the allowPrivateIp() early return sits
 * after that check, so even the incidental range block for 169.254.169.254
 * vanished when private IPs were opted in. The fix canonicalizes the host
 * before the BLOCKED_HOSTS check and makes isPrivateIp() consult
 * PRIVATE_CIDR (now incl. 100.64.0.0/10 and 169.254.0.0/16) for IPv4 too.
 * The metadata-literal tests below run against the LOCAL mock server, so
 * they need no internet: allowPrivateIp(true) lets the test reach the
 * mock server, and the canonical BLOCKED_HOSTS check must still fire on
 * the encoded redirect target.
 */
final class HttpSsrfTest extends TestCase
{
    private const PORT = 18905;

    private $serverProcess = null;

    protected function setUp(): void
    {
        parent::setUp();
    }

    protected function tearDown(): void
    {
        $this->stopServer();
        Http::allowPrivateIp(false);
        Http::proxy(null);
        parent::tearDown();
    }

    private function baseUrl(): string
    {
        return 'http://127.0.0.1:' . self::PORT;
    }

    // --- Numeric IP literals: blocked before any network access ---

    public function testHexLiteralBlocked(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::get('http://0x7f000001:9/x');
    }

    public function testDecimalLiteralBlocked(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::get('http://2130706433:9/x');
    }

    public function testOctalLiteralBlocked(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::get('http://0177.0.0.1:9/x');
    }

    /** @return list<array{string}> */
    public static function loopbackLiteralProvider(): array
    {
        return [
            ['http://127.1:9/x'],
            ['http://127.0.1:9/x'],
            ['http://0x7f.0.0.1:9/x'],
            ['http://0xa9fea9fe:9/x'], // hex for 169.254.169.254 (metadata)
            ['http://0:9/x'],           // 0.0.0.0
            ['http://017700000001:9/x'], // octal single number == 127.0.0.1
        ];
    }

    #[DataProvider('loopbackLiteralProvider')]
    public function testLoopbackLiteralFormsBlocked(string $url): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::get($url);
    }

    public function testStreamHexLiteralBlocked(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::stream('GET', 'http://0x7f000001:9/x');
    }

    // --- C1: metadata IPs in encoded forms (direct + stream) ---
    //
    // Both metadata endpoints, every inet_aton encoding curl understands:
    // hex / decimal / octal single numbers, dotted octal, short forms
    // (a.b.c / a.b), and trailing-dot dotted quads. The Alicloud rows are
    // the C1 hole: on the base commit they pass validateUrl() and the
    // request is actually attempted (proxy 'Empty reply from server').
    // The AWS rows were blocked incidentally via filter_var NO_RES_RANGE;
    // they pin the behaviour and, with allowPrivateIp(true) below, prove
    // the canonical BLOCKED_HOSTS check (the range check is skipped
    // there, so only the canonical comparison can block them).

    /** @return list<array{string}> */
    public static function metadataLiteralProvider(): array
    {
        return [
            // Alicloud 100.100.100.200
            ['http://0x646464c8:9/x'],
            ['http://1684301000:9/x'],
            ['http://014431062310:9/x'],
            ['http://0144.0144.0144.0310:9/x'],
            ['http://100.100.100.200:9/x'],
            ['http://100.100.100.200.:9/x'],
            ['http://100.100.25800:9/x'],
            ['http://100.6579400:9/x'],
            // AWS/GCP/Azure 169.254.169.254
            ['http://0xa9fea9fe:9/x'],
            ['http://2852039166:9/x'],
            ['http://025177524776:9/x'],
            ['http://0251.0376.0251.0376:9/x'],
            ['http://169.254.169.254:9/x'],
            ['http://169.254.169.254.:9/x'],
            ['http://169.254.43518:9/x'],
            ['http://169.16689662:9/x'],
        ];
    }

    #[DataProvider('metadataLiteralProvider')]
    public function testMetadataLiteralFormsBlocked(string $url): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::get($url);
    }

    #[DataProvider('metadataLiteralProvider')]
    public function testMetadataLiteralFormsBlockedWhenPrivateIpAllowed(string $url): void
    {
        // The BLOCKED_HOSTS check runs BEFORE the allowPrivateIp() early
        // return, so a metadata endpoint stays blocked even for an
        // opted-in caller. On the base commit every row here passes
        // validation and the request is attempted instead.
        Http::allowPrivateIp(true);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::get($url);
    }

    public function testStreamMetadataLiteralBlocked(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::stream('GET', 'http://0x646464c8:9/x');
    }

    public function testStreamMetadataLiteralBlockedWhenPrivateIpAllowed(): void
    {
        Http::allowPrivateIp(true);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::stream('GET', 'http://0xa9fea9fe:9/x');
    }

    public function testIsPrivateIpCoversCgnatAndLinkLocal(): void
    {
        $method = new ReflectionMethod(Http::class, 'isPrivateIp');
        // CGNAT 100.64.0.0/10 — the C1 gap (Alicloud metadata lives here).
        $this->assertTrue($method->invoke(null, '100.100.100.200'));
        $this->assertTrue($method->invoke(null, '100.64.0.1'));
        $this->assertTrue($method->invoke(null, '100.127.255.255'));
        $this->assertFalse($method->invoke(null, '100.128.0.1'));
        // Link-local 169.254.0.0/16 — AWS/GCP/Azure metadata lives here.
        $this->assertTrue($method->invoke(null, '169.254.169.254'));
        $this->assertTrue($method->invoke(null, '169.254.0.1'));
        $this->assertFalse($method->invoke(null, '169.253.255.255'));
        // Pre-existing ranges still covered; public still passes.
        $this->assertTrue($method->invoke(null, '127.0.0.1'));
        $this->assertTrue($method->invoke(null, '10.0.0.5'));
        $this->assertTrue($method->invoke(null, '192.168.1.1'));
        $this->assertTrue($method->invoke(null, '0.0.0.0'));
        $this->assertTrue($method->invoke(null, '::1'));
        $this->assertTrue($method->invoke(null, 'fc00::1'));
        $this->assertFalse($method->invoke(null, '8.8.8.8'));
    }

    // --- Numeric literal parser (reflection, pure function) ---

    /** @return list<array{string, string|null}> */
    public static function numericLiteralCases(): array
    {
        return [
            ['0x7f000001', '127.0.0.1'],
            ['2130706433', '127.0.0.1'],
            ['0177.0.0.1', '127.0.0.1'],
            ['127.0.0.1', '127.0.0.1'],
            ['127.1', '127.0.0.1'],
            ['127.0.1', '127.0.0.1'],
            ['0x7f.0.0.1', '127.0.0.1'],
            ['0xa9fea9fe', '169.254.169.254'],
            ['0x646464c8', '100.100.100.200'],
            ['1684301000', '100.100.100.200'],
            ['014431062310', '100.100.100.200'],
            ['100.100.25800', '100.100.100.200'],
            ['2852039166', '169.254.169.254'],
            ['0', '0.0.0.0'],
            ['8.8.8.8', '8.8.8.8'],
            ['0x08080808', '8.8.8.8'],
            ['4294967295', '255.255.255.255'],
            ['0x7f000001.', '127.0.0.1'],
            ['deadbeef', null], // hostname-looking, not a literal
            ['cafe', null],
            ['example.com', null],
            ['08', null], // invalid octal: not a literal, falls through to DNS
            ['1.2.3.4.5', null],
            ['256.0.0.1', null],
            ['4294967296', null],
        ];
    }

    #[DataProvider('numericLiteralCases')]
    public function testParseNumericIpLiteral(string $host, ?string $expected): void
    {
        $method = new ReflectionMethod(Http::class, 'parseNumericIpLiteral');
        $this->assertSame($expected, $method->invoke(null, $host));
    }

    public function testPublicIpLiteralPassesValidation(): void
    {
        $method = new ReflectionMethod(Http::class, 'validateUrl');
        $this->assertSame('http://8.8.8.8/x', $method->invoke(null, 'http://8.8.8.8/x'));
        $this->assertSame('http://0x08080808/x', $method->invoke(null, 'http://0x08080808/x'));
    }

    // --- Redirect URL resolution + method semantics (reflection) ---

    /** @return list<array{string, string, string}> */
    public static function redirectResolutionCases(): array
    {
        return [
            ['http://a.test/x/y', '/z?q=1', 'http://a.test/z?q=1'],
            ['http://a.test/x/y', 'z', 'http://a.test/x/z'],
            ['http://a.test/x/y', '../z', 'http://a.test/z'],
            ['http://a.test/x/y', '../../z', 'http://a.test/z'],
            ['http://a.test/x/y', '//b.test/p', 'http://b.test/p'],
            ['https://a.test/x', 'http://b.test/p#frag', 'http://b.test/p'],
            ['http://a.test/x/y?old=1', '?new=2', 'http://a.test/x/y?new=2'],
            ['http://a.test:8080/x/y', 'sub/', 'http://a.test:8080/x/sub/'],
            ['http://a.test/x/y', './z', 'http://a.test/x/z'],
        ];
    }

    #[DataProvider('redirectResolutionCases')]
    public function testResolveRedirectUrl(string $base, string $location, string $expected): void
    {
        $method = new ReflectionMethod(Http::class, 'resolveRedirectUrl');
        $this->assertSame($expected, $method->invoke(null, $base, $location));
    }

    public function testResolveRedirectRejectsNonHttpScheme(): void
    {
        $method = new ReflectionMethod(Http::class, 'resolveRedirectUrl');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/non-HTTP/');
        $method->invoke(null, 'http://a.test/x', 'ftp://a.test/x');
    }

    /** @return list<array{int, string, mixed, string, mixed}> */
    public static function redirectMethodCases(): array
    {
        return [
            [301, 'POST', ['a' => 'b'], 'GET', null],
            [302, 'POST', ['a' => 'b'], 'GET', null],
            [303, 'POST', ['a' => 'b'], 'GET', null],
            [303, 'PUT', ['a' => 'b'], 'GET', null],
            [303, 'HEAD', null, 'HEAD', null],
            [301, 'PUT', ['a' => 'b'], 'PUT', ['a' => 'b']],
            [307, 'POST', ['a' => 'b'], 'POST', ['a' => 'b']],
            [308, 'POST', ['a' => 'b'], 'POST', ['a' => 'b']],
            [307, 'DELETE', null, 'DELETE', null],
        ];
    }

    #[DataProvider('redirectMethodCases')]
    public function testRedirectMethodAndBody(int $status, string $method, mixed $data, string $wantMethod, mixed $wantData): void
    {
        $ref = new ReflectionMethod(Http::class, 'redirectMethodAndBody');
        $this->assertSame([$wantMethod, $wantData], $ref->invoke(null, $status, $method, $data));
    }

    public function testStripAuthOnOriginChange(): void
    {
        $ref = new ReflectionMethod(Http::class, 'stripAuthOnOriginChange');
        $headers = ['Authorization' => 'Bearer secret', 'X-Test' => 'keep'];
        // Same host: kept.
        $this->assertSame(
            $headers,
            $ref->invoke(null, $headers, 'https://a.test/x', 'https://a.test/y')
        );
        // Cross-host: Authorization dropped, other headers kept.
        $this->assertSame(
            ['X-Test' => 'keep'],
            $ref->invoke(null, $headers, 'https://a.test/x', 'https://b.test/y')
        );
        // https -> http downgrade on the same host: dropped as well.
        $this->assertSame(
            ['X-Test' => 'keep'],
            $ref->invoke(null, $headers, 'https://a.test/x', 'http://a.test/y')
        );
    }

    // --- Redirect following against the local mock server (private IP opt-in) ---

    public function testNormalGetUnaffected(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $response = Http::get($this->baseUrl() . '/ok');
        $this->assertSame(200, $response->status());
        $this->assertSame('OK-BODY', $response->body());
    }

    public function testNormalPostUnaffected(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $response = Http::post($this->baseUrl() . '/echo-method', ['a' => 'b']);
        $this->assertSame(200, $response->status());
        $data = $response->json();
        $this->assertSame('POST', $data['method']);
        $this->assertStringContainsString('a=b', (string) $data['body']);
    }

    public function testRedirect301ToRelativePathFollowed(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $response = Http::get($this->baseUrl() . '/redir-301-ok');
        $this->assertSame(200, $response->status());
        $this->assertSame('OK-BODY', $response->body());
    }

    public function testRedirectAbsoluteUrlFollowed(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $response = Http::get($this->baseUrl() . '/redir-301-abs');
        $this->assertSame(200, $response->status());
        $this->assertSame('OK-BODY', $response->body());
    }

    public function testRedirectChainFollowed(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $response = Http::get($this->baseUrl() . '/redir-chain-ok');
        $this->assertSame(200, $response->status());
        $this->assertSame('OK-BODY', $response->body());
    }

    public function testRedirect301PostBecomesGet(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $response = Http::post($this->baseUrl() . '/redir-301-post', ['a' => 'b']);
        $this->assertSame(200, $response->status());
        $data = $response->json();
        $this->assertSame('GET', $data['method']);
        $this->assertSame('', (string) $data['body']);
    }

    public function testRedirect302PostBecomesGet(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $response = Http::post($this->baseUrl() . '/redir-302-post', ['a' => 'b']);
        $data = $response->json();
        $this->assertSame('GET', $data['method']);
        $this->assertSame('', (string) $data['body']);
    }

    public function testRedirect303PostBecomesGet(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $response = Http::post($this->baseUrl() . '/redir-303-post', ['a' => 'b']);
        $data = $response->json();
        $this->assertSame('GET', $data['method']);
        $this->assertSame('', (string) $data['body']);
    }

    public function testRedirect307PostKeepsMethodAndBody(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $response = Http::post($this->baseUrl() . '/redir-307-post', ['a' => 'b']);
        $this->assertSame(200, $response->status());
        $data = $response->json();
        $this->assertSame('POST', $data['method']);
        $this->assertStringContainsString('a=b', (string) $data['body']);
    }

    public function testRedirect308PostKeepsMethodAndBody(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $response = Http::post($this->baseUrl() . '/redir-308-post', ['a' => 'b']);
        $data = $response->json();
        $this->assertSame('POST', $data['method']);
        $this->assertStringContainsString('a=b', (string) $data['body']);
    }

    public function testRedirectLoopbackFollowedWhenPrivateIpAllowed(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $response = Http::get($this->baseUrl() . '/redir-301-loopback');
        $this->assertSame(200, $response->status());
        $this->assertStringContainsString('CANARY-SSRF-HIT', $response->body());
    }

    public function testMaxRedirectsExceeded(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/Maximum \(5\) redirects/');
        Http::get($this->baseUrl() . '/redir-loop');
    }

    public function testStreamFollowsRedirectAndDiscardsRedirectBody(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $chunks = [];
        $response = Http::stream(
            'GET',
            $this->baseUrl() . '/redir-301-stream',
            null,
            [],
            static function (string $chunk) use (&$chunks): void {
                $chunks[] = $chunk;
            }
        );
        $this->assertSame(200, $response->status());
        $this->assertSame('CHUNK-1CHUNK-2', $response->body());
        $this->assertSame('CHUNK-1CHUNK-2', implode('', $chunks));
        $this->assertStringNotContainsString('REDIRECT-BODY', $response->body());
        $this->assertStringNotContainsString('REDIRECT-BODY', implode('', $chunks));
    }

    // --- Redirect to loopback BLOCKED (protection on; public redirector) ---
    //
    // httpbin.org's /redirect-to refuses loopback targets itself (403), so
    // these tests use redirectors that still issue the redirect:
    // tinyurl.com/2cfu49ot (301 -> http://127.0.0.1:18099/canary, set up by
    // the original verifier) and postman-echo.com/redirect-to (302 to any
    // URL). Each test first checks the redirector still behaves as expected
    // and skips otherwise, so link rot / service changes skip instead of
    // failing. A transport error on the public hop (e.g. this VM's flaky
    // egress proxy closing the transfer early: 'transfer closed with N
    // bytes remaining to read') is likewise inconclusive — the loopback was
    // never fetched — so the assertion helper skips instead of failing;
    // only a followed redirect fails hard. The loopback target never needs
    // a live server: the block throws while validating the redirect target,
    // before any connection.
    //
    // R1A-N1 made Http ignore ambient proxy env vars, so in a
    // proxy-required environment (this sandbox) the Http::get() under
    // test must be pointed at the egress proxy EXPLICITLY via
    // Http::proxy() — otherwise the public hop dies with a transport
    // error ('wrong version number': direct TLS to a host that only
    // answers via the proxy) and the helper below skips as inconclusive.
    // requireRedirector() needs no such help: its raw curl honours the
    // ambient env vars. tearDown() resets the proxy to null.

    /**
     * Point Http at the egress proxy from the environment, so the public
     * redirector hop is reachable in proxy-required environments.
     * Reads https_proxy first, then http_proxy; when neither is set the
     * request goes direct, which is correct on a machine with direct
     * internet access.
     */
    private function useAmbientProxy(): void
    {
        $proxy = getenv('https_proxy') ?: getenv('http_proxy');
        if (is_string($proxy) && $proxy !== '') {
            Http::proxy($proxy);
        }
    }

    private function hasInternet(): bool
    {
        return @fsockopen('httpbin.org', 443, $errno, $errstr, 2) !== false;
    }

    /**
     * Skip the test unless $url answers with a redirect to a Location
     * containing $needle (raw curl, no follow).
     */
    private function requireRedirector(string $url, string $needle): void
    {
        if (!$this->hasInternet()) {
            $this->markTestSkipped('No internet: redirect-block test needs a public redirector');
        }
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER => true,
            CURLOPT_NOBODY => true,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $response = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        $location = '';
        if (is_string($response) && preg_match('/^Location:\s*(.+?)\s*$/mi', $response, $m) === 1) {
            $location = $m[1];
        }
        if (!in_array($code, [301, 302, 303, 307, 308], true) || !str_contains($location, $needle)) {
            $this->markTestSkipped('Public redirector unavailable or changed: ' . $url);
        }
    }

    /**
     * Assert a request to a public redirector is SSRF-blocked on the
     * redirect hop to loopback. Three outcomes:
     *
     *  - RuntimeException containing 'SSRF blocked': the fix worked — the
     *    redirect target was rejected while validating the hop, before any
     *    connection. PASS.
     *  - Any other RuntimeException mentioning 127.0.0.1: the redirect was
     *    FOLLOWED and the loopback was contacted (no canary server listens
     *    on the target port, so a followed redirect surfaces as a connect
     *    error, e.g. 'Failed to connect to 127.0.0.1 port ...: Connection
     *    refused'). That is the real hole: HARD FAIL.
     *  - Any other RuntimeException (e.g. 'transfer closed with N bytes
     *    remaining to read' from this VM's flaky egress proxy): the
     *    transport died on the public hop before the redirect target was
     *    ever validated or fetched, so it proves nothing about the fix:
     *    SKIP as inconclusive instead of failing.
     *  - Success: the redirect was followed and returned a body: HARD FAIL.
     *
     * @param callable(): HttpResponse $call
     */
    private function assertRedirectToLoopbackBlocked(callable $call): void
    {
        try {
            $response = $call();
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
            if (str_contains($message, 'SSRF blocked')) {
                // The block fired: assert it explicitly so the test is not
                // flagged risky for performing no assertions.
                $this->assertStringContainsString('SSRF blocked', $message);
                return;
            }
            if (str_contains($message, '127.0.0.1')) {
                $this->fail('Redirect to loopback was followed and contacted: ' . $message);
            }
            $this->markTestSkipped(
                'Inconclusive transport error (network/proxy flake), not an SSRF verdict: ' . $message
            );
        }
        $this->fail('Redirect to loopback was followed: status=' . $response->status()
            . ' body=' . substr($response->body(), 0, 80));
    }

    public function testRedirectToLoopbackBlocked301(): void
    {
        $url = 'https://tinyurl.com/2cfu49ot';
        $this->requireRedirector($url, '127.0.0.1');
        $this->useAmbientProxy();
        $this->assertRedirectToLoopbackBlocked(static fn () => Http::get($url));
    }

    public function testRedirectToLoopbackBlocked302(): void
    {
        $url = 'https://postman-echo.com/redirect-to?url=' . rawurlencode('http://127.0.0.1:18905/canary');
        $this->requireRedirector($url, '127.0.0.1');
        $this->useAmbientProxy();
        $this->assertRedirectToLoopbackBlocked(static fn () => Http::get($url));
    }

    public function testRedirectChainToLoopbackBlocked(): void
    {
        // Hop 1 (public): postman-echo 302 -> tinyurl. Hop 2: tinyurl 301 -> loopback.
        $middle = 'https://tinyurl.com/2cfu49ot';
        $url = 'https://postman-echo.com/redirect-to?url=' . rawurlencode($middle);
        $this->requireRedirector($url, 'tinyurl.com');
        $this->requireRedirector($middle, '127.0.0.1');
        $this->useAmbientProxy();
        $this->assertRedirectToLoopbackBlocked(static fn () => Http::get($url));
    }

    public function testStreamRedirectToLoopbackBlocked(): void
    {
        $url = 'https://tinyurl.com/2cfu49ot';
        $this->requireRedirector($url, '127.0.0.1');
        $this->useAmbientProxy();
        $this->assertRedirectToLoopbackBlocked(static fn () => Http::stream('GET', $url));
    }

    // --- C1: redirect to an ENCODED metadata IP (local mock server) ---
    //
    // allowPrivateIp(true) is needed to reach the mock server at
    // 127.0.0.1, which also proves the canonical BLOCKED_HOSTS check
    // fires even when private IPs are opted in. On the base commit the
    // redirect hop passes validation and curl actually attempts the
    // metadata IP (proxy error, no 'SSRF blocked'), so these fail there.

    public function testRedirectToEncodedAlicloudMetadataBlocked301(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::get($this->baseUrl() . '/redir-301-meta-ali-hex');
    }

    public function testRedirectToEncodedAlicloudMetadataBlockedDecimal(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::get($this->baseUrl() . '/redir-301-meta-ali-dec');
    }

    public function testRedirectToEncodedAlicloudMetadataBlockedOctal(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::get($this->baseUrl() . '/redir-301-meta-ali-oct');
    }

    public function testRedirectToEncodedAwsMetadataBlocked301(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::get($this->baseUrl() . '/redir-301-meta-aws-hex');
    }

    public function testRedirectChainToEncodedMetadataBlocked(): void
    {
        // Hop 1 (local): /redir-chain-meta -> /redir-301-meta-ali-hex.
        // Hop 2: encoded Alicloud metadata IP — must be blocked there.
        Http::allowPrivateIp(true);
        $this->startServer();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::get($this->baseUrl() . '/redir-chain-meta');
    }

    public function testStreamRedirectToEncodedMetadataBlocked(): void
    {
        Http::allowPrivateIp(true);
        $this->startServer();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/SSRF blocked/');
        Http::stream('GET', $this->baseUrl() . '/redir-301-meta-ali-hex');
    }

    // --- Mock server helpers (same pattern as AiStreamingTest) ---

    private function startServer(): void
    {
        if ($this->serverProcess !== null) {
            return;
        }
        $log = sys_get_temp_dir() . '/ssrf-mock-server.log';
        $router = __DIR__ . '/../fixtures/ssrf-mock-server.php';
        $attempts = 0;
        while ($attempts < 3) {
            $attempts++;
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
                [PHP_BINARY, '-S', '127.0.0.1:' . self::PORT, $router],
                [0 => ['file', $nul, 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'w']],
                $pipes
            );
            if (!is_resource($process)) {
                $this->stopServer();
                continue;
            }
            $this->serverProcess = $process;
            $deadline = microtime(true) + 5.0;
            while (microtime(true) < $deadline) {
                $socket = @fsockopen('127.0.0.1', self::PORT, $errno, $errstr, 0.2);
                if ($socket !== false) {
                    fclose($socket);
                    return;
                }
                usleep(100000);
            }
            $this->stopServer();
        }
        $this->fail('Mock SSRF server did not start on port ' . self::PORT);
    }

    private function stopServer(): void
    {
        if ($this->serverProcess === null) {
            return;
        }
        $process = $this->serverProcess;
        $this->serverProcess = null;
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
            $socket = @fsockopen('127.0.0.1', self::PORT, $errno, $errstr, 0.2);
            if ($socket === false) {
                return;
            }
            fclose($socket);
            usleep(100000);
        }
    }
}
