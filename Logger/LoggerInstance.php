<?php

declare(strict_types=1);

namespace Siro\Core\Logger;

use Siro\Core\Cache;
use Siro\Core\Env;
use Throwable;

final class LoggerInstance implements LoggerInterface
{
    private string $logDir = '';
    private string $dailyDir = '';
    private string $mainDir = '';
    private string $traceDir = '';
    private int $retentionDays = 30;
    private int $slowThreshold = 100;
    private int $maxFileSize = 50 * 1024 * 1024;
    private int $maxTotalSize = 1024 * 1024 * 1024;
    private bool $debugEnabled = true;

    /** @var array{headers: array<int, string>, body: array<int, string>, query: array<int, string>} */
    private array $sanitizeConfig = [
        'headers' => ['authorization', 'cookie', 'x-api-key', 'api-key', 'apikey', 'x-csrf-token', 'session-id'],
        'body' => [
            'password',
            'passwd',
            'token',
            'access_token',
            'refresh_token',
            'otp',
            'secret',
            'secret_key',
            'secretkey',
            'api_key',
            'apikey',
            'api-key',
            'key',
            'auth',
            'authorization',
            'bearer',
            'credit_card',
            'credit-card',
            'card_number',
            'cvv',
            'pin',
            'ssn',
            'passport'
        ],
        'query' => ['token', 'key', 'secret', 'api_key', 'apikey', 'code', 'password', 'passwd'],
    ];

    public function boot(string $basePath): void
    {
        $this->logDir = rtrim($basePath, DIRECTORY_SEPARATOR)
            . DIRECTORY_SEPARATOR . 'storage'
            . DIRECTORY_SEPARATOR . 'logs';
        $this->dailyDir = $this->logDir . DIRECTORY_SEPARATOR . 'daily';
        $this->mainDir = $this->logDir . DIRECTORY_SEPARATOR . 'main';
        $this->traceDir = $this->logDir . DIRECTORY_SEPARATOR . 'traces';
        if (!is_dir($this->logDir)) {
            mkdir($this->logDir, 0775, true);
        }
        if (!is_dir($this->dailyDir)) {
            mkdir($this->dailyDir, 0775, true);
        }
        if (!is_dir($this->mainDir)) {
            mkdir($this->mainDir, 0775, true);
        }
        if (!is_dir($this->traceDir)) {
            mkdir($this->traceDir, 0775, true);
        }
        $this->protectLogDir();

        $this->retentionDays = max(1, (int) Env::get('LOG_RETENTION_DAYS', '30'));
        $this->slowThreshold = max(0, (int) Env::get('DB_SLOW_QUERY_THRESHOLD', '100'));
        $this->debugEnabled = strtolower((string) Env::get('LOG_LEVEL', 'debug')) !== 'error';
        $maxMb = max(100, (int) Env::get('LOG_MAX_SIZE_MB', '1024'));
        $this->maxTotalSize = $maxMb * 1024 * 1024;

        $this->protectLogDir();
    }

    public function reset(): void
    {
        $this->logDir = '';
        $this->dailyDir = '';
        $this->mainDir = '';
        $this->traceDir = '';
        $this->retentionDays = 30;
        $this->slowThreshold = 100;
        $this->maxFileSize = 50 * 1024 * 1024;
        $this->maxTotalSize = 1024 * 1024 * 1024;
        $this->debugEnabled = true;
        $this->compiledSanitizePatterns = null;
    }

    /** @param array{headers?: array<int, string>, body?: array<int, string>, query?: array<int, string>} $config */
    public function setSanitizeConfig(array $config): void
    {
        if (isset($config['headers'])) {
            $this->sanitizeConfig['headers'] = $config['headers'];
        }
        if (isset($config['body'])) {
            $this->sanitizeConfig['body'] = $config['body'];
        }
        if (isset($config['query'])) {
            $this->sanitizeConfig['query'] = $config['query'];
        }
    }

