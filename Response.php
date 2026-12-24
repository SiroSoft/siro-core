<?php

declare(strict_types=1);

namespace Siro\Core;

use InvalidArgumentException;
use RuntimeException;

/**
 * JSON response builder and HTTP sender.
 *
 * Provides static factories for common API responses (success, error,
 * created, noContent, paginated) and fluent header customization.
 * Automatically sets security headers and handles JSON encoding.
 *
 * @package Siro\Core
 */
final class Response
{
    private static bool $debugEnabled = false;
    /** @var array<string, mixed> */
    private static array $debugMeta = [];
    private static string $requestId = '';
    private static float $requestStartedAt = 0.0;

    /** @var array<string, mixed> */
    private array $payload;
    private readonly int $statusCode;
    /** @var array<string, string> */
    private array $extraHeaders = [];
    private bool $isFileResponse = false;
    private string $filePath = '';
    private bool $isRaw = false;
    private string $rawContent = '';
    private bool $isProblem = false;

    /**
     * JSON-envelope constructor.
     *
     * Use this for JSON API responses. For raw (non-JSON) content such as
     * CSV, PDF or HTML, use {@see Response::raw()} (or `file()` /
     * `download()`) instead of passing a string payload here.
     *
     * @param array<string, mixed> $payload
     */
    public function __construct(array $payload, int $statusCode = 200)
    {
        if ($statusCode < 100 || $statusCode > 599) {
            throw new InvalidArgumentException(
                'Response status code must be between 100 and 599, got ' . $statusCode . '. '
                . 'If you meant to send raw content, use Response::raw($content, $contentType, $statusCode) '
                . 'instead of new Response(...).'
            );
        }
        $this->payload = $payload;
        $this->statusCode = $statusCode;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $meta
     */
    /** @param array<string, mixed> $meta */
    public static function success(
        mixed $data = null,
        string $message = 'OK',
        int $statusCode = 200,
        array $meta = []
    ): self {
        $meta['timestamp'] = date('c');
        return new self([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'meta' => $meta,
        ], $statusCode);
    }

    /** @param array<string, mixed> $errors */
    public static function error(
        string $message,
        int $statusCode = 400,
        array $errors = [],
        string $errorCode = ''
    ): self {
        $meta = ['timestamp' => date('c')];
        if ($errors !== []) {
            $meta['errors'] = $errors;
        }
        if ($errorCode !== '') {
            $meta['error_code'] = $errorCode;
        }
        return new self([
            'success' => false,
            'message' => $message,
            'meta' => $meta,
        ], $statusCode);
    }

    /**
     * RFC 7807 Problem Details response.
     *
     * Returns application/problem+json with standard error fields.
     *
     * @param string $title Human-readable error title
     * @param int $statusCode HTTP status code
     * @param string $detail Detailed error explanation
     * @param string $type URI identifying the problem type
     * @param string $instance URI identifying the specific occurrence
     * @param array<string, mixed> $extensions RFC 7807 extension members
     *        (e.g. ['errors' => [...]]) merged after the standard fields;
     *        keys colliding with standard fields are ignored.
     */
    public static function problem(
        string $title = 'An error occurred',
        int $statusCode = 400,
        string $detail = '',
        string $type = 'about:blank',
        string $instance = '',
        array $extensions = [],
    ): self {
        $payload = [
            'type' => $type,
            'title' => $title,
            'status' => $statusCode,
            'detail' => $detail,
        ];
        if ($instance !== '') {
            $payload['instance'] = $instance;
        }
        foreach ($extensions as $key => $value) {
            if (!array_key_exists($key, $payload)) {
                $payload[$key] = $value;
            }
        }
        $response = new self($payload, $statusCode);
        $response->isProblem = true;
        $response->extraHeaders['Content-Type'] = 'application/problem+json';
        return $response;
    }

    public function isProblem(): bool
    {
        return $this->isProblem;
    }

    /**
     * Should this request receive RFC 7807 problem details instead of the
     * legacy success/error envelope? True when ANY of:
     * - the Accept header asks for application/problem+json;
     * - the request runs on API version >= 2 (an app that registers v2 opts
     *   into problem details as its default error format);
     * - config `api.problem_details_default` or env
     *   SIRO_PROBLEM_DETAILS_DEFAULT enables it app-wide.
     * Default is false: the legacy envelope stays the default so existing
     * clients keep working unchanged.
     */
    public static function wantsProblemDetails(Request $request): bool
    {
        $accept = (string) $request->header('accept', '');
        if ($accept !== '') {
            foreach (explode(',', $accept) as $part) {
                $mediaType = strtolower(trim(explode(';', $part, 2)[0]));
                if ($mediaType === 'application/problem+json') {
                    return true;
                }
            }
        }

        if ($request->version() >= 2) {
            return true;
        }

        $configDefault = Config::get('api.problem_details_default', false);
        if (in_array($configDefault, [true, 1, '1', 'true'], true)) {
            return true;
        }

        return Env::bool('SIRO_PROBLEM_DETAILS_DEFAULT', false);
    }

    /**
     * Build an RFC 7807 problem response for a known exception type.
     * Type URIs are stable per error kind so clients can match on them.
     * The generic 500 case never leaks the exception message into `detail`.
     */
    public static function fromException(\Throwable $e, Request $request): self
    {
        $instance = $request->path();

        if ($e instanceof ValidationException) {
            return self::problem(
                'Validation Failed',
                422,
                $e->getMessage(),
                'https://siro.dev/problems/validation-failed',
                $instance,
                ['errors' => $e->errors()],
            );
        }
        if ($e instanceof ModelNotFoundException) {
            return self::problem(
                'Not Found',
                404,
                $e->getMessage(),
                'https://siro.dev/problems/not-found',
                $instance,
            );
        }
        if ($e instanceof AuthorizationException) {
            return self::problem(
                'Forbidden',
                403,
                $e->getMessage(),
                'https://siro.dev/problems/forbidden',
                $instance,
            );
        }
        if ($e instanceof MalformedBodyException) {
            return self::problem(
                'Malformed Request Body',
                400,
                $e->getMessage(),
                'https://siro.dev/problems/malformed-body',
                $instance,
            );
        }

        return self::problem(
            'Internal Server Error',
            500,
            'Internal Server Error',
            'https://siro.dev/problems/internal-server-error',
            $instance,
        );
    }

    public static function created(mixed $data = null, string $message = 'Created'): self
    {
        return self::success($data, $message, 201);
    }

    public static function noContent(): self
    {
        return new self([
            'success' => true,
            'message' => 'No Content',
            'data' => null,
            'meta' => [],
        ], 204);
    }

    /**
     * Create a redirect response.
     */
    public static function redirect(string $url, int $statusCode = 302): self
    {
        // Only allow relative URLs or same-host URLs
        if (str_starts_with($url, '/') === false) {
            $parsed = parse_url($url);
            if ($parsed === false || !isset($parsed['host'])) {
                $url = '/';
            } else {
                $allowedUrl = (string) \Siro\Core\Env::get('APP_URL', '');
                $parsedAllowed = parse_url($allowedUrl);
                $actualHost = is_string($parsedAllowed['host'] ?? null) ? $parsedAllowed['host'] : '';
                $parsedHost = $parsed['host'];
                if ($actualHost !== '' && $actualHost !== $parsedHost) {
                    $url = '/';
                }
            }
        }
        $response = new self([], $statusCode);
        $response->extraHeaders['Location'] = $url;
        return $response;
    }

    /**
     * Create a raw response with custom content type.
     *
     * When no content type is given, the type is auto-detected from the
     * content (valid JSON, XML, or HTML). A content type passed explicitly
     * is always respected and never overwritten by detection — use it for
     * non-JSON file exports such as `Response::raw($csv, 'text/csv')`.
     */
    public static function raw(string $content, ?string $contentType = null, int $statusCode = 200): self
    {
        // Auto-detect content-type from content only when the caller did
        // not pass one explicitly.
        if ($contentType === null) {
            $contentType = self::detectMimeType($content) ?? 'text/plain';
        }

        $response = new self([], $statusCode);
        $response->isRaw = true;
        $response->rawContent = $content;
        $response->extraHeaders['Content-Type'] = $contentType;
        return $response;
    }

    /** Auto-detect MIME type từ nội dung response */
    private static function detectMimeType(string $content): ?string
    {
        if ($content === '') {
            return null;
        }

        // JSON
        if (str_starts_with($content, '{') || str_starts_with($content, '[')) {
            json_decode($content);
            if (json_last_error() === JSON_ERROR_NONE) {
                return 'application/json';
            }
        }

        // XML
        if (str_starts_with($content, '<?xml')) {
            return 'application/xml';
        }
        if (str_starts_with($content, '<')) {
            return 'text/html';
        }

        return null;
    }

    /**
     * Security headers shared by the JSON, raw and file response branches.
     *
     * @return array<string, string>
     */
    private static function securityHeaders(): array
    {
        return [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; "
                . "img-src 'self' data:; font-src 'self'; connect-src 'self'; "
                . "frame-ancestors 'none'; form-action 'self'; base-uri 'self'",
        ];
    }

    /**
     * Merge the shared security headers into extraHeaders, without
     * overriding any header the caller set explicitly (matched
     * case-insensitively, e.g. a custom Content-Security-Policy wins).
     */
    private function applySecurityHeaders(): void
    {
        $existing = [];
        foreach (array_keys($this->extraHeaders) as $name) {
            $existing[strtolower($name)] = true;
        }
        foreach (self::securityHeaders() as $name => $value) {
            if (!isset($existing[strtolower($name)])) {
                $this->extraHeaders[$name] = $value;
            }
        }
    }

    /**
     * Create a file download response.
     */
    private static function sanitizeDownloadPath(string $filePath): string
    {
        // Resolve symlinks and relative paths, validate within project
        $real = realpath($filePath);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            // Generic message on purpose: the requested path must never leak
            // into an error response (F3, v1.4.1). Callers that need the path
            // already have it; the 404 body must not reveal it.
            throw new RuntimeException('File not found');
        }
        // Ensure file is within project directory to prevent path traversal
        $base = defined('SIRO_BASE_PATH') && is_string(SIRO_BASE_PATH) ? SIRO_BASE_PATH : (string) getcwd();
        $base = rtrim($base, DIRECTORY_SEPARATOR);
        if (!str_starts_with($real, $base)) {
            throw new RuntimeException('Access denied: file is outside project directory');
        }
        return $real;
    }

