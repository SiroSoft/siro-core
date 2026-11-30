# REPORT — sched-n2 (audit #2 R1C N2 + M17)

Branch: `fix/audit2-sched-n2` (base `757f6691`, no push/PR/merge/tag).
Worktree: `~/workspace/framework-review/work/v1.6.0/audit2-fix/sched-n2`

## What was wrong
1. **N2 (HIGH)** — `ScheduleTask::withoutOverlapping()` derived the closure mutex key from `spl_object_id($this->task)`, which depends on allocation order. Two `schedule:run` invocations that build the schedule differently got different keys, so the overlap lock was checked against a key nobody else ever wrote.
2. **M17** — `Schedule::run()` did `isLocked()` (`Cache::has`) then `markRun()` (`Cache::remember`) as two separate steps. Both processes could observe "unlocked" before either marked (audit: 20/20 paired doubles).

## Fix (root cause, in scope files only)
- `ScheduleTask.php`
  - Removed `spl_object_id()` key derivation and the eagerly-computed `$mutexKey` property. New public `mutexKey()` computes the key lazily from current state, so `name()`/`cron()` call order doesn't matter.
  - Stable identity (`taskIdentity()`): caller-supplied `->name('…')` wins when set (new `name()` method); else for closures the source location via `ReflectionFunction` (file + start/end line) plus a deterministic rendering of bound `use` variables (scalars/arrays by value, objects by class name — never an object id), so closures defined at the same location closing over different values don't share a mutex; else the command string / callable identity. String tasks keep their exact legacy key (`schedule:` + `sha1(expression_command)`).
  - Atomic acquisition: new `acquireMutex(): bool` — one `Cache::remember()` call storing a per-process random token (the drivers' `remember()` is lock-protected: Redis SETNX lock / file flock, double-checked). The winner's token is stored; a loser gets the winner's token back instead of its own and loses. `markRun(int)` now returns `bool` (false = mutex held, run must be skipped; `lastRun` only recorded on success). `unlock()` also resets the acquired flag. No `Cache.php`/driver changes (out of this lane's scope — there is no `Cache::add`/SET NX API).
- `Schedule.php` — `run()` no longer does `isLocked()` then `markRun()`; it gates on `markRun()`'s bool return. The TOCTOU is closed at the call site.
- Unchanged by design: N3 (mutex never released after the run — lock still lives for the TTL) and the 1440 TTL-unit interpretation (value passed straight through to `Cache::remember()` as before).

## Files changed
- `ScheduleTask.php` (+189/−15 vs base for the two files combined; see `git diff --stat`)
- `Schedule.php`
- `tests/unit/ScheduleMutexTest.php` (new, 7 tests)
- `PROGRESS-sched-n2.md`, `REPORT-sched-n2.md` (lane bookkeeping)

## Tests
New `tests/unit/ScheduleMutexTest.php` — all 7 **FAIL on base, PASS after fix**:
- (a) `testClosureMutexKeyStableAcrossProcessesWithShiftedAllocation` — same fixture file run in two processes, 2nd allocating 7 extra objects/closures first; keys identical.
- (a) `testClosureLockVisibleAcrossDifferentlyBuiltBootstraps` — lock taken by one bootstrap visible to a differently-built one (base: `unlocked`).
- (a) `testNamedClosureMutexKeyStableAndDistinct` — same name → same key across source locations; different names differ.
- (b) `testPairedSimultaneousRunsExecuteClosureOnlyOnce` — two concurrent `Schedule::run()` processes, 200 ms task, exactly 1 execution. Uses a test-only `BarrierCache` decorator (in-test fixture, implements `CacheInterface`, delegates everything; `has()` evaluates then barriers until BOTH runners have observed the state) to force the exact TOCTOU interleaving deterministically — the naive concurrent-launch version passed on base 5/5 because process-startup jitter exceeds the µs check→mark window. Fails on base 3/3, passes after fix 5/5.
- (b) `testSecondAcquireOfSameMutexFails` — second `markRun()` for the same key returns false.
- (c) `testCommandTaskMutexKeyUnchanged` — same/different commands; exact legacy value `schedule:sha1('* * * * *_test:cmd')`.
- (c) `testCommandTaskLockVisibleToIdenticalTask`.

## Verification runs (after fix)
- `ScheduleMutexTest` + `ScheduleTest`: 20 tests, 39 assertions — OK. Mutex suite repeated 5× — OK each time.
- Scheduler-related: `ScheduleTest` + `ScheduleTraceDataTest` + `ScheduleListAndRouteCacheTest`: 27 tests, 73 assertions — OK.
- Full `tests/unit`: **3,852 tests, 8,453 assertions — OK** (5 warnings, 1 deprecation, 80 skipped; none from the touched files — scheduler tests run with `--display-warnings` show none).
- PHPStan level max on `ScheduleTask.php`, `Schedule.php`, `ScheduleMutexTest.php`: **[OK] No errors** (one `getStaticVariables()` key-type annotation fix needed during the run).
- Manual probes (in `/tmp/audit2-sched-n2/`, not committed): Redis-driver paired runs → exactly 1 execution; factory-built closures with same/different captures → same/different keys as expected.
- Env: PHP 8.4.28, Redis PONG — no VM-restart recovery needed.

## Failures / open items
- None in this lane. Residual (documented, not fixed — needs a `Cache::add`/SET NX API, i.e. `Cache.php` + driver changes outside this lane's scope): `Cache::remember()` has a degraded path — if its internal driver lock cannot be acquired within 5 s, it computes and overwrites without the lock, so a process stalled >5 s at that point could still win the mutex. In practice the lock is held only for the microsecond callback+set, so this is theoretical; a true atomic `Cache::add` would remove it.
- Behaviour change to note (intended): `ScheduleTask::markRun()` now returns `bool` instead of `void`; `ScheduleTask::mutexKey()` and `name()` are new public API; array-callable tasks now key on `Class::method` instead of the old degenerate empty identity (all array callables previously shared one key).

## Doc impacts
- None edited (code lanes don't edit docs). If docs describe `withoutOverlapping()`, they should now say: closure keys are stable across bootstraps (source location or `->name('…')`), acquisition is atomic, and the mutex is still held for the full TTL after the run (N3 follow-up, unchanged).
