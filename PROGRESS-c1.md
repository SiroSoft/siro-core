# C1 — Alicloud metadata reachable via encoded IP literals — PROGRESS

Branch: `fix/audit-c1` (base `4543a46`, PR #114 merged). Worktree: `~/workspace/framework-review/work/v1.6.0/audit-fix/c1`.

## Finding (audit round 3, CRITICAL)
- `Http::validateUrl()` checks `BLOCKED_HOSTS` against the raw host string BEFORE numeric-literal parsing, and `isPrivateIp('100.100.100.200')` is false (`100.64.0.0/10` CGNAT missing from `PRIVATE_CIDR`; `169.254.0.0/16` also missing).
- Proven: `parseNumericIpLiteral('0x646464c8')` → `'100.100.100.200'`, `isPrivateIp` → false.
- Literal dotted forms of both metadata IPs ARE blocked (already in `BLOCKED_HOSTS`); only encoded forms escape.

## Plan
1. Reproduce on base commit (reflection + live fetch attempt).
2. Fix `Http.php`:
   - (a) add `100.64.0.0/10` and `169.254.0.0/16` to `PRIVATE_CIDR`, and make `isPrivateIp()` actually consult `PRIVATE_CIDR` for IPv4 (today the IPv4 path only uses `filter_var` flags; the IPv6 path is the only one that loops the list).
   - (b) in `validateUrl()`, canonicalize the host via `parseNumericIpLiteral()` (falls back to lowercased, trailing-dot-stripped host) BEFORE the `BLOCKED_HOSTS` check, so the check runs before the `allowPrivateIp` early return and catches hex/decimal/octal/trailing-dot forms.
3. Regression tests in `tests/unit/HttpSsrfTest.php` + new mock-server redirect routes: direct + redirect, `get` + `stream`, hex/decimal/octal/trailing-dot forms of BOTH metadata IPs. Redirect tests run against the LOCAL mock server (no public redirector flake).
4. Fail-before verification: stash the `Http.php` fix, run new tests (must FAIL), restore.
5. Verify: full `HttpSsrfTest`, PHPStan max + phpcs on touched files, audit reproduction re-run.
6. Commit on `fix/audit-c1`. No push / PR / merge / tag.

## Steps
- [x] Step 0 — explored `Http.php` (`validateUrl` L101, `PRIVATE_CIDR` L45, `isPrivateIp` L224), `HttpSsrfTest.php`, `ssrf-mock-server.php`.
- [x] Step 1 — reproduce on base. CONFIRMED: `isPrivateIp('100.100.100.200')` false, all 6 Alicloud encoded forms PASS `validateUrl()`, live `Http::get('http://0x646464c8:9/x')` → `HTTP request failed: Empty reply from server` (request actually attempted, proxy replied). AWS encoded forms were blocked only incidentally via `filter_var` NO_RES_RANGE, not via BLOCKED_HOSTS.
- [x] Step 2 — implement fix. `Http.php`: (a) `PRIVATE_CIDR` += `100.64.0.0/10`, `169.254.0.0/16`; (b) new `ipInCidr()` helper, `isPrivateIp()` now consults `PRIVATE_CIDR` for IPv4 too (was IPv6-only; IPv4 relied on `filter_var` flags, which miss CGNAT); (c) `validateUrl()` canonicalizes host via `parseNumericIpLiteral()` (fallback: lowercased, trailing-dot-stripped) BEFORE the `BLOCKED_HOSTS` check, so the check runs before the `allowPrivateIp` early return. Repro re-run: all 11 encoded/trailing-dot forms BLOCKED, `isPrivateIp('100.100.100.200')` true, `8.8.8.8` still false, live `Http::get` → `SSRF blocked: target host is blocked`.
- [x] Step 3 — add regression tests + fixture routes. `HttpSsrfTest.php` +41 tests: 16-form metadata provider × `get` and × `get`+`allowPrivateIp(true)`, 2 stream tests, `testIsPrivateIpCoversCgnatAndLinkLocal` (incl. CGNAT/link-local boundary cases 100.128.0.1 / 169.253.255.255 false), 5 numeric-literal parser rows, 6 local redirect tests (`get` hex/dec/octal/AWS-hex, 2-hop chain, `stream`). Fixture: 5 new routes (`/redir-301-meta-ali-hex|dec|oct`, `/redir-301-meta-aws-hex`, `/redir-chain-meta`).
- [x] Step 4 — fail-before check. `git stash push Http.php` → new tests: 30/41 FAIL on base (all 16 allowPrivateIp rows, all 6 redirect tests, isPrivateIp test, 7 Alicloud direct rows — incl. live 'Empty reply from server' proving the request was attempted). 11 pass on base: the AWS direct-form rows, already blocked incidentally via `filter_var` NO_RES_RANGE. Fix restored via `git stash pop`.
- [x] Step 5 — full verification. `HttpSsrfTest` 114/114 OK (200 assertions, 0 skipped). `HttpTest`+`HttpEncodeBodyTest` alongside: 150 tests OK, 32 skipped (all pre-existing live-network skips in `HttpTest`, none in `HttpSsrfTest`). PHPStan max on touched files: OK, no errors (after fixing a `string|null` destructure nit in `ipInCidr`). phpcs: 0 errors, 1 WARNING — pre-existing 130-char `testRedirectMethodAndBody` signature line (present on base at old line 198; none of my added lines exceed 120). Repro re-run: all encoded forms BLOCKED, live `Http::get` → `SSRF blocked: target host is blocked`.
- [x] Step 6 — write REPORT-c1.md, commit.