    private static function sanitizeFilename(string $filename): string
    {
        // Strip all dangerous characters for HTTP headers
        $clean = preg_replace('/[^\p{L}\p{N}\s._\-,()\[\]!@#$%^&+=~]/u', '', $filename) ?? $filename;
        $clean = preg_replace('/\R/', '', $clean) ?? $clean;
        $clean = str_replace(['"', '\\', "\0", "\x00"], '', $clean);
        return trim($clean);
    }

    /** @param array<string, string> $headers */
    public static function download(string $filePath, ?string $filename = null, array $headers = []): self
    {
        try {
            $filePath = self::sanitizeDownloadPath($filePath);
        } catch (RuntimeException $e) {
            return self::error($e->getMessage(), 404);
        }

        $response = new self([], 200);
        $response->isFileResponse = true;
        $response->filePath = $filePath;
        if ($filename !== null) {
            $filename = self::sanitizeFilename($filename);
        }
        $disposition = $filename ? 'attachment; filename="' . $filename . '"' : 'attachment';
        $response->extraHeaders['Content-Disposition'] = $disposition;
        $response->extraHeaders['Content-Type'] = mime_content_type($filePath) ?: 'application/octet-stream';
        $response->extraHeaders['Content-Length'] = (string) filesize($filePath);

        foreach ($headers as $name => $value) {
            $response->extraHeaders[$name] = $value;
        }

        return $response;
    }

