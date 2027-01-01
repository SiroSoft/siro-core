<?php

declare(strict_types=1);

namespace Siro\Core;

/**
 * HTTP request abstraction.
 *
 * Wraps $_SERVER, $_GET, $_POST, $_FILES, php://input into
 * a typed object with typed input helpers, file upload support,
 * IP resolution with trusted proxy support, and auto-validation.
 *
 * @package Siro\Core
 */
final class Request
{
    private readonly string $method;
    private readonly string $path;
    /** @var array<int|string, mixed> */
    private readonly array $queryParams;
    /** @var array<string, string> */
    private readonly array $headerBag;
    /** @var array<string, mixed> */
    private readonly array $bodyData;
    /** @var array<string, string> */
    private array $routeParams = [];
    /** @var array<string, mixed>|null */
    private ?array $authenticatedUser = null;
    /** @var array<string, mixed> */
    private array $attributes = [];
    /** @var array<string, UploadedFile> */
    private array $uploadedFiles = [];
    private readonly string $clientIp;
    private int $apiVersion = 1;
    private mixed $versionedHandler = null;
    private bool $bodyParseFailed = false;

    private static ?string $rawBodyCache = null;

    public static function getRawBodyCache(): ?string
    {
        return self::$rawBodyCache;
    }

    /**
     * Single accessor for the raw request body.
     *
     * The php://input stream is read-once per process. This method reads it
     * at most once per request lifecycle and caches the result, so debug or
     * logging code must use this accessor instead of reading php://input
     * directly. Call resetCache() between requests in long-running workers.
     */
    public static function rawBody(): string
    {
        if (self::$rawBodyCache !== null) {
            return self::$rawBodyCache;
        }

        $body = (string) file_get_contents('php://input');
        if ($body !== '') {
            self::$rawBodyCache = $body;
        }

        return $body;
    }

    /**
     * Clear the cached raw body. Must be called between requests in
     * long-running runtimes (FPM workers, FrankenPHP, RoadRunner) to avoid
     * leaking one request's body into the next.
     */
    public static function resetCache(): void
    {
        self::$rawBodyCache = null;
    }

    /**
     * @param array<int|string, mixed> $query
     * @param array<string, string> $headers
     * @param array<string, mixed> $jsonBody
     */
    public function __construct(
        string $method = 'GET',
        string $path = '/',
        array $query = [],
        array $headers = [],
        array $jsonBody = [],
        string $clientIp = '127.0.0.1'
    ) {
        $this->method = strtoupper($method);
        $this->path = $path;
        $this->queryParams = $query;
        $normalizedHeaders = [];
        foreach ($headers as $name => $value) {
            $normalizedHeaders[strtolower((string) $name)] = (string) $value;
        }
        $this->headerBag = $normalizedHeaders;
        $this->bodyData = $jsonBody;
        $this->clientIp = $clientIp;
    }

