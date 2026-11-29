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
        // legitimate webhook target).
        if (in_array(strtolower($host), self::BLOCKED_HOSTS, true)) {
            throw new \RuntimeException('SSRF blocked: target host is blocked');
        }

        // Explicit opt-in (allowPrivateIp() or WEBHOOK_ALLOW_PRIVATE_IP=true)
        // lifts only the private-range check, for developer-configured
        // endpoints such as a localhost webhook catcher.
        if (self::isPrivateIpAllowed()) {
            return $url;
        }

        // Resolve hostname to IP(s) for private range check
        $ips = gethostbynamel($host);
        if ($ips === false) {
            if (filter_var($host, FILTER_VALIDATE_IP)) {
                $ips = [$host];
            } else {
                throw new \RuntimeException('SSRF blocked: unable to resolve host');
            }
        }

        foreach ($ips as $ip) {
            if (self::isPrivateIp($ip)) {
                throw new \RuntimeException('SSRF blocked: target resolves to private IP range');
            }
        }

        return $url;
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

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            foreach (self::PRIVATE_CIDR as $cidr) {
                if (str_contains($cidr, ':')) {
                    [$subnet, $mask] = explode('/', $cidr) + [1 => '128'];
                    $mask = (int) $mask;
                    $ipBin = inet_pton($ip);
                    $subnetBin = inet_pton($subnet);
                    if ($ipBin !== false && $subnetBin !== false) {
                        $fullMask = str_repeat("\xff", (int) ($mask / 8));
                        if ($mask % 8 !== 0) {
                            $fullMask .= chr((0xff << (8 - ($mask % 8))) & 0xff);
                        }
                        $fullMask = str_pad($fullMask, 16, "\x00");
                        if (($ipBin & $fullMask) === ($subnetBin & $fullMask)) {
                            return true;
                        }
                    }
                }
            }
            return false;
        }

        // IPv4: use filter_var
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return true;
        }
        return false;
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

        $body = '';
        $rawHeaders = '';

        $ch = curl_init();
        /** @var array<int, mixed> $curlOpts */
        $curlOpts = [
            CURLOPT_URL => $url,
            CURLOPT_TIMEOUT => self::$timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];
        if (!self::$verifySsl) {
            $curlOpts[CURLOPT_SSL_VERIFYPEER] = false;
            $curlOpts[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        curl_setopt_array($ch, $curlOpts);

        $allHeaders = array_merge(self::$defaultHeaders, $headers);

        if ($method !== 'GET' && $method !== '') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        }

        if ($data !== null) {
            $data = self::encodeBody($data, $allHeaders);
            if (is_string($data) && $data !== '') {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
            }
        }

        if ($allHeaders !== []) {
            $formatted = [];
            foreach ($allHeaders as $k => $v) {
                $formatted[] = "{$k}: {$v}";
            }
            curl_setopt($ch, CURLOPT_HTTPHEADER, $formatted);
        }

        $writeFn = static function (mixed $handle, string $chunk) use ($onChunk, &$body): int {
            $body .= $chunk;
            if ($onChunk !== null) {
                $onChunk($chunk);
            }
            return strlen($chunk);
        };
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, $writeFn);
        $headerFn = static function (mixed $handle, string $header) use (&$rawHeaders): int {
            $rawHeaders .= $header;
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
            $info['http_code'],
            $body,
            $rawHeaders,
        );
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
     * @param array<string, string> $allHeaders Merged default + request headers.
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

    /** @param array<string, string> $headers */
    private static function request(string $method, string $url, mixed $data, array $headers): HttpResponse
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('curl extension is required for HTTP client.');
        }

        $url = self::validateUrl($url);
        $startTime = microtime(true);

        $ch = curl_init();
        /** @var array<int, mixed> $curlOpts */
        $curlOpts = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => self::$timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_HEADER => true,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
        ];
        if (!self::$verifySsl) {
            $curlOpts[CURLOPT_SSL_VERIFYPEER] = false;
            $curlOpts[CURLOPT_SSL_VERIFYHOST] = 0;
        }
        curl_setopt_array($ch, $curlOpts);

        $allHeaders = array_merge(self::$defaultHeaders, $headers);

        if ($method !== 'GET' && $method !== '') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        }

        if ($data !== null) {
            $data = self::encodeBody($data, $allHeaders);
            if (is_string($data) && $data !== '') {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $data);
            }
        }

        if ($allHeaders !== []) {
            $formatted = [];
            foreach ($allHeaders as $k => $v) {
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

        // Capture successful request
        if (self::$captureEnabled) {
            self::$capturedCalls[] = [
                'method' => $method,
                'url' => self::sanitizeUrl($url),
                'status' => $capturedStatus,
                'duration_ms' => round($durationMs, 2),
                'error' => '',
            ];
        }

        $headerSize = $info['header_size'];
        $body = substr((string) $response, $headerSize);
        $rawHeaders = substr((string) $response, 0, $headerSize);

        return new HttpResponse(
            $info['http_code'],
            $body,
            $rawHeaders,
        );
    }
}
