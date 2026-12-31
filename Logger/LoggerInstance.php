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
        // Header matching is token-based (see isSensitiveKey), so the
        // single-token entries below catch custom headers too:
        // 'secret' → X-Custom-Secret, 'token' → X-Auth-Token,
        // 'key' → X-Api-Key, 'signature' → X-Webhook-Signature
        // (canary gate 2026-12-11: X-Custom-Secret leaked verbatim).
        'headers' => [
            'authorization', 'cookie', 'set-cookie', 'x-api-key', 'api-key', 'apikey',
            'x-csrf-token', 'session-id', 'session_id', 'sessionid',
            'secret', 'token', 'key', 'password', 'passwd', 'auth', 'bearer',
            'credential', 'credentials', 'private', 'signature', 'session', 'otp',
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
            // User agents are attacker-controlled echo surface: a bare
            // token-shaped secret in the UA must not land in the log
            // (canary gate 2026-12-11), so use the strong detector.
            $parts[] = 'ua:' . mb_substr($this->sanitizeStrong($userAgent), 0, 60);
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
            // Exception messages routinely echo user input (and, in the
            // canary gate, a bare secret with no key= context): strong
            // token-shaped redaction. The stack trace below keeps the
            // gentler pattern-only pass so class/file names survive.
            $message = $this->sanitizeStrong($error->getMessage());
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
            $line = sprintf('[%s] %s', date('Y-m-d H:i:s'), $this->sanitizeStrong($error));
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

        $this->writeTrace($traceId, $this->sanitizeTraceData($data));
    }

    /**
     * Field-aware redaction of a whole trace payload — the single gate
     * every trace field passes before it is written, and again when a
     * stored trace is read back for CLI output (log:trace / log:replay /
     * log:export / why / debug:last), so traces written by older versions
     * do not re-leak on display.
     *
     * Canary gate 2026-12-11 (27 positions): path segments, exception
     * messages, SQL literals, user agents, custom secret headers and
     * neutral-key response echoes all leaked because trace() only
     * sanitized headers/body/query_params. Every field is now covered:
     * known fields get their specific rule, unknown fields get the
     * recursive safety net (sensitive key → wholesale, string →
     * key-context patterns + token-shaped detector).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function sanitizeTraceData(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            $cleanKey = $this->redactTokenShaped((string) $key, true);
            $out[$cleanKey] = $this->sanitizeTraceField((string) $key, $value);
        }
        return $out;
    }

    private function sanitizeTraceField(string $key, mixed $value): mixed
    {
        switch (strtolower($key)) {
            case 'path':
            case 'url':
                return is_string($value) ? $this->redactUrl($value) : $value;
            case 'user_agent':
            case 'useragent':
                return is_string($value) ? $this->redactFreeText($value, true) : $value;
            case 'request_headers':
            case 'response_headers':
            case 'headers':
                if (!is_array($value)) {
                    return $value;
                }
                /** @var array<string, string> $headers */
                $headers = [];
                foreach ($value as $hKey => $hValue) {
                    $headers[(string) $hKey] = is_string($hValue) ? $hValue : (string) json_encode($hValue);
                }
                return $this->sanitizeHeaders($headers);
            case 'request_body':
            case 'response_body':
            case 'body':
                if (is_string($value)) {
                    return $this->sanitizeJsonBody($value);
                }
                // Legacy traces sometimes store the body already decoded;
                // hand readers back a sanitized JSON string either way.
                return is_array($value)
                    ? (string) json_encode($this->sanitizeTraceValue($value), JSON_UNESCAPED_UNICODE)
                    : $value;
            case 'query_params':
            case 'query':
                if (!is_array($value)) {
                    return $value;
                }
                $params = [];
                foreach ($value as $pKey => $pValue) {
                    $cleanKey = $this->redactTokenShaped((string) $pKey, true);
                    if ($this->isSensitiveKey((string) $pKey, $this->sanitizeConfig['query'])) {
                        $params[$cleanKey] = '[REDACTED]';
                    } else {
                        $params[$cleanKey] = $this->sanitizeTraceValue($pValue);
                    }
                }
                return $params;
            case 'exception':
            case 'error':
                if (is_string($value)) {
                    return $this->redactFreeText($value, true);
                }
                if (is_array($value)) {
                    $ex = [];
                    foreach ($value as $exKey => $exValue) {
                        $ex[$exKey] = match (strtolower((string) $exKey)) {
                            'message' => is_string($exValue) ? $this->redactFreeText($exValue, true) : $exValue,
                            'class', 'file', 'line', 'code' => $exValue,
                            default => $this->sanitizeTraceValue($exValue),
                        };
                    }
                    return $ex;
                }
                return $value;
            case 'queries':
                if (!is_array($value)) {
                    return $value;
                }
                $queries = [];
                foreach ($value as $query) {
                    if (is_array($query)) {
                        $clean = [];
                        foreach ($query as $qKey => $qValue) {
                            $clean[$qKey] = match (strtolower((string) $qKey)) {
                                'sql' => is_string($qValue) ? $this->sanitizeSql($qValue) : $qValue,
                                // Binding summaries (App::summarizeBindings)
                                // keep numbers/bools and string lengths only.
                                // Raw legacy bindings are reduced the same
                                // way here so a secret parameter never
                                // survives a read-back either.
                                'bindings', 'params', 'parameters' => $this->sanitizeBindings($qValue),
                                default => $this->sanitizeTraceValue($qValue),
                            };
                        }
                        $queries[] = $clean;
                    } elseif (is_string($query)) {
                        $queries[] = $this->sanitizeSql($query);
                    } else {
                        $queries[] = $query;
                    }
                }
                return $queries;
            case 'outbound_http':
                if (!is_array($value)) {
                    return $value;
                }
                $calls = [];
                foreach ($value as $call) {
                    if (is_array($call)) {
                        $clean = [];
                        foreach ($call as $cKey => $cValue) {
                            $clean[$cKey] = match (strtolower((string) $cKey)) {
                                'url' => is_string($cValue) ? $this->redactUrl($cValue) : $cValue,
                                'error' => is_string($cValue) ? $this->redactFreeText($cValue, true) : $cValue,
                                'headers', 'request_headers', 'response_headers' => $this
                                    ->sanitizeTraceField((string) $cKey, $cValue),
                                'body', 'request_body', 'response_body' => $this
                                    ->sanitizeTraceField((string) $cKey, $cValue),
                                default => $this->sanitizeTraceValue($cValue),
                            };
                        }
                        $calls[] = $clean;
                    } else {
                        $calls[] = $this->sanitizeTraceValue($call);
                    }
                }
                return $calls;
            case 'auth_header':
            case 'cookie':
            case 'set_cookie':
                // Wholesale: even a prefix of a credential is a leak
                // (TraceData used to keep substr($value, 0, 15)).
                if (!is_string($value) || $value === '') {
                    return $value;
                }
                return str_contains($value, 'REDACTED') ? $value : '[REDACTED]';
            case 'mail_sent':
            case 'queue_jobs':
                return $this->sanitizeTraceValue($value);
            case 'method':
            case 'status':
            case 'status_code':
            case 'time_ms':
            case 'duration_ms':
            case 'timestamp':
            case 'timestamp_us':
            case 'started_at':
            case 'trace_id':
            case 'ip':
            case 'host':
            case 'content_type':
            case 'memory_mb':
                // Correlation / routing metadata: key-context patterns
                // only, so ids and hosts stay usable for debugging.
                return is_string($value) ? $this->redactPatterns($value) : $value;
            default:
                if ($this->isSensitiveKey($key, $this->sanitizeConfig['body'])) {
                    return '[REDACTED]';
                }
                return $this->sanitizeTraceValue($value);
        }
    }

    /**
     * Reduce raw SQL bindings to the trace-safe summary shape: numbers,
     * bools and null keep values, strings become type+length (an existing
     * summary string passes through unchanged).
     */
    private function sanitizeBindings(mixed $value): mixed
    {
        if (!is_array($value)) {
            return '[REDACTED]';
        }
        $out = [];
        foreach ($value as $k => $v) {
            $cleanKey = is_string($k) ? $this->redactTokenShaped($k, true) : $k;
            $out[$cleanKey] = match (true) {
                is_int($v), is_float($v), is_bool($v), $v === null => $v,
                is_string($v) && preg_match('/^\[REDACTED string len=\d+\]$/', $v) === 1 => $v,
                is_string($v) => '[REDACTED string len=' . strlen($v) . ']',
                is_array($v) => '[array count=' . count($v) . ']',
                default => '[REDACTED]',
            };
        }
        return $out;
    }

    /**
     * Recursive safety net for trace values without a field-specific
     * rule: sensitive keys wholesale, strings through key-context
     * patterns + the strong token-shaped detector.
     */
    private function sanitizeTraceValue(mixed $value): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $cleanKey = is_string($k) ? $this->redactTokenShaped($k, true) : $k;
                if (is_string($k) && $this->isSensitiveKey($k, $this->sanitizeConfig['body'])) {
                    $out[$cleanKey] = '[REDACTED]';
                } elseif (is_string($k) && in_array(strtolower($k), ['name', 'class', 'job', 'file'], true)) {
                    // Middleware / job / class names are identifiers, not data.
                    $out[$cleanKey] = is_string($v) ? $this->redactPatterns($v) : $this->sanitizeTraceValue($v);
                } else {
                    $out[$cleanKey] = $this->sanitizeTraceValue($v);
                }
            }
            return $out;
        }
        if (is_string($value)) {
            return $this->redactFreeText($value, true);
        }
        return $value;
    }

    /**
     * Redact secret-shaped string literals from SQL before it is stored
     * or displayed. Bound parameters never reach the trace, but a secret
     * interpolated straight into the SQL text did (canary gate
     * 2026-12-11). Short/plain literals ('active', 'bob@example.com')
     * survive for debugging; token-shaped literals and any literal
     * compared against a sensitive column do not.
     */
    public function sanitizeSql(string $sql): string
    {
        // Sensitive column comparison: password = 'x', token IN ('a','b'),
        // api_key = 123456 — redact the value whatever its shape.
        $sensitiveCol = '(?:passwords?|passwds?|pass|tokens?|access[_-]?tokens?|refresh[_-]?tokens?'
            . '|secrets?(?:[_-]?keys?)?|api[_-]?keys?|apikeys?|auth|otps?|pins?|session[_-]?ids?'
            . '|credit[_-]?cards?|card[_-]?numbers?|cvvs?|ssn|passports?)';
        $out = preg_replace_callback(
            '/(\b' . $sensitiveCol . '\b\s*(?:=|!=|<>|like)\s*)(\'[^\']*\'|"[^"]*"|[^\s,;)]+)/i',
            static fn (array $m): string => $m[1] . "'[REDACTED]'",
            $sql
        );
        $sql = $out === null ? $sql : $out;
        $out = preg_replace_callback(
            '/(\b' . $sensitiveCol . '\b\s+in\s*\()([^)]*)(\))/i',
            static fn (array $m): string => $m[1] . "'[REDACTED]'" . $m[3],
            $sql
        );
        $sql = $out === null ? $sql : $out;

        // Any remaining quoted literal whose content is token-shaped.
        $out = preg_replace_callback(
            "/'((?:[^']|'')*)'|\"([^\"]*)\"/",
            function (array $m): string {
                $content = str_replace("''", "'", $m[1] !== '' ? $m[1] : ($m[2] ?? ''));
                if ($content === '' || $content === '[REDACTED]') {
                    return $m[0];
                }
                $clean = $this->redactFreeText($content, true);
                return $clean === $content ? $m[0] : "'[REDACTED]'";
            },
            $sql
        );
        $sql = $out === null ? $sql : $out;

        // Unquoted token-shaped runs (e.g. WHERE x = CANARY...Z9xQ).
        return $this->redactTokenShaped($this->redactPatterns($sql), true);
    }

    /**
     * Public URL redaction for outbound-call capture: sensitive query /
     * fragment / matrix params, userinfo password, and token-shaped
     * path segments.
     */
    public function sanitizeUrl(string $url): string
    {
        return $this->redactUrl($url);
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
        return $this->redactFreeText($this->escapeLog($message), false);
    }

    /**
     * Strong variant for attacker-controlled echo surfaces (exception
     * messages, user agents, error lines): shorter token-shaped secrets
     * are redacted too. See isTokenShaped() for the DX keep-list.
     */
    private function sanitizeStrong(string $message): string
    {
        return $this->redactFreeText($this->escapeLog($message), true);
    }

    /**
     * Key-context patterns plus the token-shaped detector. This is the
     * safety net for a bare secret with no `key=` context around it —
     * the shape that leaked in every canary FAIL position.
     */
    private function redactFreeText(string $message, bool $strong): string
    {
        return $this->redactTokenShaped($this->redactPatterns($message), $strong);
    }

    /**
     * Redact JWTs and token-shaped runs (long letter+digit mixes).
     * Identifier-shaped runs survive so logs stay debuggable: UUIDs
     * (resource ids), CamelCase class names, snake_case / UPPER_SNAKE
     * identifiers, kebab slugs with a year/id segment, plain numbers,
     * plain words, emails and dates never match.
     */
    private function redactTokenShaped(string $message, bool $strong): string
    {
        $out = preg_replace(
            '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/',
            '[REDACTED]',
            $message
        );
        $message = $out === null ? $message : $out;

        $out = preg_replace_callback(
            '/[A-Za-z0-9][A-Za-z0-9_-]{14,}(?:={1,2})?/',
            fn (array $m): string => $this->isTokenShaped($m[0], $strong) ? '[REDACTED]' : $m[0],
            $message
        );
        return $out === null ? $message : $out;
    }

    private function isTokenShaped(string $token, bool $strong): bool
    {
        $core = rtrim($token, '=');
        $len = strlen($core);
        if ($len < ($strong ? 16 : 20)) {
            return false;
        }
        // UUIDs are resource identifiers, routinely logged on purpose.
        if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $core)) {
            return false;
        }
        $hasUpper = (bool) preg_match('/[A-Z]/', $core);
        $hasLower = (bool) preg_match('/[a-z]/', $core);
        $digitCount = (int) preg_match_all('/[0-9]/', $core);
        if (!$hasUpper && !$hasLower) {
            return false; // plain number / id
        }
        if ($digitCount === 0) {
            return false; // plain word / class name without digits
        }
        // Identifier-shaped keep-list (DX): CamelCase class names,
        // snake_case and UPPER_SNAKE names, kebab slugs whose only
        // digit-bearing segment is a pure number (year / id).
        if (preg_match('/^[A-Z][a-z]+(?:[A-Z][a-z]+|[0-9]+)+$/', $core)) {
            return false;
        }
        if (
            preg_match('/^[a-z][a-z0-9]*(?:_[a-z0-9]+)+$/', $core)
            || preg_match('/^[A-Z][A-Z0-9]*(?:_[A-Z0-9]+)+$/', $core)
        ) {
            // …unless a segment itself looks like a random token chunk
            // (letter+digit mix of 8+), e.g. sk_live_<random>.
            foreach (explode('_', $core) as $segment) {
                if (
                    strlen($segment) >= 8
                    && preg_match('/[A-Za-z]/', $segment)
                    && preg_match('/[0-9]/', $segment)
                    && !preg_match('/^[a-z]+[0-9]{1,4}$/', $segment)
                ) {
                    return true;
                }
            }
            return false;
        }
        if (preg_match('/^[a-z][a-z0-9]*(?:-[a-z0-9]+)+$/', $core)) {
            $digitSegments = 0;
            foreach (explode('-', $core) as $segment) {
                if (preg_match('/[0-9]/', $segment)) {
                    $digitSegments++;
                    if (!preg_match('/^[0-9]+$/', $segment) && strlen($segment) >= 6) {
                        return true;
                    }
                }
            }
            return $digitSegments > 1 && $len >= 24;
        }

        if ($strong) {
            // Echo surfaces: any long letter+digit mix that is not an
            // identifier above. Uppercase or several digits or simply
            // very long (hex/base64-ish) all count.
            return $hasUpper || $digitCount >= 4 || $len >= 24;
        }

        // Developer free text: require a genuinely mixed token so
        // ordinary ids and hashes in prose survive where possible.
        if ($hasUpper && $hasLower) {
            return true;
        }
        if ($hasUpper && $digitCount >= 2) {
            return true; // e.g. cloud access-key shape
        }
        return $len >= 32 && $digitCount >= 4; // long hex secret/hash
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
        $out = [];
        foreach ($headers as $key => $value) {
            $cleanKey = $this->redactTokenShaped((string) $key, true);
            // Idempotency-Key is a client-generated dedupe id, not a
            // credential; keep it for request correlation.
            if (strtolower((string) $key) === 'idempotency-key') {
                $out[$cleanKey] = $this->redactFreeText($value, true);
            } elseif (in_array(strtolower((string) $key), ['cookie', 'set-cookie'], true)) {
                $out[$cleanKey] = $this->sanitizeCookieHeader($value);
            } elseif ($this->isSensitiveKey((string) $key, $this->sanitizeConfig['headers'])) {
                $out[$cleanKey] = '[REDACTED]';
            } else {
                // Non-sensitive header values are still echo surface
                // (User-Agent above all): strong token-shaped pass.
                $out[$cleanKey] = $this->redactFreeText($value, true);
            }
        }
        return $out;
    }

    /**
     * Cookie / Set-Cookie: redact session-like and token-shaped cookie
     * values, keep ordinary cookies (theme=dark) and attributes
     * (Path=/, HttpOnly) for debugging.
     */
    private function sanitizeCookieHeader(string $value): string
    {
        $parts = explode(';', $value);
        foreach ($parts as $i => $part) {
            $eqPos = strpos($part, '=');
            if ($eqPos === false) {
                $parts[$i] = $this->redactFreeText(trim($part), true);
                continue;
            }
            $name = trim(substr($part, 0, $eqPos));
            $cookieValue = trim(substr($part, $eqPos + 1));
            $sensitiveName = $this->isSensitiveKey($name, $this->sanitizeConfig['body'])
                || $this->isSensitiveKey($name, ['session', 'auth', 'token', 'secret', 'key', 'credential'])
                || in_array(strtolower($name), ['phpsessid', 'jsessionid', 'sid', 'sessionid'], true);
            $clean = $sensitiveName ? '[REDACTED]' : $this->redactFreeText($cookieValue, true);
            $parts[$i] = $name . '=' . $clean;
        }
        return implode('; ', $parts);
    }

    public function sanitizeJsonBody(string $json): string
    {
        $decoded = json_decode($json);
        if (is_array($decoded) || $decoded instanceof \stdClass) {
            // Object-preserving decode: '{}' must stay '{}', not become
            // '[]' (replay edit-mode and body-shape checks depend on it).
            $clean = $this->sanitizeJsonValue($decoded);
            $encoded = json_encode($clean, JSON_UNESCAPED_UNICODE);
            return $encoded !== false ? $encoded : $json;
        }

        // XML bodies: sensitive-tag content wholesale (token-based tag
        // names, so <new_password> counts), then the strong safety net
        // over neutral text/attribute echoes.
        $trimmed = ltrim($json);
        if (str_starts_with($trimmed, '<')) {
            return $this->sanitizeXmlBody($json);
        }

        // Not JSON — most commonly application/x-www-form-urlencoded.
        // Redact key=value pairs whose key is sensitive, in place, then run
        // the generic pattern redaction over whatever remains.
        return $this->sanitizeFormBody($json);
    }

    private function sanitizeXmlBody(string $xml): string
    {
        $out = preg_replace_callback(
            '/<([A-Za-z_][A-Za-z0-9_.-]*)(\s[^>]*)?>([^<]*)<\/\1>/',
            function (array $m): string {
                if ($this->isSensitiveKey($m[1], $this->sanitizeConfig['body'])) {
                    return '<' . $m[1] . $m[2] . '>[REDACTED]</' . $m[1] . '>';
                }
                return $m[0];
            },
            $xml
        );
        return $this->redactFreeText($out === null ? $xml : $out, true);
    }

    /**
     * Redact a URL/path for logs and traces: sensitive query, fragment
     * and matrix (`;k=v`) params, userinfo passwords, neutral-param
     * token-shaped values, and token-shaped path *segments* (canary
     * gate 2026-12-11: `/canary/path/<secret>` leaked verbatim).
     * Ordinary segments — slugs, numeric ids, UUIDs — are preserved
     * byte-for-byte so traces and replay stay useful.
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
        $query = '';
        $beforeQuery = $beforeFrag;
        if ($qPos !== false) {
            $query = '?' . $this->redactPairs(substr($beforeFrag, $qPos + 1), $this->sanitizeConfig['query']);
            $beforeQuery = substr($beforeFrag, 0, $qPos);
        }

        return $this->redactUrlPath($beforeQuery) . $query . $this->redactFragment($fragment);
    }

    /**
     * Scheme/authority/path part of a URL: redact userinfo credentials
     * and token-shaped segments, keep everything else as-is.
     */
    private function redactUrlPath(string $url): string
    {
        $prefix = '';
        $rest = $url;
        if (preg_match('#^([A-Za-z][A-Za-z0-9+.-]*://)([^/]*)(.*)$#s', $url, $m)) {
            $prefix = $m[1];
            $authority = $m[2];
            $rest = $m[3];
            $atPos = strrpos($authority, '@');
            if ($atPos !== false) {
                $userinfo = substr($authority, 0, $atPos);
                $host = substr($authority, $atPos + 1);
                $colonPos = strpos($userinfo, ':');
                $user = $colonPos === false ? $userinfo : substr($userinfo, 0, $colonPos);
                $authority = $this->redactFreeText(urldecode($user), true)
                    . ($colonPos === false ? '' : ':[REDACTED]')
                    . '@' . $host;
            }
            $prefix .= $authority;
        }

        $segments = explode('/', $rest);
        foreach ($segments as $i => $segment) {
            if ($segment === '') {
                continue;
            }
            // Matrix params: /path;jsessionid=…;theme=dark
            $parts = explode(';', $segment);
            $parts[0] = $this->redactPathSegment($parts[0]);
            for ($j = 1, $n = count($parts); $j < $n; $j++) {
                $eqPos = strpos($parts[$j], '=');
                if ($eqPos !== false) {
                    $k = substr($parts[$j], 0, $eqPos);
                    $v = substr($parts[$j], $eqPos + 1);
                    $parts[$j] = $this->redactTokenShaped($k, true) . '='
                        . ($this->isSensitiveKey(urldecode($k), $this->sanitizeConfig['query'])
                            ? '[REDACTED]'
                            : $this->redactFreeText(urldecode($v), true));
                } else {
                    $parts[$j] = $this->redactPathSegment($parts[$j]);
                }
            }
            $segments[$i] = implode(';', $parts);
        }

        return $prefix . implode('/', $segments);
    }

    private function redactPathSegment(string $segment): string
    {
        $decoded = urldecode($segment);
        // Keep a short file extension readable: <token>.pdf → [REDACTED].pdf
        if (
            preg_match('/^(.+)\.([A-Za-z0-9]{1,5})$/', $decoded, $m)
            && $this->redactFreeText($m[1], true) !== $m[1]
        ) {
            return '[REDACTED].' . $m[2];
        }
        $clean = $this->redactFreeText($decoded, true);
        // Untouched segments keep their original encoding byte-for-byte.
        return $clean === $decoded ? $segment : $clean;
    }

    /**
     * Redact inside a `#fragment` (audit #3 R1B-C4, extended by the
     * canary gate): fragments can carry `?api_key=…`, `api_key=…`, or a
     * bare token-shaped segment (`#/reset/<secret>`).
     */
    private function redactFragment(string $fragment): string
    {
        if ($fragment === '') {
            return $fragment;
        }
        $hash = str_starts_with($fragment, '#') ? '#' : '';
        $body = $hash === '#' ? substr($fragment, 1) : $fragment;
        if (str_contains($body, '=')) {
            $redacted = preg_replace_callback(
                '/(^|[&;?\/])([^=&;\s?\/]+)=([^&;]*)/',
                function (array $m): string {
                    $key = urldecode($m[2]);
                    if ($this->isSensitiveKey($key, $this->sanitizeConfig['query'])) {
                        return $m[1] . $m[2] . '=[REDACTED]';
                    }
                    return $m[1] . $this->redactTokenShaped($m[2], true) . '='
                        . $this->redactFreeText(urldecode($m[3]), true);
                },
                $body
            );
            $body = $redacted === null ? $body : $redacted;
        }
        // Bare segments / token-shaped runs anywhere in the fragment.
        return $hash . $this->redactFreeText($body, true);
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
                // Neutral key, token-shaped value: still an echo of a
                // secret (canary gate: response/form neutral keys).
                $cleanValue = $this->redactFreeText(urldecode($m[3]), true);
                $cleanKey = $this->redactTokenShaped($m[2], true);
                if ($cleanValue === urldecode($m[3]) && $cleanKey === $m[2]) {
                    return $m[0];
                }
                return $m[1] . $cleanKey . '=' . $cleanValue;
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

        return $this->redactFreeText($redacted, true);
    }

    /**
     * Recursive JSON body redaction preserving object/list shape:
     * sensitive keys wholesale whatever the value type, neutral string
     * values through key-context patterns plus the strong token-shaped
     * safety net (canary gate: a secret echoed under `data` leaked).
     */
    private function sanitizeJsonValue(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            $out = new \stdClass();
            foreach (get_object_vars($value) as $key => $item) {
                $cleanKey = $this->redactTokenShaped($key, true);
                $out->{$cleanKey} = $this->isSensitiveKey($key, $this->sanitizeConfig['body'])
                    ? '[REDACTED]'
                    : $this->sanitizeJsonValue($item);
            }
            return $out;
        }
        if (is_array($value)) {
            return array_map(fn (mixed $item): mixed => $this->sanitizeJsonValue($item), $value);
        }
        if (is_string($value)) {
            return $this->redactFreeText($value, true);
        }
        return $value;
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
            $cleanKey = is_string($key) ? $this->redactTokenShaped($key, true) : $key;
            if ($this->isSensitiveKey((string) $key, $fields)) {
                $out[$cleanKey] = '[REDACTED]';
            } elseif (is_array($value)) {
                $out[$cleanKey] = $this->sanitizeContext($value);
            } elseif (is_string($value)) {
                $out[$cleanKey] = $this->redactFreeText($value, true);
            } else {
                $out[$cleanKey] = $value;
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
        return $this->cleanupDue($this->logDir . DIRECTORY_SEPARATOR . '.last-log-clean');
    }

    /**
     * Retention cleanup scans every trace/log file, so it must not run
     * on every request: under php -S / FPM the logger instance is fresh
     * per request and the in-process flag alone let cleanOldTraces()
     * glob + stat thousands of files per request (measured 2026-12-31:
     * TRACE_ENABLED on dropped a mixed workload from ~155 to ~23 req/s
     * with 2.3k trace files). A marker file throttles cleanup to once
     * per interval across processes; racing workers may both clean,
     * which is harmless (unlink of an already-gone file is ignored).
     */
    private function cleanupDue(string $marker): bool
    {
        $interval = max(0, (int) Env::get('LOG_CLEAN_INTERVAL_SECONDS', '3600'));
        if ($interval === 0) {
            return true;
        }
        $last = @filemtime($marker);
        if ($last !== false && (time() - $last) < $interval) {
            return false;
        }
        @touch($marker);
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
        return $this->cleanupDue($this->traceDir . DIRECTORY_SEPARATOR . '.last-trace-clean');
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
