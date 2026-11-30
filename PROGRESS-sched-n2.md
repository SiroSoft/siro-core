# PROGRESS — sched-n2 (fix/audit2-sched-n2)

## Step 1 — Read contract + finding + code (30 Nov ~12:30 ICT)
- CONTRACT.md read. Finding N2 (R1C §N2) + M17 (§M17, 20/20 paired doubles) read.
- Root cause confirmed in `ScheduleTask.php:119-149`:
  - `withoutOverlapping()` derives the closure mutex key from `spl_object_id($this->task)` — allocation-order dependent, so two `schedule:run` invocations that build the schedule differently get different keys.
  - `Schedule::run()` does `isLocked()` (`Cache::has`) then `markRun()` (`Cache::remember`) as two separate steps — TOCTOU; `Cache::remember` itself is lock-protected but the scheduler never uses that atomicity.
- Constraints noted: scope = `ScheduleTask.php` + `Schedule.php` (mutex only) + tests. No `Cache.php`/driver changes (no `Cache::add` exists; adding one would touch out-of-scope files). N3 (never-released mutex) and the 1440 TTL-unit interpretation stay untouched.
- Env: PHP 8.4.28, Redis PONG, pcntl available.
## Step 3 — Fix implemented, new tests pass (30 Nov ~12:50 ICT)
- `ScheduleTask.php`:
  - Removed `spl_object_id()` key derivation. New `name(string)` method; `mutexKey()` is now public and computed lazily from current state (name → closure source location via `ReflectionFunction` file + start/end line + deterministic rendering of bound `use` vars → command string / callable identity). String tasks keep the exact legacy key (`schedule:sha1(expr_cmd)`).
  - New `acquireMutex(): bool` — single `Cache::remember()` call storing a per-process random token; winner's token is stored, loser gets the winner's token back. `markRun(int): bool` now acquires atomically and returns false when the mutex is held (lastRun only recorded on success). `unlock()` resets the acquired flag. No `Cache.php`/driver changes (out of scope); N3 (no release after run) and the 1440 TTL-unit interpretation unchanged.
- `Schedule.php`: `run()` no longer does `isLocked()` then `markRun()`; it gates on `markRun()`'s bool return — the TOCTOU is closed at the call site.
- Result: `ScheduleMutexTest` (7) + `ScheduleTest` (13) = **20 tests, 39 assertions, OK**.
- Still to do: repeat paired test for stability, Redis-driver paired probe, wider scheduler suite + PHPStan, REPORT + commit.
- New `tests/unit/ScheduleMutexTest.php` (7 tests):
  - (a) `testClosureMutexKeyStableAcrossProcessesWithShiftedAllocation` — fixture run twice, 2nd with 7 extra allocations first; FAILS on base (no `mutexKey()` yet / key differs).
  - (a) `testClosureLockVisibleAcrossDifferentlyBuiltBootstraps` — FAILS on base: 2nd bootstrap reports `unlocked` (real N2 repro).
  - (a) `testNamedClosureMutexKeyStableAndDistinct` — ERRORS on base (no `name()`).
  - (b) `testPairedSimultaneousRunsExecuteClosureOnlyOnce` — first version PASSED on base 5/5 (process-startup jitter separates the two runs so they never overlap in the µs check→mark window). Fixed with a test-only `BarrierCache` decorator (in-test fixture file, implements `CacheInterface`, delegates everything; `has()` evaluates first, then barriers until BOTH runners have observed the state). Now FAILS on base 3/3 — deterministic TOCTOU repro.
  - (b) `testSecondAcquireOfSameMutexFails` — ERRORS on base (no `name()`; `markRun()` returns void).
  - (c) `testCommandTaskMutexKeyUnchanged` (exact legacy `schedule:sha1('* * * * *_test:cmd')` value) + `testCommandTaskLockVisibleToIdenticalTask`.
- Base run: 7 tests, 3 errors + 3 failures, 1 pass (the (c) behavioural lock test, which passes on base as expected).
## Step 4 — Verified + committed (30 Nov ~13:20 ICT)
- Scheduler suites: 27 tests OK; full tests/unit: 3852 tests / 8453 assertions OK (5 warnings, 1 deprecation, 80 skipped — none from touched files).
- PHPStan level max on touched files: OK (fixed one getStaticVariables() key-type annotation).
- Manual probes: Redis-driver paired runs = 1 execution; factory closures same/diff captures = same/diff keys.
- REPORT-sched-n2.md written. Committing on fix/audit2-sched-n2.
