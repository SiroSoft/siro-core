<?php

declare(strict_types=1);

namespace Siro\Core;

use RuntimeException;

/**
 * Zero-dependency HTTP client.
 *
 * Static methods for GET/POST/PUT/PATCH/DELETE requests via cURL.
 * Returns HttpResponse objects with status, body, JSON parsing, and headers.
 *
 * @package Siro\Core
 */

final class Http
{
    private static int $timeout = 30;
    private static bool $verifySsl = true;
    /**
     * Default cap on response bodies (bytes). 10 MB: untrusted HTTP
     * responses must not grow the process without bound (M3). null =
     * unlimited (opt-out, e.g. for trusted large downloads — see
     * RuntimeManager::download(), which sets its own limit instead).
     * Per-request overrides take precedence over this default.
     */
    private static ?int $maxResponseSize = 10485760;
    /**
     * Explicit outbound proxy URL, or null for "no proxy". Default null:
     * Http never honors ambient proxy env vars (http_proxy/https_proxy)
     * — libcurl would otherwise route even SSRF-validated requests
     * through a proxy that resolves hostnames itself (R1A-N1). Set an
     * explicit proxy with proxy(); pass null to go back to direct.
     */
    private static ?string $proxy = null;
    /** @var array<string, string> */ private static array $defaultHeaders = [];
    private static bool $ssrfProtectionEnabled = true;
    /**
     * Explicit opt-in to allow private-IP targets (e.g. webhooks to a
     * localhost catcher in development). Default false: SSRF protection
     * stays on unless the application opts in — see allowPrivateIp() and
     * the WEBHOOK_ALLOW_PRIVATE_IP env toggle. Never enabled implicitly.
     */
    private static bool $allowPrivateIp = false;

    // --- Execution tracing ---
    /** @var array<int, array{method: string, url: string, status: int, duration_ms: float, error: string}> */
    private static array $capturedCalls = [];
    private static bool $captureEnabled = false;

    /** @var array<string> */
    private const BLOCKED_HOSTS = [
        '169.254.169.254',  // AWS/GCP/Azure metadata
        '100.100.100.200',  // Alicloud metadata
    ];

    /** @var array<string> */
    private const PRIVATE_CIDR = [
        '127.0.0.0/8',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
        '100.64.0.0/10',  // CGNAT (RFC 6598) — includes Alicloud metadata 100.100.100.200
        '169.254.0.0/16', // Link-local (RFC 3927) — includes AWS/GCP/Azure metadata 169.254.169.254
        '224.0.0.0/4',    // IPv4 multicast (RFC 5771)
        '::1/128',
        '::/128',         // IPv6 unspecified address
        'fe80::/10',      // IPv6 link-local (RFC 4291)
        'fc00::/7',
        'ff00::/8',       // IPv6 multicast (RFC 4291)
    ];

    /** @var array<string> Header names stripped on any origin change (M2). */
    private const CREDENTIAL_HEADERS = [
        'authorization',
        'cookie',
        'x-api-key',
        'proxy-authorization',
    ];

    public static function disableSsrfProtection(): void
    {
        self::$ssrfProtectionEnabled = false;
    }

    /**
     * Opt in to allowing private-IP targets (loopback, RFC 1918, …) for
     * outbound requests. Default is false — SSRF protection stays on.
     * The same opt-in can be set without code via the environment:
     * WEBHOOK_ALLOW_PRIVATE_IP=true (e.g. in .env). Intended for
     * developer-configured webhook endpoints / local test receivers;
     * never enable it for user-supplied URLs.
     */
    public static function allowPrivateIp(bool $allow = true): void
    {
        self::$allowPrivateIp = $allow;
    }

    /**
     * Whether private-IP targets are currently allowed: either the
     * programmatic opt-in (allowPrivateIp()) or the explicit env toggle
     * WEBHOOK_ALLOW_PRIVATE_IP=true. Anything else (missing, "false",
     * "0", …) means blocked.
     */
    public static function isPrivateIpAllowed(): bool
    {
        if (self::$allowPrivateIp) {
            return true;
        }
        $env = Env::get('WEBHOOK_ALLOW_PRIVATE_IP', '');
        return $env !== null && $env !== '' && filter_var($env, FILTER_VALIDATE_BOOLEAN);
    }

    public static function timeout(int $seconds): void
    {
        self::$timeout = max(1, $seconds);
    }

    /**
     * Current timeout (seconds). Getters exist so callers that temporarily
     * raise the timeout can save/restore the previous value instead of
     * restoring a hardcoded default (M7).
     */
    public static function getTimeout(): int
    {
        return self::$timeout;
    }

    /**
     * Set the default response-size cap (bytes). null (or 0) = unlimited.
     * Default 10 MB. Callers that need a larger body for one request pass
     * a per-request override to get()/post()/stream() instead of changing
     * this process-wide default.
     */
    public static function maxResponseSize(?int $bytes): void
    {
        self::$maxResponseSize = ($bytes === null || $bytes <= 0) ? null : $bytes;
    }

    /** Current default response-size cap in bytes, or null for unlimited. */
    public static function getMaxResponseSize(): ?int
    {
        return self::$maxResponseSize;
    }

    /**
     * Set an explicit outbound proxy URL (e.g. 'http://127.0.0.1:8080'),
     * or null to go direct. By default Http uses NO proxy at all, even
     * when http_proxy/https_proxy env vars are set (R1A-N1).
     */
    public static function proxy(?string $proxy): void
    {
        self::$proxy = ($proxy === null || trim($proxy) === '') ? null : trim($proxy);
    }