    public function request(
        string $method,
        string $path,
        int $status,
        float $timeMs,
        string $ip = '',
        string $traceId = '',
        string $userAgent = ''
    ): void {
        $parts = [
            date('Y-m-d H:i:s'),
            strtoupper($method),
            $this->redactUrl($path),
            $status,
            sprintf('%.2fms', $timeMs),
        ];

        if ($traceId !== '') {
            $parts[] = 'trace:' . $traceId;
        }
        if ($ip !== '') {
            $parts[] = 'ip:' . $ip;
        }
        if ($userAgent !== '') {
            $parts[] = 'ua:' . $this->escapeLog(mb_substr($userAgent, 0, 60));
        }

        $this->write('request', implode(' | ', $parts));
    }

    public function slowRequest(string $method, string $path, int $status, float $timeMs): void
    {
        if ($timeMs <= $this->slowThreshold) {
            return;
        }

        $line = sprintf(
            '[%s] %s %s %d %.2fms (threshold: %dms)',
            date('Y-m-d H:i:s'),
            strtoupper($method),
            $this->redactUrl($path),
            $status,
            $timeMs,
            $this->slowThreshold
        );

        $this->write('slow', $line, true);
    }

    public function error(Throwable|string $error): void
    {
        if ($error instanceof Throwable) {
            $message = $this->sanitize($error->getMessage());
            $line = sprintf(
                '[%s] %s: %s in %s:%d',
                date('Y-m-d H:i:s'),
                $error::class,
                $message,
                $error->getFile(),
                $error->getLine()
            );

            $trace = $error->getTraceAsString();
            if ($trace !== '') {
                $line .= PHP_EOL . '  Stack trace:' . PHP_EOL . '  ' . str_replace(PHP_EOL, PHP_EOL . '  ', $this
                    ->sanitize($trace));
            }
        } else {
            $line = sprintf('[%s] %s', date('Y-m-d H:i:s'), $this->sanitize($error));
        }

        $this->write('error', $this->escapeLog($line), true);
    }

    public function warning(string $message): void
    {
        $line = sprintf('[%s] [WARNING] %s', date('Y-m-d H:i:s'), $this->sanitize($message));
        $this->write('warning', $this->escapeLog($line), false);
    }

