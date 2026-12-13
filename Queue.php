<?php

declare(strict_types=1);

namespace Siro\Core;

use Siro\Core\Queue\RedisQueueDriver;
use Siro\Core\Webhook\WebhookDeliveryJob;
use Throwable;

/**
 * DB-based job queue.
 *
 * Push jobs to the database, then process them with queue:work.
 * Supports automatic retry with exponential backoff, priority,
 * job timeouts, and class-based jobs.
 *
 * Usage:
 *   Queue::push(SendEmail::class, ['to' => '...'])
 *
 * Run worker:
 *   php siro queue:work
 *   php siro queue:work --daemon
 *
 * @package Siro\Core
 */
final class Queue
{
    private static bool $faked = false;
    /** @var array<int, array{job: string, data: mixed}> */
    private static array $fakeJobs = [];
    private static ?RedisQueueDriver $redisDriver = null;

    /**
     * Runtime max-attempts override (queue:work --tries=N). Consulted at
     * work-time by both drivers, so it also covers jobs pushed after the
     * worker started — unlike rewriting pending rows.
     */
    private static ?int $maxAttemptsOverride = null;

    /** @var array<string, true> Whitelist of allowed job classes */
    private static array $allowedJobs = [];

    /**
     * Validate a job name for push(). Throws on empty, blank, or malformed
     * names: such a job can never resolve to a class, so accepting it only
     * creates a poison job that burns attempts, lands in failed_jobs, and
     * gets re-queued forever by retryFailed().
     */
    private static function validateJobName(string $job): void
    {
        if (trim($job) === '') {
            throw new \InvalidArgumentException('Queue job name must not be empty.');
        }
        if (!preg_match('/^\\\\?[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff\\\\]*$/', $job)) {
            throw new \InvalidArgumentException(
                "Queue job name '{$job}' is not a valid job class name. " .
                'Use a fully-qualified class name.'
            );
        }
    }

    /**
     * Same shape check as validateJobName(), but non-throwing: used by
     * retryFailed() to decide whether a failed row may be re-queued at all.
     * A row that fails this check is left in failed_jobs (never deleted,
     * never re-queued) so the poison cycle cannot restart.
     */
    private static function isRetryableJobName(string $job): bool
    {
        if (trim($job) === '') {
            return false;
        }
        return preg_match('/^\\\\?[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff\\\\]*$/', $job) === 1;
    }

    /** Register a job class as allowed for queue processing */
    public static function registerJob(string $jobClass): void
    {
        self::$allowedJobs[$jobClass] = true;
    }

    /** Check if a job class is registered/allowed */
    public static function isJobAllowed(string $jobClass): bool
    {
        return isset(self::$allowedJobs[$jobClass]);
    }

    public static function reset(): void
    {
        self::$faked = false;
        self::$fakeJobs = [];
        self::$maxAttemptsOverride = null;
    }

    /**
     * Override the per-job max_attempts for jobs processed by this worker
     * (queue:work --tries=N). Applies to both the db and redis drivers.
     * Pass null to clear (QueueWorkCommand does this at the start of
     * every run, so an override never leaks into the next run).
     */
    public static function setMaxAttemptsOverride(?int $maxAttempts): void
    {
        self::$maxAttemptsOverride = $maxAttempts !== null ? max(1, $maxAttempts) : null;
    }

    /**
     * Effective max attempts for one job: the runtime override wins,
     * otherwise the stored per-job value, otherwise the default.
     */
    private static function effectiveMaxAttempts(mixed $stored): int
    {
        if (self::$maxAttemptsOverride !== null) {
            return self::$maxAttemptsOverride;
        }
        return is_numeric($stored) ? (int) $stored : self::DEFAULT_MAX_ATTEMPTS;
    }

    /** Register built-in core job classes */
    private static function ensureBuiltinJobsRegistered(): void
    {
        if (!isset(self::$allowedJobs[SendMailJob::class])) {
            self::$allowedJobs[SendMailJob::class] = true;
        }
        // Core webhook deliveries must work out of the box: webhook:test
        // queues this job, and a skeleton app has no app/Jobs class to
        // trigger App's auto-registration for it.
        if (!isset(self::$allowedJobs[WebhookDeliveryJob::class])) {
            self::$allowedJobs[WebhookDeliveryJob::class] = true;
        }
    }