    /** The explicit proxy URL, or null when requests go direct. */
    public static function getProxy(): ?string
    {
        return self::$proxy;
    }

    /**
     * Set TLS verification. Every call applies (M6): the old
     * first-call-wins latch is gone, so a verify(false) in one place no
     * longer disables verification process-wide forever.
     */
    public static function verify(bool $verify = true): void
    {
        self::$verifySsl = $verify;
    }

    /** Whether TLS peer/host verification is currently enabled. */
    public static function isSslVerificationEnabled(): bool
    {
        return self::$verifySsl;
    }

    /**
     * Effective response-size cap for one request: the per-request
     * override wins (0 = unlimited for this request, null = use the
     * process default); otherwise the static default. Returns null for
     * unlimited.
     */
    private static function effectiveMaxSize(?int $perRequest): ?int
    {
        if ($perRequest !== null) {
            return $perRequest <= 0 ? null : $perRequest;
        }
        return self::$maxResponseSize;
    }

    /** @return array<int, mixed> curl proxy options (R1A-N1). */
    private static function curlProxyOptions(): array
    {
        if (self::$proxy === null) {
            // Explicit empty proxy: libcurl must NOT fall back to the
            // ambient http_proxy/https_proxy env vars.
            return [CURLOPT_PROXY => ''];
        }
        return [
            CURLOPT_PROXY => self::$proxy,
            // Even with an explicit proxy, loopback/private targets go
            // direct — a proxy must never be the one resolving them.
            CURLOPT_NOPROXY => 'localhost,127.0.0.1,::1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16,169.254.0.0/16',
        ];
    }