    /** @param array<string, mixed> $context */
    public function debug(string $message, array $context = []): void
    {
        if (!$this->debugEnabled) {
            return;
        }
        $line = sprintf('[%s] [DEBUG] %s', date('Y-m-d H:i:s'), $this->sanitize($message));
        if ($context !== []) {
            $line .= ' ' . (string) json_encode(
                $this->sanitizeContext($context),
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        }
        $this->write('debug', $this->escapeLog($line), false);
    }

    /**
     * Security audit log — always written, separate file for SIEM.
     *
     * @param string $event Event type (auth.failed, csrf.failed, etc.)
     * @param array<string, mixed> $context
     */
    public function security(string $event, array $context = []): void
    {
        $line = sprintf(
            '[%s] [SECURITY] %s %s',
            date('Y-m-d H:i:s'),
            $this->sanitize($event),
            (string) json_encode($this->sanitizeContext($context), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
        $this->write('security', $this->escapeLog($line), true);
    }

    /** @param array<string, mixed> $data */
    public function trace(string $traceId, array $data): void
    {
        $data['timestamp'] = date('Y-m-d H:i:s');
        $data['trace_id'] = $traceId;

        if (isset($data['request_headers']) && is_array($data['request_headers'])) {
            /** @var array<string, string> $reqHeaders */
            $reqHeaders = $data['request_headers'];
            $data['request_headers'] = $this->sanitizeHeaders($reqHeaders);
        }

        if (isset($data['request_body']) && is_string($data['request_body'])) {
            $data['request_body'] = $this->sanitizeJsonBody($data['request_body']);
        }

        if (isset($data['response_body']) && is_string($data['response_body'])) {
            $data['response_body'] = $this->sanitizeJsonBody($data['response_body']);
        }

        if (isset($data['query_params']) && is_array($data['query_params'])) {
            foreach ($data['query_params'] as $paramKey => $paramValue) {
                if ($this->isSensitiveKey((string) $paramKey, $this->sanitizeConfig['query'])) {
                    $data['query_params'][$paramKey] = '[REDACTED]';
                }
            }
        }

        $this->writeTrace($traceId, $data);
    }

    /** @var array{patterns: array<int, string>, replacements: array<int, string>}|null */
    private ?array $compiledSanitizePatterns = null;

    /** @return array{patterns: array<int, string>, replacements: array<int, string>} */
    private function getSanitizePatterns(): array
    {
        if ($this->compiledSanitizePatterns !== null) {
            return $this->compiledSanitizePatterns;
        }

        $sensitive = [
            // The Authorization pattern must match `Bearer <token>` as ONE
            // value (and run before the standalone Bearer pattern): the
            // generic `authorization\s*[:=]` pattern on its own consumes
            // the word `Bearer` as the "value" and leaves the real token
            // in plaintext (audit #2 R1B N6).
            '/(authorization\s*[:=]\s*(?:bearer\s+)?)([^\s,;&]+)/i' => '$1[REDACTED]',
            '/(bearer\s+)([^\s,;&]{8,})/i' => '$1[REDACTED]',
            '/((?:password|passwd)\s*[:=]\s*["\']?)([^\s,;&"\']{3,})/i' => '$1[REDACTED]',
            '/(\bpassword\b)([^"]*?)(\d{3,})/i' => '$1[REDACTED]',
            '/(((?:access|refresh)[_-]?)?token\s*[:=]\s*["\']?)([^\s,;&"\']{8,})/i' => '$1[REDACTED]',
            '/(secret(?:[_-]?key)?\s*[:=]\s*["\']?)([^\s,;&"\']{4,})/i' => '$1[REDACTED]',
            '/(otp\s*[:=]\s*["\']?)([^\s,;&"\']{4,})/i' => '$1[REDACTED]',
            '/(credit_card|card_number|cvv|ssn|passport)\s*[:=]\s*["\']?([^\s,;&"\']{4,})/i' => '$1[REDACTED]',
            '/(\bapi[_-]?key\b\s*[:=]\s*["\']?)([^\s,;&"\']{4,})/i' => '$1[REDACTED]',
            '/(\bkey\s*[:=]\s*["\']?)([^\s,;&"\']{4,})/i' => '$1[REDACTED]',
            '/(session[_-]?id\s*[:=]\s*["\']?)([^\s,;&"\']{4,})/i' => '$1[REDACTED]',
            '/"authorization"\s*:\s*"[^"]+"/i' => '"authorization":"[REDACTED]"',
            '/"(bearer|token|access_token|refresh_token)"\s*:\s*"[^"]{8,}"/i' => '"$1":"[REDACTED]"',
            '/"(password|passwd|pass)"\s*:\s*"[^"]{3,}"/i' => '"$1":"[REDACTED]"',
            '/"(secret|secret_key|secretkey|api_key|apikey|apiKey|api-key|key)"\s*:\s*"[^"]{4,}"/i'
                => '"$1":"[REDACTED]"',
            '/"(otp|otp_code|otp_secret)"\s*:\s*"[^"]{4,}"/i' => '"$1":"[REDACTED]"',
            '/"(credit_card|card_number|cvv|cvc|ssn|passport)"\s*:\s*"[^"]{4,}"/i' => '"$1":"[REDACTED]"',
            '/"(session_id|sessionid)"\s*:\s*"[^"]{4,}"/i' => '"$1":"[REDACTED]"',
            '/"(refresh_token|access_token)"\s*:\s*"[^"]{8,}"/i' => '"$1":"[REDACTED]"',
            '/\b(?:4[0-9]{12}(?:[0-9]{3})?|5[1-5][0-9]{14}|3[47][0-9]{13}|6(?:011|5[0-9]{2})[0-9]{12})\b/' =>
                '[REDACTED-CARD]',
        ];

        $this->compiledSanitizePatterns = [
            'patterns' => array_keys($sensitive),
            'replacements' => array_values($sensitive),
        ];

        return $this->compiledSanitizePatterns;
    }

    public function sanitize(string $message): string
    {
        return $this->redactPatterns($this->escapeLog($message));
    }

    /**
     * Pattern redaction without the newline escaping of sanitize(): used for
     * string values inside JSON bodies / contexts, where a real newline must
     * survive as data (json_encode escapes it) instead of becoming a literal
     * '\n' in the value.
     */
    private function redactPatterns(string $message): string
    {
        // Substring gate (no \b): '_' is a word character, so a \b gate never
        // fires on api_key / secret_key / apikey. 'key' as a substring covers
        // api_key, apikey, secret_key and bare key= pairs.
        $gate = '/password|passwd|secret|token|key|auth|bearer|otp|credit[_-]?card|card[_-]?number'
            . '|cvv|cvc|ssn|passport|session[_-]?id/i';
        if (!preg_match($gate, $message)) {
            return $message;
        }

        $patterns = $this->getSanitizePatterns();

        /** @var array<int, string> $patternList */
        $patternList = $patterns['patterns'];
        /** @var array<int, string> $replacementList */
        $replacementList = $patterns['replacements'];
        return (string) preg_replace($patternList, $replacementList, $message);
    }

    /**
     * @param array<string, string> $headers
     * @return array<string, string>
     */
    public function sanitizeHeaders(array $headers): array
    {
        foreach ($headers as $key => $value) {
            if ($this->isSensitiveKey((string) $key, $this->sanitizeConfig['headers'])) {
                $headers[$key] = '[REDACTED]';
            }
        }
        return $headers;
    }

    public function sanitizeJsonBody(string $json): string
    {
        /** @var array<string, mixed>|null $decoded */
        $decoded = json_decode($json, true);
        if (is_array($decoded)) {
            $decoded = $this->sanitizeRecursive($decoded, $this->sanitizeConfig['body']);

            $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE);
            return $encoded !== false ? $encoded : $json;
        }

        // Not JSON — most commonly application/x-www-form-urlencoded.
        // Redact key=value pairs whose key is sensitive, in place, then run
        // the generic pattern redaction over whatever remains.
        return $this->sanitizeFormBody($json);
    }

    /**
     * Redact sensitive values in a URL query string, using the same
     * sensitive-key list as trace `query_params` (audit #2 R1B N5).
     * `request()`/`slowRequest()` used to write the raw path — including
     * `?api_key=…&secret=…` — verbatim to the request/slow logs. The path
     * itself (and non-sensitive pairs, and any `#fragment`) is preserved
     * byte-for-byte.
     */
    private function redactUrl(string $path): string
    {
        $qPos = strpos($path, '?');
        if ($qPos === false) {
            return $path;
        }
        $fragPos = strpos($path, '#', $qPos);
        $query = $fragPos === false
            ? substr($path, $qPos + 1)
            : substr($path, $qPos + 1, $fragPos - $qPos - 1);
        $suffix = $fragPos === false ? '' : substr($path, $fragPos);

        $redacted = preg_replace_callback(
            '/(^|&)([^=&\s]+)=([^&]*)/',
            function (array $m): string {
                $key = urldecode($m[2]);
                if ($this->isSensitiveKey($key, $this->sanitizeConfig['query'])) {
                    return $m[1] . $m[2] . '=[REDACTED]';
                }
                return $m[0];
            },
            $query
        );
        if ($redacted === null) {
            $redacted = $query;
        }

        return substr($path, 0, $qPos + 1) . $redacted . $suffix;
    }

    /**
     * Redact sensitive key=value pairs in a form-encoded (or otherwise
     * &-separated) body, preserving the rest of the string byte-for-byte.
     */
    private function sanitizeFormBody(string $body): string
    {
        $redacted = preg_replace_callback(
            '/(^|&)([^=&\s]+)=([^&]*)/',
            function (array $m): string {
                $key = urldecode($m[2]);
                if ($this->isSensitiveKey($key, $this->sanitizeConfig['body'])) {
                    return $m[1] . $m[2] . '=[REDACTED]';
                }
                return $m[0];
            },
            $body
        );
        if ($redacted === null) {
            $redacted = $body;
        }

        return $this->redactPatterns($redacted);
    }

    /**
     * @param array<mixed, mixed> $data
     * @param array<int, string> $sensitiveFields
     * @return array<mixed, mixed>
     */
    private function sanitizeRecursive(array $data, array $sensitiveFields): array
    {
        foreach ($data as $key => &$value) {
            if ($this->isSensitiveKey((string) $key, $sensitiveFields)) {
                // Any value under a sensitive key is redacted, whatever its type.
                $value = '[REDACTED]';
            } elseif (is_array($value)) {
                $value = $this->sanitizeRecursive($value, $sensitiveFields);
            } elseif (is_string($value)) {
                // Catch embedded sensitive patterns inside free-form strings.
                $value = $this->redactPatterns($value);
            }
        }
        return $data;
    }

    /**
     * Recursively redact a debug()/security() context array before it is
     * json_encoded into a log line: sensitive keys are replaced wholesale,
     * other string values run through sanitize() for embedded patterns.
     *
     * @param array<mixed, mixed> $context
     * @return array<mixed, mixed>
     */
    private function sanitizeContext(array $context): array
    {
        $fields = $this->sanitizeConfig['body'];
        $out = [];
        foreach ($context as $key => $value) {
            if ($this->isSensitiveKey((string) $key, $fields)) {
                $out[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $out[$key] = $this->sanitizeContext($value);
            } elseif (is_string($value)) {
                $out[$key] = $this->redactPatterns($value);
            } else {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * Whether a field/header/query key is sensitive. Matching is token-based,
     * not substring-based: the key and the field are split on separators and
     * camelCase boundaries, so bare `key` matches `api_key` / `apiKey` /
     * `Api-Key` but NOT `monkey` or `keyboard`, and `pin` matches `user_pin`
     * but NOT `shipping`.
     *
     * @param array<int, string> $sensitiveFields
     */
    private function isSensitiveKey(string $key, array $sensitiveFields): bool
    {
        foreach ($sensitiveFields as $field) {
            if ($this->isSensitiveField($key, $field)) {
                return true;
            }
        }
        return false;
    }

    private function isSensitiveField(string $key, string $field): bool
    {
        $lk = strtolower($key);
        $lf = strtolower($field);
        if ($lk === $lf) {
            return true;
        }

        $keyTokens = $this->fieldTokens($key);
        $fieldTokens = $this->fieldTokens($field);
        if ($fieldTokens === []) {
            return false;
        }

        // Single-token field (e.g. 'key', 'token', 'secret'): any key token equal to it.
        if (count($fieldTokens) === 1) {
            return in_array($fieldTokens[0], $keyTokens, true);
        }

        // Multi-token field (e.g. 'api_key', 'credit_card'): its token sequence
        // must appear contiguously inside the key's tokens.
        $n = count($fieldTokens);
        $m = count($keyTokens);
        for ($i = 0; $i <= $m - $n; $i++) {
            if (array_slice($keyTokens, $i, $n) === $fieldTokens) {
                return true;
            }
        }
        return false;
    }

    /**
     * Split a field name into lowercase tokens on separators and camelCase boundaries.
     *
     * @return array<int, string>
     */
    private function fieldTokens(string $key): array
    {
        $spaced = (string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $key);
        $spaced = (string) preg_replace('/(?<=[A-Z])(?=[A-Z][a-z])/', '_', $spaced);
        $parts = preg_split('/[^a-zA-Z0-9]+/', $spaced) ?: [];
        $tokens = [];
        foreach ($parts as $part) {
            if ($part !== '') {
                $tokens[] = strtolower($part);
            }
        }
        return $tokens;
    }

    public function escapeLog(string $message): string
    {
        return str_replace(["\r\n", "\n", "\r"], '\n', $message);
    }

    public function getLogDir(): string
    {
        return $this->logDir;
    }

    private function getDailyMonthDir(): string
    {
        return $this->dailyDir . DIRECTORY_SEPARATOR . date('Y-m');
    }

    private function getTraceDateDir(string $traceId = ''): string
    {
        $dir = $this
            ->traceDir . DIRECTORY_SEPARATOR . date('Y') . DIRECTORY_SEPARATOR . date('m') . DIRECTORY_SEPARATOR .
            date('d');
        if ($traceId !== '') {
            $prefix = substr(hash('xxh3', $traceId), 0, 2);
            $dir .= DIRECTORY_SEPARATOR . $prefix;
        }
        return $dir;
    }

    private function write(string $type, string $line, bool $alsoDaily = false): void
    {
        if ($this->logDir === '') {
            $this->logDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'logs';
            $this->dailyDir = $this->logDir . DIRECTORY_SEPARATOR . 'daily';
            $this->mainDir = $this->logDir . DIRECTORY_SEPARATOR . 'main';
        }

        $line = $this->escapeLog($line) . PHP_EOL;

        $monthDir = $this->getDailyMonthDir();
        if (!is_dir($monthDir)) {
            mkdir($monthDir, 0775, true);
        }
        $dailyFile = $monthDir . DIRECTORY_SEPARATOR . $type . '-' . date('Y-m-d') . '.log';
        @file_put_contents($dailyFile, $line, FILE_APPEND | LOCK_EX);

        if ($alsoDaily) {
            if (!is_dir($this->mainDir)) {
                mkdir($this->mainDir, 0775, true);
            }
            $mainFile = $this->mainDir . DIRECTORY_SEPARATOR . $type . '.log';
            @file_put_contents($mainFile, $line, FILE_APPEND | LOCK_EX);
            if (is_file($mainFile) && filesize($mainFile) > $this->maxFileSize) {
                $rotated = $mainFile . '.' . date('Y-m-d-Hi');
                rename($mainFile, $rotated);
            }
        }

        if ($this->shouldCleanLogs()) {
            $this->cleanOldLogs();
        }
    }

    private bool $logsCleaned = false;

    private function shouldCleanLogs(): bool
    {
        if ($this->logsCleaned) {
            return false;
        }
        $this->logsCleaned = true;
        return true;
    }

    /** @param array<string, mixed> $data */
    private function writeTrace(string $traceId, array $data): void
    {
        $traceDateDir = $this->getTraceDateDir($traceId);
        if (!is_dir($traceDateDir)) {
            mkdir($traceDateDir, 0775, true);
        }
        $traceFile = $traceDateDir . DIRECTORY_SEPARATOR . $traceId . '.json';
        file_put_contents(
            $traceFile,
            (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
        );

        if ($this->shouldCleanTraces()) {
            $this->cleanOldTraces();
        }
    }

    private bool $tracesCleaned = false;

    private function shouldCleanTraces(): bool
    {
        if ($this->tracesCleaned) {
            return false;
        }
        $this->tracesCleaned = true;
        return true;
    }

    private function cleanOldTraces(): void
    {
        if (!is_dir($this->traceDir)) {
            return;
        }

        $cutoff = time() - ($this->retentionDays * 86400);
        $yearDirs = glob($this->traceDir . DIRECTORY_SEPARATOR . '????', GLOB_ONLYDIR) ?: [];
        foreach ($yearDirs as $yearDir) {
            $monthDirs = glob($yearDir . DIRECTORY_SEPARATOR . '??', GLOB_ONLYDIR) ?: [];
            foreach ($monthDirs as $monthDir) {
                $dayDirs = glob($monthDir . DIRECTORY_SEPARATOR . '??', GLOB_ONLYDIR) ?: [];
                foreach ($dayDirs as $dayDir) {
                    $prefixDirs = glob($dayDir . DIRECTORY_SEPARATOR . '??', GLOB_ONLYDIR) ?: [];
                    foreach ($prefixDirs as $prefixDir) {
                        foreach (glob($prefixDir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
                            if (filemtime($file) < $cutoff && is_file($file)) {
                                unlink($file);
                            }
                        }
                        if (count(glob($prefixDir . DIRECTORY_SEPARATOR . '*') ?: []) === 0) {
                            rmdir($prefixDir);
                        }
                    }
                    foreach (glob($dayDir . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
                        if (filemtime($file) < $cutoff && is_file($file)) {
                            unlink($file);
                        }
                    }
                    if (count(glob($dayDir . DIRECTORY_SEPARATOR . '*') ?: []) === 0) {
                        rmdir($dayDir);
                    }
                }
                if (count(glob($monthDir . DIRECTORY_SEPARATOR . '*') ?: []) === 0) {
                    rmdir($monthDir);
                }
            }
            if (count(glob($yearDir . DIRECTORY_SEPARATOR . '*') ?: []) === 0) {
                rmdir($yearDir);
            }
        }
    }

    private function cleanOldLogs(): void
    {
        if ($this->logDir === '') {
            return;
        }

        $cutoff = time() - ($this->retentionDays * 86400);
        $totalSize = 0;
        $allFiles = [];

        // Scan daily month dirs
        $monthDirs = glob($this->dailyDir . DIRECTORY_SEPARATOR . '????-??', GLOB_ONLYDIR) ?: [];
        foreach ($monthDirs as $monthDir) {
            if (!is_dir($monthDir)) {
                continue;
            }
            foreach (glob($monthDir . DIRECTORY_SEPARATOR . '*-????-??-??.log') ?: [] as $file) {
                if (filemtime($file) < $cutoff) {
                    if (is_file($file)) {
                        unlink($file);
                    }
                } else {
                    $totalSize += is_file($file) ? filesize($file) : 0;
                    $allFiles[] = $file;
                }
            }
        }

        // Scan main dir
        foreach (glob($this->mainDir . DIRECTORY_SEPARATOR . '*.log*') ?: [] as $file) {
            if (is_file($file) && filemtime($file) < $cutoff) {
                unlink($file);
            } elseif (is_file($file)) {
                $totalSize += filesize($file);
                $allFiles[] = $file;
            }
        }

        // Enforce max total size — remove oldest files first
        if ($totalSize > $this->maxTotalSize) {
            usort($allFiles, fn (string $a, string $b) => filemtime($a) <=> filemtime($b));
            while ($totalSize > $this->maxTotalSize && $allFiles !== []) {
                $oldest = array_shift($allFiles);
                if (is_file($oldest)) {
                    $totalSize -= filesize($oldest);
                    unlink($oldest);
                }
            }
        }

        // Remove empty month dirs
        foreach ($monthDirs as $monthDir) {
            if (is_dir($monthDir) && count(glob($monthDir . DIRECTORY_SEPARATOR . '*') ?: []) === 0) {
                rmdir($monthDir);
            }
        }
    }

    private function protectLogDir(): void
    {
        $dirs = array_filter([$this->logDir, $this->dailyDir, $this->mainDir, $this
            ->traceDir], fn (string $d) => is_dir($d));

        foreach ($dirs as $dir) {
            $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
            if (!file_exists($htaccess)) {
                file_put_contents($htaccess, "Deny from all\n");
            }
        }

        $nginxConf = $this->logDir . DIRECTORY_SEPARATOR . 'nginx-deny.conf';
        if (!file_exists($nginxConf)) {
            file_put_contents($nginxConf, "deny all;\n");
        }

        foreach ($dirs as $dir) {
            $webConfig = $dir . DIRECTORY_SEPARATOR . 'web.config';
            if (!file_exists($webConfig)) {
                file_put_contents($webConfig, '<?xml version="1.0" encoding="UTF-8"?>
<configuration>
    <system.webServer>
        <security>
            <requestFiltering>
                <denyUrlSequences>
                    <add sequence="."/>
                </denyUrlSequences>
            </requestFiltering>
        </security>
    </system.webServer>
</configuration>
');
            }
        }
    }
}