    private static function getRedisDriver(): ?RedisQueueDriver
    {
        if (self::$redisDriver === null) {
            $driver = new RedisQueueDriver();
            if ($driver->isAvailable()) {
                self::$redisDriver = $driver;
            }
        }
        return self::$redisDriver;
    }

    public static function driverName(): string
    {
        if (Env::get('QUEUE_DRIVER', 'db') === 'redis' && self::getRedisDriver() !== null) {
            return 'redis';
        }
        return 'db';
    }

    public static function fake(): void
    {
        self::$faked = true;
        self::$fakeJobs = [];
    }

    /** @return array<int, array{job: string, data: mixed}> */
    public static function getFakedJobs(): array
    {
        return self::$fakeJobs;
    }

    public static function assertPushed(string $job, ?callable $callback = null): void
    {
        $matched = array_filter(
            self::$fakeJobs,
            fn($j) => $j['job'] === $job && ($callback === null || $callback($j['data']))
        );
        \PHPUnit\Framework\Assert::assertGreaterThan(0, count($matched), "Job {$job} was not pushed.");
    }

    public static function assertNotPushed(string $job): void
    {
        $matched = array_filter(self::$fakeJobs, fn($j) => $j['job'] === $job);
        \PHPUnit\Framework\Assert::assertCount(0, $matched, "Job {$job} was pushed unexpectedly.");
    }

