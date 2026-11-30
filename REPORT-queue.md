# Queue lane — closing report (audit #3 fix round)

- **Branch:** `fix/audit3-queue` (local only — no push / PR / merge / tag)
- **Base:** merged main `6c9cb12` (`git rev-parse origin/main` verified equal before creating the worktree)
- **Worktree:** `~/workspace/framework-review/work/v1.6.0/audit3-fix/queue`
- **Items:** R1C-C3, R1C-C4, R1C-C5, R1C-C6 + R3C §5 SQLite-lock probe
- **CHANGELOG.md / UPGRADE.md:** not touched (docs lane owns them). Behaviour changes are listed in §4 below for the coordinator to add at assembly.

## 1. What was fixed

### R1C-C3 — `Queue::push('')` poison job (LOW) — FIXED

- `Queue::push()` now validates at push time, before the fake path too:
  `InvalidArgumentException` on an empty, blank, or malformed job name (must look
  like a PHP class name, optional leading `\`) and on non-JSON-encodable `$data`
  (e.g. invalid UTF-8, INF) — previously the redis path silently dropped such data
  and the DB path stored a corrupt row.
- `Queue::retryFailed()` now skips empty/invalid-job rows and **leaves them in
  `failed_jobs`** (single id → `false`; `'all'` → skips them, still re-queues the
  valid ones). This breaks the audit's full cycle at both ends: no new poison job
  can be pushed, and legacy `job=''` rows already in `failed_jobs` can no longer
  be re-queued into `jobs`.
- All in-repo `push()` callers (`Mail`, `WebhookDispatcher`, soak tools) pass real
  FQCNs, so the validation changes no working call path.

### R1C-C4 — `push()` silently clamps timeout to 30 s (LOW) — FIXED by DOCUMENTING

- **Decision: document the floor, do not honour sub-30 values.** Rationale: the
  timeout doubles as the worker's claim-lock duration (`work()` locks the row for
  `min(timeout, 3600)`), so a 1–5 s timeout would let another worker re-pick a
  still-running job. And since timeouts are not enforced as a hard interrupt of a
  running job anyway (M16, out of scope), honouring 5 s would be a lie in the other
  direction.
- The floor is now explicit: `Queue::MIN_TIMEOUT = 30` replaces the two magic `30`s,
  the `push()` docblock states "Minimum 30 seconds: smaller values are raised to
  30" plus that the timeout is a claim/deadline hint, not a hard interrupt, and
  `docs/CLI.md` (queue notes) carries the same note. Behaviour is unchanged
  (`timeout:5` → stored `30`, `timeout:120` → `120`).

### R1C-C5 — Redis `work()` silently drops malformed payloads (LOW) — FIXED

- `Queue::workRedis()` on a payload that is not valid JSON (or valid JSON that is
  not an object) now, in order: (1) `Logger::error()` with a loud message naming
  the dead-letter key (no payload content — it may be sensitive), (2) best-effort
  `failed_jobs` row (`job=''`, `data` = raw payload, `error` = "Malformed queue
  payload: invalid JSON"; skipped silently if the worker has no DB/failed_jobs
  table), (3) raw payload preserved on the dead-letter list
  `siro:queue:{queue}:dead` via new `RedisQueueDriver::deadLetter()`.
- `work()` now returns `true` for a dead-lettered payload (a payload was consumed;
  it was never an empty queue).

### R1C-C6 — Redis driver not fork-safe (LOW) — FIXED (true fix, not scoped away)

- Root cause: one process-wide `\Redis` socket (`CacheInstance::$sharedRedis`),
  held by `RedisDriver` and `RedisQueueDriver`, inherited across `pcntl_fork()` —
  parent and children then read each other's replies (crossed `SETNX` results,
  `RedisException: read error on connection`).
- Fix, at the source and in both holders:
  - `Cache/CacheInstance.php`: `getRedisConnection()` tracks the PID that created
    the shared connection (`$sharedRedisPid`); a forked child closes its copy of
    the descriptor (the parent's own descriptor stays open) and reconnects on a
    fresh socket. New `sharedRedis()` accessor lets drivers tell the shared
    connection apart from an injected one.
  - `Cache/Drivers/RedisDriver.php`: every operation goes through `connection()`,
    which detects a PID change, drops inherited lock state (a child must never
    unlock its parent's lock), and swaps in a fresh connection when the driver
    holds the shared one. `lock()` no longer lets a broken socket kill the caller
    with an uncaught `RedisException`: it best-effort deletes a half-acquired key
    and returns `false` (caller degrades).
  - `Queue/RedisQueueDriver.php`: same per-operation fork check in `connection()`,
    so `Queue::workAll()` children (which already purge the DB connection) now
    also get a fresh Redis socket.
- `ThrottleMiddleware` also calls `getRedisConnection()` per request, so it picks
  up the PID-aware reconnect automatically (no change needed there).

### R3C §5 probe — SQLite "database is locked" after `Queue::work()` — REPRODUCED, REAL BUG, FIXED

- Probe (file SQLite, base code): after `Queue::work()` a second PDO connection's
  `DELETE FROM jobs` failed `SQLSTATE[HY000]: General error: 5 database is locked`
  (after the ~60 s busy timeout); after `Database::purgeAll()` it succeeded.
  Isolation showed a plain `Database::first()` alone reproduces it.
- Root cause (not in Queue): `DatabaseInstance::first()` does a single `fetch()`
  on a **cached** prepared statement and never calls `closeCursor()`. A single fetch
  does not step the statement past its last row, so the statement keeps its SQLite
  SHARED read lock for the lifetime of the process, blocking every other
  connection's write. Same-connection writes (the worker's own DELETE/UPDATE)
  worked, which is why the worker itself never noticed.
- Fix at the root in `DB/DatabaseInstance.php`: `closeCursor()` after `fetch()` in
  `first()` (both the plain and query-cached branches), after `fetchAll()` in
  `select()` / `selectCached()`, and after `rowCount()` in `execute()`. Cached
  statements re-execute normally after `closeCursor()`.
- Probe re-run after the fix: all second-connection DELETEs succeed, total 0.5 s
  (was 121 s with two lock failures). Impact beyond queue: any long-lived process
  that called `first()` on file SQLite was pinning a read lock against all other
  writers (including a second queue worker).

## 2. Files changed

| File | Change |
|---|---|
| `Queue.php` | C3 validation (`validateJobName`, data encodability) + `MIN_TIMEOUT`; C4 docblock; C5 dead-letter in `workRedis()`; `retryFailed()` skips invalid rows |
| `Queue/RedisQueueDriver.php` | `deadLetter()`; fork-safe `connection()` (PID check + re-fetch) |
| `Cache/CacheInstance.php` | PID-tracked shared Redis connection; `sharedRedis()` accessor |
| `Cache/Drivers/RedisDriver.php` | Fork-safe `connection()`; `lock()` no longer fatals on a broken socket |
| `DB/DatabaseInstance.php` | `closeCursor()` after fetch/fetchAll/rowCount (SQLite-lock root fix) |
| `docs/CLI.md` | Queue notes: 30 s timeout floor documented |
| `tests/unit/QueueAudit3Test.php` | **New** — 14 regression tests (see §3) |
| `PROGRESS.md` | Lane progress log (worktree-local) |

Not touched: `CHANGELOG.md`, `UPGRADE.md`, `scripts/release-check.php`.

## 3. Tests

### New suite — `tests/unit/QueueAudit3Test.php` (14 tests, 39 assertions)

| Test | Covers |
|---|---|
| `testPushEmptyJobNameThrows` / `testPushWhitespaceJobNameThrows` / `testPushInvalidJobNameThrows` | C3 |
| `testPushValidJobNameStillAccepted` | C3 guard |
| `testPushNonEncodableDataThrows` | C3 (invalid payload) |
| `testRetryFailedSkipsEmptyJobRow` | C3 (cycle break, single + `all`) |
| `testPushTimeoutFloorIsDocumented` | C4 (docblock states minimum + 30) |
| `testPushTimeoutBelowFloorStoresThirty` | C4 (behaviour: 5→30, 120→120) |
| `testRedisMalformedPayloadIsDeadLetteredNotDropped` | C5 (log + failed_jobs + dead-letter list, `work()` true) |
| `testRedisValidJsonNonArrayPayloadIsDeadLettered` | C5 (non-object JSON) |
| `testForkedChildrenDoNotShareRedisConnection` | C6 (10 forked pairs, exactly one winner, no errors) |
| `testExecSpawnedPairsStillHoldExactlyOnce` | C6 guard (20 exec-spawned pairs) |
| `testFirstDoesNotLockDatabaseForOtherConnections` | SQLite-lock lead |
| `testQueueWorkDoesNotLockDatabaseForOtherConnections` | SQLite-lock lead |

- **On base `6c9cb12`: 11 fail / 3 pass.** Failing: all C3 tests, retryFailed, C4
  docblock, both C5 tests, fork test (pairs 5/6/9 bad: 1 double-win + 2
  `read error on connection` — matches the audit's 4/10 + 4/10), both SQLite-lock
  tests. Passing on base (guards, as expected): valid push, floor stores 30,
  exec-spawned 20/20.
- **After fix: 14/14 OK (39 assertions), 3 consecutive full-suite runs.**
- Redis tests use the lane prefix `audit3-queue:*` and delete only their own keys
  (`siro:queue:default*` + `audit3-queue:*`); SQLite tests use temp-file DBs.

### Existing suites (all after the fix)

- Queue + cache + schedule filter: **220 tests OK (655 assertions)** — Queue*,
  MailQueueMutation, Cache*, RedisDriver*, ScheduleMutex, Schedule tests.
- DB / QueryBuilder filter: **1281 tests OK (1359 assertions)** — 1 pre-existing
  deprecation (`RawExpression` in `ModelQueryBuilderAdvancedTest`, unrelated).
- `MutationCoverageTest --filter testRedisDriver`: **18 tests OK (27 assertions)**.
- **PHPStan level max: no errors** on all changed files + the new test (5 initial
  `getmypid(): int|false` errors fixed with `(int)` casts).
- **phpcs: exit 0** on all changed files (auto-fixed formatting in the new test;
  the helper job class was replaced by the existing `QWTestJob` fixture).
- Full release gate (22k tests) was **not** run here — left to the assembly gate.

## 4. Behaviour changes (for CHANGELOG/UPGRADE — docs lane)

1. `Queue::push('')` / blank / malformed job name now throws `InvalidArgumentException`
   instead of inserting a poison job. Same for non-JSON-encodable job data.
2. `Queue::retryFailed()` no longer re-queues failed rows with an empty/invalid job
   name; those rows stay in `failed_jobs` (visible, inspectable, never auto-cycled).
   `retryFailed('all')` returns `true` only if at least one valid job was re-queued.
3. Redis `work()` on a malformed payload now returns `true` (was `false`, i.e. it
   looked like an empty queue) and the payload is preserved on
   `siro:queue:{queue}:dead` + a `failed_jobs` row + an error log line.
4. `Queue::push(..., timeout: N)` still raises N < 30 to 30 — now documented in the
   docblock and `docs/CLI.md` (no behaviour change).
5. `Database::first()` / `select()` / `execute()` now release the statement cursor
   after fetching — observable fix: a second SQLite connection can write
   immediately after queue work (previously "database is locked" for ~60 s).
6. Forked children (e.g. `Queue::workAll()` workers, forking test harnesses) now get
   a fresh Redis connection instead of sharing the parent's socket; `RedisDriver::lock()`
   returns `false` instead of throwing on a broken socket.

## 5. Open items / caveats

1. **Fork-test flake (disclosed, unresolved cause).** Immediately after the fix,
   the isolated fork test failed 2 of 4 runs (one run: pairs 6+7 double-winning,
   no socket errors). Since then it passed 24+ consecutive times (10× instrumented
   isolated, 10× uninstrumented isolated, 3× full new suite, plus 30 clean pairs
   in standalone scripts). The socket-error mode is gone for good. Suspected cause
   of the two failures — **not proven**: another parallel lane's suite flushing the
   shared Redis (`Cache::flush()` with no prefix = `FLUSHDB`) mid-race would delete
   the mutex value between the winner's `set()` and the loser's double-check `get()`,
   which produces exactly a double-win. The test now records each child's mutex key
   + post-acquire value to aid future diagnosis. If it flakes in CI, re-run before
   treating it as a regression; consider giving race tests an isolated Redis DB.
2. **Mid-run VM restart.** The VM restarted during this lane: `/tmp` wiped (probe
   script + base-run log lost — the probe is re-proven by the suite's SQLite-lock
   tests), PHP and redis gone. Recovered per `AGENTS.md`: removed dead
   `mirror.cogentco.com`, re-added the sury repo, installed PHP 8.4.28 + extensions
   (sqlite3, redis, pcntl, mbstring, curl, xml, zip, intl), installed and started
   redis-server on 6379. The worktree was intact; no work was lost.
3. M16 (timeouts never enforced as a hard interrupt) is unchanged and out of scope;
   the C4 docblock now says so explicitly instead of implying enforcement.
4. No live MySQL verification was needed for this lane (SQLite + Redis only).
