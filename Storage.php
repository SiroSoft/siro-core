<?php

declare(strict_types=1);

namespace Siro\Core;

use RuntimeException;

/**
 * Filesystem storage abstraction.
 *
 * Supports local filesystem and S3-compatible object storage.
 * Config via .env:
 *   STORAGE_DRIVER=local|s3
 *   STORAGE_PATH=storage/app          (local)
 *   STORAGE_S3_KEY=your-key           (S3)
 *   STORAGE_S3_SECRET=your-secret     (S3)
 *   STORAGE_S3_REGION=us-east-1       (S3)
 *   STORAGE_S3_BUCKET=my-bucket       (S3)
 *   STORAGE_S3_ENDPOINT=              (S3-compatible, optional)
 *
 * Usage:
 *   Storage::put('file.txt', 'content');
 *   Storage::get('file.txt');
 *   Storage::delete('file.txt');
 *   Storage::exists('file.txt');
 *   Storage::url('file.txt');
 *
 * @package Siro\Core
 */
final class Storage
{
    private const LOCAL = 'local';
    private const S3 = 's3';
    private static bool $faked = false;
    /** @var array<string, string> */
    private static array $fakeFiles = [];

    public static function reset(): void
    {
        self::$faked = false;
        self::$fakeFiles = [];
        self::$config = [];
        self::$driver = self::LOCAL;
        self::$booted = false;
        self::$basePath = null;
    }

    public static function fake(): void
    {
        self::$faked = true;
        self::$fakeFiles = [];
    }

    public static function assertExists(string $path): void
    {
        \PHPUnit\Framework\Assert::assertArrayHasKey($path, self::$fakeFiles, "File '{$path}' was not stored.");
    }

    public static function assertMissing(string $path): void
    {
        \PHPUnit\Framework\Assert::assertArrayNotHasKey(
            $path,
            self::$fakeFiles,
            "File '{$path}' was stored unexpectedly."
        );
    }

    /** @var array<string, mixed> */
    private static array $config = [];
    private static string $driver = self::LOCAL;
    private static bool $booted = false;
    private static ?string $basePath = null;

    /**
     * Initialize storage configuration.
     *
     * The base path is explicit (App/Console pass theirs) or taken from the
     * SIRO_BASE_PATH / BASE_PATH constants. It is NEVER derived from the
     * process working directory: under a web SAPI the CWD is deployment
     * detail (project root under `siro serve`, public/ under CGI), and
     * treating it as the storage root turned Storage::delete() into
     * arbitrary file deletion (F1). A local-driver boot without any known
     * base path therefore throws instead of guessing. The S3 driver does
     * not need a local base.
     */
    public static function boot(?string $basePath = null): void
    {
        $driver = strtolower(trim((string) Env::get('STORAGE_DRIVER', self::LOCAL)));
        if ($driver !== self::LOCAL && $driver !== self::S3) {
            throw new RuntimeException('Unknown STORAGE_DRIVER: ' . $driver);
        }
        $base = $basePath;
        if ($base === null || $base === '') {
            $base = defined('SIRO_BASE_PATH') && is_string(SIRO_BASE_PATH) && SIRO_BASE_PATH !== ''
                ? SIRO_BASE_PATH
                : (defined('BASE_PATH') && is_string(BASE_PATH) && BASE_PATH !== '' ? BASE_PATH : null);
        }
        if ($base !== null) {
            if (str_contains($base, "\0")) {
                throw new RuntimeException('Invalid storage base path.');
            }
            $base = rtrim($base, '/\\');
            if ($base === '') {
                $base = DIRECTORY_SEPARATOR;
            }
        }
        if ($driver === self::LOCAL && $base === null) {
            throw new RuntimeException(
                'Storage::boot() requires a base path (argument or SIRO_BASE_PATH/BASE_PATH constant); '
                . 'refusing to fall back to the working directory.'
            );
        }
        $storagePath = trim((string) Env::get('STORAGE_PATH', 'storage/app'));
        if ($driver === self::LOCAL) {
            self::validateStoragePath($storagePath, (string) $base);
        }
        self::$driver = $driver;
        self::$basePath = $base;
        self::$config = [
            'path' => $storagePath,
            's3' => [
                'key' => (string) Env::get('STORAGE_S3_KEY', ''),
                'secret' => (string) Env::get('STORAGE_S3_SECRET', ''),
                'region' => (string) Env::get('STORAGE_S3_REGION', 'us-east-1'),
                'bucket' => (string) Env::get('STORAGE_S3_BUCKET', ''),
                'endpoint' => (string) Env::get('STORAGE_S3_ENDPOINT', ''),
            ],
        ];
        self::$booted = true;
    }

