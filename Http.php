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
    private static bool $sslConfigured = false;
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
        '::1/128',
        'fc00::/7',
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

    public static function verify(bool $verify = true): void
    {
        if (self::$sslConfigured) {
            return;
        }
        self::$verifySsl = $verify;
        self::$sslConfigured = true;
    }

    private static function validateUrl(string $url): string
    {
        if (!self::$ssrfProtectionEnabled) {
            return $url;
        }

        $parsed = parse_url($url);
        if ($parsed === false || !isset($parsed['host'])) {
            throw new \RuntimeException('Invalid URL: unable to parse host');
        }

        $host = $parsed['host'];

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

        // Explicit opt-in (allowPrivateIp() or WEBHOOK_ALLOW_PRIVATE_IP=true)
        // lifts only the private-range check, for developer-configured
        // endpoints such as a localhost webhook catcher.
        if (self::isPrivateIpAllowed()) {
            return $url;
        }

        // Resolve hostname to IP(s) for private range check. Numeric IP
        // literals (decimal/hex/octal, inet_aton forms) are parsed BEFORE
        // DNS: gethostbynamel() may wildcard-resolve them to a public IP
        // while curl parses them as loopback/private (e.g. 0x7f000001 is
        // 127.0.0.1 to curl, but resolved to a public IP here).
        $literalIp = self::parseNumericIpLiteral($host);
        if ($literalIp !== null) {
            $ips = [$literalIp];
        } else {
            $ips = gethostbynamel($host);
            if ($ips === false) {
                if (filter_var($host, FILTER_VALIDATE_IP)) {
                    $ips = [$host];
                } else {
                    throw new \RuntimeException('SSRF blocked: unable to resolve host');
                }
            }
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
     */
    public static function get(string $url, array $query = [], array $headers = []): HttpResponse
    {
        if ($query !== []) {
            $url .= (str_contains($url, '?') ? '&' : '?') . http_build_query($query);
        }
        return self::request('GET', $url, null, $headers);
    }

    /** @param array<string, string> $headers */
    public static function post(string $url, mixed $data = null, array $headers = []): HttpResponse
    {
        return self::request('POST', $url, $data, $headers);
    }

    /** @param array<string, string> $headers */
    public static function put(string $url, mixed $data = null, array $headers = []): HttpResponse
    {
        return self::request('PUT', $url, $data, $headers);
    }

    /** @param array<string, string> $headers */
    public static function patch(string $url, mixed $data = null, array $headers = []): HttpResponse
    {
        return self::request('PATCH', $url, $data, $headers);
    }

    /** @param array<string, string> $headers */
    public static function delete(string $url, mixed $data = null, array $headers = []): HttpResponse
    {
        return self::request('DELETE', $url, $data, $headers);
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
     */
    public static function stream(
        string $method,
        string $url,
        mixed $data = null,
        array $headers = [],
        ?callable $onChunk = null
    ): HttpResponse {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('curl extension is required for HTTP client.');
        }

        $url = self::validateUrl($url);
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
            /** @var array{status: int|null, location: string|null, body: string, headers: string} $hop */
            $hop = ['status' => null, 'location' => null, 'body' => '', 'headers' => ''];

            $ch = curl_init();
            /** @var array<int, mixed> $curlOpts */
            $curlOpts = [
                CURLOPT_URL => $currentUrl,
                CURLOPT_TIMEOUT => max(1, (int) ceil($deadline - microtime(true))),
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            ];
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

            $writeFn = static function (mixed $handle, string $chunk) use ($onChunk, &$hop): int {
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
                $hop['body'] .= $chunk;
                if ($onChunk !== null) {
                    $onChunk($chunk);
                }
                return strlen($chunk);
            };
            curl_setopt($ch, CURLOPT_WRITEFUNCTION, $writeFn);
            $headerFn = static function (mixed $handle, string $header) use (&$hop): int {
                $hop['headers'] .= $header;
                if (preg_match('/^HTTP\/\S+\s+(\d{3})/', $header, $m) === 1) {
                    $hop['status'] = (int) $m[1];
                } elseif (str_starts_with(strtolower($header), 'location:')) {
                    $hop['location'] = trim(substr($header, strlen('location:')));
                }
                return strlen($header);
            };
            curl_setopt($ch, CURLOPT_HEADERFUNCTION, $headerFn);

            $success = curl_exec($ch);
            $error = curl_error($ch);
            /** @var array{http_code: int} $info */
            $info = curl_getinfo($ch);
            curl_close($ch);

            $durationMs = (microtime(true) - $startTime) * 1000;
            $capturedStatus = $info['http_code'];

            if ($success === false) {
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
     * Sanitize URL for trace storage: strip query params, keep scheme+host+path.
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
        return $scheme . '://' . $host . $port . $path;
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
            return self::stripFragment($location);
        }
        $base = parse_url($currentUrl);
        if ($base === false) {
            throw new RuntimeException('Invalid redirect: unable to parse current URL');
        }
        // Protocol-relative: //host/path — inherit the current scheme.
        if (isset($parsed['host'])) {
            return ($base['scheme'] ?? 'http') . ':' . self::stripFragment($location);
        }
        $authority = '';
        if (isset($base['user'])) {
            $authority .= $base['user'];
            if (isset($base['pass'])) {
                $authority .= ':' . $base['pass'];
            }
            $authority .= '@';
        }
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

    /** Extract the first Location header value from a raw header block. */
    private static function extractLocation(string $rawHeaders): ?string
    {
        if (preg_match('/^Location:\s*(.+?)\s*$/mi', $rawHeaders, $m) === 1) {
            return trim($m[1]);
        }
        return null;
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
     * Drop the Authorization header when a redirect leaves the original
     * origin (host change, or https→http downgrade) — the same stripping
     * curl did under FOLLOWLOCATION, so credentials never leak to the
     * redirect target's host. Header keys are normally strings, but a
     * caller may pass a bare 'Name: value' list (integer keys), so both
     * forms are handled.
     *
     * @param array<int|string, string> $headers
     * @return array<int|string, string>
     */
    private static function stripAuthOnOriginChange(array $headers, string $fromUrl, string $toUrl): array
    {
        $from = parse_url($fromUrl);
        $to = parse_url($toUrl);
        $sameHost = isset($from['host'], $to['host'])
            && strtolower($from['host']) === strtolower($to['host']);
        $downgrade = ($from['scheme'] ?? 'http') === 'https' && ($to['scheme'] ?? 'http') === 'http';
        if ($sameHost && !$downgrade) {
            return $headers;
        }
        foreach ($headers as $k => $v) {
            $name = is_int($k)
                ? strtolower(trim(explode(':', (string) $v, 2)[0]))
                : strtolower((string) $k);
            if ($name === 'authorization') {
                unset($headers[$k]);
            }
        }
        return $headers;
    }

    /** @param array<string, string> $headers */
    private static function request(string $method, string $url, mixed $data, array $headers): HttpResponse
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('curl extension is required for HTTP client.');
        }

        $url = self::validateUrl($url);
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
            /** @var array{header_size: int, http_code: int} $info */
            $info = curl_getinfo($ch);
            curl_close($ch);

            $durationMs = (microtime(true) - $startTime) * 1000;
            $capturedStatus = $info['http_code'];

            if ($response === false) {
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