    public static function fromGlobals(): self
    {
        $method = isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD']) ?
            $_SERVER['REQUEST_METHOD'] : 'GET';
        $uriStr = $_SERVER['REQUEST_URI'] ?? '/';
        $uri = is_string($uriStr) ? $uriStr : '/';
        $path = parse_url($uri, PHP_URL_PATH) ?: '/';
        $path = self::normalizePath($path);

        $query = $_GET;
        $headers = self::parseHeaders();
        $contentType = (string) ($headers['content-type'] ?? '');
        $isMultipart = str_contains($contentType, 'multipart/form-data');

        $maxBodySize = (int) (\Siro\Core\Env::get('MAX_BODY_SIZE_MB', '2')) * 1024 * 1024;

        // Validate request size using ACTUAL content length, not just header
        $contentLength = isset($_SERVER['CONTENT_LENGTH']) && is_numeric($_SERVER['CONTENT_LENGTH']) ?
            (int) $_SERVER['CONTENT_LENGTH'] : 0;

        // BLOCK: Content-Length header can be spoofed, validate actual body size
        if ($contentLength > 0 && $contentLength > $maxBodySize) {
            throw new \RuntimeException('Request body too large (max ' . ($maxBodySize / 1024 / 1024) . 'MB)');
        }

        // For non-multipart requests, read and validate actual body size
        if (!$isMultipart && in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
            $body = self::rawBody();
            $actualSize = strlen($body);

            if ($actualSize > $maxBodySize) {
                throw new \RuntimeException('Request body too large (max ' . ($maxBodySize / 1024 / 1024) . 'MB)');
            }
        }

        $jsonBody = [];

        if ($isMultipart) {
            // For multipart, PHP automatically populates $_POST and $_FILES
            $jsonBody = $_POST;
        } elseif (in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) && !empty($_POST)) {
            // For form submissions, use $_POST
            $jsonBody = $_POST;
        } else {
            // For JSON API requests, use the single body accessor (read-once safe)
            $rawBody = self::rawBody();
            $bodyParseFailed = false;

            if ($rawBody !== '') {
                $decoded = json_decode($rawBody, true);
                if (json_last_error() !== JSON_ERROR_NONE) {
                    // Do not silently swallow: validate() reports malformed_body
                    // instead of a misleading "field is required" error.
                    $jsonBody = [];
                    $bodyParseFailed = true;
                } elseif (is_array($decoded)) {
                    $jsonBody = $decoded;
                }
            }
        }

        $clientIp = self::resolveClientIp();
        /** @var array<string, mixed> $jsonBody */
        $request = new self($method, $path, $query, $headers, $jsonBody, $clientIp);
        if ($bodyParseFailed ?? false) {
            $request->setBodyParseFailed();
        }

        if ($isMultipart) {
            $request->parseUploadedFiles();
        }

