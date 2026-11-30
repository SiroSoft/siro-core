# REPORT — sched lane: R1C-C1 scheduler mutex false-sharing

- **Lane / branch:** `fix/audit3-sched` (worktree `audit3-fix/sched`), base `6c9cb12`
  (`git rev-parse origin/main` verified `6c9cb126605fa1711f57cf3c0774a79d9231d831` before
  creating the worktree — main had not moved, no rebase needed).
- **Finding:** R1C-C1 (MEDIUM, confirmed in Round 3 by R1C §3.1 and R3C §3.1):
  closures closing over different objects of the same class shared one mutex key,
  as did array-callables on different instances. A `foreach ($tenants…)` loop
  collapsed to a single mutex — only the first task ran per TTL.
- **Status:** DONE, committed on `fix/audit3-sched`. No push / PR / merge / tag.

## Root cause

`ScheduleTask::stableValue()` rendered **any** object as `'object:' . get_class($value)`,
and `taskIdentity()` rendered array-callables as `Class::method` with no instance
identity. The PR #116 fix made keys stable across processes but stable *across
distinct tasks* as well.

## Fix (`ScheduleTask.php`, +135/−9)

New `stableObjectIdentity()` renders a **stable per-instance discriminator derived
from the object's state — never `spl_object_id()`** (output contains no object id;
`spl_object_id()` is used only as an in-render visited marker for the cycle guard
and is never emitted):

- `DateTimeInterface` → value (`Y-m-d\TH:i:s.uP` + timezone);
- `UnitEnum` → case name (+ backed value for `BackedEnum`);
- other objects → readable properties (public, protected **and** private, incl.
  inherited private), sorted by name, rendered recursively via `stableValue()`
  with a depth cap of 3; re-entrant renders of an object already on the current
  path render as `Class#cycle`; an object is removed from the visited set once
  its subtree is done, so the same instance bound twice renders identically
  both times (identity = state, not reference-graph shape);
- objects with no readable properties fall back to `__toString()` (guarded so a
  throwing `__toString()` cannot break key computation); with neither, only the
  class name — see the `->name()` requirement below.

Applied in all three identity sites: closure bound vars (`stableValue()`),
array-callable targets, and bare invokable-object tasks (`taskIdentity()`).
`describe()` (display only, not mutex identity) intentionally untouched.
String/command task identity is byte-identical to before.

## The `->name()` requirement (documented, no throw — deliberate)

An object with **no readable stable state** (no properties, no `__toString`, not
an enum/datetime — e.g. an empty `stdClass`, or an object whose state lives only
in resources) still falls back to class-only identity. Such tasks **MUST use
`->name()`** to disambiguate, or distinct tasks will share a mutex and all but
the first will be silently suppressed. This is documented in the
`withoutOverlapping()` and `stableObjectIdentity()` docblocks.

Deliberate decision, recorded for the coordinator: I did **not** throw when no
discriminator exists. Throwing would be a breaking change for currently-working
schedules (any closure binding an opaque-state object), and two instances with
genuinely identical state *are* the same task, so sharing their mutex is
correct. The fallback is now covered by a test that locks the behaviour in and
documents the `->name()` requirement.

## Behaviour change for the docs lane (CHANGELOG/UPGRADE — NOT touched here)

