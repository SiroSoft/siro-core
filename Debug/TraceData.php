<?php

declare(strict_types=1);

namespace Siro\Core\Debug;

/**
 * Static trace data collector for the request lifecycle.
 *
 * Middleware, Router, and App enrich this during a request,
 * then App writes it all to the trace file at the end.
 *
 * @package Siro\Core\Debug
 */
final class TraceData
{
    /** @var array<int, array{name:string, passed:bool, time_ms:float}> */
    private static array $middleware = [];

    /** @var array<int, array{sql:string, time_ms:float, rows:int}> */
    private static array $queries = [];

    private static string $requestBody = '';
    private static string $responseBody = '';

    /** @var array<string, string> */
    private static array $requestHeaders = [];

    private static string $authHeader = '';
    private static string $contentType = '';

    /** @var array{class:string, message:string}|null */
    private static ?array $exception = null;

    /** @var array<int, array{method: string, url: string, status: int, duration_ms: float, error: string}> */
    private static array $outboundHttp = [];

    /** @var array<int, array{job: string, source_trace_id: string, dispatched_at: string}> */
    private static array $queueJobs = [];

    /** @var array<int, array{to: string, subject: string, sent_at: string}> */
    private static array $mailSent = [];

    public static function reset(): void
    {
        self::$middleware = [];
        self::$queries = [];
        self::$requestBody = '';
        self::$responseBody = '';
        self::$requestHeaders = [];
        self::$authHeader = '';
        self::$contentType = '';
        self::$exception = null;
        self::$outboundHttp = [];
        self::$queueJobs = [];
        self::$mailSent = [];
    }

    public static function addMiddleware(string $name, bool $passed, float $timeMs): void
    {
        self::$middleware[] = ['name' => $name, 'passed' => $passed, 'time_ms' => $timeMs];
    }

    public static function addQuery(string $sql, float $timeMs, int $rows): void
    {
        self::$queries[] = ['sql' => $sql, 'time_ms' => $timeMs, 'rows' => $rows];
    }

    public static function setRequestBody(string $body): void
    {
        self::$requestBody = $body;
    }

    public static function setResponseBody(string $body): void
    {
        self::$responseBody = $body;
    }

    /** @param array<string, string> $headers */
    public static function setRequestHeaders(array $headers): void
    {
        foreach ($headers as $key => $value) {
            $lk = strtolower($key);
            if ($lk === 'authorization') {
                // No credential prefix: even substr($value, 0, 15) is a
                // partial leak (canary gate 2026-12-11).
                self::$authHeader = '[REDACTED]';
            } elseif ($lk === 'content-type') {
                self::$contentType = $value;
            }
        }
        // Same token-based header rules as the trace writer, applied at
        // capture time so no consumer of getAll() sees raw secrets.
        self::$requestHeaders = \Siro\Core\Logger::sanitizeHeaders($headers);
    }

    public static function setException(string $class, string $message): void
    {
        self::$exception = ['class' => $class, 'message' => $message];
    }

    /**
     * @param array<int, array{method: string, url: string, status: int, duration_ms: float, error: string}> $calls
     */
    public static function setOutboundHttp(array $calls): void
    {
        self::$outboundHttp = $calls;
    }

    /**
     * @param array<int, array{job: string, source_trace_id: string, dispatched_at: string}> $jobs
     */
    public static function setQueueJobs(array $jobs): void
    {
        self::$queueJobs = $jobs;
    }

    /**
     * Record one dispatched job. Queue::push() calls this so replay
     * side-effect detection sees queue dispatches — setQueueJobs() alone
     * was dead code and traces never contained queue_jobs (UAT 2026-12-13).
     */
    public static function addQueueJob(string $job): void
    {
        self::$queueJobs[] = [
            'job' => $job,
            'source_trace_id' => \Siro\Core\Response::getRequestTraceId(),
            'dispatched_at' => date('c'),
        ];
    }

    /**
     * Record one sent mail. Recipient local part is masked at capture
     * time; the subject still passes trace redaction on write.
     */
    public static function addMailSent(string $to, string $subject): void
    {
        $at = strrpos($to, '@');
        $masked = $at === false ? '[REDACTED]' : substr($to, 0, 1) . '***' . substr($to, $at);
        self::$mailSent[] = ['to' => $masked, 'subject' => $subject, 'sent_at' => date('c')];
    }

    /** @return array<string, mixed> */
    public static function getAll(): array
    {
        $data = [];
        if (self::$middleware !== []) {
            $data['middleware'] = self::$middleware;
        }
        if (self::$queries !== []) {
            $data['queries'] = self::$queries;
        }
        if (self::$requestBody !== '') {
            $data['request_body'] = self::$requestBody;
        }
        if (self::$responseBody !== '') {
            $data['response_body'] = self::$responseBody;
        }
        if (self::$requestHeaders !== []) {
            $data['request_headers'] = self::$requestHeaders;
        }
        if (self::$authHeader !== '') {
            $data['auth_header'] = self::$authHeader;
        }
        if (self::$contentType !== '') {
            $data['content_type'] = self::$contentType;
        }
        if (self::$exception !== null) {
            $data['exception'] = self::$exception;
        }
        if (self::$outboundHttp !== []) {
            $data['outbound_http'] = self::$outboundHttp;
        }
        if (self::$queueJobs !== []) {
            $data['queue_jobs'] = self::$queueJobs;
        }
        if (self::$mailSent !== []) {
            $data['mail_sent'] = self::$mailSent;
        }
        return $data;
    }
}
