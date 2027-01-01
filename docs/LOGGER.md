---
title: L OG GE R
description: SiroPHP L OG GE R reference
sidebar_position: 7
sidebar_label: L OG GE R
---

# Logger

The siro-core Logger provides structured, secure logging with automatic sanitization, daily rotation (month-partitioned), SIEM-ready security audit trails, trace logging (hash-prefix partitioned), and slow query detection.

---

## Configuration

### Boot

Call `Logger::boot()` early in your application bootstrap to initialise the log directory, set retention, and create access-denial files.

```php
use Siro\Core\Logger;

Logger::boot(__DIR__);                // uses <basePath>/storage/logs/
Logger::boot('/var/www/myapp/public'); // custom base path
```

### Log Levels & Retention

| Environment Variable        | Default | Description                                    |
|-----------------------------|---------|------------------------------------------------|
| `LOG_LEVEL`                 | `debug` | Set to `error` to suppress debug logs entirely |
| `LOG_RETENTION_DAYS`        | `30`    | Days to keep daily log files before cleanup     |
| `TRACE_ENABLED`             | `false` | Persist redacted request traces in production without debug responses |
| `TRACE_SAMPLE_RATE`         | `1.0`   | Fraction of production traces to persist (`0.1` = ~10%, `0` = none except basic 5xx traces; local debug always traces fully) |
| `LOG_CLEAN_INTERVAL_SECONDS` | `3600` | Minimum seconds between retention-cleanup sweeps across processes (`0` = clean on every write) |

### Trace overhead (measured 2026-12-31)

Production mode (`APP_ENV=production`, `APP_DEBUG=false`), skeleton app on
core main, `php -S` with 4 workers + OPcache, PHP 8.4.29, mixed workload
50% `GET /` + 50% `GET /api/dashboard/stats` (auth + DB), 600 requests per
round at concurrency 10, alternating on/off rounds. The bench host was
loaded (load average 8–11), so treat absolutes as same-session comparisons,
not production capacity:

| `TRACE_ENABLED` | median req/s | median p95 | RSS (master + 4 workers) |
|-----------------|-------------:|-----------:|-------------------------:|
| `false`         | 189.6        | 99.6 ms    | 128.6 MiB                |
| `true`          | 149.1        | 120.1 ms   | 130.4 MiB                |

That is roughly a **21% throughput cost** for full-fidelity tracing of every
request, with ~+2 MiB RSS. Set `TRACE_SAMPLE_RATE=0.1` (for example) to
persist only ~10% of production traces and cut most of that cost;
sampled-out requests skip body/query capture, and 5xx responses still
write a basic trace so errors stay visible. Before the
cleanup-throttle fix in the same change, the same workload collapsed to
~23 req/s once a few thousand trace files existed, because retention
cleanup scanned the whole trace tree on every request; cleanup now runs at
most once per `LOG_CLEAN_INTERVAL_SECONDS`.
| `LOG_MAX_SIZE_MB`           | `1024`  | Total log size limit (MB); oldest files auto-deleted |
| `DB_SLOW_QUERY_THRESHOLD`   | `100`   | Query duration in ms above which it is flagged  |

These are read automatically inside `boot()`:

```php
Logger::boot(__DIR__);
// LOG_LEVEL=error          → debug() writes nothing, 0 I/O
// LOG_RETENTION_DAYS=60    → keeps logs for 60 days
// LOG_MAX_SIZE_MB=512      → max 512MB total, auto-purge oldest
// DB_SLOW_QUERY_THRESHOLD=200 → flags queries slower than 200ms
```

### Reset

```php
Logger::reset(); // clears all internal state
```

---

## Directory Structure

Logs are automatically organised into three subdirectories to prevent flat-folder performance degradation:

```
storage/logs/
  daily/2026-05/          ← month-partitioned daily files
    error-2026-05-13.log
    request-2026-05-13.log
    slow-2026-05-13.log
    security-2026-05-13.log
    debug-2026-05-13.log
  main/                   ← cumulative files (rotated at 50MB)
    error.log
    slow.log
    security.log
  traces/2026/05/13/ab/   ← date + hash-prefix partitioned
    trace-xxx.json
    trace-yyy.json
```