> **Changed:** `withoutOverlapping()` mutex keys now distinguish tasks that close
> over (or are) different objects of the same class, based on the objects'
> state. Previously all such tasks shared one key and only the first ran per
> TTL. Tasks whose bound objects have no readable stable state (no properties,
> no `__toString`, not an enum/datetime) still share a key by class name and
> **must** use `->name()` to disambiguate. Identically-defined tasks built in
> different processes still share one key. (Audit #3 R1C-C1.)

Suggested release-note warning text: *"If you schedule closures over objects
in a loop (e.g. per-tenant tasks) without `->name()`, each task now correctly
gets its own mutex — previously only the first ran. If a bound object exposes
no readable state, give the task an explicit `->name()` or it will still share
a mutex with other tasks over objects of the same class."*

## Regression tests (new file `tests/unit/ScheduleMutexObjectIdentityTest.php`)

Fail-on-base proof (run **before** the fix, base `6c9cb12`): **8 tests, 5 failures**
— `testForeachLoopOverDifferentObjectsYieldsDistinctKeys`,
`testForeachLoopTasksAllRun` (only `1` ran, expected `1,2,3`),
`testArrayCallablesOnDifferentInstancesYieldDistinctKeys`,
`testObjectsWithDifferentPublicPropertiesYieldDistinctKeys`,
`testBoundEnumAndDatetimeValuesYieldDistinctKeys`. The other 3 passed on base
as expected (identical-state sharing, cross-process stability, stdClass fallback).

After the fix: **OK (8 tests, 15 assertions)**.

| Test | What it proves |
|---|---|
| `testForeachLoopOverDifferentObjectsYieldsDistinctKeys` | 3 distinct keys for `Counter(1/2/3)` closures from one loop source location (private state) |
| `testForeachLoopTasksAllRun` | behavioural: all 3 tenant-loop tasks run via `Schedule::run()` (file cache), not just the first |
| `testArrayCallablesOnDifferentInstancesYieldDistinctKeys` | `[Counter(1),'n']` vs `[Counter(2),'n']` distinct |
| `testObjectsWithDifferentPublicPropertiesYieldDistinctKeys` | tenants `acme`/`globex`/`initech` (public `$slug`) distinct |
| `testIdenticalObjectsShareKeyAcrossProcessesWithShiftedAllocation` | `FixtureCounter(5)` key identical plain vs 37-junk-allocation shifted, separate processes (R1C-N2 guarantee) |
| `testInstancesWithIdenticalStateShareKey` | two `Counter(7)` instances share one key (same state = same task) |
| `testBoundEnumAndDatetimeValuesYieldDistinctKeys` | `Colour::Red` vs `Colour::Blue` distinct |
| `testObjectWithNoReadableStateFallsBackToClassName` | two empty `stdClass` instances share a key — locks in the documented fallback + `->name()` requirement |

## Existing suites / gates

- Scheduler tests (`ScheduleMutexObjectIdentityTest` + `ScheduleMutexTest` +
  `ScheduleTest` + `ScheduleTraceDataTest`): **OK (32 tests, 64 assertions)** —
  includes the audit #2 R1C-N2 cross-process key-stability tests and the
  barrier-forced paired-simultaneous-run test.
- 20/20 exec-spawned paired-run check (audit-style, file driver, 200 ms task,
  fresh key per round, `/tmp/audit3-sched/pair-driver.php`):
  **exactly-once=20/20, doubles=0, zeros=0**.
- PHPStan level max on `ScheduleTask.php` + new test file: **[OK] No errors**.
- Full `tests/unit` suite: **3,898 tests, 8,603 assertions, 3 failures, 5 warnings,
  1 deprecation, 80 skipped** (`/tmp/audit3-sched/unit.log`, ~5.9 min). All 3 failures
  are pre-existing / unrelated to this lane (verified): the 2
  `UncoveredLinesMutationTest` throttle failures (`testThrottleFailOpenAlwaysPasses`,
  `testThrottleDisabledAlwaysPasses`, 429 vs 200) reproduce identically on base
  `6c9cb12` in the `audit-3round-3` worktree; `HttpSsrfTest::testRedirectChainToLoopbackBlocked`
  is the known live-network flake (Cloudflare 403 from the public redirector via
  the VM egress proxy — same flake the audit gate hit) and **passes on retry** in
  this worktree (1 test, 1 assertion, OK). No scheduler test fails.
- `php -l ScheduleTask.php`: clean.

## Files changed

- `ScheduleTask.php` (modified): `stableObjectIdentity()`,
  `readableObjectProperties()` (new); `stableValue()` threads a cycle-guard
  `$seen` set and delegates objects; `taskIdentity()` uses the new identity
  for array-callable targets and invokable-object tasks; docblocks updated on
  `withoutOverlapping()`, `stableStaticVars()`, `stableValue()`,
  `stableObjectIdentity()`, `readableObjectProperties()` (the old
  "objects contribute their class name" claim is gone).
- `tests/unit/ScheduleMutexObjectIdentityTest.php` (new, 8 tests).
- NOT touched: `CHANGELOG.md`, `UPGRADE.md` (docs lane owns them — behaviour
  change listed above for the coordinator).

## Failures / open items

- None in the lane's scope. Full `tests/unit`: 3 failures, all pre-existing /
  unrelated (2 throttle failures reproduce on base; 1 SSRF live-network flake
  passes on retry) — see above.
- Out of scope, unchanged: R1C-N3 (mutex never released) — the tenant-loop
  tasks still hold their (now distinct) mutexes for the TTL, as before.
