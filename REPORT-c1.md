# C1 — SSRF: Alicloud metadata reachable via encoded IP literals — CLOSING REPORT

Branch: `fix/audit-c1` (base `4543a46`, PR #114 merged). No push / PR / merge / tag (per task).

## Finding (audit round 3, CRITICAL)
`Http::validateUrl()` checked `BLOCKED_HOSTS` against the raw host string before
numeric-literal parsing, and `isPrivateIp('100.100.100.200')` was false
(`100.64.0.0/10` CGNAT missing from `PRIVATE_CIDR`; `169.254.0.0/16` also
missing). Proven by the audit: `parseNumericIpLiteral('0x646464c8')` →
`'100.100.100.200'`, `isPrivateIp` → false. Literal dotted forms of both
metadata IPs were already blocked; only encoded forms escaped.

## Reproduction on base (confirmed before fixing)
- `isPrivateIp('100.100.100.200')` → false; `isPrivateIp('100.64.0.1')` → false.
- All 6 Alicloud encoded forms PASS `validateUrl()` (hex `0x646464c8`,
  decimal `1684301000`, octal `014431062310`, dotted-octal
  `0144.0144.0144.0310`, trailing-dot `100.100.100.200.`, short form
  `100.100.25800`).
- Live `Http::get('http://0x646464c8:9/x')` → `HTTP request failed: Empty reply
  from server` — the request was actually attempted (egress proxy replied),
  not blocked.
- AWS encoded forms were blocked only incidentally via `filter_var`
  NO_RES_RANGE, not via `BLOCKED_HOSTS` — and not at all when
  `allowPrivateIp(true)` (early return skips the range check).

## Fix — `Http.php` (root cause, both parts)
1. `PRIVATE_CIDR` += `100.64.0.0/10` (CGNAT, RFC 6598 — Alicloud metadata)
   and `169.254.0.0/16` (link-local, RFC 3927 — AWS/GCP/Azure metadata).
2. New `ipInCidr()` helper; `isPrivateIp()` now consults `PRIVATE_CIDR` for
   IPv4 too. Previously the IPv4 path relied solely on `filter_var`'s
   `NO_PRIV_RANGE` / `NO_RES_RANGE` flags (the list was looped only in the
   IPv6 branch), and those flags do not cover CGNAT. The `filter_var`
   fallback is kept for reserved ranges not in the list (e.g. `0.0.0.0/8`).
3. `validateUrl()` canonicalizes the host via `parseNumericIpLiteral()`
   (fallback: lowercased, trailing-dot-stripped host) BEFORE the
   `BLOCKED_HOSTS` check, so hex/decimal/octal/short/trailing-dot forms are
   compared as their canonical dotted quad — and the check still runs before
   the `allowPrivateIp()` early return, so metadata stays blocked even for
   opted-in callers.
- Redirect re-validation behaviour untouched (`request()` / `stream()` still
  validate every hop); no existing block weakened (loopback literals,
  `169.254.169.254` in all forms, private ranges all still blocked).

## Regression tests — `tests/unit/HttpSsrfTest.php` (+41 tests), `tests/fixtures/ssrf-mock-server.php` (+5 routes)
- `metadataLiteralProvider` (16 forms: 8 Alicloud + 8 AWS — hex, decimal,
  octal single, dotted octal, literal, trailing-dot, two short forms each)
  × `testMetadataLiteralFormsBlocked` (`Http::get`) and
  × `testMetadataLiteralFormsBlockedWhenPrivateIpAllowed` (`allowPrivateIp(true)`).
- `testStreamMetadataLiteralBlocked` + `...WhenPrivateIpAllowed` (`Http::stream`).
- `testIsPrivateIpCoversCgnatAndLinkLocal` (reflection; incl. boundaries:
  `100.127.255.255` true / `100.128.0.1` false, `169.254.0.1` true /
  `169.253.255.255` false; `8.8.8.8` false; `::1`/`fc00::1` true).
- 5 new `numericLiteralCases` rows (Alicloud hex/decimal/octal/short forms).
- 6 local redirect tests against the mock server (no internet needed):
  `get` 301 hex / decimal / octal (Alicloud), 301 AWS-hex, 2-hop chain
  (`/redir-chain-meta` → `/redir-301-meta-ali-hex`), `stream` 301 hex —
  all with `allowPrivateIp(true)` (needed to reach the mock server, and
  proving the canonical `BLOCKED_HOSTS` check fires despite the opt-in).

## Verification
- **Fail-before** (`git stash push Http.php`, tests kept): 30/41 new tests
  FAIL on base — all 16 allowPrivateIp rows, all 6 redirect tests, the
  isPrivateIp test, 7 Alicloud direct rows (redirect rows fail with
  `Empty reply from server`, i.e. the metadata IP was actually attempted).
  The 11 that pass on base are the AWS direct-form rows, already blocked
  incidentally via `filter_var` NO_RES_RANGE. Fix restored with `git stash pop`.
- **Full `HttpSsrfTest`**: 114 tests, 200 assertions — OK, 0 skipped.
- **`HttpTest` + `HttpEncodeBodyTest` alongside**: 150 tests OK, 32 skipped —
  all pre-existing live-network skips in `HttpTest`; none in `HttpSsrfTest`.
- **PHPStan level max** on the 3 touched files: OK, no errors (one
  `string|null` destructure nit in `ipInCidr` fixed during verification).
- **phpcs** on the 3 touched files: 0 errors, 1 WARNING — the 130-char
  `testRedirectMethodAndBody` signature line, pre-existing on the base
  commit (verified against `HEAD:tests/unit/HttpSsrfTest.php`); none of my
  added lines exceed 120 chars. Left untouched as out of scope.
- **Audit reproduction re-run** (`/tmp/audit-c1-repro.php`): `isPrivateIp`
  now true for `100.100.100.200` / `100.64.0.1`, false for `8.8.8.8`; all 11
  encoded/trailing-dot forms BLOCKED; live `Http::get('http://0x646464c8:9/x')`
  → `SSRF blocked: target host is blocked`.

## Files changed
- `Http.php` (+73/−21): `PRIVATE_CIDR` additions, canonical `BLOCKED_HOSTS`
  check in `validateUrl()`, `isPrivateIp()` rework + `ipInCidr()` helper.
- `tests/unit/HttpSsrfTest.php` (+181): 41 new tests, class-docblock note.
- `tests/fixtures/ssrf-mock-server.php` (+12): 5 metadata-redirect routes.
- `PROGRESS-c1.md`, `REPORT-c1.md` (this file).

## Open items
- None for C1. The one phpcs warning is pre-existing and unrelated.
- Note for the audit follow-up: a DNS hostname that *resolves* to a metadata
  IP is now blocked by the range check when private IPs are not allowed; with
  `allowPrivateIp(true)` it would be permitted (explicit opt-in, same as any
  private target) — the literal/canonical `BLOCKED_HOSTS` check covers only
  literal hosts. That matches the task scope and the existing opt-in contract.