    /**
     * Create a file download response from storage path.
     */
    public static function downloadFromStorage(string $path, ?string $filename = null): self
    {
        try {
            $fullPath = Storage::localPath($path);
        } catch (RuntimeException) {
            // Traversal / unbooted storage: indistinguishable from missing.
            return self::error('File not found', 404);
        }

        if (!file_exists($fullPath) || !is_readable($fullPath)) {
            return self::error('File not found', 404);
        }

        return self::download($fullPath, $filename);
    }

    /**
     * Create a stream response for large file downloads.
     */
    public static function stream(string $filePath, ?string $filename = null, int $chunkSize = 8192): self
    {
        try {
            $filePath = self::sanitizeDownloadPath($filePath);
        } catch (RuntimeException $e) {
            return self::error($e->getMessage(), 404);
        }

        $response = new self([], 200);
        $response->isFileResponse = true;
        $response->filePath = $filePath;
        $downloadFilename = self::sanitizeFilename($filename ?? basename($filePath));
        $response->extraHeaders['Content-Disposition'] = 'attachment; filename="' . $downloadFilename . '"';
        $response->extraHeaders['Content-Type'] = mime_content_type($filePath) ?: 'application/octet-stream';
        $response->extraHeaders['Accept-Ranges'] = 'bytes';
        $response->extraHeaders['Content-Length'] = (string) filesize($filePath);
        $response->extraHeaders['X-Chunk-Size'] = (string) $chunkSize;

        return $response;
    }