- **Daily logs**: partitioned by `YYYY-MM` (1 folder per month). Cleanup scans only the current month.
- **Main logs**: cumulative `error.log`, `slow.log`, `security.log` with 50MB rotation.
- **Traces**: partitioned by date (`YYYY/MM/DD`) then by 2-char hash prefix (`00`–`ff`). Each subdirectory holds at most ~256 files.

---

## Log Types

### Request Logging

Every HTTP request can be logged with method, path, status code, duration, client IP, trace ID and user agent.

```php
Logger::request('POST', '/api/users', 201, 45.32, '192.168.1.1', 'trace-abc-123', 'Mozilla/5.0 ...');
```

Output in `storage/logs/daily/2026-05/request-2026-05-13.log`:

```
2026-05-13 10:30:00 | POST | /api/users | 201 | 45.32ms | trace:trace-abc-123 | ip:192.168.1.1 | ua:Mozilla/5.0 ...
```

### Error Logging

Log exceptions or plain strings. Stack traces are automatically sanitised. Written to both the daily file and a persistent `error.log`.

```php
try {
    // ...
} catch (\Throwable $e) {
    Logger::error($e);
}
```

```php
Logger::error('Something went wrong');
```

Written to `error-YYYY-MM-DD.log` and `error.log`.

### Debug Logging

Optional debug messages with structured context. Not written to the persistent main file (daily only).

```php
Logger::debug('Processing order', ['order_id' => 1234, 'items' => 5]);
```

Output in `debug-YYYY-MM-DD.log`:

```
[2026-05-13 10:30:00] [DEBUG] Processing order {"order_id":1234,"items":5}
```

### Security Audit Log (SIEM-ready)

Every security-relevant event is captured with structured context. Always written to both the daily file and a persistent `security.log` for SIEM ingestion.

```php
Logger::security('auth.failed', ['ip' => '192.168.1.1', 'email' => 'user@example.com', 'reason' => 'invalid_password']);
Logger::security('csrf.failed', ['ip' => '10.0.0.1', 'route' => '/admin/delete']);
Logger::security('rate_limit.exceeded', ['ip' => '203.0.113.5', 'route' => '/api/login']);
```

Output in `security-YYYY-MM-DD.log` and `security.log`:

```
[2026-05-13 10:30:00] [SECURITY] auth.failed {"ip":"192.168.1.1","email":"user@example.com","reason":"invalid_password"}
```

### Slow Query Logging

Automatically flags requests that exceed the configured threshold.

```php
Logger::slowRequest('GET', '/api/reports', 200, 850.0);
// (not written because 850ms > 100ms default threshold)

Logger::slowRequest('GET', '/api/reports', 200, 15.0);
// (not written — below threshold)
```

Output in `slow-YYYY-MM-DD.log` and `slow.log`:

```
[2026-05-13 10:30:00] GET /api/reports 200 850.00ms (threshold: 100ms)
```

---

## Daily Log Rotation

Every log type has a **daily file** (`error-2026-05-13.log`, `request-2026-05-13.log`, etc.). The `error`, `slow`, and `security` types are additionally written to a non-dated main file (`error.log`, `slow.log`, `security.log`). When the main file exceeds 50 MB it is rotated with a timestamp suffix.

Old daily logs are cleaned up automatically based on `LOG_RETENTION_DAYS`:

```
storage/logs/
  error-2026-04-01.log  ← deleted (older than 30 days)
  error-2026-05-13.log  ← kept
  request-2026-05-13.log
  debug-2026-05-13.log
  slow-2026-05-13.log
  security-2026-05-13.log
  error.log              ← persistent main file
  slow.log
  security.log
```

---

## Log Sanitization

### Sensitive Field Redaction

The logger automatically redacts sensitive data using regex patterns. The following are caught:

