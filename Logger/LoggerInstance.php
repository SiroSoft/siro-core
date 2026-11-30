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
        // Query list is the body list plus 'code' (auth codes only ever
        // arrive in query strings). 'code' is deliberately NOT in the body
        // list: {"code":200} is a status code, not a secret (audit #3 R1B-C1).
        'headers' => [
            'authorization', 'cookie', 'x-api-key', 'api-key', 'apikey',
            'x-csrf-token', 'session-id', 'session_id', 'sessionid',
        ],
        'body' => [
            'password',
            'passwd',
            'pass',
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
            'passport',
            'session_id',
            'sessionid'
        ],
        'query' => [
            'password', 'passwd', 'pass', 'token', 'access_token', 'refresh_token',
            'otp', 'secret', 'secret_key', 'secretkey', 'api_key', 'apikey', 'api-key',
            'key', 'auth', 'authorization', 'bearer', 'credit_card', 'credit-card',
            'card_number', 'cvv', 'pin', 'ssn', 'passport', 'session_id', 'sessionid', 'code',
        ],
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
            // Trace IDs, IPs and user agents are caller-supplied and can
            // embed secrets (audit #3 R1B-C4): sanitize like any other
            // free text instead of writing them verbatim.
            $parts[] = 'trace:' . $this->sanitize($traceId);
        }
        if ($ip !== '') {
            $parts[] = 'ip:' . $this->sanitize($ip);
        }
        if ($userAgent !== '') {
            $parts[] = 'ua:' . mb_substr($this->sanitize($userAgent), 0, 60);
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
        // The trace id is caller-supplied and is stored in the JSON body:
        // redact embedded secrets there (the filename keeps the raw id so
        // the trace stays findable by id). Audit #3 R1B-C4.
        $data['trace_id'] = $this->redactPatterns($traceId);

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
            // Digest auth: credentials are spread over comma-separated
            // key="value" pairs — redact the whole pair sequence, not just
            // the first token (audit #3 R1B-C2). Must run before the generic
            // Authorization pattern below.
            '/(authorization\s*[:=]\s*digest\s+)((?:[a-z][a-z0-9_-]*=(?:"[^"]*"|[^\s,]+)'
                . '(?:,\s*)?)+)/i' => '$1[REDACTED]',
            // The Authorization pattern must match `<scheme> <token>` as ONE
            // value (and run before the standalone Bearer pattern): the
            // generic `authorization\s*[:=]` pattern on its own consumes
            // the word `Bearer` as the "value" and leaves the real token
            // in plaintext (audit #2 R1B N6). Any scheme, not just Bearer:
            // Basic carries base64 credentials (audit #3 R1B-C2).
            '/(authorization\s*[:=]\s*(?:bearer|basic|digest|negotiate|ntlm)?\s*)([^\s,;&]+)/i' => '$1[REDACTED]',
            // Bare "Bearer <token>" / "Bearer: <token>".
            '/(bearer\s*[:=]?\s+)([^\s,;&]{8,})/i' => '$1[REDACTED]',
            // Cookie header: redact a session value, keep other cookies.
            '/(cookie\s*[:=]\s*(?:.*?;\s*)?session(?:[_-]?ids?)?\s*=\s*)([^\s;,]+)/i' => '$1[REDACTED]',
            '/((?:passwords?|passwds?|pass)\s*[:=]\s*["\']?)([^\s,;&"\']{3,})/i' => '$1[REDACTED]',
            '/(\bpassword\b)([^"]*?)(\d{3,})/i' => '$1[REDACTED]',
            '/(((?:access|refresh)[_-]?)?tokens?\s*[:=]\s*["\']?)([^\s,;&"\']{8,})/i' => '$1[REDACTED]',
            '/(secrets?(?:[_-]?keys?)?\s*[:=]\s*["\']?)([^\s,;&"\']{4,})/i' => '$1[REDACTED]',
            '/(otps?\s*[:=]\s*["\']?)([^\s,;&"\']{4,})/i' => '$1[REDACTED]',
            '/(credit_cards?|card_numbers?|cvvs?|ssn|passports?)\s*[:=]\s*["\']?([^\s,;&"\']{4,})/i' => '$1[REDACTED]',
            '/(\bapi[ _-]?keys?\b\s*[:=]\s*["\']?)([^\s,;&"\']{4,})/i' => '$1[REDACTED]',
            '/(\bkeys?\s*[:=]\s*["\']?)([^\s,;&"\']{4,})/i' => '$1[REDACTED]',
            '/(session[_-]?ids?\s*[:=]\s*["\']?)([^\s,;&"\']{4,})/i' => '$1[REDACTED]',
            '/(session\s*=\s*["\']?)([^\s,;&"\']{4,})/i' => '$1[REDACTED]',
            '/(auth\s*=\s*["\']?)([^\s,;&"\']{4,})/i' => '$1[REDACTED]',
            '/(pins?\s*[:=]\s*["\']?)([^\s,;&"\']{4,})/i' => '$1[REDACTED]',
            '/"(authorization|auth)"\s*:\s*"[^"]+"/i' => '"$1":"[REDACTED]"',
            '/"(bearer|tokens?|access_tokens?|refresh_tokens?)"\s*:\s*"[^"]{8,}"/i' => '"$1":"[REDACTED]"',
            '/"(passwords?|passwds?|pass)"\s*:\s*"[^"]{3,}"/i' => '"$1":"[REDACTED]"',
            '/"(secrets?|secret_keys?|secretkeys?|api_keys?|apikeys?|apiKeys?|api-keys?|keys?)"\s*:\s*"[^"]{4,}"/i'
                => '"$1":"[REDACTED]"',
            '/"(otps?|otp_code|otp_secret)"\s*:\s*"[^"]{4,}"/i' => '"$1":"[REDACTED]"',
            '/"(credit_cards?|card_numbers?|cvv|cvc|ssn|passports?)"\s*:\s*"[^"]{4,}"/i' => '"$1":"[REDACTED]"',
            '/"(session_ids?|sessionids?)"\s*:\s*"[^"]{4,}"/i' => '"$1":"[REDACTED]"',
            '/"(pins?)"\s*:\s*"[^"]{4,}"/i' => '"$1":"[REDACTED]"',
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
        $gate = '/pass|secret|token|key|auth|bearer|otp|credit[_-]?card|card[_-]?number'
            . '|cvv|cvc|ssn|passport|session|cookie|basic|digest|pin/i';
        if (!preg_match($gate, $message)) {
            return $message;
        }

        $patterns = $this->getSanitizePatterns();

        /** @var array<int, string> $patternList */
        $patternList = $patterns['patterns'];
        /** @var array<int, string> $replacementList */
        $replacementList = $patterns['replacements'];
        $redacted = (string) preg_replace($patternList, $replacementList, $message);

        return $this->redactSpaceSeparated($redacted);
    }

    /**
     * Space-separated "key value" / "key is value" forms (audit #3 R1B-C2):
     * `secret <v>`, `api_key <v>`, `password is <v>`, `my api key is <v>`,
     * `x-api-key <v>`. There is no [: =] delimiter, so only token-shaped
     * values are redacted: at least 8 chars containing a digit, an uppercase
     * letter or a non-alphanumeric — plain lowercase prose words
     * ("password is required") are left alone.
     */
    private function redactSpaceSeparated(string $message): string
    {
        $pattern = '/\b((?:api[ _-]?keys?|secret(?:[ _-]?keys?)?|passwords?|passwds?|pass|tokens?'
            . '|auth(?:orization)?|otps?|session(?:[ _-]?ids?)?|pins?|keys?))\s+((?:is\s+)?)(["\']?)'
            . '([^\s,;&"\']+)\3/i';
        $out = preg_replace_callback($pattern, static function (array $m): string {
            $value = $m[4];
            if (strlen($value) < 8 || !preg_match('/[0-9A-Z_\-]/', $value)) {
                return $m[0];
            }
            return $m[1] . ' ' . $m[2] . $m[3] . '[REDACTED]';
        }, $message);
        return $out === null ? $message : $out;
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
     * itself is preserved byte-for-byte, except that `#fragment` pairs and
     * `;`-separated params are redacted the same way (audit #3 R1B-C4) —
     * a secret in a path *segment* (not a key=value pair) is still not
     * redacted, so do not put secrets in URL paths.
     */
    private function redactUrl(string $path): string
    {
        $fragPos = strpos($path, '#');
        $fragment = '';
        $beforeFrag = $path;
        if ($fragPos !== false) {
            $fragment = substr($path, $fragPos);
            $beforeFrag = substr($path, 0, $fragPos);
        }

        $qPos = strpos($beforeFrag, '?');
        if ($qPos === false) {
            return $beforeFrag . $this->redactFragment($fragment);
        }

        $redacted = $this->redactPairs(substr($beforeFrag, $qPos + 1), $this->sanitizeConfig['query']);

        return substr($beforeFrag, 0, $qPos + 1) . $redacted . $this->redactFragment($fragment);
    }

    /**
     * Redact sensitive key=value pairs inside a `#fragment` (audit #3
     * R1B-C4): fragments can carry `?api_key=…` or `api_key=…` and were
     * previously preserved verbatim. A fragment with no `=` is untouched.
     */
    private function redactFragment(string $fragment): string
    {
        if ($fragment === '' || !str_contains($fragment, '=')) {
            return $fragment;
        }
        $hash = str_starts_with($fragment, '#') ? '#' : '';
        $body = $hash === '#' ? substr($fragment, 1) : $fragment;
        $redacted = preg_replace_callback(
            '/(^|[&;?])([^=&;\s?]+)=([^&;]*)/',
            function (array $m): string {
                $key = urldecode($m[2]);
                if ($this->isSensitiveKey($key, $this->sanitizeConfig['query'])) {
                    return $m[1] . $m[2] . '=[REDACTED]';
                }
                return $m[0];
            },
            $body
        );
        return $hash . ($redacted === null ? $body : $redacted);
    }

    /**
     * Redact sensitive key=value pairs in a `&`- or `;`-separated string
     * (query strings and form-encoded bodies), preserving the rest
     * byte-for-byte.
     *
     * @param array<int, string> $sensitiveFields
     */
    private function redactPairs(string $input, array $sensitiveFields): string
    {
        $redacted = preg_replace_callback(
            '/(^|[&;])([^=&;\s]+)=([^&;]*)/',
            function (array $m) use ($sensitiveFields): string {
                $key = urldecode($m[2]);
                if ($this->isSensitiveKey($key, $sensitiveFields)) {
                    return $m[1] . $m[2] . '=[REDACTED]';
                }
                return $m[0];
            },
            $input
        );
        return $redacted === null ? $input : $redacted;
    }

    /**
     * Redact sensitive key=value pairs in a form-encoded (or otherwise
     * &-separated) body, preserving the rest of the string byte-for-byte.
     */
    private function sanitizeFormBody(string $body): string
    {
        $redacted = $this->redactPairs($body, $this->sanitizeConfig['body']);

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

        // Plural keys (tokens, apiKeys, passwords, session_ids) match their
        // singular field: compare singularized tokens (audit #3 R1B-C3).
        $keyTokens = array_map($this->singularizeToken(...), $keyTokens);
        $fieldTokens = array_map($this->singularizeToken(...), $fieldTokens);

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
     * Singularize one field-name token so plural keys match their singular
     * sensitive field: tokens→token, keys→key, ids→id, passwords→password,
     * passes→pass. Tokens ending in "ss" (pass, class) or "us" (status) are
     * left alone, so `pass` never becomes `pas`.
     */
    private function singularizeToken(string $token): string
    {
        if (str_ends_with($token, 'ies') && strlen($token) > 3) {
            return substr($token, 0, -3) . 'y';
        }
        if (str_ends_with($token, 'ses') && strlen($token) > 3) {
            return substr($token, 0, -2);
        }
        if (str_ends_with($token, 'ss') || str_ends_with($token, 'us')) {
            return $token;
        }
        if (str_ends_with($token, 's') && strlen($token) > 2) {
            return substr($token, 0, -1);
        }
        return $token;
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
