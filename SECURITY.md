# Security Policy

Last updated: 2026-12-10. This policy covers `sirosoft/core` (the SiroPHP
framework core). The application skeleton (`sirosoft/api`) inherits these
practices; report skeleton-specific issues the same way.

## Supported versions

| Version | Security fixes |
| ------- | -------------- |
| 1.6.x (latest) | ✅ |
| 1.5.x | ❌ — please upgrade |
| < 1.5 | ❌ — please upgrade |

Only the latest minor line receives security fixes. If you are on an older
line, upgrade to the latest 1.6.x release first; if the issue still
reproduces there, report it.

## Reporting a vulnerability

Please report privately — do not open a public issue for a suspected
vulnerability.

1. **Preferred:** GitHub private vulnerability reporting on this repository
   (Security tab → "Report a vulnerability"). It is enabled.
2. **Email:** founder@sirophp.com with subject `[security] <short summary>`.

Include: affected version, a minimal reproduction (route/code/config),
the impact you observed, and any suggested fix. Please do not exploit the
issue beyond what is needed to demonstrate it, and do not access other
people's data.

### What to expect

- Acknowledgement within **3 business days**.
- An initial severity assessment after triage; we will tell you whether we
  accept the report and the target fix window.
- Coordinated disclosure: we agree on a disclosure date with you, publish
  the fix in a patch release, and credit you in the advisory unless you ask
  not to be named.
- There is currently **no paid bug-bounty program**. Recognition is credit
  in the advisory and changelog.

Target fix windows after a report is accepted (best effort, severity is
assessed during triage): Critical (RCE, auth bypass, SQL injection with
data exfiltration) — emergency patch, target 7 days; High — target 14 days;
Medium/Low — next scheduled release. If we cannot meet a window we will say
so and explain why rather than going silent.

## Security practices in the framework (verifiable in this repository)

These are controls that exist in the code today — not a certification, and
not a substitute for reviewing your own application:

- **Zero runtime dependencies** in core beyond PHP and its extensions, so
  the supply-chain surface of a fresh install is the framework itself.
- **Strict validation:** unknown validator rule names throw
  `InvalidArgumentException` instead of silently passing
  (`Validator.php`), so a typo in a rule cannot quietly disable a check.
- **Authentication:** JWT (HS256) with constant-time signature comparison
  (`hash_equals`); signing secrets shorter than 32 characters or matching
  known placeholders are rejected (`Auth/JWT.php`). Generated auth hashes
  passwords with bcrypt cost 12. API keys are stored hashed, not in plain
  text.
- **Rate limiting:** per-route throttle middleware sends `Retry-After`
  (including on successful responses, so clients can pace themselves) and
  returns 429 when the limit is exceeded (`Middleware/ThrottleMiddleware.php`).
- **Mass assignment:** models use an explicit `$fillable` allowlist;
  attributes outside it are discarded (with a debug-mode warning).
- **Database access:** queries go through PDO prepared statements with
  bound parameters.
- **CSRF / security headers:** CSRF token middleware and a CSP middleware
  that also sets `X-Content-Type-Options: nosniff`,
  `X-Frame-Options: DENY` and HSTS are included
  (`Middleware/CsrfMiddleware.php`, `Middleware/CspMiddleware.php`).
  They are opt-in per route/app — enabling them is part of deploying
  securely.
- **Trace/log redaction:** every trace field passes one field-aware gate
  (`Logger::sanitizeTraceData()`) before writing, and stored traces are
  re-redacted when CLI commands display, export or replay them.
  Sensitive keys are redacted recursively in JSON, form-encoded and XML
  bodies; headers match token-based (`secret`/`token`/`key` catch custom
  headers such as `X-Custom-Secret`); token-shaped secrets are also
  caught with no key context in URL path segments, exception messages,
  SQL literals, user agents and neutral-key body echoes. Ordinary slugs,
  numeric ids and UUIDs survive for debugging. Redaction is still a
  safety net, not a guarantee: a short or word-shaped secret with no
  sensitive key around it cannot be recognised — never put secrets in
  URLs or custom fields and expect them to be caught.
- **Replay safety:** `log:replay` supports `--dry-run`, `--diff` and
  `--safe`; in a production environment it auto-switches to dry-run and
  requires explicit confirmation before executing a replayed request.
- **Config hygiene:** `php siro env:check` validates required environment
  values (including JWT secret strength) without printing secret values.
- **Static analysis gate:** PHPStan at level max is part of the release
  gate for framework changes.

## Known limitations (honest status, 2026-12-10)

- No independent third-party penetration test has been run recently, and
  there is **no current OWASP ASVS coverage claim**: an earlier internal
  self-assessment figure was withdrawn until a public rubric with tests
  exists. Do not describe SiroPHP as penetration-tested or ASVS-certified.
- The `Ai/` track is **EXPERIMENTAL**; its Gemini and Anthropic provider
  integrations have not been live-verified and have not had a dedicated
  security review. Treat AI-generated output as untrusted input.
- Dependency-review CI is configured but only becomes an effective gate
  once the repository dependency graph is enabled in GitHub settings.
- Debug/trace features are for development and controlled diagnostics.
  Keep `APP_DEBUG=false` in production; trace files can contain request
  context even after redaction.

## Secure deployment checklist

```env
APP_ENV=production
APP_DEBUG=false
JWT_SECRET=<at least 32 random characters, not a placeholder>
```

- Serve over HTTPS only; set HSTS at the web server or via the CSP
  middleware.
- Enable CSRF protection on state-changing browser routes and throttling
  on auth endpoints (e.g. `->throttle(5, 1)` on login).
- Run `php siro env:check` after changing configuration.
- Keep `sirosoft/core` updated (`composer update sirosoft/core`) and run
  `composer audit` for your application's own dependencies.
- Restrict filesystem permissions for `.env`, storage and log directories.

## Advisories

Published advisories live at
https://github.com/SiroSoft/siro-core/security/advisories