    /**
     * Create a file response (inline display).
     */
    /** @param array<string, string> $headers */
    public static function file(string $filePath, ?string $contentType = null, array $headers = []): self
    {
        try {
            $filePath = self::sanitizeDownloadPath($filePath);
        } catch (RuntimeException $e) {
            return self::error($e->getMessage(), 404);
        }

        $response = new self([], 200);
        $response->isFileResponse = true;
        $response->filePath = $filePath;
        $response->extraHeaders['Content-Disposition'] = 'inline';
        $response
            ->extraHeaders['Content-Type'] = $contentType ?? (mime_content_type($filePath) ?:
            'application/octet-stream');
        $response->extraHeaders['Content-Length'] = (string) filesize($filePath);

        foreach ($headers as $name => $value) {
            $response->extraHeaders[$name] = $value;
        }

        return $response;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function json(array $payload, int $statusCode = 200): self
    {
        return new self($payload, $statusCode);
    }

    /**
     * Create a paginated response.
     *
     * @param array<int, mixed> $data
     * @param array{page: int, per_page: int, total: int, last_page: int} $meta
     */
    public static function paginated(array $data, array $meta, string $message = 'OK', int $statusCode = 200): self
    {
        $meta['timestamp'] = date('c');
        return new self([
            'success' => true,
            'message' => $message,
            'data' => $data,
            'meta' => $meta,
        ], $statusCode);
    }

    public static function enableDebug(bool $enabled): void
    {
        self::$debugEnabled = $enabled;
    }

    /** @param array<string, mixed> $meta */
    public static function setDebugMeta(array $meta): void
    {
        self::$debugMeta = $meta;
    }

    public static function setRequestMeta(string $requestId, float $startedAt): void
    {
        self::$requestId = $requestId;
        self::$requestStartedAt = $startedAt;
    }

    public static function getRequestTraceId(): string
    {
        return self::$requestId;
    }

    public function header(string $name, string $value): self
    {
        $this->extraHeaders[$name] = $value;
        return $this;
    }

    public function isFileResponse(): bool
    {
        return $this->isFileResponse;
    }

    public function getHeader(string $name): ?string
    {
        return $this->extraHeaders[$name] ?? null;
    }

    /** @return array<int, string> */
    public function getHeaders(): array
    {
        $headers = [];
        foreach ($this->extraHeaders as $name => $value) {
            $headers[] = "{$name}: {$value}";
        }
        return $headers;
    }

    /** @param array<string, string> $headers */
    public function withHeaders(array $headers): self
    {
        foreach ($headers as $name => $value) {
            $this->extraHeaders[$name] = $value;
        }
        return $this;
    }

    public function send(): void
    {
        $isCli = php_sapi_name() === 'cli';

        if ($this->isFileResponse) {
            $this->sendFile($isCli);
            return;
        }

        if ($this->isRaw) {
            $this->sendRaw($isCli);
            return;
        }

        if (self::$debugEnabled) {
            $this->payload['debug'] = self::$debugMeta;
        }

        // Merged before the SAPI check so the headers are also visible via
        // headers()/getHeaders() in CLI (e.g. in tests); the loop below
        // emits them in non-CLI mode.
        $this->applySecurityHeaders();

        if (!$isCli) {
            http_response_code($this->statusCode);
            // A problem response (or an explicit caller header) already
            // carries its own Content-Type in extraHeaders — never emit a
            // second, conflicting one. Matched case-insensitively, like the
            // security-header merge above.
            $hasContentType = false;
            foreach (array_keys($this->extraHeaders) as $headerName) {
                if (strtolower($headerName) === 'content-type') {
                    $hasContentType = true;
                    break;
                }
            }
            if (!$hasContentType) {
                header('Content-Type: application/json; charset=utf-8');
            }

            if (self::$requestId !== '') {
                header('X-Request-Id: ' . self::$requestId);
            }
            if (self::$requestStartedAt > 0.0) {
                $elapsed = (microtime(true) - self::$requestStartedAt) * 1000;
                header('X-Response-Time: ' . number_format($elapsed, 2) . 'ms');
            }

            foreach ($this->extraHeaders as $name => $value) {
                $safeName = str_replace(["\r", "\n", "\0"], '', $name);
                $safeValue = str_replace(["\r", "\n", "\0"], '', $value);
                header($safeName . ': ' . $safeValue);
            }
        }

        $encoded = json_encode(
            $this->payload,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
        );

        if ($encoded === false) {
            if (!$isCli) {
                http_response_code(500);
            }
            echo '{"success":false,"message":"JSON encoding error","errors":{}}';
            return;
        }

        if (!$isCli) {
            $acceptEncoding = isset($_SERVER['HTTP_ACCEPT_ENCODING']) && is_scalar($_SERVER['HTTP_ACCEPT_ENCODING'])
                ? (string) $_SERVER['HTTP_ACCEPT_ENCODING']
                : '';
            if (str_contains($acceptEncoding, 'gzip') && function_exists('gzencode')) {
                header('Content-Encoding: gzip');
                echo gzencode($encoded);
                return;
            }
        }

        echo $encoded;
    }

    private function sendFile(bool $isCli): void
    {
        // Merged before the SAPI check so the headers are also visible via
        // headers()/getHeaders() in CLI (e.g. in tests).
        $this->applySecurityHeaders();

        if (!$isCli) {
            http_response_code($this->statusCode);

            $canGzip = $this->shouldGzipFile();
            if ($canGzip) {
                unset($this->extraHeaders['Content-Length']);
                $this->extraHeaders['Content-Encoding'] = 'gzip';
            }

            foreach ($this->extraHeaders as $name => $value) {
                $safeName = str_replace(["\r", "\n", "\0"], '', $name);
                $safeValue = str_replace(["\r", "\n", "\0"], '', $value);
                header($safeName . ': ' . $safeValue);
            }

            if ($canGzip) {
                ob_start('ob_gzhandler');
                readfile($this->filePath);
                ob_end_flush();
                return;
            }

            readfile($this->filePath);
        } else {
            echo '[File: ' . $this->filePath . ']';
        }
    }

    private function shouldGzipFile(): bool
    {
        if (ini_get('zlib.output_compression')) {
            return false;
        }
        $acceptEncoding = isset($_SERVER['HTTP_ACCEPT_ENCODING']) && is_scalar($_SERVER['HTTP_ACCEPT_ENCODING'])
            ? (string) $_SERVER['HTTP_ACCEPT_ENCODING']
            : '';
        if ($acceptEncoding === '' || !str_contains($acceptEncoding, 'gzip') || !function_exists('gzencode')) {
            return false;
        }
        $contentType = $this->extraHeaders['Content-Type'] ?? '';
        $compressible = [
            'text/', 'application/json', 'application/javascript',
            'application/xml', 'application/xhtml+xml', 'image/svg+xml',
            'application/font-woff', 'application/vnd.ms-fontobject',
            'application/x-yaml',
        ];
        foreach ($compressible as $prefix) {
            if (str_starts_with($contentType, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private function sendRaw(bool $isCli): void
    {
        // Merged before the SAPI check so the headers are also visible via
        // headers()/getHeaders() in CLI (e.g. in tests).
        $this->applySecurityHeaders();

        if (!$isCli) {
            http_response_code($this->statusCode);

            $acceptEncoding = isset($_SERVER['HTTP_ACCEPT_ENCODING']) && is_scalar($_SERVER['HTTP_ACCEPT_ENCODING'])
                ? (string) $_SERVER['HTTP_ACCEPT_ENCODING']
                : '';
            $canGzip = !ini_get('zlib.output_compression')
                && str_contains($acceptEncoding, 'gzip')
                && function_exists('gzencode')
                && $this->isRawContentCompressible();

            if ($canGzip) {
                $this->extraHeaders['Content-Encoding'] = 'gzip';
                unset($this->extraHeaders['Content-Length']);
            }

            foreach ($this->extraHeaders as $name => $value) {
                $safeName = str_replace(["\r", "\n", "\0"], '', $name);
                $safeValue = str_replace(["\r", "\n", "\0"], '', $value);
                header($safeName . ': ' . $safeValue);
            }

            if ($canGzip) {
                echo gzencode($this->rawContent);
                return;
            }
        }
        echo $this->rawContent;
    }

    private function isRawContentCompressible(): bool
    {
        $contentType = $this->extraHeaders['Content-Type'] ?? 'text/plain';
        $compressible = [
            'text/', 'application/json', 'application/javascript',
            'application/xml', 'application/xhtml+xml', 'image/svg+xml',
            'application/x-yaml',
        ];
        foreach ($compressible as $prefix) {
            if (str_starts_with($contentType, $prefix)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->extraHeaders;
    }

    /** @return array<string, mixed> */
    public function payload(): array
    {
        return $this->payload;
    }

    public function statusCode(): int
    {
        return $this->statusCode;
    }

    public function getStatusCode(): int
    {
        return $this->statusCode;
    }
}
