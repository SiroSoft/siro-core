# Queue lane — progress

Branch `fix/audit3-queue`, base `6c9cb12` (verified `git rev-parse origin/main` == `6c9cb12`).

## Baseline evidence (before any fix)

- Probe `/tmp/audit3-queue/probe-sqlite-lock.php` (file SQLite, base code):
  - control before work: second-conn DELETE OK
  - after `Queue::work()` (empty-job row, max_attempts=1): second-conn DELETE FAILED
    `SQLSTATE[HY000]: General error: 5 database is locked` (after ~60 s busy timeout)
  - after `Database::purgeAll()`: OK
  - after a plain `Database::first()`: same FAILED; after purgeAll: OK
  - **Lead reproduced and isolated**: root cause is `DatabaseInstance::first()` — it
    `fetch()`es one row from a *cached* prepared statement and never calls
    `closeCursor()`, so the framework PDO holds a SQLite SHARED read lock for the
    lifetime of the process. Fixed at the root in `DatabaseInstance` (closeCursor
    after fetch/fetchAll). Probe after fix: all DELETEs OK in 0.5 s total.
- New regression suite `tests/unit/QueueAudit3Test.php` (14 tests) on base:
  **11 fail / 3 pass** (log was in /tmp, wiped by VM restart — see below).
  Failing on base: push empty/whitespace/invalid/non-encodable, retryFailed skip,
  timeout-floor docblock, both C5 dead-letter tests, fork test (pairs 5/6/9 bad:
  1 double-win + 2 `read error on connection` — matches R3C 4/10 + 4/10),
  both SQLite-lock tests.
  Passing on base (guards): valid push accepted, timeout:5 stores 30, exec-spawned 20/20.

## Fixes (all done)

- [x] C3 push validation + retryFailed skip (`Queue.php`)
- [x] C4 docblock + CLI.md note + MIN_TIMEOUT const (decision: DOCUMENT, not honour)
- [x] C5 workRedis dead-letter (`Queue.php` + `RedisQueueDriver::deadLetter()`)
- [x] C6 fork-safe redis (`CacheInstance` PID-tracked shared connection +
      `RedisDriver::connection()` + `RedisQueueDriver::connection()` + lock() hardening)
- [x] SQLite-lock fix (`DatabaseInstance::first/select/selectCached/execute` closeCursor)
- [x] New suite green 3x (14/14); queue+cache+schedule 220/220; DB/QB 1281 tests OK
      (1 pre-existing RawExpression deprecation); RedisDriver mutation 18/18
- [x] PHPStan max clean on all changed files + new test; phpcs clean

## Environment incident (mid-run VM restart)

- Between the fork-test runs the VM restarted: `/tmp` wiped (probe script + base-run
  log lost — the probe result is re-proven by the suite's SQLite-lock tests),
  PHP and redis gone. Recovered per AGENTS.md: removed dead mirror.cogentco.com,
  re-added sury repo, installed php8.4.28 + extensions (sqlite3, redis, pcntl,
  mbstring, curl, xml, zip, intl), installed + started redis-server on 6379.
  Worktree (~/workspace) intact; no work lost.

## Fork-test flake — disclosed, not hidden

- Right after the fix, the isolated fork test failed 2 of 4 runs (one run showed
  pairs 6+7 double-winning, no socket errors). After that: 24+ consecutive passes
  (10x instrumented isolated, 10x uninstrumented isolated, 3x full new suite,
  plus 30 clean pairs in standalone scripts). The socket-error mode is gone for
  good; the residual double-win is NOT reproduced since.
- Suspected cause (NOT proven): another parallel lane's suite flushing the shared
  Redis (Cache::flush() with no prefix = FLUSHDB) mid-race would delete the mutex
  value between the winner's set and the loser's double-check get — exactly a
  double-win. The test records each child's mutex key + post-acquire value to aid
  future diagnosis. If it flakes in CI, re-run before treating as a regression;
  consider giving race tests an isolated Redis DB in future.
- [x] REPORT-queue.md written
- [ ] Commit on fix/audit3-queue
