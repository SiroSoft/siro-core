# REPORT — Lane H7: make:lang path traversal (HIGH)

Branch: `fix/audit-h7` (base `4543a46`, PR #114 merged)
Worktree: `~/workspace/framework-review/work/v1.6.0/audit-fix/h7`
Status: DONE, committed, NOT pushed (per lane instructions — no push/PR/merge/tag).

## Finding
`Commands/MakeLangCommand.php` interpolated the raw `$locale` and `$name` arguments into
the `storage/lang/{locale}/{name}.php` path. `make:lang .. ../../../r3b-pwned` exited 0
and created a file outside the project (reproduced on the base commit: file landed at
`/tmp/r3b-pwned.php` from a project in `/tmp/audit-h7-repro/proj`; the fail-before test
run later even wrote `/r3b-pwned.php` at filesystem root — both removed). Bounded as the
audit noted: content is a fixed stub, and overwriting an existing file is gated by
`confirmOverwrite()` (defaults "no" on EOF/non-TTY), so the impact was arbitrary file
CREATION anywhere writable, not arbitrary overwrite.

## Fix (root cause)
`Commands/MakeLangCommand.php` (+43/−3):
- Allowlist validation `^[A-Za-z0-9_-]+$` on both args, checked before any `mkdir` /
  write, via a new private `isSafeLangSegment()`. Rejects `.`, `/`, `\`, NUL, spaces and
  everything else that could move the path. Invalid input exits 1 with a clear error
  (`Invalid locale: use only letters, digits, "-" and "_".` / same for filename, each
  with a usage example). The offending value is deliberately not echoed (avoids
  control-character/terminal-escape injection in the message).
- Realpath containment check as defence in depth: after creating the locale dir, the
  resolved dir must be `storage/lang/` itself or under it; otherwise refuse with exit 1.

## Sibling-generator audit
Every other `make:*` generator already sanitizes: studly() in MakeController/Model/Event/
Factory/Job/Listener/Mail/Middleware/Observer/Repository/Request/Resource/Rule/Seeder/
Service/Tool/Webhook/Agent/Crud; `normalizeName()` in MakeMigration; a preg_replace strip
in MakeTest. MakeApiKey's name goes to the DB, not a path. MakeOpenApi/MakePostman take
an intentional user-chosen `--output=` path (documented feature, not a generated name) —
left unchanged, flagged here for awareness, not a same-bug case. MakeLang was the only
clear same-bug case; no other generator was changed.

## Regression tests
`tests/unit/MakeCommandsTest.php` (+92 lines, 16 new tests):
- `testMakeLangRejectsAuditTraversal` — the audit's exact attempt
  (`['..', '../../../r3b-pwned']`) exits non-zero with an "Invalid locale" error; plus a
  same-shape attempt aimed at a real sibling directory outside the project, asserting
  no file is created there (or inside the project).
- `testMakeLangRejectsTraversalVariants` (10 cases via data provider): locale `..`,
  `en/../../evil`, `en.evil`, `en\0evil`; name `..`, `../../evil`, `foo/bar`, `foo.bar`,
  `foo\bar`, `foo bar` — all exit non-zero, no `storage/lang/en` dir created.
- `testMakeLangAcceptsLegitimateNames` (5 cases): `en/messages`, `pt-BR/messages`,
  `zh_CN/validation`, `vi/custom_name`, `fr/my-messages` — all exit 0 and produce valid
  PHP lang files.

Fail-before verified: with only the command fix stashed (`git stash push
Commands/MakeLangCommand.php`), the new tests fail — 10 failures + 1 error out of 17
MakeLang tests (the NUL case errored pre-fix because `mkdir` on a NUL path throws a
ValueError; the fix also closes that path). With the fix restored: 17/17 pass.

## Verification (all on the fixed head)
- `vendor/bin/phpunit tests/unit/MakeCommandsTest.php --no-coverage` — OK (43 tests, 94 assertions)
- `vendor/bin/phpunit tests/cli/MakeCommandsTest.php --no-coverage` — OK (39 tests, 189 assertions)
- `vendor/bin/phpunit tests/unit/EnvLangServeMutationTest.php --no-coverage` — OK (13 tests, 24 assertions)
- `vendor/bin/phpstan analyse Commands/MakeLangCommand.php tests/unit/MakeCommandsTest.php --level=max` — [OK] No errors
- `vendor/bin/phpcs Commands/MakeLangCommand.php tests/unit/MakeCommandsTest.php` — clean
- Manual CLI check: `make:lang .. ../../../r3b-pwned` → exit 1, no file; `make:lang pt-BR
  validation` and `make:lang zh_CN messages` → exit 0, files under `storage/lang/`.

## Files changed
- `Commands/MakeLangCommand.php` (+43/−3)
- `tests/unit/MakeCommandsTest.php` (+92)
- `PROGRESS-h7.md`, `REPORT-h7.md` (lane docs, committed with the fix)

## Open items
- None for H7. Commit `3c9451e` on `fix/audit-h7`; not pushed (per lane instructions).
- Follow-up suggestion (out of scope): MakeOpenApi/MakePostman `--output=` is an
  intentional user-chosen path; confining it to the project would be a separate decision.
