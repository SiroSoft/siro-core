<?php

declare(strict_types=1);

namespace Siro\Core\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Siro\Core\Request;

/**
 * Attack tests for APP_TRUSTED_PROXIES:
 * - CIDR entries (documented in the skeleton .env.example) were
 *   silently dropped, so only exact IPs were ever trusted.
 * - X-Forwarded-For was read leftmost-first, so a client could spoof
 *   its IP (throttle/audit identity) by sending its own XFF header
 *   through a trusted proxy that appends the real address.
 */
final class TrustedProxyCidrTest extends TestCase
{
    /** @var array<mixed> */
    private array $savedServer = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->savedServer = $_SERVER;
        Request::resetCache();
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->savedServer;
        unset($_ENV['APP_TRUSTED_PROXIES']);
        putenv('APP_TRUSTED_PROXIES');
        Request::resetCache();
        parent::tearDown();
    }

    private function ipWith(string $trusted, string $remoteAddr, ?string $xff = null): string
    {
        $_ENV['APP_TRUSTED_PROXIES'] = $trusted;
        putenv('APP_TRUSTED_PROXIES=' . $trusted);
        $_SERVER = [
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/',
            'REMOTE_ADDR' => $remoteAddr,
        ];
        if ($xff !== null) {
            $_SERVER['HTTP_X_FORWARDED_FOR'] = $xff;
        }
        Request::resetCache();

        return Request::fromGlobals()->ip();
    }

    public function testCidrTrustedProxyIsHonoured(): void
    {
        self::assertSame(
            '5.6.7.8',
            $this->ipWith('172.16.0.0/12', '172.20.0.5', '5.6.7.8')
        );
    }

    public function testIpOutsideCidrCannotSpoofForwardedFor(): void
    {
        self::assertSame(
            '203.0.113.9',
            $this->ipWith('172.16.0.0/12', '203.0.113.9', '5.6.7.8')
        );
    }

    public function testClientSuppliedXffDoesNotSpoofThroughTrustedProxy(): void
    {
        // Attacker sends XFF: 9.9.9.9; the trusted proxy appends the
        // real client address. The spoofed leftmost entry must lose.
        self::assertSame(
            '198.51.100.7',
            $this->ipWith('10.0.0.1', '10.0.0.1', '9.9.9.9, 198.51.100.7')
        );
    }

    public function testTrustedChainEntriesAreSkippedFromTheRight(): void
    {
        self::assertSame(
            '198.51.100.7',
            $this->ipWith(
                '10.0.0.0/8',
                '10.0.0.1',
                '198.51.100.7, 10.0.0.2, 10.0.0.3'
            )
        );
    }

    public function testInvalidCidrEntriesAreIgnoredNotTrusted(): void
    {
        self::assertSame(
            '10.0.0.9',
            $this->ipWith('10.0.0.0/99, bogus/8, 10.0.0.0/x', '10.0.0.9', '5.6.7.8')
        );
    }

    public function testIpv6CidrTrustedProxy(): void
    {
        self::assertSame(
            '2001:db8::1',
            $this->ipWith('fd00::/8', 'fd00::5', '2001:db8::1')
        );
    }
}