        return $request;
    }

    private function parseUploadedFiles(): void
    {
        foreach ($_FILES as $key => $file) {
            if (!is_array($file) || !isset($file['tmp_name'])) {
                continue;
            }

            if (is_array($file['tmp_name'])) {
                /** @var array<string, mixed> $file */
                $this->parseNestedFiles($key, $file);
            } elseif ($file['error'] !== UPLOAD_ERR_NO_FILE) {
                /** @var array<string, string|int> $file */
                $this->uploadedFiles[(string) $key] = new UploadedFile($file);
            }
        }
    }

    /** @param array<string, mixed> $file */ private function parseNestedFiles(string $key, array $file): void
    {
        $names = is_array($file['name']) ? $file['name'] : [];
        $tmpNames = is_array($file['tmp_name']) ? $file['tmp_name'] : [];
        $types = is_array($file['type']) ? $file['type'] : [];
        $sizes = is_array($file['size']) ? $file['size'] : [];
        $errors = is_array($file['error']) ? $file['error'] : [];

        foreach ($tmpNames as $index => $tmpName) {
            $errVal = $errors[$index] ?? null;
            if (is_numeric($errVal) && (int) $errVal === UPLOAD_ERR_NO_FILE) {
                continue;
            }

            $sizeVal = $sizes[$index] ?? 0;
            $fileData = [
                'name' => is_scalar($names[$index] ?? null) ? (string) $names[$index] : '',
                'tmp_name' => is_scalar($tmpName ?? null) ? (string) $tmpName : '',
                'type' => is_scalar($types[$index] ?? null) ? (string) $types[$index] : '',
                'size' => is_numeric($sizeVal) ? (int) $sizeVal : 0,
                'error' => $errVal ?? UPLOAD_ERR_NO_FILE,
            ];
            /** @var array<string, string|int> $fileData */
            $this->uploadedFiles[$key . '.' . $index] = new UploadedFile($fileData);
        }
    }

    public function method(): string
    {
        return $this->method;
    }

    public function path(): string
    {
        return $this->path;
    }

    /** @return array<string, mixed> */
    public function body(): array
    {
        return $this->bodyData;
    }

    /** @return array<string, mixed> */
    public function jsonAll(): array
    {
        return $this->body();
    }

    /** @return mixed */
    public function query(?string $key = null, mixed $default = null): mixed
    {
        if ($key === null) {
            return $this->queryParams;
        }

        return $this->queryParams[$key] ?? $default;
    }

    /** @return array<int|string, mixed> */
    public function queryAll(): array
    {
        /** @var array<int|string, mixed> $result */
        $result = $this->query();
        return $result;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headerBag;
    }

    /** @return array<string, string> */
    public function headersAll(): array
    {
        return $this->headers();
    }

    public function header(string $name, ?string $default = null): ?string
    {
        $key = strtolower($name);
        return $this->headerBag[$key] ?? $default;
    }

    public function param(string $key, mixed $default = null): mixed
    {
        return $this->routeParams[$key] ?? $default;
    }

    /** @param array<string, string> $params */
    public function setParams(array $params): void
    {
        $cleaned = [];
        foreach ($params as $key => $value) {
            $cleaned[$key] = str_replace(["\0", "\x00", '%00'], '', (string) $value);
        }
        $this->routeParams = $cleaned;
    }

    /**
     * @return array<string, mixed>
     */
    public function inputAll(): array
    {
        return $this->bodyData;
    }

    public function input(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $this->bodyData)) {
            return $this->bodyData[$key];
        }

        if (array_key_exists($key, $this->routeParams)) {
            return $this->routeParams[$key];
        }

        if (array_key_exists($key, $this->queryParams)) {
            return $this->queryParams[$key];
        }

        return $default;
    }

    public function setVersion(int $version): void
    {
        $this->apiVersion = max(1, $version);
    }

    public function version(): int
    {
        return $this->apiVersion;
    }

    /** @param callable|string|array<int, mixed> $handler */
    public function setVersionedHandler(callable|string|array $handler): void
    {
        $this->versionedHandler = $handler;
    }

    public function versionedHandler(): mixed
    {
        return $this->versionedHandler;
    }

    /** @param array<string, mixed>|null $user */
    public function setUser(?array $user): void
    {
        $this->authenticatedUser = $user;
    }

    /** @return array<string, mixed>|null */
    public function user(): ?array
    {
        return $this->authenticatedUser;
    }

    public function setAttribute(string $name, mixed $value): void
    {
        $this->attributes[$name] = $value;
    }

    public function getAttribute(string $name): mixed
    {
        return $this->attributes[$name] ?? null;
    }

    public function ip(): string
    {
        return $this->clientIp;
    }

    public function hasFile(string $key): bool
    {
        return isset($this->uploadedFiles[$key]) && $this->uploadedFiles[$key]->isValid();
    }

    public function file(string $key): ?UploadedFile
    {
        return $this->uploadedFiles[$key] ?? null;
    }

    /**
     * @return array<string, UploadedFile>
     */
    public function allFiles(): array
    {
        return $this->uploadedFiles;
    }

    /**
     * @param array<int, string> $rules
     */
    public function validateFile(string $key, array $rules): ?UploadedFile
    {
        $file = $this->file($key);

        if ($file === null) {
            if (in_array('required', $rules, true)) {
                throw new ValidationException([$key => ['The file field is required.']]);
            }
            return null;
        }

        $errors = [];

        if (in_array('image', $rules, true) && !$file->isImage()) {
            $errors[] = 'The file must be an image.';
        }

        if (in_array('pdf', $rules, true) && !$file->isPdf()) {
            $errors[] = 'The file must be a PDF.';
        }

        if (($maxSize = $this->extractRuleValue($rules, 'max')) !== null) {
            if ($file->getSize() > ((int) $maxSize) * 1024) {
                $errors[] = "The file must be less than {$maxSize} KB.";
            }
        }

        if (($extensions = $this->extractRuleValue($rules, 'extensions')) !== null) {
            $allowed = array_map('trim', explode(',', $extensions));
            $ext = $file->extension();
            if (!in_array($ext, $allowed, true)) {
                $errors[] = 'The file must have one of the following extensions: ' . $extensions;
            }
        }

        // Cross-validate MIME type against claimed extension
        if (!in_array('image', $rules, true) && !in_array('pdf', $rules, true)) {
            $ext = $file->extension();
            $mime = $file->getMimeType();
            $mimeMap = [
                'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
                'png' => 'image/png', 'gif' => 'image/gif',
                'webp' => 'image/webp', 'pdf' => 'application/pdf',
                'txt' => 'text/plain', 'csv' => 'text/csv',
                'json' => 'application/json', 'xml' => 'application/xml',
                'zip' => 'application/zip', 'doc' => 'application/msword',
                'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            ];
            if (isset($mimeMap[$ext]) && $mime !== $mimeMap[$ext]) {
                $errors[] = "The file extension ({$ext}) does not match its content type ({$mime}).";
            }
        }

        if ($errors !== []) {
            throw new ValidationException([$key => $errors]);
        }

        return $file;
    }

    /**
     * @param array<int, string> $rules
     * @return string|null
     */
    private function extractRuleValue(array $rules, string $ruleName): ?string
    {
        foreach ($rules as $rule) {
            if (str_starts_with($rule, $ruleName . ':')) {
                return substr($rule, strlen($ruleName) + 1);
            }
        }
        return null;
    }

    public function cacheKey(): string
    {
        $query = $this->queryParams;
        if ($query !== []) {
            ksort($query);
        }

        $queryString = http_build_query($query);
        $suffix = $queryString !== '' ? ('?' . $queryString) : '';

        return $this->method . ':' . $this->path . $suffix;
    }

    /**
     * @internal Set by fromGlobals() when the raw body is not parseable.
     */
    public function setBodyParseFailed(): void
    {
        $this->bodyParseFailed = true;
    }

    public function bodyParseFailed(): bool
    {
        return $this->bodyParseFailed;
    }

    /**
     * Validate request data using Validator.
     * Automatically throws ValidationException on failure (returns 422).
     * A non-parseable body throws MalformedBodyException (returns 400)
     * instead of a misleading "field is required" error.
     * Returns only the fields that were validated.
     *
     * @param array<string, string> $rules
     * @return array<string, mixed> Validated data (only fields with rules)
     * @throws ValidationException
     * @throws MalformedBodyException
     */
    public function validate(array $rules): array
    {
        if ($this->bodyParseFailed) {
            throw new MalformedBodyException();
        }

        // Merge body data with uploaded files for validation
        $data = $this->body();
        foreach ($this->uploadedFiles as $key => $file) {
            $data[$key] = $file;
        }

        $errors = Validator::make($data, $rules);

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return array_intersect_key($data, $rules);
    }

    /**
     * Alias for validate(). Kept for compatibility.
     *
     * @param array<string, string> $rules
     * @return array<string, mixed>
     * @throws ValidationException
     */
    public function validated(array $rules): array
    {
        return $this->validate($rules);
    }

    /**
     * Get all input data (body + query params).
     *
     * @return array<int|string, mixed>
     */
    public function all(): array
    {
        return array_merge($this->queryParams, $this->bodyData);
    }

    /**
     * Return only the specified keys from the request body.
     *
     * @param array<int, string> $keys
     * @return array<string, mixed>
     */
    public function only(array $keys): array
    {
        $data = $this->body();
        $result = [];

        foreach ($keys as $key) {
            if (array_key_exists($key, $data)) {
                $result[$key] = $data[$key];
            }
        }

        return $result;
    }

    /**
     * Return all request data except the specified keys.
     *
     * @param array<int, string> $keys
     * @return array<string, mixed>
     */
    public function except(array $keys): array
    {
        $data = $this->body();

        foreach ($keys as $key) {
            unset($data[$key]);
        }

        return $data;
    }

    /**
     * Get input as integer.
     */
    public function int(string $key, int $default = 0): int
    {
        $value = $this->input($key, $default);
        return is_numeric($value) ? (int) $value : $default;
    }

    /**
     * Get input as string.
     */
    public function string(string $key, string $default = ''): string
    {
        $value = $this->input($key, $default);
        if (is_array($value)) {
            return $default;
        }
        return trim(is_string($value) ? $value : (is_scalar($value) ? (string) $value : $default));
    }

    /**
     * Get input as boolean.
     */
    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->input($key, $default);

        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }

        return (bool) $value;
    }

    /**
     * Get input as array.
     *
     * @param array<int|string, mixed> $default
     * @return array<int|string, mixed>
     */
    public function array(string $key, array $default = []): array
    {
        $value = $this->input($key, $default);
        return is_array($value) ? $value : $default;
    }

    /**
     * Get input as float.
     */
    public function float(string $key, float $default = 0.0): float
    {
        $value = $this->input($key, $default);
        return is_numeric($value) ? (float) $value : $default;
    }

    /**
     * Get query parameter as integer.
     */
    public function queryInt(string $key, int $default = 0): int
    {
        $value = $this->query($key, $default);
        return is_numeric($value) ? (int) $value : $default;
    }

    /**
     * Get query parameter as string.
     */
    public function queryString(string $key, string $default = ''): string
    {
        $value = $this->query($key, $default);
        if (is_string($value)) {
            return $value;
        }
        return $default;
    }

    private static function normalizePath(string $path): string
    {
        // Strip null bytes and URL-encoded null bytes
        $path = str_replace(["\0", "\x00", '%00'], '', $path);

        if ($path === '') {
            return '/';
        }

        $normalized = '/' . trim($path, '/');
        return match ($normalized) {
            '//', '/.' => '/',
            default => $normalized,
        };
    }

    private static function resolveClientIp(): string
    {
        $remoteAddr = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
        $remoteIp = (is_string($remoteAddr) && self::isValidIp($remoteAddr)) ? $remoteAddr : '0.0.0.0';

        $trustedProxies = self::trustedProxies();
        if ($remoteIp === '0.0.0.0' || !self::isTrustedProxy($remoteIp, $trustedProxies)) {
            return $remoteIp;
        }

        $forwardedFor = $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '';
        if (is_string($forwardedFor) && $forwardedFor !== '') {
            // Walk the chain from the right: each trusted proxy appends
            // the address it saw, so the first untrusted address from
            // the right is the client. Taking the leftmost entry would
            // let a client spoof its IP by sending its own
            // X-Forwarded-For header through the proxy.
            $chain = array_map('trim', explode(',', $forwardedFor));
            for ($i = count($chain) - 1; $i >= 0; $i--) {
                $ip = $chain[$i];
                if (!self::isValidIp($ip)) {
                    continue;
                }
                if (!self::isTrustedProxy($ip, $trustedProxies)) {
                    return $ip;
                }
            }
        }

        $realIp = $_SERVER['HTTP_X_REAL_IP'] ?? '';
        if (is_string($realIp) && self::isValidIp(trim($realIp))) {
            return trim($realIp);
        }

        return $remoteIp;
    }

    /**
     * Trusted proxy entries are exact IPs or CIDR ranges
     * (e.g. "127.0.0.1,::1,172.16.0.0/12"). CIDR entries used to be
     * silently dropped by an isValidIp() check, so the documented
     * skeleton default only ever trusted 127.0.0.1.
     *
     * @return array<int, string>
     */
    private static function trustedProxies(): array
    {
        $raw = Env::get('APP_TRUSTED_PROXIES', '') ?? '';
        $items = array_map('trim', explode(',', $raw));

        $trusted = [];
        foreach ($items as $item) {
            if ($item !== '' && self::isValidProxyEntry($item)) {
                $trusted[] = $item;
            }
        }

        return $trusted;
    }

    private static function isValidProxyEntry(string $entry): bool
    {
        if (self::isValidIp($entry)) {
            return true;
        }
        if (!str_contains($entry, '/')) {
            return false;
        }
        [$network, $prefix] = explode('/', $entry, 2);
        if (!self::isValidIp($network) || !ctype_digit($prefix)) {
            return false;
        }
        $maxPrefix = str_contains($network, ':') ? 128 : 32;

        return (int) $prefix <= $maxPrefix;
    }

    /** @param array<int, string> $trustedProxies */
    private static function isTrustedProxy(string $ip, array $trustedProxies): bool
    {
        foreach ($trustedProxies as $entry) {
            if ($entry === $ip) {
                return true;
            }
            if (str_contains($entry, '/') && self::ipInCidr($ip, $entry)) {
                return true;
            }
        }

        return false;
    }

    private static function ipInCidr(string $ip, string $cidr): bool
    {
        [$network, $prefix] = explode('/', $cidr, 2);
        $ipBin = inet_pton($ip);
        $networkBin = inet_pton($network);
        if ($ipBin === false || $networkBin === false || strlen($ipBin) !== strlen($networkBin)) {
            return false;
        }
        $prefixLen = (int) $prefix;
        $fullBytes = intdiv($prefixLen, 8);
        $remainingBits = $prefixLen % 8;
        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($networkBin, 0, $fullBytes)) {
            return false;
        }
        if ($remainingBits === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($ipBin[$fullBytes]) & $mask) === (ord($networkBin[$fullBytes]) & $mask);
    }

    private static function isValidIp(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP) !== false;
    }

    /**
     * Parse incoming HTTP headers with $_SERVER fallback for runtimes
     * where getallheaders() is missing or incomplete (e.g. FrankenPHP workers).
     *
     * @return array<string, string>
     */
    public static function parseHeaders(): array
    {
        $headers = [];

        if (function_exists('getallheaders')) {
            $allHeaders = getallheaders();
            foreach ($allHeaders as $name => $value) {
                $headers[strtolower((string) $name)] = is_string($value) ? $value : '';
            }
        }

        // Supplement from $_SERVER when getallheaders() is missing OR
        // incomplete (e.g. FrankenPHP workers may omit Origin).
        foreach ($_SERVER as $key => $value) {
            if (!str_starts_with($key, 'HTTP_')) {
                continue;
            }

            $name = strtolower(str_replace('_', '-', substr($key, 5)));
            if (!isset($headers[$name]) || $headers[$name] === '') {
                $headers[$name] = is_string($value) ? $value : '';
            }
        }

        foreach ($_SERVER as $key => $value) {
            if (!str_starts_with($key, 'HTTP_')) {
                continue;
            }

            $name = strtolower(str_replace('_', '-', substr($key, 5)));
            $headers[$name] = is_string($value) ? $value : '';
        }

        if (isset($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = is_string($_SERVER['CONTENT_TYPE']) ? $_SERVER['CONTENT_TYPE'] : '';
        }

        if (isset($_SERVER['CONTENT_LENGTH'])) {
            $headers['content-length'] = is_string($_SERVER['CONTENT_LENGTH']) ? $_SERVER['CONTENT_LENGTH'] : '';
        }

        if (isset($_SERVER['PHP_AUTH_USER'])) {
            $authUser = is_string($_SERVER['PHP_AUTH_USER']) ? $_SERVER['PHP_AUTH_USER'] : '';
            $authPw = isset($_SERVER['PHP_AUTH_PW']) && is_string($_SERVER['PHP_AUTH_PW']) ? $_SERVER['PHP_AUTH_PW'] :
                '';
            $headers['authorization'] = 'Basic ' . base64_encode($authUser . ':' . $authPw);
        }

        return $headers;
    }
}
