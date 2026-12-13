<?php

declare(strict_types=1);

namespace Siro\Core\Commands;

/**
 * Shared trace display for `why` (DebugLastCommand) and `api:why`
 * (ApiWhyCommand). Both commands previously duplicated ~300 lines and
 * had drifted: api:why fixed middleware own-time, why did not; neither
 * showed request/response bodies, outbound HTTP, queue or mail side
 * effects, and N+1 detection read Model's in-process relation counter
 * — always empty in the CLI process, so a real N+1 trace showed
 * nothing (UAT 2026-12-13, api:why 11/24 facts).
 *
 * Trace data arrives already redacted (CommandSupport::sanitizeTrace);
 * bodies are printed as stored, truncated for terminal sanity.
 */
trait WhyTraceDisplay
{
    private const WHY_SLOW_SQL_MS = 100;
    private const WHY_RESET = "\033[0m";
    private const WHY_RED = "\033[31m";
    private const WHY_GREEN = "\033[32m";
    private const WHY_YELLOW = "\033[33m";
    private const WHY_CYAN = "\033[36m";
    private const WHY_BOLD = "\033[1m";
    private const WHY_GRAY = "\033[90m";
    private const WHY_NPLUS1_THRESHOLD = 3;

    /** @param array<string, mixed> $data */
    private function displayWhyTrace(string $method, string $path, array $data, string $traceId): void
    {
        $statusVal = $data['status'] ?? 0;
        $status = is_numeric($statusVal) ? (int) $statusVal : 0;
        $timeMs = is_numeric($data['time_ms'] ?? null) ? (float) $data['time_ms'] : 0.0;
        $exceptionRaw = $data['exception'] ?? $data['error'] ?? null;

        $this->write('');
        $this->write('  ' . self::WHY_BOLD . 'Request' . self::WHY_RESET);
        $this->write('  ' . self::WHY_GRAY . str_repeat('─', 56) . self::WHY_RESET);
        $this->write('  Route:    ' . self::WHY_CYAN . $method . ' ' . $path . self::WHY_RESET);
        $statusIcon = $status >= 500 ? '✗' : ($status >= 400 ? '!' : ($status >= 200 && $status < 300 ? '✓' : '?'));
        $statusColor = $status >= 500 ? self::WHY_RED : ($status >= 400 ? self::WHY_YELLOW : self::WHY_GREEN);
        $durationColor = $timeMs > 500 ? self::WHY_RED : ($timeMs > 100 ? self::WHY_YELLOW : self::WHY_GREEN);
        $this->write('  Status:   ' . $statusColor . $statusIcon . ' ' . $status . self::WHY_RESET);
        $this->write('  Duration: ' . $durationColor . sprintf('%.0fms', $timeMs) . self::WHY_RESET);
        if ($traceId !== '') {
            $this->write('  Trace ID: ' . self::WHY_CYAN . $traceId . self::WHY_RESET);
        }
        $this->write('  ' . self::WHY_GRAY . str_repeat('─', 56) . self::WHY_RESET);

        $this->displayWhyBody('Request Body', $data['request_body'] ?? null);
        $this->displayWhyMiddleware($data);
        $queries = $this->displayWhyQueries($data);
        $this->displayWhyNPlusOne($queries);
        $this->displayWhySideEffects($data);

        $exceptionMsg = '';
        $exceptionClass = '';
        if (is_string($exceptionRaw) && $exceptionRaw !== '') {
            $exceptionMsg = $exceptionRaw;
        } elseif (is_array($exceptionRaw)) {
            $exceptionClass = is_string($exceptionRaw['class'] ?? null) ? $exceptionRaw['class'] : '';
            $exceptionMsg = is_string($exceptionRaw['message'] ?? null) ? $exceptionRaw['message'] : '';
        }
        if ($exceptionMsg !== '') {
            $displayEx = $exceptionClass !== '' ? $exceptionClass . ': ' . $exceptionMsg : $exceptionMsg;
            $this->write('  ' . self::WHY_BOLD . self::WHY_RED . 'Exception' . self::WHY_RESET);
            $this->write('    └ ' . $displayEx);
            $this->write('');
        }

        // Cause/fix must not depend on an exception being present:
        // 401/403/422/429 are produced by middleware/validation and
        // often carry no exception in the trace.
        if ($exceptionMsg !== '' || $status >= 400) {
            $cause = $this->guessCause($exceptionClass, $exceptionMsg, $status);
            if ($cause !== []) {
                $this->write('  ' . self::WHY_BOLD . 'Possible Cause' . self::WHY_RESET);
                foreach ($cause as $c) {
                    $this->write('    ' . self::WHY_YELLOW . '•' . self::WHY_RESET . ' ' . $c);
                }
                $this->write('');
            }
            $fix = $this->guessFix($exceptionClass, $exceptionMsg, $status, $traceId);
            if ($fix !== []) {
                $this->write('  ' . self::WHY_BOLD . 'Suggested Fix' . self::WHY_RESET);
                foreach ($fix as $f) {
                    $this->write('    ' . self::WHY_GREEN . '▸' . self::WHY_RESET . ' ' . $f);
                }
                $this->write('');
            }
        }

        $this->displayWhyBody('Response Body', $data['response_body'] ?? null);

        $source = $data['response_source'] ?? '';
        if (!is_string($source) || $source === '') {
            $source = $this->findResponseSource($data);
        }
        if ($source !== '') {
            $this->write('  ' . self::WHY_BOLD . 'Response Source' . self::WHY_RESET);
            $this->write('    └ ' . self::WHY_CYAN . $source . self::WHY_RESET);
            $this->write('');
        }

        $isWriteMethod = in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true);
        $forceFlag = $isWriteMethod ? ' --force' : '';
        $this->write('  ' . self::WHY_BOLD . 'Replay' . self::WHY_RESET);
        $this->write('    ' . self::WHY_CYAN . '[r]' . self::WHY_RESET . '  php siro replay ' . $traceId . $forceFlag);
        $this->write('    ' . self::WHY_CYAN . '[e]' . self::WHY_RESET . '  php siro replay ' . $traceId . ' --edit');
        $this->write('    ' . self::WHY_CYAN . '[d]' . self::WHY_RESET . '  php siro replay ' . $traceId . ' --diff');
        $this->write('    ' . self::WHY_CYAN . '[t]' . self::WHY_RESET . '  php siro replay ' . $traceId . ' --test');
        $this->write('');
        $this->write('  ' . self::WHY_GRAY . str_repeat('─', 56) . self::WHY_RESET);
    }

    private function displayWhyBody(string $title, mixed $body): void
    {
        if (!is_string($body) || $body === '' || $body === '{}' || $body === '[]') {
            return;
        }
        $decoded = json_decode($body, true);
        $pretty = is_array($decoded)
            ? (string) json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            : $body;
        if (strlen($pretty) > 1200) {
            $pretty = substr($pretty, 0, 1200) . "\n    … (truncated, full body in trace file)";
        }
        $this->write('  ' . self::WHY_BOLD . $title . self::WHY_RESET . self::WHY_GRAY . ' (redacted)' . self::WHY_RESET);
        foreach (explode("\n", $pretty) as $line) {
            $this->write('    ' . $line);
        }
        $this->write('');
    }

    /** @param array<string, mixed> $data */
    private function displayWhyMiddleware(array $data): void
    {
        $middleware = $data['middleware'] ?? null;
        if (!is_array($middleware) || $middleware === []) {
            return;
        }
        $this->write('  ' . self::WHY_BOLD . 'Middleware Pipeline' . self::WHY_RESET);
        $mwCount = count($middleware);
        // Trace times are inclusive and recorded inner-first: own cost
        // is the increment over the previous entry.
        $prevTime = 0.0;
        foreach ($middleware as $idx => $mw) {
            if (!is_array($mw)) {
                continue;
            }
            $mwName = is_string($mw['name'] ?? null) ? $mw['name'] : '?';
            $mwPassed = (bool) ($mw['passed'] ?? true);
            $mwTime = is_numeric($mw['time_ms'] ?? null) ? (float) $mw['time_ms'] : 0.0;
            $ownTime = max(0.0, $mwTime - $prevTime);
            $prevTime = $mwTime;
            $connector = ($idx < $mwCount - 1) ? '├' : '└';
            $icon = $mwPassed ? self::WHY_GREEN . '✓' : self::WHY_RED . '✗';
            $slowMark = $ownTime > self::WHY_SLOW_SQL_MS ? ' ' . self::WHY_YELLOW . '⚠ slow' . self::WHY_RESET : '';
            $lineColor = !$mwPassed ? self::WHY_RED : self::WHY_GRAY;
            $this->write('    ' . $lineColor . $connector . ' ' . $icon . self::WHY_RESET . ' ' . $mwName . ' '
                . self::WHY_GRAY . sprintf('%.1fms', $ownTime) . self::WHY_RESET . $slowMark);
        }
        $this->write('');
    }

    /**
     * @param array<string, mixed> $data
     * @return array<int, array<string, mixed>> normalized query rows
     */
    private function displayWhyQueries(array $data): array
    {
        $queries = $data['queries'] ?? [];
        if (!is_array($queries) || $queries === []) {
            return [];
        }
        $rows = [];
        foreach ($queries as $q) {
            if (is_array($q)) {
                /** @var array<string, mixed> $q */
                $rows[] = $q;
            }
        }
        $totalSqlTime = 0.0;
        foreach ($rows as $q) {
            $totalSqlTime += is_numeric($q['time_ms'] ?? null) ? (float) $q['time_ms'] : 0.0;
        }
        $this->write('  ' . self::WHY_BOLD . 'SQL Queries' . self::WHY_RESET
            . self::WHY_GRAY . ' (' . count($rows) . ' queries, ' . sprintf('%.0fms', $totalSqlTime) . ' total)'
            . self::WHY_RESET);
        foreach ($rows as $idx => $q) {
            $qTime = is_numeric($q['time_ms'] ?? null) ? (float) $q['time_ms'] : 0.0;
            $qSql = is_string($q['sql'] ?? null) ? $q['sql'] : '?';
            $qAction = strtoupper(explode(' ', trim($qSql))[0]);
            $qBody = trim(substr($qSql, strlen($qAction)));
            $qDisplay = strlen($qBody) > 80 ? substr($qBody, 0, 77) . '...' : $qBody;
            $qColor = $qTime > self::WHY_SLOW_SQL_MS ? self::WHY_YELLOW : self::WHY_GRAY;
            $qIcon = $qTime > self::WHY_SLOW_SQL_MS ? '⚠' : '▸';
            $slowLabel = $qTime > self::WHY_SLOW_SQL_MS ? ' ' . self::WHY_YELLOW . '⚠ slow' . self::WHY_RESET : '';
            $connector = ($idx < count($rows) - 1) ? '├' : '└';
            $this->write('    ' . $qColor . $connector . ' ' . $qIcon . ' ' . $qAction . self::WHY_RESET . ' '
                . $qDisplay . ' ' . self::WHY_GRAY . sprintf('%.0fms', $qTime) . self::WHY_RESET . $slowLabel);
            $bindings = $q['bindings'] ?? null;
            if (is_array($bindings) && $bindings !== []) {
                $this->write('    ' . self::WHY_GRAY . '    bindings: '
                    . (string) json_encode($bindings, JSON_UNESCAPED_UNICODE) . self::WHY_RESET);
            }
        }
        $this->write('    ' . self::WHY_GRAY . '  Total SQL: ' . sprintf('%.0fms', $totalSqlTime) . self::WHY_RESET);
        $this->write('');
        return $rows;
    }

    /** @param array<int, array<string, mixed>> $queries */
    private function displayWhyNPlusOne(array $queries): void
    {
        // Primary signal: repeated SELECT shape inside the trace itself.
        $groups = [];
        foreach ($queries as $q) {
            $sql = is_string($q['sql'] ?? null) ? $q['sql'] : '';
            if (preg_match('/^\s*SELECT\b/i', $sql) !== 1) {
                continue;
            }
            $shape = preg_replace('/\b(?:\d+(?:\.\d+)?|\'[^\']*\'|"[^"]*")\b/', '?', $sql);
            $shape = is_string($shape) ? (string) preg_replace('/\s+/', ' ', trim($shape)) : $sql;
            $groups[$shape] = ($groups[$shape] ?? 0) + 1;
        }
        foreach ($groups as $shape => $count) {
            if ($count >= self::WHY_NPLUS1_THRESHOLD) {
                $this->write('  ' . self::WHY_YELLOW . '⚠ N+1' . self::WHY_RESET . ' ' . $count
                    . 'x same query shape: ' . $shape);
                $this->write('    Fix: eager-load the relation (with(...)) or batch the lookup (WHERE IN).');
            }
        }
        // Secondary signal (in-process only; empty in a fresh CLI run):
        // relation access counts when why runs inside the app process.
        if (class_exists(\Siro\Core\Model::class)) {
            foreach (\Siro\Core\Model::getRelationAccessCount() as $key => $count) {
                if ($count >= 2) {
                    $parts = explode('::', $key);
                    $relName = $parts[1] ?? $key;
                    $this->write('  ' . self::WHY_YELLOW . '⚠ N+1' . self::WHY_RESET . ' ' . $key
                        . ' accessed ' . $count . 'x');
                    $this->write('    Fix: ' . self::WHY_CYAN . "with('" . $relName . "')" . self::WHY_RESET);
                }
            }
        }
    }

    /** @param array<string, mixed> $data */
    private function displayWhySideEffects(array $data): void
    {
        $outbound = $data['outbound_http'] ?? null;
        if (is_array($outbound) && $outbound !== []) {
            $this->write('  ' . self::WHY_BOLD . 'Outbound HTTP' . self::WHY_RESET
                . self::WHY_GRAY . ' (' . count($outbound) . ')' . self::WHY_RESET);
            foreach ($outbound as $call) {
                if (!is_array($call)) {
                    continue;
                }
                $m = is_string($call['method'] ?? null) ? $call['method'] : '?';
                $url = is_string($call['url'] ?? null) ? $call['url'] : '?';
                $st = is_numeric($call['status'] ?? null) ? (int) $call['status'] : 0;
                $dur = is_numeric($call['duration_ms'] ?? null) ? (float) $call['duration_ms'] : 0.0;
                $err = is_string($call['error'] ?? null) && $call['error'] !== '' ? ' error: ' . $call['error'] : '';
                $this->write('    ▸ ' . $m . ' ' . $url . ' → ' . $st . ' '
                    . self::WHY_GRAY . sprintf('%.0fms', $dur) . self::WHY_RESET . $err);
            }
            $this->write('');
        }
        $jobs = $data['queue_jobs'] ?? null;
        if (is_array($jobs) && $jobs !== []) {
            $this->write('  ' . self::WHY_BOLD . 'Queue Jobs' . self::WHY_RESET
                . self::WHY_GRAY . ' (' . count($jobs) . ')' . self::WHY_RESET);
            foreach ($jobs as $job) {
                if (is_array($job)) {
                    $this->write('    ▸ ' . (is_string($job['job'] ?? null) ? $job['job'] : '?'));
                }
            }
            $this->write('');
        }
        $mails = $data['mail_sent'] ?? null;
        if (is_array($mails) && $mails !== []) {
            $this->write('  ' . self::WHY_BOLD . 'Mail Sent' . self::WHY_RESET
                . self::WHY_GRAY . ' (' . count($mails) . ')' . self::WHY_RESET);
            foreach ($mails as $mail) {
                if (is_array($mail)) {
                    $to = is_string($mail['to'] ?? null) ? $mail['to'] : '?';
                    $subject = is_string($mail['subject'] ?? null) ? $mail['subject'] : '';
                    $this->write('    ▸ ' . $to . ($subject !== '' ? ' — ' . $subject : ''));
                }
            }
            $this->write('');
        }
    }

    /** @param array<string, mixed> $data */
    private function findResponseSource(array $data): string
    {
        $responseBody = $data['response_body'] ?? '';
        if (is_string($responseBody) && $responseBody !== '') {
            $decoded = json_decode($responseBody, true);
            if (is_array($decoded) && isset($decoded['_source'])) {
                return is_string($decoded['_source']) ? $decoded['_source'] : '';
            }
        }
        return '';
    }

    /** @return list<string> */
    private function guessCause(string $class, string $message, int $status): array
    {
        $lowerMsg = strtolower($message);

        if (str_contains($lowerMsg, 'no such table') || str_contains($lowerMsg, "doesn't exist")) {
            return ['Referenced table does not exist in database', 'Migration may not have been run yet'];
        }
        if (str_contains($lowerMsg, 'no such column') || str_contains($lowerMsg, 'unknown column')) {
            return ['Referenced column does not exist', 'Migration or schema is out of sync with code'];
        }
        if (str_contains($lowerMsg, 'deadlock')) {
            return ['Concurrent transaction conflict', 'Missing retry logic for deadlock scenarios'];
        }
        if (str_contains($lowerMsg, 'timeout') || str_contains($lowerMsg, 'timed out')) {
            return ['Database connection or query timeout', 'Slow query exceeding default threshold'];
        }
        if (str_contains($lowerMsg, 'duplicate') || str_contains($lowerMsg, 'unique constraint')) {
            return ['Duplicate entry violates unique constraint', 'Record with this value already exists'];
        }
        if (str_contains($lowerMsg, 'foreign key constraint')) {
            return ['Foreign key constraint failed', 'Referenced record is missing or still referenced'];
        }
        if (str_contains($lowerMsg, 'syntax error')) {
            return ['SQL syntax error in query', 'Check for missing quotes, commas, or keywords'];
        }
        if ($status === 401 || str_contains($lowerMsg, 'unauthorized') || str_contains($lowerMsg, 'unauthenticated')) {
            return ['Missing, invalid or expired authentication token'];
        }
        if ($status === 403 || str_contains($lowerMsg, 'forbidden')) {
            return ['Authenticated user lacks required role or permission'];
        }
        if ($status === 404) {
            return ['Route or record not found', 'Check the path/id against registered routes'];
        }
        if ($status === 422) {
            return ['Request body fails validation rules', 'Missing or malformed required fields'];
        }
        if ($status === 429) {
            return ['Rate limit exceeded (throttle middleware)', 'Too many requests in the current window'];
        }
        if (
            str_contains($lowerMsg, 'not found') || str_contains($lowerMsg, 'not exist')
            || str_contains($lowerMsg, 'does not exist')
        ) {
            return ['Missing record in database', 'Invalid foreign key or ID reference'];
        }
        if ($status >= 500) {
            return [
                'Unhandled exception in controller or service layer',
                'Review exception details above for root cause',
            ];
        }
        return [];
    }

    /** @return list<string> */
    private function guessFix(string $class, string $message, int $status, string $traceId = ''): array
    {
        $lowerMsg = strtolower($message);
        $replayCmd = 'php siro replay ' . $traceId;
        $testCmd = 'php siro replay ' . $traceId . ' --test';

        if (str_contains($lowerMsg, 'no such table') || str_contains($lowerMsg, "doesn't exist")) {
            return [
                'Run pending migrations: php siro migrate',
                'Check if the migration file exists in database/migrations/',
                $testCmd . ' to generate regression test',
            ];
        }
        if (str_contains($lowerMsg, 'deadlock')) {
            return [
                'Wrap transaction in retry loop (max 3 attempts)',
                'Reduce transaction scope — only lock what you need',
                $replayCmd . ' --edit to test fix',
            ];
        }
        if (str_contains($lowerMsg, 'timeout') || str_contains($lowerMsg, 'timed out')) {
            return [
                'Add missing database indexes for slow queries',
                'Increase timeout in config/database.php',
                $testCmd,
            ];
        }
        if (str_contains($lowerMsg, 'duplicate') || str_contains($lowerMsg, 'unique')) {
            return [
                'Add duplicate check before insert/update',
                'Use updateOrCreate() or firstOrCreate()',
                $testCmd,
            ];
        }
        if (str_contains($lowerMsg, 'foreign key constraint')) {
            return [
                'Verify the referenced record exists before insert/update',
                'Check delete order / ON DELETE behaviour in the migration',
                $testCmd,
            ];
        }
        if ($status === 401) {
            return [
                'Include Authorization: Bearer <token> header',
                'Login first, then replay with --header "Authorization: Bearer <token>"',
            ];
        }
        if ($status === 403) {
            return [
                'Check user role in controller or middleware',
                'Add ->middleware(["auth", "role:admin"]) to route',
            ];
        }
        if ($status === 404) {
            return ['php siro route:list to verify the route exists', $testCmd];
        }
        if ($status === 422) {
            return [
                $replayCmd . ' --set field=value to fix request body',
                'Check validation rules in controller or FormRequest',
                $testCmd,
            ];
        }
        if ($status === 429) {
            return [
                'Wait for the throttle window or raise the route limit (throttle:N,minutes)',
                'Check Retry-After / X-RateLimit headers in the response',
            ];
        }
        if (str_contains($lowerMsg, 'not found') || str_contains($lowerMsg, 'does not exist')) {
            return [
                'Verify the record exists before querying',
                'Check foreign key constraint integrity',
                $testCmd,
            ];
        }
        if ($status >= 500) {
            return [
                $replayCmd . ' --force to reproduce locally',
                $replayCmd . ' --edit to test potential fixes',
                $testCmd . ' to lock in the fix',
            ];
        }
        return [];
    }
}