    public static function dashboardHtml(): string
    {
        $pending = 0;
        $processing = 0;
        $failed = 0;
        $latest = [];
        $avgAttempts = 0;
        $totalProcessed = 0;
        try {
            $now = time();
            $pending = Database::table('jobs')->where('locked_until', null)->count();
            $processing = Database::table('jobs')->where('locked_until', '>', $now)->count();
            $failed = Database::table('failed_jobs')->count();
            $totalRow = Database::first("SELECT COUNT(*) AS cnt FROM jobs");
            $totalProcessed = is_numeric($totalRow['cnt'] ?? null) ? (int) $totalRow['cnt'] : 0;
            $avgRow = Database::first("SELECT COALESCE(AVG(attempts), 0) AS avg FROM jobs");
            $avgAttempts = round(is_numeric($avgRow['avg'] ?? null) ? (float) $avgRow['avg'] : 0.0, 1);
            $latest = Database::table('jobs')->orderBy('id', 'desc')->limit(10)->get();
        } catch (\Throwable) {
        }
        $successRate = $totalProcessed > 0 ? round((($totalProcessed - $failed) / $totalProcessed) * 100, 1) : 100;

        $rows = '';
        foreach ($latest as $j) {
            $jId = $j['id'] ?? '';
            $jJob = $j['job'] ?? '';
            $jAttempts = $j['attempts'] ?? 0;
            $jMaxAttempts = $j['max_attempts'] ?? 3;
            $jPriority = $j['priority'] ?? 0;
            $jAvailable = $j['available_at'] ?? 0;
            $lockedUntil = $j['locked_until'] ?? null;
            $status = (is_numeric($lockedUntil) && (int) $lockedUntil > time()) ? 'processing' : 'pending';
            $badge = $status === 'processing' ? '<span class="badge badge-blue">PROCESSING</span>' :
                '<span class="badge badge-green">PENDING</span>';
            $jIdEsc = htmlspecialchars(is_scalar($jId) ? (string) $jId : '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $jJobEsc = htmlspecialchars(is_scalar($jJob) ? (string) $jJob : '', ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $jAttemptsEsc = htmlspecialchars(
                is_scalar($jAttempts) ? (string) $jAttempts : '0',
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );
            $jMaxAttemptsEsc = htmlspecialchars(
                is_scalar($jMaxAttempts) ? (string) $jMaxAttempts : '3',
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );
            $jPriorityEsc = htmlspecialchars(
                is_scalar($jPriority) ? (string) $jPriority : '0',
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );
            $jAvailableEsc = htmlspecialchars(
                date('Y-m-d H:i:s', is_numeric($jAvailable) ? (int) $jAvailable : 0),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            );
            $rows .= '<tr><td>' . $jIdEsc . '</td><td>' . $jJobEsc . ' ' . $badge . '</td>'
                . '<td>' . $jAttemptsEsc . '/' . $jMaxAttemptsEsc . '</td>'
                . '<td>' . $jPriorityEsc . '</td>'
                . '<td>' . $jAvailableEsc . '</td></tr>';
        }

        return '<!DOCTYPE html><html><head><title>Queue Dashboard - Siro</title>'
            . '<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta http-equiv="refresh" content="10">'
            . '<style>body{font-family:-apple-system,sans-serif;max-width:960px;margin:0 ' .
                'auto;padding:20px;background:#f5f5f5}'
            . '.stat{display:inline-block;background:#fff;border-radius:8px;padding:20px 30px;margin:10px;'
            . 'box-shadow:0 1px 3px rgba(0,0,0,.1);text-align:center;min-width:160px}'
            . '.stat h3{margin:0;font-size:14px;color:#666}'
            . '.stat .num{font-size:32px;font-weight:700;color:#333}'
            . 'table{width:100%;border-collapse:collapse;background:#fff;border-radius:8px;overflow:hidden;box-' .
                'shadow:0 1px 3px rgba(0,0,0,.1)}'
            . 'th,td{padding:12px 16px;text-align:left;border-bottom:1px solid #eee}'
            . 'th{background:#fafafa;font-weight:600;color:#666;font-size:13px}'
            . 'h1{color:#333}'
            . '.badge{display:inline-block;padding:2px 8px;border-radius:12px;font-size:12px;font-weight:600}'
            . '.badge-green{background:#e6ffe6;color:#0a0}'
            . '.badge-blue{background:#e6f0ff;color:#06c}'
            . '.badge-red{background:#ffe6e6;color:#c00}</style></head><body>'
            . '<h1>Queue Dashboard <span style="font-size:14px;color:#999">auto-refresh 10s</span></h1>'
            . '<div class="stat"><h3>Pending</h3><div class="num">' . htmlspecialchars((string) $pending, ENT_QUOTES |
                ENT_HTML5, 'UTF-8') . '</div></div>'
            . '<div class="stat"><h3>Processing</h3><div class="num">'
            . htmlspecialchars((string) $processing, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</div></div>'
            . '<div class="stat"><h3>Failed</h3><div class="num">' . htmlspecialchars((string) $failed, ENT_QUOTES |
                ENT_HTML5, 'UTF-8') . '</div></div>'
            . '<div class="stat"><h3>Success Rate</h3><div class="num">'
            . htmlspecialchars((string) $successRate, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '%</div></div>'
            . '<div class="stat"><h3>Avg Attempts</h3><div class="num">'
            . htmlspecialchars((string) $avgAttempts, ENT_QUOTES | ENT_HTML5, 'UTF-8') . '</div></div>'
            . '<h2>Recent Jobs</h2>'
            . '<table><thead><tr><th>ID</th><th>Job</th><th>Attempts</th><th>Priority</th><th>Available</th></tr></' .
                'thead><tbody>'
            . $rows . '</tbody></table>'
            . '<p style="color:#999;font-size:12px;margin-top:20px">Siro Queue Dashboard · <a ' .
                'href="/metrics">Metrics</a></p></body></html>';
    }

    private const DEFAULT_MAX_ATTEMPTS = 3;
    private const DEFAULT_TIMEOUT = 120;
    private const DEFAULT_PRIORITY = 0;

    /**
     * Minimum job timeout in seconds. Values below this are raised to 30.
     * The floor keeps the worker's claim lock (which lasts for the timeout)
     * long enough that a job cannot be immediately re-picked by another
     * worker while the first is still running it.
     */
    private const MIN_TIMEOUT = 30;

    /**
     * Push a job onto the queue.
     *
     * @param string $job Fully-qualified class name with handle() method.
     *   Must not be empty and must look like a PHP class name; an empty,
     *   blank, or malformed job name is rejected with InvalidArgumentException
     *   instead of creating a poison job that can never succeed.
     * @param mixed $data Data passed to the job's handle() method. Must be
     *   JSON-encodable; non-encodable data (e.g. invalid UTF-8, INF) is
     *   rejected with InvalidArgumentException instead of being silently dropped.
     * @param int $delay Seconds to delay before making available
     * @param int $priority Higher priority jobs run first (default 0)
     * @param int $maxAttempts Maximum retry attempts (default 3)
     * @param int $timeout Max execution time in seconds (default 120).
     *   Minimum 30 seconds: smaller values are raised to 30 (see MIN_TIMEOUT).
     *   The timeout is enforced (see executeWithTimeout()): with the pcntl
     *   extension available the running job is interrupted by SIGALRM when
     *   it expires; without pcntl the deadline is checked after the job
     *   and an overrun is logged as a warning instead.
     */
    public static function push(
        string $job,
        mixed $data = [],
        int $delay = 0,
        int $priority = self::DEFAULT_PRIORITY,
        int $maxAttempts = self::DEFAULT_MAX_ATTEMPTS,
        int $timeout = self::DEFAULT_TIMEOUT,
    ): void {
        self::ensureBuiltinJobsRegistered();
        self::validateJobName($job);

        // Attach source trace ID if available
        $traceId = \Siro\Core\Response::getRequestTraceId();
        if ($traceId !== '' && is_array($data)) {
            $data['_source_trace_id'] = $traceId;
        }

        if (json_encode($data, JSON_UNESCAPED_UNICODE) === false) {
            throw new \InvalidArgumentException(
                'Queue job data must be JSON-encodable.'
            );
        }

        if (self::$faked) {
            self::$fakeJobs[] = ['job' => $job, 'data' => $data];
            return;
        }

        if (Env::get('QUEUE_DRIVER', 'db') === 'redis') {
            $redis = self::getRedisDriver();
            if ($redis !== null) {
                $payload = json_encode([
                    'job' => $job,
                    'data' => $data,
                    'attempts' => 0,
                    'max_attempts' => max(1, $maxAttempts),
                    'timeout' => max(self::MIN_TIMEOUT, $timeout),
                    'created_at' => date('Y-m-d H:i:s'),
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (!is_string($payload)) {
                    return;
                }

                if ($delay > 0) {
                    $redis->release('default', $payload, $delay);
                } else {
                    $redis->push('default', $payload);
                }
                \Siro\Core\Debug\TraceData::addQueueJob($job);
                return;
            }
        }

        $payload = [
            'job' => $job,
            'data' => json_encode($data, JSON_UNESCAPED_UNICODE),
            'attempts' => 0,
            'max_attempts' => max(1, $maxAttempts),
            'priority' => $priority,
            'timeout' => max(self::MIN_TIMEOUT, $timeout),
            'available_at' => time() + max(0, $delay),
            'created_at' => date('Y-m-d H:i:s'),
        ];

        Database::table('jobs')->insert($payload);
        \Siro\Core\Debug\TraceData::addQueueJob($job);
    }

    /**
     * Process the next available job.
     * Returns true if a job was processed, false if queue is empty.
     */
    public static function work(): bool
    {
        self::ensureBuiltinJobsRegistered();

        if (Env::get('QUEUE_DRIVER', 'db') === 'redis') {
            return self::workRedis();
        }

        $pdo = Database::connection();
        $pdo->beginTransaction();

        try {
            $now = time();
            $row = Database::first(
                "SELECT * FROM jobs WHERE available_at <= :now AND (locked_until IS NULL OR locked_until < :now2) " .
                    "ORDER BY priority DESC, id ASC LIMIT 1",
                ['now' => $now, 'now2' => $now]
            );

            if ($row === null) {
                $pdo->commit();
                return false;
            }

            $lockDuration = min(is_numeric($row['timeout'] ?? null) ? (int) $row['timeout'] : 60, 3600);
            $affected = Database::execute(
                "UPDATE jobs SET locked_until = :lock WHERE id = :id AND (locked_until IS NULL OR locked_until < " .
                    ":now3)",
                ['lock' => $now + $lockDuration, 'id' => $row['id'], 'now3' => $now]
            );

            if ($affected === 0) {
                $pdo->commit();
                return false;
            }

            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            return false;
        }

        $success = false;
        $error = null;

        try {
            $rowData = is_string($row['data'] ?? null) ? $row['data'] : '[]';
            $decodedData = json_decode($rowData, true);
            if (is_array($decodedData) && $decodedData !== [] && array_is_list($decodedData)) {
                // A job payload must be an object: a non-empty JSON array
                // (e.g. [1,2,3]) is malformed. Dead-letter it immediately
                // (failed_jobs row, job row deleted) instead of running
                // the job with list data and retrying until max attempts
                // (audit G2, same hole as the Redis work() path). Empty
                // '[]' is the normal encoding of empty job data and
                // still runs.
                $arrayError = 'Malformed queue payload: JSON array — a job payload must be an object';
                Logger::error($arrayError);
                Database::execute(
                    "INSERT INTO failed_jobs (job, data, error, failed_at) VALUES (:job, :data, :error, :failed_at)",
                    [
                        'job' => $row['job'],
                        'data' => $rowData,
                        'error' => $arrayError,
                        'failed_at' => date('Y-m-d H:i:s'),
                    ]
                );
                Database::execute("DELETE FROM jobs WHERE id = :id", ['id' => $row['id']]);
                return true;
            }
            /** @var array<string, mixed> $jobData */
            $jobData = is_array($decodedData) ? $decodedData : [];
            $timeoutVal = isset($row['timeout']) && is_numeric($row['timeout']) ? (int) $row['timeout'] :
                self::DEFAULT_TIMEOUT;
            $timeout = $timeoutVal;
            $maxExecTime = time() + $timeout;

            $rowJob = $row['job'] ?? '';
            if (is_string($rowJob) && $rowJob !== '') {
                if (!self::isJobAllowed($rowJob)) {
                    throw new \RuntimeException("Job class '{$rowJob}' is not registered in the allowed jobs " .
                        "whitelist. Use Queue::registerJob() to allow it.");
                }
                if (!class_exists($rowJob)) {
                    throw new \RuntimeException("Job class '{$rowJob}' does not exist.");
                }

                if (!is_subclass_of($rowJob, QueueInterface::class)) {
                    throw new \RuntimeException("Job class '{$rowJob}' must implement QueueInterface.");
                }

                $instance = new $rowJob();

                self::executeWithTimeout(function () use ($instance, $jobData): void {
                    $instance->handle($jobData);
                }, $maxExecTime);
                $success = true;
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
            Logger::error($e);
        }

        if ($success) {
            Database::execute("DELETE FROM jobs WHERE id = :id", ['id' => $row['id']]);
        } else {
            $attemptsVal = $row['attempts'] ?? 0;
            $attempts = (is_numeric($attemptsVal) ? (int) $attemptsVal : 0) + 1;
            $maxAttempts = self::effectiveMaxAttempts($row['max_attempts'] ?? null);

            if ($attempts >= $maxAttempts) {
                Database::execute(
                    "INSERT INTO failed_jobs (job, data, error, failed_at) VALUES (:job, :data, :error, :failed_at)",
                    [
                        'job' => $row['job'],
                        'data' => $row['data'],
                        'error' => $error ?? 'Unknown error',
                        'failed_at' => date('Y-m-d H:i:s'),
                    ]
                );
                Database::execute("DELETE FROM jobs WHERE id = :id", ['id' => $row['id']]);
            } else {
                $backoff = self::calculateBackoff($attempts);
                Database::execute(
                    "UPDATE jobs SET attempts = :attempts, locked_until = NULL, available_at = :available_at WHERE " .
                        "id = :id",
                    [
                        'attempts' => $attempts,
                        'available_at' => time() + $backoff,
                        'id' => $row['id'],
                    ]
                );
            }
        }

        return true;
    }

    private static function workRedis(): bool
    {
        $redis = self::getRedisDriver();
        if ($redis === null) {
            return false;
        }

        $redis->migrateDelayed('default');
        $raw = $redis->pop('default');
        if ($raw === null) {
            return false;
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || array_is_list($decoded)) {
            // Malformed payload: never silently drop it. A job payload
            // must be a JSON object; a JSON array (e.g. [1,2,3]) is valid
            // JSON but not a job, so it is dead-lettered immediately
            // instead of being retried until max attempts (audit G2).
            // Log loudly, record it in failed_jobs for inspection, and
            // keep the raw bytes on a dead-letter list so nothing is
            // lost. A payload was consumed, so this is not an empty
            // queue — report true.
            $reason = !is_array($decoded)
                ? 'Malformed queue payload: invalid JSON'
                : 'Malformed queue payload: JSON array — a job payload must be an object';
            self::deadLetterPayload($redis, $raw, $reason);
            return true;
        }

        /** @var array<string, mixed> $decoded */
        $job = isset($decoded['job']) && is_string($decoded['job']) ? $decoded['job'] : '';
        $jobData = isset($decoded['data']) && is_array($decoded['data']) ? $decoded['data'] : [];
        $attempts = isset($decoded['attempts']) && is_numeric($decoded['attempts']) ? (int) $decoded['attempts'] : 0;
        $maxAttempts = self::effectiveMaxAttempts($decoded['max_attempts'] ?? null);
        $timeout = isset($decoded['timeout']) && is_numeric($decoded['timeout']) ? (int) $decoded['timeout'] :
            self::DEFAULT_TIMEOUT;
        $maxExecTime = time() + $timeout;

        $success = false;
        $error = null;

        try {
            if ($job !== '') {
                if (!self::isJobAllowed($job)) {
                    throw new \RuntimeException("Job class '{$job}' is not registered in the allowed jobs whitelist. " .
                        "Use Queue::registerJob() to allow it.");
                }
                if (!class_exists($job)) {
                    throw new \RuntimeException("Job class '{$job}' does not exist.");
                }

                if (!is_subclass_of($job, QueueInterface::class)) {
                    throw new \RuntimeException("Job class '{$job}' must implement QueueInterface.");
                }

                $instance = new $job();

                /** @var array<string, mixed> $jobData */
                self::executeWithTimeout(function () use ($instance, $jobData): void {
                    $instance->handle($jobData);
                }, $maxExecTime);
                $success = true;
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
            Logger::error($e);
        }

        if ($success) {
            return true;
        }

        $attempts++;
        $decoded['attempts'] = $attempts;

        if ($attempts >= $maxAttempts) {
            $error = $error ?? 'Max attempts reached';
            Database::execute(
                "INSERT INTO failed_jobs (job, data, error, failed_at) VALUES (:job, :data, :error, :failed_at)",
                [
                    'job' => $job,
                    'data' => $raw,
                    'error' => $error,
                    'failed_at' => date('Y-m-d H:i:s'),
                ]
            );
        } else {
            $backoff = self::calculateBackoff($attempts);
            $encoded = json_encode($decoded, JSON_UNESCAPED_UNICODE);
            if (is_string($encoded)) {
                $redis->release('default', $encoded, $backoff);
            }
        }

        return true;
    }

    /**
     * Dead-letter a Redis payload that can never be processed: log loudly,
     * record it in failed_jobs for inspection (when a database is
     * available), and keep the raw bytes on the dead-letter list so
     * nothing is lost.
     */
    private static function deadLetterPayload(RedisQueueDriver $redis, string $raw, string $error): void
    {
        Logger::error($error . ' — moved to dead-letter queue siro:queue:default:dead');
        try {
            Database::execute(
                "INSERT INTO failed_jobs (job, data, error, failed_at) VALUES (:job, :data, :error, :failed_at)",
                [
                    'job' => '',
                    'data' => $raw,
                    'error' => $error,
                    'failed_at' => date('Y-m-d H:i:s'),
                ]
            );
        } catch (Throwable) {
            // Redis-only workers may have no database/failed_jobs table;
            // the dead-letter key below remains the durable record.
        }
        $redis->deadLetter('default', $raw);
    }

    /**
     * Calculate exponential backoff seconds based on attempt number.
     * Attempt 1: 5s, 2: 10s, 3: 20s, etc. Max 300s (5 min).
     */
    private static function calculateBackoff(int $attempt): int
    {
        return (int) min(5 * (2 ** ($attempt - 1)), 300);
    }

    /**
     * Execute a callable with a timeout.
     *
     * When the pcntl extension is available, the timeout is a hard
     * interrupt: SIGALRM is armed for the remaining time and its handler
     * throws a RuntimeException, so an over-running job is stopped
     * mid-execution instead of running to completion. Previously the
     * deadline was checked once before the call and set_time_limit()
     * was skipped because CLI max_execution_time is 0, so the timeout
     * was never enforced at all (audit M16). The previous SIGALRM
     * handler and the async-signals setting are restored afterwards,
     * and the alarm is always cancelled, so no alarm leaks into the
     * caller.
     *
     * When pcntl is unavailable (e.g. Windows, or the pcntl functions
     * are disabled), the job runs to completion and the deadline is
     * checked afterwards: an overrun is logged as a warning, but the
     * job's result stands — failing it after the fact would only cause
     * a retry of already-completed work.
     *
     * Nested calls reset the alarm: the inner call wins, and the outer
     * call's alarm is not re-armed when the inner call returns.
     *
     * Throws RuntimeException if execution exceeds maxExecTime.
     */
    private static function executeWithTimeout(callable $fn, int $maxExecTime): void
    {
        if (time() >= $maxExecTime) {
            throw new \RuntimeException('Job timed out before execution started');
        }

        $remaining = $maxExecTime - time();
        if ($remaining > 0 && (int) ini_get('max_execution_time') !== 0) {
            @set_time_limit($remaining);
        }

        if (!self::isPcntlTimeoutAvailable()) {
            $fn();
            if (time() >= $maxExecTime) {
                Logger::warning(
                    'Queue job timed out after ' . $remaining . 's and was not interrupted ' .
                    '(pcntl unavailable): job ran to completion.'
                );
            }
            return;
        }

        $previousHandler = pcntl_signal_get_handler(SIGALRM);
        $previousAsync = pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function () use ($remaining): void {
            throw new \RuntimeException('Queue job timed out after ' . $remaining . 's');
        });
        pcntl_alarm($remaining);
        try {
            $fn();
        } finally {
            pcntl_alarm(0);
            // get_handler() returns an int constant (SIG_DFL/SIG_IGN) or
            // a callable (a closure, an array callable, or a string
            // function name) — both are valid handlers for pcntl_signal().
            /** @var callable|int $restoreHandler */
            $restoreHandler = $previousHandler;
            pcntl_signal(SIGALRM, $restoreHandler);
            pcntl_async_signals($previousAsync);
        }
    }

    /**
     * Whether the pcntl-based timeout interrupt is available. Checked via
     * function_exists() (not extension_loaded()) so a php.ini
     * disable_functions list is honoured too.
     */
    private static function isPcntlTimeoutAvailable(): bool
    {
        return function_exists('pcntl_alarm')
            && function_exists('pcntl_signal')
            && function_exists('pcntl_async_signals')
            && function_exists('pcntl_signal_get_handler');
    }

    /**
     * Process queue jobs using multiple worker processes.
     * Forks N children using pcntl_fork(), each calling work() in a loop
     * until signalled (SIGTERM/SIGINT).
     *
     * Single-process fallback: when pcntl is unavailable (Windows) or
     * $workers <= 1, it DRAINS the queue once — processes each pending
     * job and returns the processed count. It does NOT loop forever.
     * That drain semantic is intentional (pinned by QueueMutationTest /
     * QueueExtraMutationTest); callers that need a daemon loop must
     * implement it, as QueueWorkCommand does.
     */
    public static function workAll(int $workers = 4): int
    {
        if (!extension_loaded('pcntl') || !function_exists('pcntl_fork') || $workers <= 1) {
            $processed = 0;
            while (self::work()) {
                $processed++;
            }
            return $processed;
        }

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
        }

        // Purge DB connection before forking — each child needs its own PDO
        \Siro\Core\Database::purgeAll();

        /** @var array<int, int> $children */
        $children = [];

        if (function_exists('pcntl_signal')) {
            $killChildren = function () use (&$children): void {
                foreach ($children as $pid) {
                    if (function_exists('posix_kill')) {
                        @posix_kill($pid, SIGTERM);
                    }
                }
                exit(0);
            };
            pcntl_signal(SIGTERM, $killChildren);
            pcntl_signal(SIGINT, $killChildren);
        }

        for ($i = 0; $i < $workers; $i++) {
            $pid = pcntl_fork();
            if ($pid === -1) {
                continue;
            }
            if ($pid === 0) {
                if (function_exists('pcntl_async_signals')) {
                    pcntl_async_signals(true);
                }
                pcntl_signal(SIGTERM, function (): void {
                    exit(0);
                });
                pcntl_signal(SIGINT, function (): void {
                    exit(0);
                });
                // Reconnect DB — child has its own connection after fork
                try {
                    \Siro\Core\Database::connection()->query('SELECT 1');
                } catch (\Throwable) {
                }
                $deadline = time() + 86400 * 365;
                while (time() < $deadline) {
                    try {
                        self::work();
                    } catch (\Throwable) {
                    }
                    usleep(100000);
                }
                exit(0);
            }
            $children[] = $pid;
        }

        // ─── Parent: supervise with non-blocking waits so signals are
        // dispatched. A blocking pcntl_waitpid() swallows SIGTERM here
        // (same root cause as TQ-M13 in QueueWorkCommand): the parent
        // never returns to the VM to run the handler, so it hangs until
        // a child exits — children run ~1 year, i.e. forever. The
        // SIGTERM/SIGINT handler registered above kills the children and
        // exits; this loop only reaps children that exit on their own.
        $status = 0;
        while ($children !== []) {
            $exited = pcntl_waitpid(-1, $status, WNOHANG);
            if ($exited > 0) {
                $children = array_values(array_filter($children, fn (int $p): bool => $p !== $exited));
                continue;
            }
            if ($exited === -1) {
                break;
            }
            usleep(100000);
            if (function_exists('pcntl_signal_dispatch')) {
                pcntl_signal_dispatch();
            }
        }

        // A child still alive here errored out of the wait above — stop
        // it and reap it so no orphan worker keeps eating jobs after
        // the parent is gone.
        foreach ($children as $pid) {
            if (function_exists('posix_kill')) {
                @posix_kill($pid, SIGTERM);
            }
        }
        foreach ($children as $pid) {
            pcntl_waitpid($pid, $status);
        }

        return 0;
    }

    /**
     * Get the count of pending jobs in the queue.
     */
    public static function pendingCount(): int
    {
        try {
            $row = Database::first("SELECT COUNT(*) AS count FROM jobs WHERE available_at <= :now", ['now' => time()]);
            $countVal = $row['count'] ?? 0;
            return is_numeric($countVal) ? (int) $countVal : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Get the count of failed jobs.
     */
    public static function failedCount(): int
    {
        try {
            $row = Database::first("SELECT COUNT(*) AS count FROM failed_jobs");
            $countVal = $row['count'] ?? 0;
            return is_numeric($countVal) ? (int) $countVal : 0;
        } catch (\Throwable) {
            return 0;
        }
    }

    /**
     * Retry a specific failed job by re-pushing it to the queue.
     */
    private static function decodeJobData(mixed $data): mixed
    {
        if ($data === null || $data === '') {
            return [];
        }

        $strData = is_string($data) ? $data : (is_scalar($data) ? (string) $data : '');
        $decoded = json_decode($strData, true);
        return is_array($decoded) ? $decoded : [];
    }

    public static function retryFailed(int|string $id): bool
    {
        try {
            if ($id === 'all') {
                $rows = Database::select("SELECT * FROM failed_jobs");
                $count = 0;
                foreach ($rows as $row) {
                    $jobName = is_string($row['job'] ?? null) ? $row['job'] : '';
                    if (!self::isRetryableJobName($jobName)) {
                        // Leave the row in failed_jobs: re-queueing an
                        // empty/invalid job would restart the poison cycle.
                        continue;
                    }
                    self::push(
                        $jobName,
                        self::decodeJobData($row['data'] ?? null),
                        0,
                        self::DEFAULT_PRIORITY,
                        self::DEFAULT_MAX_ATTEMPTS,
                        isset($row['timeout']) && is_numeric($row['timeout']) ? (int) $row['timeout'] :
                            self::DEFAULT_TIMEOUT
                    );
                    Database::execute("DELETE FROM failed_jobs WHERE id = :id", ['id' => $row['id']]);
                    $count++;
                }
                return $count > 0;
            }

            $row = Database::first("SELECT * FROM failed_jobs WHERE id = :id", ['id' => $id]);
            if ($row === null) {
                return false;
            }

            $jobName = is_string($row['job'] ?? null) ? $row['job'] : '';
            if (!self::isRetryableJobName($jobName)) {
                // Keep the row: re-queueing an empty/invalid job would
                // restart the poison cycle (push -> work -> failed -> retry).
                return false;
            }
            self::push(
                $jobName,
                self::decodeJobData($row['data'] ?? null),
                0,
                self::DEFAULT_PRIORITY,
                self::DEFAULT_MAX_ATTEMPTS,
                isset($row['timeout']) && is_numeric($row['timeout']) ? (int) $row['timeout'] : self::DEFAULT_TIMEOUT
            );
            Database::execute("DELETE FROM failed_jobs WHERE id = :id", ['id' => $row['id']]);
            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Flush all failed jobs.
     */
    public static function flushFailed(): int
    {
        $count = Database::execute("DELETE FROM failed_jobs");
        return $count;
    }

    /**
     * Get failed jobs list.
     * @return array<int, array<string, mixed>>
     */
    public static function getFailedJobs(int $limit = 50): array
    {
        return Database::select(
            "SELECT * FROM failed_jobs ORDER BY id DESC LIMIT :lim",
            ['lim' => max(1, (int) $limit)]
        );
    }
}