- **Headers:** token-based — `authorization`, `cookie`, `set-cookie`, `secret`, `token`, `key`, `password`, `auth`, `bearer`, `credential`, `private`, `signature`, `session`, `otp` (so `X-Custom-Secret`, `X-Auth-Token` and `X-Webhook-Signature` are caught too; `Idempotency-Key` is kept for correlation)
- **Body fields:** `password`, `passwd`, `pass`, `token`, `access_token`, `refresh_token`, `otp`, `secret`, `secret_key`, `secretkey`, `api_key`, `apikey`, `api-key`, `key`, `auth`, `authorization`, `bearer`, `credit_card`, `credit-card`, `card_number`, `cvv`, `pin`, `ssn`, `passport`, `session_id`, `sessionid`
- **Query params:** `password`, `passwd`, `pass`, `token`, `access_token`, `refresh_token`, `otp`, `secret`, `secret_key`, `secretkey`, `api_key`, `apikey`, `api-key`, `key`, `auth`, `authorization`, `bearer`, `credit_card`, `credit-card`, `card_number`, `cvv`, `pin`, `ssn`, `passport`, `session_id`, `sessionid`, `code`
- **Credit card numbers:** any 13-19 digit sequence → `[REDACTED-CARD]`
- **JSON patterns:** all of the above matched inside JSON strings
- **Key-value patterns:** `password=secret123`, `Authorization: Bearer xyz`, `Authorization: Basic xyz`, `api_key=xyz`, etc.

**Scope — every trace/log surface passes the gate.** `trace()` runs the
whole payload through `Logger::sanitizeTraceData()` (field-aware: path,
user agent, headers, bodies, query params, exception, SQL, outbound
calls, plus a recursive safety net for custom fields), and CLI readers
(`log:trace`, `log:replay`, `log:export`, `log:tail`, `log:top`,
`debug:last`, `api:why`, `db:why`) re-redact stored traces on display,
so traces written by older versions do not re-leak. `debug()` and
`security()` contexts are recursively redacted, and `error()` /
`warning()` messages are pattern-redacted. On top of key-context
patterns, a **token-shaped detector** catches bare secrets with no
`key=` context — long letter+digit mixes and JWTs — in URL path
segments, exception messages, SQL literals, user agents and
neutral-key body echoes. Identifier-shaped values survive for
debugging: slugs (`hello-world-2026`), numeric ids, UUIDs, CamelCase
class names and snake_case names are not redacted. A short or
word-shaped secret with no sensitive key around it still cannot be
recognised, so do not put secrets in URL paths.
`request()` also sanitizes the client IP, trace ID and user agent. Free-text
`Authorization: <scheme> <credentials>` is redacted as one value for any
scheme (`Bearer`, `Basic`, `Digest`, … — `Authorization: Bearer [REDACTED]`),
`Cookie: … session=…` values are redacted, and space-separated forms such as
`secret <value>` or `password is <value>` are redacted when the value looks
like a token (at least 8 characters with a digit, an uppercase letter or a
symbol; plain lowercase prose such as "password is required" is left alone).
Plural key names (`tokens`, `apiKeys`, `passwords`, `session_ids`) are
recognised as their singular sensitive field.

Field matching is token-based (split on `_`, `-` and camelCase boundaries), so a bare `key` field matches `api_key`, `apiKey` and `Api-Key` — but not lookalikes such as `monkey` or `keyboard`. Values under a sensitive key are redacted whatever their type (string, number, nested object).

`debug()` and `security()` contexts are recursively redacted before being written, and `security()` event strings are sanitized too. Non-JSON request/response bodies (e.g. `application/x-www-form-urlencoded`) are redacted per `key=value` pair the same way.

```php
Logger::error("Connecting with password=supersecret and token=abc123def456");
// Stored as: Connecting with password=[REDACTED] and token=[REDACTED]
```

### Custom Sanitize Configuration

```php
Logger::setSanitizeConfig([
    'headers' => ['authorization', 'x-api-key', 'custom-sensitive-header'],
    'body'    => ['password', 'token', 'ssn', 'custom-field'],
    'query'   => ['token', 'code'],
]);
```

### JSON Body Sanitization (new in v0.24)

Recursively sanitizes JSON request/response bodies before logging traces:

```php
$sanitized = Logger::sanitizeJsonBody('{"user":{"password":"secret123","email":"test@example.com"}}');
// {"user":{"password":"[REDACTED]","email":"test@example.com"}}
```

```php
$headers = Logger::sanitizeHeaders(['Authorization' => 'Bearer xyz', 'X-Custom' => 'visible']);
// ['Authorization' => '[REDACTED]', 'X-Custom' => 'visible']
```

---

## Trace Logging