    /**
     * Strip the brackets parse_url() keeps around IPv6 literal hosts:
     * parse_url('http://[::1]/', PHP_URL_HOST) returns '[::1]', which
     * matches no IP check and resolves to nothing. The brackets belong
     * to the URL syntax, not the address — curl still receives the
     * original bracketed URL.
     */
    private static function normalizeHost(string $host): string
    {
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            return substr($host, 1, -1);
        }
        return $host;
    }

    /**
     * Resolve $host to its IP addresses (both families) for SSRF
     * validation and DNS pinning. Numeric IP literals are canonicalized
     * first (never DNS-resolved); hostnames resolve A records via
     * gethostbynamel() and AAAA records via dns_get_record(). Returns []
     * when nothing resolves.
     *
     * @return array<int, string>
     */
    private static function resolveHostIps(string $host): array
    {
        $host = self::normalizeHost($host);
        $literalIp = self::parseNumericIpLiteral($host);
        if ($literalIp !== null) {
            return [$literalIp];
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [$host];
        }
        $ips = gethostbynamel($host) ?: [];
        $aaaa = dns_get_record($host, DNS_AAAA);
        if (is_array($aaaa)) {
            foreach ($aaaa as $record) {
                $ipv6 = $record['ipv6'] ?? null;
                if (is_string($ipv6) && filter_var($ipv6, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
                    $ips[] = $ipv6;
                }
            }
        }
        /** @var array<int, string> $ips */
        return array_values(array_unique($ips));
    }

    /**
     * Whether $url points at a private/reserved/blocked target: any
     * resolved address (A or AAAA, incl. encoded numeric literals) in a
     * private/reserved range, or a canonicalized blocked metadata host.
     * Unresolvable hosts return false (cannot be classified; the hint
     * caller treats them as "not known private"). Shared by Http's own
     * guard and by WebhookTestCommand::isPrivateUrl() (R1A-note-1), so
     * there is exactly one private-target definition in the codebase.
     */
    public static function isPrivateTarget(string $url): bool
    {
        $parsed = parse_url($url);
        if ($parsed === false || !isset($parsed['host'])) {
            return false;
        }
        $host = self::normalizeHost($parsed['host']);
        $canonicalHost = self::parseNumericIpLiteral($host) ?? strtolower(rtrim($host, '.'));
        if (in_array($canonicalHost, self::BLOCKED_HOSTS, true)) {
            return true;
        }
        foreach (self::resolveHostIps($host) as $ip) {
            if (self::isPrivateIp($ip)) {
                return true;
            }
        }
        return false;
    }

    /**
     * CURLOPT_RESOLVE entries pinning $url's hostname to the addresses
     * validated by validateUrl() (R1A-N2): curl connects to a validated
     * address instead of re-resolving, so a DNS answer that changes
     * between validation and connect (rebinding) cannot redirect the
     * request to a private address. The hostname is preserved in the
     * entry, so TLS verification / SNI still see the original host.
     * IP-literal hosts need no pinning (nothing to re-resolve).
     *
     * @return array<int, string> e.g. ['example.com:443:93.184.216.34,2606:2800:220:1:248:1893:25c8:1946']
     */
    public static function resolveForCurl(string $url): array
    {
        $parsed = parse_url($url);
        if ($parsed === false || !isset($parsed['host'])) {
            return [];
        }
        $host = self::normalizeHost($parsed['host']);
        if (self::parseNumericIpLiteral($host) !== null || filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return [];
        }
        $ips = self::resolveHostIps($host);
        if ($ips === []) {
            return [];
        }
        $scheme = strtolower($parsed['scheme'] ?? 'http');
        $port = $parsed['port'] ?? ($scheme === 'https' ? 443 : 80);
        return [$host . ':' . $port . ':' . implode(',', $ips)];
    }

    /**
     * Validate an outbound URL against the SSRF guard and return it
     * unchanged. Public so other transports (RuntimeManager::download(),
     * Storage's S3 methods) share this one validator instead of growing
     * their own. $allowPrivate skips only the private-range check (for
     * operator-configured endpoints such as a local S3/MinIO); the
     * blocked-metadata-host check always runs.
     *
     * @throws \RuntimeException when the URL is blocked.
     */
    public static function validateUrl(string $url, bool $allowPrivate = false): string
    {
        if (!self::$ssrfProtectionEnabled) {
            return $url;
        }

        $parsed = parse_url($url);
        if ($parsed === false || !isset($parsed['host'])) {
            throw new \RuntimeException('Invalid URL: unable to parse host');
        }

        $host = self::normalizeHost($parsed['host']);

        // Block known sensitive hosts — ALWAYS, even when private IPs
        // are explicitly allowed (a metadata endpoint is never a
        // legitimate webhook target). The host is CANONICALIZED first:
        // curl parses inet_aton-style numeric literals (0x646464c8,
        // 1684301000, 0144.0144.0144.0310, trailing-dot forms) as the
        // metadata IPs, so comparing the raw host string against
        // BLOCKED_HOSTS misses every encoded form. The canonical dotted
        // quad is compared instead.
        $canonicalHost = self::parseNumericIpLiteral($host) ?? strtolower(rtrim($host, '.'));
        if (in_array($canonicalHost, self::BLOCKED_HOSTS, true)) {
            throw new \RuntimeException('SSRF blocked: target host is blocked');
        }

        // Explicit opt-in (allowPrivateIp() or WEBHOOK_ALLOW_PRIVATE_IP=true,
        // or the $allowPrivate parameter for operator-configured
        // endpoints) lifts only the private-range check, for
        // developer-configured endpoints such as a localhost webhook
        // catcher.
        if ($allowPrivate || self::isPrivateIpAllowed()) {
            return $url;
        }

        // Resolve hostname to IP(s) for private range check — BOTH
        // families (M1): gethostbynamel() is IPv4-only, so a hostname
        // with a public A record and a private AAAA record used to pass
        // validation while curl connected over IPv6. Numeric IP literals
        // (decimal/hex/octal, inet_aton forms) are parsed BEFORE DNS:
        // gethostbynamel() may wildcard-resolve them to a public IP
        // while curl parses them as loopback/private (e.g. 0x7f000001 is
        // 127.0.0.1 to curl, but resolved to a public IP here).
        $ips = self::resolveHostIps($host);
        if ($ips === []) {
            throw new \RuntimeException('SSRF blocked: unable to resolve host');
        }

        foreach ($ips as $ip) {
            if (self::isPrivateIp($ip)) {
                throw new \RuntimeException('SSRF blocked: target resolves to private IP range');
            }
        }

        return $url;
    }

    /**
     * Parse an inet_aton-style numeric IPv4 literal into a canonical
     * dotted-quad string, or null when $host is not such a literal.
     *
     * curl (via inet_aton) accepts far more than dotted quads: a single
     * number (decimal `2130706433`, hex `0x7f000001`, octal `017700000001`),
     * short forms (`127.1`, `127.0.1`), and per-part bases (`0177.0.0.1`,
     * `0x7f.0.0.1`). A hostname that merely looks hex-ish (`deadbeef`,
     * `cafe`) is NOT a literal and returns null so normal DNS applies.
     */
    private static function parseNumericIpLiteral(string $host): ?string
    {
        $host = rtrim($host, '.');
        if ($host === '' || !preg_match('/^[0-9a-fA-FxX.]+$/', $host)) {
            return null;
        }
        $parts = explode('.', $host);
        $count = count($parts);
        if ($count > 4) {
            return null;
        }
        $values = [];
        foreach ($parts as $part) {
            if ($part === '') {
                return null;
            }
            $lower = strtolower($part);
            if (str_starts_with($lower, '0x')) {
                $hex = substr($part, 2);
                if ($hex === '' || !ctype_xdigit($hex)) {
                    return null;
                }
                $values[] = hexdec($hex);
            } elseif (strlen($part) > 1 && $part[0] === '0' && ctype_digit($part)) {
                if (!preg_match('/^[0-7]+$/', $part)) {
                    return null; // e.g. 08/09: invalid octal, not a literal
                }
                $values[] = octdec($part);
            } elseif (ctype_digit($part)) {
                $values[] = (int) $part;
            } else {
                return null;
            }
        }
        // inet_aton ranges: every part but the last is one octet; the
        // last part holds the remaining bytes (up to 32 bits for a single
        // number, 24 for a.b, 16 for a.b.c, 8 for a.b.c.d).
        for ($i = 0; $i < $count - 1; $i++) {
            if ($values[$i] > 255) {
                return null;
            }
        }
        $maxLast = (1 << (8 * (5 - $count))) - 1;
        if ($values[$count - 1] > $maxLast) {
            return null;
        }
        $octets = [];
        for ($i = 0; $i < $count - 1; $i++) {
            $octets[] = (int) $values[$i];
        }
        $last = (int) $values[$count - 1];
        $remaining = 4 - ($count - 1);
        for ($i = $remaining - 1; $i >= 0; $i--) {
            $octets[] = ($last >> (8 * $i)) & 0xff;
        }
        return implode('.', $octets);
    }

    private static function isPrivateIp(string $ip): bool
    {
        // Check for IPv4-mapped IPv6 (::ffff:0:0/96)
        $binary = inet_pton($ip);
        if (
            $binary !== false && strlen($binary) === 16 && str_starts_with(
                $binary,
                "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xff\xff"
            )
        ) {
            $ipv4 = inet_ntop(substr($binary, 12));
            if ($ipv4 !== false) {
                return self::isPrivateIp($ipv4);
            }
        }

        // Explicit CIDR list (both families) is the single source of
        // truth for private/reserved ranges. filter_var's
        // NO_PRIV_RANGE / NO_RES_RANGE flags do NOT cover CGNAT
        // 100.64.0.0/10, so the list must be consulted directly —
        // relying on filter_var alone left 100.100.100.200 (Alicloud
        // metadata) reachable via encoded IP literals.
        foreach (self::PRIVATE_CIDR as $cidr) {
            if (self::ipInCidr($ip, $cidr)) {
                return true;
            }
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            return false;
        }

        // IPv4: filter_var flags cover reserved ranges not listed above
        // (e.g. 0.0.0.0/8).
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return true;
        }
        return false;
    }

    /**
     * Whether $ip falls inside $cidr ('a.b.c.d/n' or IPv6 'x::/n').
     * Returns false when the address families differ or either side is
     * not a valid IP / CIDR.
     */
    private static function ipInCidr(string $ip, string $cidr): bool
    {
        $parts = explode('/', $cidr);
        $subnet = $parts[0];
        $mask = isset($parts[1]) ? (int) $parts[1] : null;
        $ipBin = inet_pton($ip);
        $subnetBin = inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }
        $maxBits = strlen($ipBin) * 8;
        $mask = $mask === null ? $maxBits : (int) $mask;
        if ($mask < 0 || $mask > $maxBits) {
            return false;
        }
        $maskBin = str_repeat("\xff", (int) ($mask / 8));
        if ($mask % 8 !== 0) {
            $maskBin .= chr((0xff << (8 - ($mask % 8))) & 0xff);
        }
        $maskBin = str_pad($maskBin, strlen($ipBin), "\x00");
        return ($ipBin & $maskBin) === ($subnetBin & $maskBin);
    }

    /** @param array<string, string> $headers */ public static function withHeaders(array $headers): void
    {
        self::$defaultHeaders = array_merge(self::$defaultHeaders, $headers);
    }

    /**
     * @param array<string, string> $query
     * @param array<string, string> $headers
     * @param int|null $maxResponseSize per-request body cap in bytes:
     *        null = process default (10 MB), 0 = unlimited.
     */
    public static function get(
        string $url,
        array $query = [],
        array $headers = [],
        ?int $maxResponseSize = null
    ): HttpResponse {
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        return self::request('GET', $url, null, $headers, $maxResponseSize);
    }

    /**
     * @param array<string, string> $headers
     * @param int|null $maxResponseSize per-request body cap in bytes:
     *        null = process default (10 MB), 0 = unlimited.
     */
    public static function post(
        string $url,
        mixed $data = null,
        array $headers = [],
        ?int $maxResponseSize = null
    ): HttpResponse {
        return self::request('POST', $url, $data, $headers, $maxResponseSize);
    }

    /** @param array<string, string> $headers */
    public static function put(
        string $url,
        mixed $data = null,
        array $headers = [],
        ?int $maxResponseSize = null
    ): HttpResponse {
        return self::request('PUT', $url, $data, $headers, $maxResponseSize);
    }

    /** @param array<string, string> $headers */
    public static function patch(
        string $url,
        mixed $data = null,
        array $headers = [],
        ?int $maxResponseSize = null
    ): HttpResponse {
        return self::request('PATCH', $url, $data, $headers, $maxResponseSize);
    }

    /** @param array<string, string> $headers */
    public static function delete(
        string $url,
        mixed $data = null,
        array $headers = [],
        ?int $maxResponseSize = null
    ): HttpResponse {
        return self::request('DELETE', $url, $data, $headers, $maxResponseSize);
    }

    /**
     * Stream a response, invoking $onChunk per received chunk.
     *
     * Returns an HttpResponse with the full concatenated body (status +
     * body), exactly like the other verbs. SSRF protection applies
     * exactly as for get()/post() and the configured timeout is respected.
     *
     * @param array<string, string> $headers
     * @param callable(string $chunk): void|null $onChunk
     * @param int|null $maxResponseSize per-request body cap in bytes:
     *        null = process default (10 MB), 0 = unlimited.
     */
    public static function stream(
        string $method,
        string $url,
        mixed $data = null,
        array $headers = [],
        ?callable $onChunk = null,
        ?int $maxResponseSize = null
    ): HttpResponse {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('curl extension is required for HTTP client.');
        }

        $url = self::validateUrl($url);
        $maxSize = self::effectiveMaxSize($maxResponseSize);
        $startTime = microtime(true);
        // Overall deadline: the configured timeout bounds the whole
        // redirect chain, not each hop (see request()).
        $deadline = $startTime + self::$timeout;
        $redirects = 0;
        $currentMethod = $method;
        $currentData = $data;
        $currentUrl = $url;
        $currentHeaders = array_merge(self::$defaultHeaders, $headers);

        // Redirects are followed MANUALLY, not via CURLOPT_FOLLOWLOCATION:
        // curl would fetch the target without re-running SSRF validation,
        // so a public URL 301-redirecting to a loopback/private address
        // would bypass the check. Every hop is re-validated here.
        while (true) {
            /** @var array{status: int|null, location: string|null, body: string, headers: string, sizeExceeded: bool, bytesReceived: int} $hop */
            $hop = [
                'status' => null,
                'location' => null,
                'body' => '',
                'headers' => '',
                'sizeExceeded' => false,
                'bytesReceived' => 0,
            ];

            $ch = curl_init();
            /** @var array<int, mixed> $curlOpts */
            $curlOpts = [
                CURLOPT_URL => $currentUrl,
                CURLOPT_TIMEOUT => max(1, (int) ceil($deadline - microtime(true))),
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            ];
            if ($maxSize !== null) {
                $curlOpts[CURLOPT_MAXFILESIZE] = $maxSize;
            }
            $curlOpts += self::curlProxyOptions();
            $resolve = self::resolveForCurl($currentUrl);
            if ($resolve !== []) {
                $curlOpts[CURLOPT_RESOLVE] = $resolve;
            }
            if (!self::$verifySsl) {
                $curlOpts[CURLOPT_SSL_VERIFYPEER] = false;
                $curlOpts[CURLOPT_SSL_VERIFYHOST] = 0;
            }
            curl_setopt_array($ch, $curlOpts);

            if ($currentMethod !== 'GET' && $currentMethod !== '') {
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $currentMethod);
            }

            if ($currentData !== null) {
                $encoded = self::encodeBody($currentData, $currentHeaders);
                if (is_string($encoded) && $encoded !== '') {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $encoded);
                }
            }

            if ($currentHeaders !== []) {
                $formatted = [];
                foreach ($currentHeaders as $k => $v) {
                    $formatted[] = "{$k}: {$v}";
                }
                curl_setopt($ch, CURLOPT_HTTPHEADER, $formatted);
            }

            $writeFn = static function (mixed $handle, string $chunk) use ($onChunk, &$hop, $maxSize): int {
                // A redirect hop's body is discarded, exactly as curl did
                // under FOLLOWLOCATION: only the final response reaches the
                // caller, live chunk by chunk. Headers are fully parsed
                // before any body chunk arrives, so $hop['status'] and
                // $hop['location'] are already final here.
                if (
                    $hop['status'] !== null
                    && in_array($hop['status'], [301, 302, 303, 307, 308], true)
                    && $hop['location'] !== null
                ) {
                    return strlen($chunk);
                }
                // Response-size cap (M3): abort the transfer as soon as
                // the final body exceeds the limit instead of buffering
                // an unbounded body. Returning 0 aborts curl with a
                // write error; the caller turns it into a size exception.
                $hop['bytesReceived'] += strlen($chunk);
                if ($maxSize !== null && $hop['bytesReceived'] > $maxSize) {
                    $hop['sizeExceeded'] = true;
                    return 0;
                }
                $hop['body'] .= $chunk;
                if ($onChunk !== null) {
                    $onChunk($chunk);
                }
                return strlen($chunk);
            };
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, $writeFn);
            $headerFn = static function (mixed $handle, string $header) use (&$hop, $maxSize): int {
                $hop['headers'] .= $header;
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $m) === 1) {
                    $hop['status'] = (int) $m[1];
                } elseif (str_starts_with(strtolower($header), 'location:')) {
                    $hop['location'] = trim(substr($header, strlen('location:')));
                } elseif (
                    $maxSize !== null
                    && $hop['status'] !== null
                    && !in_array($hop['status'], [301, 302, 303, 307, 308], true)
                    && preg_match('/^Content-Length:\s*(\d+)/i', $header, $m) === 1
                    && (int) $m[1] > $maxSize
                ) {
                    // Content-Length pre-check: refuse a body that is
                    // already known to exceed the cap before reading it.
                    $hop['sizeExceeded'] = true;
                    return 0;
                }
                return strlen($header);
            };
            curl_setopt($ch, CURLOPT_HEADERFUNCTION, $headerFn);

            $success = curl_exec($ch);
            $error = curl_error($ch);
            $curlErrno = curl_errno($ch);
            /** @var array{http_code: int} $info */
            $info = curl_getinfo($ch);
            curl_close($ch);

            $durationMs = (microtime(true) - $startTime) * 1000;
            $capturedStatus = $info['http_code'];

            if ($success === false) {
                if ($hop['sizeExceeded']) {
                    throw new RuntimeException(
                        'HTTP response exceeded the maximum size of ' . $maxSize . ' bytes'
                    );
                }
                // CURLOPT_MAXFILESIZE can abort the transfer before the
                // write callback ever sees an over-limit chunk — curl
                // reports it as error 63, not via the callback flag.
                if (
                    $curlErrno === CURLE_FILESIZE_EXCEEDED
                    || str_contains($error, 'maximum allowed file size')
                ) {
                    throw new RuntimeException(
                        'HTTP response exceeded the maximum size of ' . $maxSize . ' bytes'
                    );
                }
                if (self::$captureEnabled) {
                    self::$capturedCalls[] = [
                        'method' => $method,
                        'url' => self::sanitizeUrl($url),
                        'status' => $capturedStatus,
                        'duration_ms' => round($durationMs, 2),
                        'error' => $error,
                    ];
                }
                throw new RuntimeException("HTTP request failed: {$error}");
            }

            $status = $hop['status'] ?? $info['http_code'];
            if ($hop['location'] === null || !in_array($status, [301, 302, 303, 307, 308], true)) {
                if (self::$captureEnabled) {
                    self::$capturedCalls[] = [
                        'method' => $method,
                        'url' => self::sanitizeUrl($url),
                        'status' => $capturedStatus,
                        'duration_ms' => round($durationMs, 2),
                        'error' => '',
                    ];
                }

                return new HttpResponse(
                    $status,
                    $hop['body'],
                    $hop['headers'],
                );
            }

            if ($redirects >= 5) {
                throw new RuntimeException('HTTP request failed: Maximum (5) redirects hit');
            }
            $redirects++;

            $nextUrl = self::validateUrl(self::resolveRedirectUrl($currentUrl, $hop['location']));
            $currentHeaders = self::stripAuthOnOriginChange($currentHeaders, $currentUrl, $nextUrl);
            [$currentMethod, $currentData] = self::redirectMethodAndBody($status, $currentMethod, $currentData);
            $currentUrl = $nextUrl;
        }
    }

    /**
     * Enable/disable outbound HTTP call capture for tracing.
     */
    public static function setCaptureEnabled(bool $enabled): void
    {
        self::$captureEnabled = $enabled;
    }

    /**
     * Get captured outbound HTTP calls.
     *
     * @return array<int, array{method: string, url: string, status: int, duration_ms: float, error: string}>
     */
    public static function getCapturedCalls(): array
    {
        return self::$capturedCalls;
    }

    /**
     * Clear captured calls.
     */
    public static function clearCapturedCalls(): void
    {
        self::$capturedCalls = [];
    }

    /**
     * Encode a request body according to the declared Content-Type.
     *
     * Array bodies are encoded as form-urlencoded by default. When a
     * Content-Type header is present the declared type wins: JSON media
     * types produce a JSON string, everything else (including
     * application/x-www-form-urlencoded) produces an http_build_query string.
     *
     * Previously an explicit Content-Type always forced JSON, so calls that
     * sent a form-urlencoded payload (e.g. Cloudflare Turnstile siteverify)
     * were rejected with missing-input-secret.
     *
     * @param array<int|string, string> $allHeaders Merged default + request headers.
     */
    private static function encodeBody(mixed $data, array $allHeaders): mixed
    {
        if (!is_array($data)) {
            return $data;
        }

        $contentType = strtolower(trim((string) ($allHeaders['Content-Type'] ?? '')));
        if (str_contains($contentType, 'json')) {
            return (string) json_encode($data, JSON_UNESCAPED_UNICODE);
        }

        return http_build_query($data);
    }

    /**
     * Sanitize URL for trace storage: strip query params and userinfo,
     * keep scheme+host+path with token-shaped path segments redacted
     * (canary gate 2026-12-11: outbound path segment leaked).
     */
    private static function sanitizeUrl(string $url): string
    {
        $parsed = parse_url($url);
        if ($parsed === false) {
            return '[invalid]';
        }
        $scheme = $parsed['scheme'] ?? 'http';
        $host = $parsed['host'] ?? '';
        $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';
        $path = $parsed['path'] ?? '/';
        return Logger::sanitizeUrl($scheme . '://' . $host . $port . $path);
    }

    /**
     * Resolve a redirect Location against the current URL (RFC 3986 §5.2).
     * Handles absolute URLs, protocol-relative URLs, absolute paths and
     * relative paths (with dot-segment removal). Any fragment is dropped:
     * curl never sends fragments, and they must not leak into the next hop.
     * A non-HTTP(S) target is refused outright.
     */
    private static function resolveRedirectUrl(string $currentUrl, string $location): string
    {
        $location = trim($location);
        if ($location === '') {
            throw new RuntimeException('Invalid redirect: empty Location header');
        }
        $parsed = parse_url($location);
        if ($parsed === false) {
            throw new RuntimeException('Invalid redirect: unable to parse Location header');
        }
        // Absolute URL with a scheme.
        if (isset($parsed['scheme'])) {
            $scheme = strtolower($parsed['scheme']);
            if ($scheme !== 'http' && $scheme !== 'https') {
                throw new RuntimeException('SSRF blocked: redirect to non-HTTP(S) URL');
            }
            // R3A-N4: strip any userinfo (user:pass@) from the redirect
            // target. curl would turn it into a Basic Authorization
            // header, silently replacing the app's own Authorization
            // header with the redirector's credentials (auth confusion).
            return self::stripFragment(self::stripUserinfo($location));
        }
        $base = parse_url($currentUrl);
        if ($base === false) {
            throw new RuntimeException('Invalid redirect: unable to parse current URL');
        }
        // Protocol-relative: //host/path — inherit the current scheme.
        if (isset($parsed['host'])) {
            return ($base['scheme'] ?? 'http') . ':' . self::stripFragment(self::stripUserinfo($location));
        }
        // Relative redirect: same origin, but the base URL's userinfo is
        // NOT inherited (R3A-N4) — credentials from the original URL must
        // not be re-attached to a redirect target.
        $authority = '';
        $authority .= $base['host'] ?? '';
        if (isset($base['port'])) {
            $authority .= ':' . $base['port'];
        }
        $path = $parsed['path'] ?? '';
        if ($path === '') {
            // e.g. Location: ?page=2 — keep the base path, replace query.
            $merged = $base['path'] ?? '/';
        } elseif (str_starts_with($path, '/')) {
            $merged = $path;
        } else {
            $basePath = $base['path'] ?? '/';
            $dir = substr($basePath, 0, (int) strrpos($basePath, '/') + 1);
            $merged = self::removeDotSegments($dir . $path);
        }
        $url = ($base['scheme'] ?? 'http') . '://' . $authority . $merged;
        if (isset($parsed['query'])) {
            $url .= '?' . $parsed['query'];
        }
        return $url;
    }

    private static function stripFragment(string $url): string
    {
        $pos = strpos($url, '#');
        return $pos === false ? $url : substr($url, 0, $pos);
    }

    /**
     * Remove any `user[:pass]@` userinfo from an absolute or
     * protocol-relative URL (R3A-N4). Returns the URL unchanged when it
     * carries no userinfo.
     */
    private static function stripUserinfo(string $url): string
    {
        $schemePos = strpos($url, '://');
        if ($schemePos !== false) {
            $afterScheme = substr($url, $schemePos + 3);
            $atPos = strpos($afterScheme, '@');
            $slashPos = strpos($afterScheme, '/');
            if ($atPos !== false && ($slashPos === false || $atPos < $slashPos)) {
                return substr($url, 0, $schemePos + 3) . substr($afterScheme, $atPos + 1);
            }
            return $url;
        }
        if (str_starts_with($url, '//')) {
            $rest = substr($url, 2);
            $atPos = strpos($rest, '@');
            $slashPos = strpos($rest, '/');
            if ($atPos !== false && ($slashPos === false || $atPos < $slashPos)) {
                return '//' . substr($rest, $atPos + 1);
            }
        }
        return $url;
    }

    /** RFC 3986 §5.2.4 dot-segment removal (keeps the leading slash). */
    private static function removeDotSegments(string $path): string
    {
        $segments = explode('/', $path);
        $out = [];
        foreach ($segments as $seg) {
            if ($seg === '.') {
                continue;
            }
            if ($seg === '..') {
                if (count($out) > 1 || (count($out) === 1 && $out[0] !== '')) {
                    array_pop($out);
                }
                continue;
            }
            $out[] = $seg;
        }
        $result = implode('/', $out);
        $last = $segments[count($segments) - 1];
        if ($result !== '' && !str_ends_with($result, '/') && ($last === '.' || $last === '..')) {
            $result .= '/';
        }
        return $result === '' ? '/' : $result;
    }

    /** Extract the LAST Location header value from a raw header block (R3A-N3).
     * get() and stream() now agree: on a multi-Location response the last
     * header wins, matching curl's FOLLOWLOCATION behaviour — on transports
     * that deliver the headers (libcurl <= 8.5). libcurl >= 8.17 (curl PR
     * #19134) rejects a second differing Location header at the transfer
     * level, so on those transports the request fails closed with
     * "Multiple Location headers" before this code ever runs; the
     * invariant in both cases is that the FIRST Location is never followed. */
    private static function extractLocation(string $rawHeaders): ?string
    {
        if (preg_match_all('/^Location:\s*(.+?)\s*$/mi', $rawHeaders, $m) === false || $m[1] === []) {
            return null;
        }
        $last = $m[1][count($m[1]) - 1];
        return trim((string) $last);
    }

    /**
     * Method/body for the next hop after a redirect, mirroring curl's
     * FOLLOWLOCATION semantics: 301/302 switch POST to GET; 303 switches
     * everything except HEAD to GET; 307/308 re-send method + body.
     *
     * @return array{0: string, 1: mixed} [method, data]
     */
    private static function redirectMethodAndBody(int $status, string $method, mixed $data): array
    {
        if ($status === 307 || $status === 308) {
            return [$method, $data];
        }
        if ($status === 303) {
            return $method === 'HEAD' ? [$method, $data] : ['GET', null];
        }
        // 301 / 302: only POST becomes GET.
        return $method === 'POST' ? ['GET', null] : [$method, $data];
    }

    /**
     * Drop credential headers when a redirect leaves the original origin
     * (M2): ANY change of scheme, host, or port strips Authorization,
     * Cookie, X-Api-Key and Proxy-Authorization. The old code only
     * stripped Authorization, only on a host change or https→http
     * downgrade, so a port-only change leaked every credential header,
     * and Cookie / X-Api-Key leaked cross-host. Header keys are normally
     * strings, but a caller may pass a bare 'Name: value' list (integer
     * keys), so both forms are handled.
     *
     * @param array<int|string, string> $headers
     * @return array<int|string, string>
     */
    private static function stripAuthOnOriginChange(array $headers, string $fromUrl, string $toUrl): array
    {
        $from = parse_url($fromUrl);
        $to = parse_url($toUrl);
        $sameOrigin = self::isSameOrigin($from, $to);
        if ($sameOrigin) {
            return $headers;
        }
        foreach ($headers as $k => $v) {
            $name = is_int($k)
                ? strtolower(trim(explode(':', (string) $v, 2)[0]))
                : strtolower((string) $k);
            if (in_array($name, self::CREDENTIAL_HEADERS, true)) {
                unset($headers[$k]);
            }
        }
        return $headers;
    }

    /**
     * Same origin = same scheme + same host (case-insensitive) + same
     * effective port (explicit port, or 443 for https / 80 for http).
     * A port-only change is an origin change (M2).
     *
     * @param array<string, mixed>|false $from
     * @param array<string, mixed>|false $to
     */
    private static function isSameOrigin(array|false $from, array|false $to): bool
    {
        if ($from === false || $to === false) {
            return false;
        }
        $fromScheme = strtolower(self::parseUrlString($from, 'scheme', 'http'));
        $toScheme = strtolower(self::parseUrlString($to, 'scheme', 'http'));
        if ($fromScheme !== $toScheme) {
            return false;
        }
        $fromHost = strtolower(self::parseUrlString($from, 'host', ''));
        $toHost = strtolower(self::parseUrlString($to, 'host', ''));
        if ($fromHost === '' || $fromHost !== $toHost) {
            return false;
        }
        $defaultPort = $fromScheme === 'https' ? 443 : 80;
        $fromPort = self::parseUrlPort($from, $defaultPort);
        $toPort = self::parseUrlPort($to, $defaultPort);
        return $fromPort === $toPort;
    }

    /**
     * String component of a parse_url() result, or $default when the
     * component is missing or not a string.
     *
     * @param array<string, mixed> $parsed
     */
    private static function parseUrlString(array $parsed, string $key, string $default): string
    {
        $value = $parsed[$key] ?? null;
        return is_string($value) ? $value : $default;
    }

    /**
     * Port component of a parse_url() result, or $default when missing
     * or not numeric.
     *
     * @param array<string, mixed> $parsed
     */
    private static function parseUrlPort(array $parsed, int $default): int
    {
        $value = $parsed['port'] ?? null;
        return is_numeric($value) ? (int) $value : $default;
    }

    /** @param array<string, string> $headers */
    private static function request(
        string $method,
        string $url,
        mixed $data,
        array $headers,
        ?int $maxResponseSize = null
    ): HttpResponse {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('curl extension is required for HTTP client.');
        }

        $url = self::validateUrl($url);
        $maxSize = self::effectiveMaxSize($maxResponseSize);
        $startTime = microtime(true);
        // Overall deadline: the configured timeout bounds the whole
        // redirect chain, not each hop — curl's CURLOPT_TIMEOUT behaved
        // the same way under FOLLOWLOCATION.
        $deadline = $startTime + self::$timeout;
        $redirects = 0;
        $currentMethod = $method;
        $currentData = $data;
        $currentUrl = $url;
        $currentHeaders = array_merge(self::$defaultHeaders, $headers);

        while (true) {
            $ch = curl_init();
            /** @var array<int, mixed> $curlOpts */
            $curlOpts = [
                CURLOPT_URL => $currentUrl,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => max(1, (int) ceil($deadline - microtime(true))),
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_HEADER => true,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            ];
            if ($maxSize !== null) {
                $curlOpts[CURLOPT_MAXFILESIZE] = $maxSize;
            }
            $curlOpts += self::curlProxyOptions();
            $resolve = self::resolveForCurl($currentUrl);
            if ($resolve !== []) {
                $curlOpts[CURLOPT_RESOLVE] = $resolve;
            }
            if (!self::$verifySsl) {
                $curlOpts[CURLOPT_SSL_VERIFYPEER] = false;
                $curlOpts[CURLOPT_SSL_VERIFYHOST] = 0;
            }
            curl_setopt_array($ch, $curlOpts);

            if ($currentMethod !== 'GET' && $currentMethod !== '') {
                curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $currentMethod);
            }

            if ($currentData !== null) {
                $encoded = self::encodeBody($currentData, $currentHeaders);
                if (is_string($encoded) && $encoded !== '') {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, $encoded);
                }
            }

            if ($currentHeaders !== []) {
                $formatted = [];
                foreach ($currentHeaders as $k => $v) {
                    $formatted[] = "{$k}: {$v}";
                }
                curl_setopt($ch, CURLOPT_HTTPHEADER, $formatted);
            }

            $response = curl_exec($ch);
            $error = curl_error($ch);
            $curlErrno = curl_errno($ch);
            /** @var array{header_size: int, http_code: int} $info */
            $info = curl_getinfo($ch);
            curl_close($ch);

            $durationMs = (microtime(true) - $startTime) * 1000;
            $capturedStatus = $info['http_code'];

            if ($response === false) {
                // CURLOPT_MAXFILESIZE aborts the transfer with error 63
                // ('Maximum file size exceeded') — surface it as a size
                // exception, not a generic transport failure.
                if (
                    $curlErrno === CURLE_FILESIZE_EXCEEDED
                    || str_contains($error, 'Maximum file size exceeded')
                ) {
                    throw new RuntimeException(
                        'HTTP response exceeded the maximum size of ' . $maxSize . ' bytes'
                    );
                }
                // Capture failed request with error
                if (self::$captureEnabled) {
                    self::$capturedCalls[] = [
                        'method' => $method,
                        'url' => self::sanitizeUrl($url),
                        'status' => $capturedStatus,
                        'duration_ms' => round($durationMs, 2),
                        'error' => $error,
                    ];
                }
                throw new RuntimeException("HTTP request failed: {$error}");
            }

            $headerSize = $info['header_size'];
            $body = substr((string) $response, $headerSize);
            $rawHeaders = substr((string) $response, 0, $headerSize);
            $status = $info['http_code'];

            $location = self::extractLocation($rawHeaders);
            if ($location === null || !in_array($status, [301, 302, 303, 307, 308], true)) {
                // Final response (also: a 3xx without Location).
                // Belt-and-braces size check: CURLOPT_MAXFILESIZE should
                // already have aborted an over-limit body, but enforce
                // the cap on the buffered body too (M3).
                if ($maxSize !== null && strlen($body) > $maxSize) {
                    throw new RuntimeException(
                        'HTTP response exceeded the maximum size of ' . $maxSize . ' bytes'
                    );
                }
                if (self::$captureEnabled) {
                    self::$capturedCalls[] = [
                        'method' => $method,
                        'url' => self::sanitizeUrl($url),
                        'status' => $capturedStatus,
                        'duration_ms' => round($durationMs, 2),
                        'error' => '',
                    ];
                }

                return new HttpResponse(
                    $status,
                    $body,
                    $rawHeaders,
                );
            }

            if ($redirects >= 5) {
                throw new RuntimeException('HTTP request failed: Maximum (5) redirects hit');
            }
            $redirects++;

            // Redirects are followed MANUALLY, not via CURLOPT_FOLLOWLOCATION:
            // curl would fetch the target without re-running SSRF validation,
            // so a public URL 301-redirecting to a loopback/private address
            // would bypass the check. Every hop is re-validated here.
            $nextUrl = self::validateUrl(self::resolveRedirectUrl($currentUrl, $location));
            $currentHeaders = self::stripAuthOnOriginChange($currentHeaders, $currentUrl, $nextUrl);
            [$currentMethod, $currentData] = self::redirectMethodAndBody($status, $currentMethod, $currentData);
            $currentUrl = $nextUrl;
        }
    }
}
