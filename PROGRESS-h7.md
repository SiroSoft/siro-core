# PROGRESS — Lane H7: make:lang path traversal

Branch: `fix/audit-h7` (base `4543a46`, PR #114 merged)
Worktree: `~/workspace/framework-review/work/v1.6.0/audit-fix/h7`

## Finding
`Commands/MakeLangCommand.php:30-31,41-52` — `$locale` and `$name` were used raw in the
`storage/lang/{locale}/{name}.php` path. `make:lang .. ../../../r3b-pwned` exited 0 and
created a file outside the project. Bounded: fixed stub content; overwriting an existing
file was gated by `confirmOverwrite()` (defaults "no" on EOF/non-TTY) — so arbitrary file
CREATION anywhere writable, not arbitrary overwrite.

## Steps
- [x] Read MakeLangCommand + CommandSupport (studly pattern) + sibling make:* generators
- [x] Sibling audit: every other make:* sanitizes (studly() or explicit preg_replace strip):
  MakeController/Model/Event/Factory/Job/Listener/Mail/Middleware/Observer/Repository/
  Request/Resource/Rule/Seeder/Service/Tool/Webhook/Agent/Crud via studly(); MakeMigration
  via normalizeName(); MakeTest via preg_replace strip. MakeApiKey: name goes to DB, not a
  path. MakeOpenApi/MakePostman: `--output=` is an intentional user-chosen output path
  (documented feature, not a name) — NOT changed, reported only. MakeLang was the only
  clear same-bug case.
- [x] Reproduced on base commit (CLI runner /tmp/audit-h7-repro/run.php, base path
  /tmp/audit-h7-repro/proj): `make:lang .. ../../../r3b-pwned` → exit 0, file created at
  /tmp/r3b-pwned.php (outside the project). Cleaned up.
- [x] Fix applied to Commands/MakeLangCommand.php:
  - allowlist validation `^[A-Za-z0-9_-]+$` on both `$locale` and `$name`, before any
    mkdir/write; non-zero exit + clear error on rejection
  - realpath containment check (defence in depth): resolved lang dir must stay under
    storage/lang/
  - private `isSafeLangSegment()` helper
- [x] Regression tests added to tests/unit/MakeCommandsTest.php (16 new tests):
  testMakeLangRejectsAuditTraversal (exact audit args + sibling outside-dir target),
  testMakeLangRejectsTraversalVariants (10 variants incl. NUL, backslash, dot, space),
  testMakeLangAcceptsLegitimateNames (en, pt-BR, zh_CN, custom_name, my-messages)
- [x] Fail-before verified: with the fix stashed, new tests fail 10 + 1 error (the
  pre-fix run also created /r3b-pwned.php at filesystem root — removed afterwards).
  With the fix: 17/17 MakeLang tests pass.
- [x] Verify: tests/unit/MakeCommandsTest.php 43/43 OK; tests/cli/MakeCommandsTest.php
  39/39 OK; tests/unit/EnvLangServeMutationTest.php 13/13 OK; PHPStan level max on
  touched files: no errors; phpcs on touched files: clean.
- [x] Committed + REPORT-h7.md written.