Trace logging captures full request/response lifecycle for debugging. Each trace is stored as a separate JSON file in `storage/logs/traces/`.

```php
Logger::trace('trace-abc-123', [
    'request_headers' => ['Authorization' => 'Bearer xyz'],
    'request_body'    => '{"email":"test@test.com","password":"secret"}',
    'response_body'   => '{"token":"abc123","user":{"email":"test@test.com"}}',
    'query_params'    => ['token' => 'abc', 'page' => 1],
    'duration_ms'     => 120.5,
]);
```

Automatically sanitizes `request_headers`, `request_body`, `response_body`, and `query_params`.

Old trace files are removed based on `LOG_RETENTION_DAYS`.

### Trace Schema

Each trace JSON includes:

```json
{
  "method": "POST",
  "path": "/api/checkout",
  "status": 200,
  "time_ms": 342.15,
  "trace_id": "siro_a1b2c3d4e5f6",
  "middleware": [{"name": "auth", "passed": true, "time_ms": 15.3}],
  "queries": [{"sql": "INSERT INTO orders ...", "time_ms": 25.4, "rows": 1}],
  "outbound_http": [{"method": "POST", "url": "https://api.stripe.com/...", "status": 200, "duration_ms": 234.5, "error": ""}],
  "queue_jobs": [{"job": "SendEmail", "source_trace_id": "siro_abc", "dispatched_at": "..."}],
  "request_headers": {"authorization": "***REDACTED***"},
  "auth_header": "***REDACTED***",
  "exception": {"class": "PDOException", "message": "..."}
}
```

**Notes:**
- `outbound_http` only captures requests made through `Siro\Core\Http`. Native cURL/Guzzle calls are not captured.
- `queue_jobs` includes `_source_trace_id` for correlating async work back to the originating request.
- Sensitive headers and body fields are automatically redacted.
- Redaction covers every trace field, including `path`/`url` (query, fragment, matrix params, userinfo and token-shaped segments), `exception.message`, `queries[].sql` (token-shaped literals and sensitive-column comparisons; bindings are dropped), `outbound_http` and custom fields. Object values inside `debug()`/`security()` contexts are not introspected; pass secrets as arrays or scalars under sensitive keys.

### CLI: Trace Listing & Replay

```bash
# List recent traces
php siro log:trace

# Replay a specific trace (auto-blocks risky traces)
php siro log:replay trace-abc-123

# Replay with --force (bypasses risk guard)
php siro log:replay trace-abc-123 --force

# Preview replay without executing
php siro log:replay trace-abc-123 --dry-run

# Replay against a different environment
php siro log:replay trace-abc-123 --target=https://staging.example.com

# Replay with modified headers
php siro log:replay trace-abc-123 --override="Authorization: Bearer new-token"
```

**Replay safety:** Before replaying, Siro analyzes the trace for side-effect risks (DB writes, outbound HTTP, queued jobs). Risky traces are blocked by default. Use `--force` to execute anyway. Siro does not sandbox or isolate side effects — it detects and warns about them.

---

## Slow Query Logging

Set the threshold in your `.env`:

```dotenv
DB_SLOW_QUERY_THRESHOLD=200
```

The logger flags any request slower than the threshold when you call `slowRequest()`:

```php
Logger::slowRequest('POST', '/api/orders', 201, 1500.0);
```

```bash
# View slow log statistics
php siro log:slow --stats

# Watch slow logs in real time
php siro log:tail --slow
```

---

## Log Directory Protection

On `boot()`, the logger automatically creates access-denial files in the log directory to prevent direct web access:

### `.htaccess` (Apache)

```
Deny from all
```

### `web.config` (IIS)

```xml
<?xml version="1.0" encoding="UTF-8"?>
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
```

### `nginx-deny.conf` (NGINX)

```
deny all;
```

These are created only if they do not already exist, so custom configurations are preserved.

---

## Helper Methods

```php
Logger::sanitize($message);         // redact sensitive data from a string
Logger::sanitizeHeaders($headers);  // redact sensitive headers from an array
Logger::sanitizeJsonBody($json);    // recursively redact sensitive JSON fields
Logger::escapeLog($message);        // replace newlines with \n
Logger::getLogDir();                // absolute path to the log directory
```