    /**
     * STORAGE_PATH is operator configuration, not user input, but a value
     * resolving to the project root (or above) re-arms F1. Reject
     * empty/dot paths, any `..` segment, null bytes, and anything
     * resolving to the base directory itself or an ancestor of it.
     * Relative paths resolve under the base; absolute operator paths
     * outside the project are allowed.
     */
    private static function validateStoragePath(string $storagePath, string $base): void
    {
        if ($storagePath === '' || str_contains($storagePath, "\0") || str_contains($storagePath, '\\')) {
            throw new RuntimeException('Invalid STORAGE_PATH: ' . $storagePath);
        }
        $segments = array_values(array_filter(
            explode('/', $storagePath),
            static fn (string $seg): bool => $seg !== '' && $seg !== '.'
        ));
        if ($segments === [] || in_array('..', $segments, true)) {
            throw new RuntimeException('Invalid STORAGE_PATH: ' . $storagePath);
        }
        $resolved = self::isAbsolutePath($storagePath)
            ? '/' . implode('/', $segments)
            : rtrim($base, '/') . '/' . implode('/', $segments);
        $baseNorm = '/' . trim(str_replace('\\', '/', $base), '/');
        if ($resolved === $baseNorm || str_starts_with($baseNorm, $resolved . '/')) {
            throw new RuntimeException(
                'STORAGE_PATH must not resolve to the project root or above it: ' . $storagePath
            );
        }
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\/\\\\]/', $path) === 1;
    }

    /**
     * Write content to a file.
     */
    public static function put(string $path, string $content): bool
    {
        return match (self::$driver) {
            self::S3 => self::s3Put($path, $content),
            default => self::localPut($path, $content),
        };
    }

    /**
     * Read content from a file.
     */
    public static function get(string $path): ?string
    {
        return match (self::$driver) {
            self::S3 => self::s3Get($path),
            default => self::localGet($path),
        };
    }

    /**
     * Delete a file.
     */
    public static function delete(string $path): bool
    {
        return match (self::$driver) {
            self::S3 => self::s3Delete($path),
            default => self::localDelete($path),
        };
    }

    /**
     * Check if a file exists.
     */
    public static function exists(string $path): bool
    {
        return match (self::$driver) {
            self::S3 => self::s3Exists($path),
            default => self::localExists($path),
        };
    }

    /**
     * Get the public URL for a file.
     */
    public static function url(string $path): string
    {
        return match (self::$driver) {
            self::S3 => self::s3Url($path),
            default => self::localUrl($path),
        };
    }

    /**
     * Get all files in a directory (local only).
     *
     * @return array<int, string>
     */
    public static function files(string $directory = ''): array
    {
        if (self::$driver === self::S3) {
            throw new RuntimeException('Storage::files() is not supported for S3 driver.');
        }

        return self::localFiles($directory);
    }

    /**
     * Store an uploaded file with a unique filename.
     */
    public static function putFile(string $path, string $content, ?string $filename = null): string
    {
        if ($filename === null) {
            $filename = bin2hex(random_bytes(16)) . '.' . pathinfo($path, PATHINFO_EXTENSION);
        }

        return self::put($path . '/' . $filename, $content) ? $path . '/' . $filename : '';
    }

    /**
     * Copy a file from one location to another within storage.
     */
    public static function copy(string $source, string $dest): bool
    {
        $content = self::get($source);
        if ($content === null) {
            return false;
        }

        return self::put($dest, $content);
    }

    /**
     * Get file size.
     */
    public static function size(string $path): int
    {
        if (self::$driver === self::S3) {
            throw new RuntimeException('Storage::size() is not supported for S3 driver.');
        }

        $fullPath = self::localPath($path);
        return is_file($fullPath) ? (int) filesize($fullPath) : 0;
    }

    /**
     * Get file last modified time.
     */
    public static function lastModified(string $path): int
    {
        if (self::$driver === self::S3) {
            throw new RuntimeException('Storage::lastModified() is not supported for S3 driver.');
        }

        $fullPath = self::localPath($path);
        return is_file($fullPath) ? (int) filemtime($fullPath) : 0;
    }

    // ─── Local Driver ─────────────────────────────────────

    /**
     * Resolve a managed-storage relative path to an absolute filesystem
     * path, confined to the booted storage root.
     *
     * Refuses (throws) when Storage was never booted — no CWD fallback
     * (F1) — and rejects absolute paths, `..` segments, backslash
     * separators and null bytes outright. Confinement is realpath()
     * with a trailing-separator prefix: symlink escapes and sibling
     * directories sharing a name prefix (storage/app-evil) are refused.
     * For not-yet-existing files the nearest existing ancestor is
     * checked, catching symlinked directories.
     */
    public static function localPath(string $path): string
    {
        if (!self::$booted || self::$basePath === null) {
            throw new RuntimeException(
                'Storage is not booted; refusing to resolve a local path against the working directory.'
            );
        }
        $segments = self::validateRelativePath($path);
        $allowedDir = self::allowedDir();
        $fullPath = $allowedDir . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, $segments);
        self::assertConfined($fullPath, $allowedDir, $path);
        // Lexical path, not realpath: unlink() on a symlink inside
        // storage must remove the link, not its target.
        return $fullPath;
    }

    /** @return array<int, string> clean path segments */
    private static function validateRelativePath(string $path): array
    {
        if ($path === '' || str_contains($path, "\0") || str_contains($path, '\\')) {
            throw new RuntimeException('Invalid storage path: ' . $path);
        }
        if (self::isAbsolutePath($path)) {
            throw new RuntimeException('Absolute storage paths are not allowed: ' . $path);
        }
        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                throw new RuntimeException('Path traversal detected: ' . $path);
            }
            $segments[] = $segment;
        }
        if ($segments === []) {
            throw new RuntimeException('Invalid storage path: ' . $path);
        }
        return $segments;
    }

    private static function allowedDir(): string
    {
        $storagePath = is_string(self::$config['path'] ?? null) ? self::$config['path'] : '';
        if ($storagePath === '' || self::$basePath === null) {
            throw new RuntimeException('Storage is not booted with a local path.');
        }
        $normalized = str_replace('/', DIRECTORY_SEPARATOR, trim($storagePath, '/'));
        return self::isAbsolutePath($storagePath)
            ? DIRECTORY_SEPARATOR . $normalized
            : rtrim(self::$basePath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $normalized;
    }

    private static function assertConfined(string $fullPath, string $allowedDir, string $original): void
    {
        $allowedReal = self::realpathOrVirtual($allowedDir);
        $probe = $fullPath;
        $suffix = [];
        while (true) {
            $real = realpath($probe);
            if ($real !== false) {
                break;
            }
            $parent = dirname($probe);
            if ($parent === $probe) {
                throw new RuntimeException('Path traversal detected: ' . $original);
            }
            $suffix[] = basename($probe);
            $probe = $parent;
        }
        $resolved = $suffix === []
            ? $real
            : $real . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, array_reverse($suffix));
        if (
            $resolved === $allowedReal
            || !str_starts_with($resolved, $allowedReal . DIRECTORY_SEPARATOR)
        ) {
            throw new RuntimeException('Path traversal detected: ' . $original);
        }
    }

    /**
     * realpath() for a directory that may not exist yet (first put()):
     * resolve nearest existing ancestor, re-append the remainder.
     */
    private static function realpathOrVirtual(string $dir): string
    {
        $probe = $dir;
        $suffix = [];
        while (true) {
            $real = realpath($probe);
            if ($real !== false) {
                return $suffix === []
                    ? $real
                    : $real . DIRECTORY_SEPARATOR . implode(DIRECTORY_SEPARATOR, array_reverse($suffix));
            }
            $parent = dirname($probe);
            if ($parent === $probe) {
                return $dir;
            }
            $suffix[] = basename($probe);
            $probe = $parent;
        }
    }

    private static function localPut(string $path, string $content): bool
    {
        if (self::$faked) {
            self::$fakeFiles[$path] = $content;
            return true;
        }
        $fullPath = self::localPath($path);
        $dir = dirname($fullPath);

        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        return file_put_contents($fullPath, $content) !== false;
    }

    private static function localGet(string $path): ?string
    {
        if (self::$faked) {
            return self::$fakeFiles[$path] ?? null;
        }
        $fullPath = self::localPath($path);
        if (!is_file($fullPath)) {
            return null;
        }

        $content = file_get_contents($fullPath);
        return $content !== false ? $content : null;
    }

    private static function localDelete(string $path): bool
    {
        if (self::$faked) {
            if (isset(self::$fakeFiles[$path])) {
                unset(self::$fakeFiles[$path]);
                return true;
            }
            return false;
        }
        // Defense in depth (F1): even inside the managed root, never
        // delete environment files or SQLite databases (incl. WAL/SHM/
        // journal sidecars). The default DB lives next to managed
        // storage, so a stored path of "database.sqlite" must be inert.
        $basename = strtolower(basename(str_replace('\\', '/', $path)));
        if (
            str_starts_with($basename, '.env')
            || preg_match('/\.sqlite($|-)/', $basename) === 1
        ) {
            throw new RuntimeException('Refusing to delete protected file: ' . $path);
        }
        $fullPath = self::localPath($path);
        if (!is_file($fullPath) && !is_link($fullPath)) {
            return false;
        }

        return unlink($fullPath);
    }

    private static function localExists(string $path): bool
    {
        if (self::$faked) {
            return isset(self::$fakeFiles[$path]);
        }
        return is_file(self::localPath($path));
    }

    public static function localUrl(string $path): string
    {
        return '/storage/' . ltrim($path, '/');
    }

    /**
     * @return array<int, string>
     */
    private static function localFiles(string $directory): array
    {
        if ($directory === '') {
            if (!self::$booted || self::$basePath === null) {
                throw new RuntimeException('Storage is not booted.');
            }
            $fullPath = self::allowedDir();
        } else {
            $fullPath = self::localPath($directory);
        }
        if (!is_dir($fullPath)) {
            return [];
        }

        $files = glob(rtrim($fullPath, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*') ?: [];
        $result = [];

        foreach ($files as $file) {
            if (is_file($file)) {
                $result[] = basename($file);
            }
        }

        return $result;
    }

    // ─── S3 Driver ────────────────────────────────────────

    /** @return array<string, string> */
    private static function s3Config(): array
    {
        $config = self::$config['s3'];
        /** @var array<string, string> $config */
        return $config;
    }

    private static function s3Put(string $path, string $content): bool
    {
        $cfg = self::s3Config();
        $url = self::s3ObjectUrl($path);
        self::validateS3Url($url);
        $contentType = self::mimeType($path);

        $headers = [
            'Content-Type: ' . $contentType,
            'Content-Length: ' . strlen($content),
            'Date: ' . gmdate('D, d M Y H:i:s T'),
            'Host: ' . parse_url($url, PHP_URL_HOST),
        ];

        $auth = self::s3Sign('PUT', $path, $headers, $content);
        $headers[] = 'Authorization: ' . $auth;

        $context = stream_context_create([
            'http' => [
                'method' => 'PUT',
                'header' => implode("\r\n", $headers),
                'content' => $content,
                'ignore_errors' => true,
                'timeout' => Http::getTimeout(),
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
        ]);

        try {
            $result = file_get_contents($url, false, $context);
        } catch (\Throwable $e) {
            \Siro\Core\Logger::error('S3 operation failed: ' . $e->getMessage());
            $result = false;
        }
        return $result !== false;
    }

    private static function s3Get(string $path): ?string
    {
        $cfg = self::s3Config();
        $url = self::s3ObjectUrl($path);
        self::validateS3Url($url);

        $headers = [
            'Date: ' . gmdate('D, d M Y H:i:s T'),
            'Host: ' . parse_url($url, PHP_URL_HOST),
        ];

        $auth = self::s3Sign('GET', $path, $headers);
        $headers[] = 'Authorization: ' . $auth;

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => implode("\r\n", $headers),
                'ignore_errors' => true,
                'timeout' => Http::getTimeout(),
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
        ]);

        try {
            $result = file_get_contents($url, false, $context);
        } catch (\Throwable $e) {
            \Siro\Core\Logger::error('S3 operation failed: ' . $e->getMessage());
            $result = false;
        }
        if ($result === false) {
            return null;
        }
        // Response-size limit (L1): an S3 GET must not buffer an
        // unbounded body. Same default cap as Http (10 MB); Storage
        // callers that need larger objects raise Http::maxResponseSize().
        $maxSize = Http::getMaxResponseSize();
        if ($maxSize !== null && strlen($result) > $maxSize) {
            \Siro\Core\Logger::error('S3 operation failed: response exceeded the maximum size of '
                . $maxSize . ' bytes');
            return null;
        }
        return $result;
    }

    private static function s3Delete(string $path): bool
    {
        $cfg = self::s3Config();
        $url = self::s3ObjectUrl($path);
        self::validateS3Url($url);

        $headers = [
            'Date: ' . gmdate('D, d M Y H:i:s T'),
            'Host: ' . parse_url($url, PHP_URL_HOST),
        ];

        $auth = self::s3Sign('DELETE', $path, $headers);
        $headers[] = 'Authorization: ' . $auth;

        $context = stream_context_create([
            'http' => [
                'method' => 'DELETE',
                'header' => implode("\r\n", $headers),
                'ignore_errors' => true,
                'timeout' => Http::getTimeout(),
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
        ]);

        try {
            $result = file_get_contents($url, false, $context);
        } catch (\Throwable $e) {
            \Siro\Core\Logger::error('S3 operation failed: ' . $e->getMessage());
            $result = false;
        }
        return $result !== false;
    }

    private static function s3Exists(string $path): bool
    {
        $cfg = self::s3Config();
        $url = self::s3ObjectUrl($path);
        self::validateS3Url($url);

        $headers = [
            'Date: ' . gmdate('D, d M Y H:i:s T'),
            'Host: ' . parse_url($url, PHP_URL_HOST),
        ];

        $auth = self::s3Sign('HEAD', $path, $headers);
        // L1: the computed Authorization was never sent — every HEAD
        // against real S3 returned 403. s3Get/s3Put/s3Delete already
        // append it; s3Exists is now consistent with them.
        $headers[] = 'Authorization: ' . $auth;

        $context = stream_context_create([
            'http' => [
                'method' => 'HEAD',
                'header' => implode("\r\n", $headers),
                'ignore_errors' => true,
                'timeout' => Http::getTimeout(),
                'follow_location' => 0,
                'max_redirects' => 0,
            ],
        ]);

        try {
            $result = get_headers($url, false, $context);
        } catch (\Throwable $e) {
            \Siro\Core\Logger::error('S3 HEAD operation failed: ' . $e->getMessage());
            $result = false;
        }
        if ($result === false) {
            return false;
        }
        $statusLine = $result[0] ?? '';
        preg_match('/\s(\d{3})\s/', $statusLine, $matches);
        $statusCode = (int) ($matches[1] ?? 0);
        return $statusCode >= 200 && $statusCode < 300;
    }

    /**
     * Validate an S3 object URL before any request (L1). The endpoint is
     * operator-configured (config/env), not user input, so a private
     * endpoint (local MinIO/S3-compatible on loopback/RFC 1918) is
     * legitimate and the private-range check is skipped — but the shared
     * Http validator's blocked-metadata-host check still runs, so even
     * an encoded metadata literal (0xA9FEA9FE, …) as the endpoint is
     * refused, and only http(s) schemes are allowed. Redirects are
     * disabled per-method (follow_location => 0), so there is no
     * redirect-following SSRF here at all.
     *
     * @throws \RuntimeException when the URL is blocked.
     */
    private static function validateS3Url(string $url): void
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new \RuntimeException('SSRF blocked: S3 endpoint must be http(s)');
        }
        Http::validateUrl($url, true);
    }

    private static function s3Url(string $path): string
    {
        $cfg = self::s3Config();
        $bucket = $cfg['bucket'];
        $region = $cfg['region'];

        // Encode each path segment (L1): an unencoded space or special
        // character in a key produced an invalid request URL. Plain
        // keys are unchanged by this.
        $encodedPath = implode('/', array_map(
            static fn (string $segment): string => rawurlencode($segment),
            explode('/', ltrim($path, '/'))
        ));

        if ($cfg['endpoint'] !== '') {
            return rtrim($cfg['endpoint'], '/') . '/' . $encodedPath;
        }

        return "https://{$bucket}.s3.{$region}.amazonaws.com/" . $encodedPath;
    }

    private static function s3ObjectUrl(string $path): string
    {
        return self::s3Url($path);
    }

    /** @param array<int, string> $headers */
    private static function s3Sign(string $method, string $path, array $headers, string $content = ''): string
    {
        $cfg = self::s3Config();
        $key = $cfg['key'];
        $secret = $cfg['secret'];
        $region = $cfg['region'];
        $bucket = $cfg['bucket'];
        $service = 's3';
        $algorithm = 'AWS4-HMAC-SHA256';

        $now = gmdate('Ymd\THis\Z');
        $date = substr($now, 0, 8);
        $credentialScope = "{$date}/{$region}/{$service}/aws4_request";

        $signedHeaders = [];
        $headerLines = [];
        foreach ($headers as $h) {
            $parts = explode(':', $h, 2);
            $name = strtolower(trim($parts[0]));
            $value = trim($parts[1] ?? '');
            $signedHeaders[] = $name;
            $headerLines[$name] = $value;
        }
        sort($signedHeaders);

        $canonicalUri = '/' . implode('/', array_map(
            static fn (string $segment): string => rawurlencode($segment),
            explode('/', ltrim($path, '/'))
        ));
        $canonicalQueryString = '';
        // Compute SHA256 hash of payload for PUT requests instead of using UNSIGNED-PAYLOAD
        $payload = $method === 'PUT'
            ? hash('sha256', $content)
            : 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

        $canonicalHeaders = '';
        foreach ($signedHeaders as $name) {
            $canonicalHeaders .= $name . ':' . ($headerLines[$name] ?? '') . "\n";
        }

        $canonicalRequest = "{$method}\n{$canonicalUri}\n{$canonicalQueryString}\n{$canonicalHeaders}\n" .
            implode(';', $signedHeaders) . "\n{$payload}";
        $hash = hash('sha256', $canonicalRequest);

        $stringToSign = "{$algorithm}\n{$now}\n{$credentialScope}\n{$hash}";
        $signingKey = self::s3SigningKey($secret, $date, $region, $service);
        $signature = hash_hmac('sha256', $stringToSign, $signingKey);

        return "{$algorithm} Credential={$key}/{$credentialScope}, SignedHeaders=" . implode(';', $signedHeaders) .
            ", Signature={$signature}";
    }

    private static function s3SigningKey(string $secret, string $date, string $region, string $service): string
    {
        $kDate = hash_hmac('sha256', $date, 'AWS4' . $secret, true);
        $kRegion = hash_hmac('sha256', $region, $kDate, true);
        $kService = hash_hmac('sha256', $service, $kRegion, true);
        return hash_hmac('sha256', 'aws4_request', $kService, true);
    }

    private static function mimeType(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'gif' => 'image/gif',
            'svg' => 'image/svg+xml',
            'pdf' => 'application/pdf',
            'json' => 'application/json',
            'xml' => 'application/xml',
            'zip' => 'application/zip',
            'mp4' => 'video/mp4',
            'mp3' => 'audio/mpeg',
            'css' => 'text/css',
            'js' => 'application/javascript',
            'html' => 'text/html',
            'txt' => 'text/plain',
            'csv' => 'text/csv',
            default => 'application/octet-stream',
        };
    }
}
