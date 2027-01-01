# Changelog — siro-core

## v1.6.8 (2027-01-01)

Patch release on the v1.6.x line (cherry-picked from main: #153, #154, #155, #157, #158, #156). No breaking changes; the v2.0.0 breaking changes remain unreleased on main.

### Security
- **Trusted-proxy CIDR + X-Forwarded-For spoofing (fixed):** `APP_TRUSTED_PROXIES` CIDR entries (e.g. `172.16.0.0/12`, as documented in the skeleton `.env.example`) were silently dropped by an exact-IP check, so only `127.0.0.1` was ever trusted and apps behind a Docker/LAN proxy saw the proxy IP as every client. CIDR ranges (IPv4 + IPv6) are now honoured, and `X-Forwarded-For` is resolved from the rightmost untrusted entry instead of the leftmost — a client sending its own XFF header through a trusted proxy can no longer spoof its IP for throttle/audit identity. Attack tests: `TrustedProxyCidrTest`. Note: with CIDR now effective, keep `APP_TRUSTED_PROXIES` as narrow as your real proxy hop; do not trust whole private ranges unless every host in them is a proxy you control.

### Added
- **`TRACE_SAMPLE_RATE` sampling switch:** production `TRACE_ENABLED` previously traced every request at full fidelity (~21% throughput cost, measured 2026-12-31). `TRACE_SAMPLE_RATE` (default `1.0`, clamped to `[0, 1]`, non-numeric falls back to `1.0`) now samples per request — sampled-out requests skip body/query capture, 5xx responses still write a basic trace, and local debug always traces fully. Pinned by `TraceSamplerTest`; see `docs/LOGGER.md`.

### Fixed
- **Trace retention cleanup ran on every request:** the in-process "already cleaned" flag does not survive a request under php -S / FPM, so `cleanOldTraces()` (and `cleanOldLogs()`) globbed and stat'ed the entire trace tree per request. Measured 2026-12-31 on a production-mode skeleton app: with ~2.3k trace files, `TRACE_ENABLED=true` collapsed a mixed workload from ~155 to ~23 req/s. Cleanup is now throttled across processes by a marker file to once per `LOG_CLEAN_INTERVAL_SECONDS` (default 3600; `0` restores per-write cleanup). After the fix the same workload measured 149.1 vs 189.6 req/s trace on/off (~21% cost for full-fidelity tracing; loaded host, same-session comparison — see `docs/LOGGER.md`). Pinned by `LoggerCleanupThrottleTest`.

### Changed
- Public contact email synced to `founder@sirophp.com` (CODE_OF_CONDUCT, SECURITY, docs/SECURITY, and `composer.json` `support.email`) (#153).
- Docs: `Env::get()` precedence (`$_ENV` > `getenv()` > default) and a hermetic env swap/restore helper for tests documented in `docs/TESTING.md` and `UPGRADE.md` (#154, #98).
- Docs: absolute fastest/most-secure claims softened and the stale 328K req/s table dropped (#158).

## v1.6.7 (2026-12-24)

Security patch release (audit 2026-12-24, findings F1 + F2 template).

### Security
- **F1 — arbitrary file deletion via unbooted Storage (fixed):** `Storage` was never booted by `App`/`Console`, and `Storage::localPath()` fell back to the process working directory as the allowed root, so a stored path such as `.env`, `storage/app/database.sqlite` (CWD = project root under `siro serve`) or `index.php` (CWD = `public/` under CGI) could be unlinked through any feature deleting a user-controlled stored path. `App::boot()` and `Console` now boot Storage with the explicit base path; `Storage::boot(?string $basePath = null)` resolves base from the argument or `SIRO_BASE_PATH`/`BASE_PATH` and **throws** for the local driver when no base is known — there is no CWD fallback. `localPath()` rejects absolute paths, `..` segments, backslashes and null bytes, and confines via realpath + trailing-separator prefix (symlink and sibling-prefix escapes refused). `Storage::delete()` additionally refuses `.env*` and `*.sqlite{,-wal,-shm,-journal}` even inside the managed root, and `STORAGE_PATH` values resolving to the project root or above are rejected at boot. `reset()` now clears boot state. Upgrade note: code calling `Storage::boot()` with no argument and no base-path constant must pass the base path (apps booted through `App`/`Console` need no change); set `STORAGE_PATH=storage/app/uploads` to keep managed files separate from the SQLite database. Regression matrix: `StorageSecurityF1Test`.
- **F2 (make:auth template):** generated logout/password-reset only bumped `token_version`; outstanding refresh tokens could still rotate into a fresh pair. Template logout and password reset now revoke all refresh tokens, and `verifyAndRotate` refuses refresh tokens minted at an older `token_version` (`MakeAuthTemplateRevocationTest`).

### Added
- Reproducible lightweight + small-hosting benchmarks: `scripts/bench-light.php` (`composer bench:light`, fresh `--no-dev` installs of SiroPHP/Laravel/Slim/Symfony/API Platform/Yii measuring direct deps, total packages, vendor size, Packagist dist size, probe RSS) and `scripts/bench-small-host.php` (`composer bench:small-host`, 1-CPU-pinned mixed workload 60% CRUD / 30% auth-me / 10% bcrypt login with peak-RSS sampling). First recorded run 10 Dec 2026 with raw logs in `docs/bench-logs/`; results and caveats in `BENCHMARK.md`, tuning guide in `docs/SMALL-HOSTING.md`. No ranking claimed: API Platform/Yii small-host throughput not measured yet and the bench host was loaded.

### Added
- `Validator` now supports the Laravel-style rule names consumers actually use (issue #134): `bool` (alias of `boolean`, identical semantics), `size:N` (exact equality — numeric values/numeric strings by value, non-numeric strings by trimmed length, arrays by element count, valid uploaded files by ceil KB; the same uniform measurement as `min`/`max`, so `'123'` has size 123, not length 3) and `date_format:FMT` (strict parse under the given PHP date format with exact round-trip; a wrong-format value is a validation failure, not an exception). A missing/invalid parameter for `size`/`date_format` throws `InvalidArgumentException` (programmer error in the rule string; both names previously threw as unknown rules, so this is not a regression). The strictness shipped in 1.6.2/1.6.3 is unchanged: genuinely unknown rule names still throw, and `array`/`string`/`boolean`/`image` remain enforced — both are now documented as an explicit upgrade note in `docs/VALIDATION.md` and `UPGRADE.md`, since the 1.6.3 release notes did not call the behaviour change out.

### Fixed
- **Trace/log redaction canary gate (P0):** a 27-position canary run found token-shaped secrets leaking verbatim in URL path segments, exception messages, interpolated SQL literals, user agents, custom secret headers (`X-Custom-Secret`) and neutral-key response echoes. `Logger::trace()` now runs every field through the new field-aware `Logger::sanitizeTraceData()` gate (path/user-agent/headers/bodies/query/exception/SQL/outbound/custom fields), headers match token-based (`secret`/`token`/`key`/`signature`/…), a token-shaped detector catches bare secrets with no `key=` context while slugs/numeric ids/UUIDs/class names survive, SQL bindings are dropped from traces, `TraceData` no longer keeps an auth-header prefix, outbound URLs redact token-shaped segments, and CLI trace readers (`log:trace`/`log:replay`/`log:export`/`log:tail`/`log:top`/`debug:last`/`api:why`/`db:why`) re-redact stored traces so old files do not re-leak on display. `log:trace` now also shows the (redacted) exception and outbound HTTP calls it previously hid. Pinned by `LoggerCanaryRedactionTest` (40+ positions on disk + form/XML + legacy-trace CLI output + DX keeps).
- DX dogfood 1.6.3 (#136): `key:generate` no longer refuses on the first run in a fresh app. The production guard now only protects an existing real secret — the shipped `.env.example` placeholder (read from `.env` or loaded into the process env by the bootstrap) never counts as a key, and `APP_ENV` is read from the `.env` file when the process env does not define it (the bootstrap ran before `.env` was copied from the example, so it used to default to production and refuse). Outside production a re-run with a real secret still prints `JWT_SECRET already exists, skipped.` and exits 0; production with a real secret still refuses without `--force`.
- DX dogfood 1.6.3 (#135): `make:crud` refuses (exit 1, nothing written) when `routes/api.php` already serves the resource with hand-written routes — injecting duplicates used to shadow the shipped `products` resource (GET became public, POST with an admin token 403'd); `--force` only overwrites generator-owned files/routes. It also no longer generates a duplicate `create_{table}_table` migration on re-runs, writes the generated feature test into the directory the project's phpunit config actually scans (skeleton: `tests/feature`, so the printed `--testsuite=Feature` command no longer runs 0 tests with exit 0), and generated model/service/repository/resource code now carries PHPStan-max types (iterable value types, paginate shape, concrete model returns).
- `env:check` no longer prints secret values (presence + length only) and strips inline comments/quotes when parsing `.env`, so displayed values match the runtime values; the placeholder check also catches the hyphenated `change-this…` shipped placeholder.
- `withCount()` silently dropped every count: `ModelQueryBuilder::loadCountsIntoModels()` wrote via `Model::setAttribute()`, which discards non-fillable keys, so `*_count` never landed on any model with non-empty `$fillable` (existing tests only asserted row counts, never the value). Counts are now written via the new `Model::setInternalAttribute()`, which bypasses `$fillable`/mutators and mirrors the value into `$original` for existing models, so `save()` never tries to persist a `*_count` column. Also fixed in the same method: an explicit alias is now the attribute name as documented — `withCount('pets as pet_count')` yields `pet_count`, not `pet_count_count`.
- `JoinClause::where()` emitted broken SQL: it stored literal `?` placeholders with bindings that were never substituted (`ON … AND ? = ?`, silently returning 0 rows). `where()`/`orWhere()` (new, symmetric with `on()`/`orOn()`) now compare a column against a bound value; `JoinClause::compileWithBindings()` assigns unique named placeholders (`:join_N`) and `SqlCompiler::compileJoinsWithBindings()` (new; `compileJoins()` delegates to it) threads them into `buildSelectQuery()`/`buildCountQuery()`/`buildAggregateQuery()` ahead of the WHERE bindings. `where()` now accepts any value type (`mixed`), not just strings.
- `Blueprint::foreignId()` compiled to `VARCHAR(36)` on MySQL/PostgreSQL and `TEXT` on SQLite, so a foreign key against `id()` failed on MySQL with error 3780 (incompatible columns). It now compiles to `BIGINT UNSIGNED` (MySQL), `BIGINT` (PostgreSQL), `INTEGER` (SQLite), matching `id()` on each driver.
- `QueryBuilder::upsert($data, $update)` used `$update` as BOTH the SQLite/PostgreSQL `ON CONFLICT` target and the `SET` columns, so a value-changing upsert was impossible unless all updated columns were jointly unique (SQLite: `ON CONFLICT clause does not match any PRIMARY KEY or UNIQUE constraint`). New optional third parameter `upsert($data, $update, $conflict = null)` separates the two; when omitted it defaults to `$update`, preserving the previous behaviour. MySQL ignores the third parameter (it resolves conflicts from its unique keys).
- Coverage round (4 Dec 2026, PRs #125–#128): **statements 75.55% → 83.91% (23,934/28,524), methods 63.22% → 76.23% (1,771/2,323), classes 17.92% → 35.45% (89/251)** — the v1.0 target of statements ≥80% is now met. 823 new behavior tests (24,158 tests / 48,298 assertions total, 0 failures); `COVERAGE.md` re-measured on the final tree, README/ONBOARDING/KNOWN_ISSUES test-count pins updated. No coverage config exclusions, no assertion-free tests, no code deleted to shrink the denominator.
- `Schema::renameColumn()` on MySQL emitted `CHANGE old new` with no column definition, so every MySQL rename failed with 1064. It now reads the column definition via `SHOW COLUMNS` (`mysqlColumnDefinition()`, incl. `DEFAULT_GENERATED` extra handling).
- `SmtpMailProvider` STARTTLS was always broken on PHP 8.4: `stream_socket_enable_crypto()` was passed the SSL context as the 4th argument (it expects a session stream) → TypeError caught → every STARTTLS delivery silently failed. Verify options are now applied to the socket's own context.
- Relation fixes (5, each exposed by a new test): `BelongsToMany::query()` dropped `related.*` when `withPivot()` was used; `ModelQueryBuilder::buildRelationCondition()` used the pivot's `relatedKey` as the outer column; `whereDoesntHave()`/`orWhereDoesntHave()` dropped subquery bindings when negating; `buildNestedExists()` used `toSql()` (drops bindings) instead of `toCompiled()`; `EagerLoader::loadMorphTo()` keyed owners by id alone (morph-type collisions).
- `MigrateFresh`/`MigrateReset`/`MigrationBaseCommand` had a dead `catch (\PDOException)` — `Database::connection()` throws `DB\DatabaseConnectionException` (a RuntimeException) — widened to `\Throwable`; `DatabaseCommand::initMySQLOfficial()`/`initMysql()` warned when `.env` and `.env.example` were both missing — guarded with `is_file()`.
- Commands bug-fix round (4 Dec 2026, Lane 4): relative SQLite `database` paths in `db:health`/`db:check`/`db:stats`/`db:optimize`/`db:backup` are now resolved against the project root before `Database::configure()` — previously PDO opened them relative to the process CWD, so a skeleton app run from another directory silently connected to a different database than the one the command reported on (new `resolveDatabaseConfig()` in each command; MySQL configs and `:memory:` pass through unchanged). `log:tail --follow` no longer misses traces created in the same second as the newest file seen at startup — the follow loop now tracks seen files by path (mtime + size + printed) instead of a strict `mtime > $lastSeen` threshold, and never re-prints. `MigrateStatusCommand` had the same dead `catch (\PDOException)` as the migrate commands Lane A fixed — widened to `\Throwable`, so a refused connection prints the guidance and exits 1 instead of escaping as an uncaught exception. All three proven by failing-first tests in `tests/cli/FixBugsCommandsTest.php` (9 tests).
- CI is green again on the full matrix (was red on main since the 1 Dec 2026 PR #121 merge): DB-smoke `DatabaseIntegrationTest` now connects to `test_siro` (the only database the CI MySQL service creates — mysql:8.4 ships no `test` database, so the old config failed with `Unknown database 'test'`) and asserts `COUNT(*)` as int (mysqlnd returns int, not string).
- The two multi-`Location` HTTP tests now accept libcurl ≥ 8.17 failing closed with `Multiple Location headers` (curl PR #19134) as well as last-wins on older curl: the invariant — the FIRST `Location` is never followed, and `get()`/`stream()` agree — holds on both transports. `Http::extractLocation()` still returns the last header where the transport delivers the headers.
- Mock `php -S` servers in tests now start via `proc_open([PHP_BINARY, ...])` instead of a hardcoded `php8.4` shell backgrounding (`& echo $!`) that never started on macOS/Windows runners, where every live-HTTP test failed; the same fix covers the queue-worker spawn (`timeout` only when the binary exists) and the `ApiContractStrictTest` / webhook-receiver servers.
- `ext-sodium` is now enabled in every CI `setup-php` step: Windows runners lacked it, so `composer install` failed there (lcobucci/jwt requires it) and both Windows jobs never ran a test.
- Gitleaks now uploads a redacted JSON findings report from CI (the log alone prints only the count, so the 68 findings on 1 Dec 2026 were unattributable); the 68 are all verified fake test-fixture literals (`generic-api-key` only, tests only) and their fingerprints are added to `.gitleaksignore` — no real credential was found.
- `tools/release/release-hygiene.php` no longer flags test-fixture files under `tests/`: the contract-app fixture legitimately carries its own `.env` and `storage/logs` protection files, which broke the Release Gate with no release impact.
- Docs test-count drift corrected: README / ONBOARDING / KNOWN_ISSUES / COVERAGE.md now quote the verified gate **23,306 tests / 45,257 assertions, 0 failures** (3 Dec 2026) instead of the stale 23,279 / 45,163.
- The four public-redirector SSRF redirect-block tests in `HttpSsrfTest` now set an explicit `Http::proxy()` from the `https_proxy`/`http_proxy` environment before the request, so they run (and pass) in proxy-required environments instead of skipping as inconclusive since R1A-N1 made `Http` ignore ambient proxy variables.
- Follow-up from the PR's first CI run (3 Dec 2026): the docs-count corrections above broke `Post161DocsTest`, which hardcodes the gate numbers — the test now expects 23,306 tests / 45,257 assertions. (The local gate had run before the docs were edited, so it did not catch this; docs and their pinning test are now updated together.)
- Mock `php -S` servers now use the platform null device (`NUL` on Windows, `/dev/null` elsewhere) for stdin/stdout/stderr: `/dev/null` does not exist on Windows, so `proc_open()` failed outright and every live-HTTP test failed on windows-latest (55 failures + 1 error on the first CI run). Same fix for the docs server, webhook receiver, MCP/OAuth2 E2E servers, and the parallel-reserve workers.
- Windows line endings: `ApiContractStrictTest` now compares the regenerated OpenAPI spec modulo CRLF/LF (checkout converts line endings on Windows runners), and `VersionDriftTest` trims `\r` from `.env` values.
- `Audit3CliFixTest::testComposerResolverFallsBackToWorkspaceShim` no longer hardcodes `HOME=/home/hatch` and the real shim, and no longer assumes `/usr/bin:/bin` has no composer (setup-php installs it there, so the PATH candidate won on CI): it now plants a valid fixture stub at `$HOME/workspace/bin/composer` and uses a PATH with no composer at all.
- `SystemCommandsTest::rmdir()` no longer calls `unlink()/rmdir()` on `getRealPath()`'s `false` (dangling `public/storage` junction): symlinks are unlinked by their own path.
- The Release Gate job now runs a `mysql:8.4` service: `release-check.php` includes the MySQL migration gate, which failed at "Connect to MySQL" with no server on the runner — previously masked by the earlier release-hygiene failure.
- Follow-up from the PR's second CI run (3 Dec 2026): `OAuth2E2eTest` picked its free port with `socket_create()`/`socket_bind()`, which need ext-sockets — not a framework requirement and missing from the Windows CI PHP, so `setUpBeforeClass` errored on windows-latest (the last remaining Windows failure). It now probes for a free port with `fsockopen`, like `ApiContractStrictTest::startServer()`.
- Follow-up from the PR's fifth CI run (3 Dec 2026): the server now started on windows-latest, but all 4 authorize-flow tests got status 0 while token/API tests passed — `http()` ran curl via `exec()+escapeshellarg()`, and on Windows `escapeshellarg()` replaces `%` with spaces, corrupting every authorize URL's `%XX`-encoded `redirect_uri` so curl rejected the URL with no response. `http()` now runs curl via `proc_open` array form (bypassing cmd.exe), and surfaces curl's stderr in the failure message when no response arrives.
- `log:replay` auth discovery now only reads an `App\Models\User` whose file lives under the replayed project root, so a User class loaded from elsewhere in the process (e.g. another project's model or a test fixture) can no longer leak its `username`/`pass` fillable into discovery; the leaking `LogReplayExecutionTest` fixture class is removed.
- `QueryBuilder::having()` and `orHaving()` now throw `InvalidArgumentException` for array values (`having() does not accept an array value … use havingRaw() instead`) instead of silently binding them as the string "Array" via PDO (same guard as `where()` since L14-1).
- Constructing a `RawExpression` no longer fires `E_USER_DEPRECATED`: since L13, `DB::raw()` / `selectRaw()` / `groupByRaw()` are the sanctioned escape hatch for raw SQL, so the warning fired on exactly the path the framework itself directs callers to. Raw values still bypass parameter binding and must only hold trusted, sanitized SQL.
- P0-6 (O4): rate-limit plans now persist — the `api_keys` table gains a `plan` column (`VARCHAR(50) NOT NULL DEFAULT 'free'`) in `Auth\ApiKey::createTable()` (all three drivers, plus an in-place `ALTER TABLE` for pre-existing tables) and in migration `2026_12_03_130000_add_plan_to_api_keys` (`php siro migrate`). `ApiKey::create()` takes an optional `plan` (normalized, empty falls back to `'free'`), `ApiKey::setPlan()` changes the plan of an existing key, and `validate()`/`listForUser()` return it; `ApiKeyMiddleware` forwards the stored plan so `ThrottleMiddleware::definePlan()` now fires from the database instead of only from in-memory key data. `php siro make:apikey` takes an optional fourth `[plan]` argument. Covered by new unit tests (`ApiKeyTest`, incl. a legacy-table upgrade test) and a new integration test (`ApiKeyPlanThrottleTest`) that proves the partner tier is enforced through the real middleware stack.
- P0-8: new HTTP benchmark suite `php scripts/bench-http.php` (also `composer bench:http`) — hello / CRUD / auth workloads against a real `php -S` server running the full per-request path (`App::boot()` → routes → `App::run()`), SQLite seed of 12 products + 1 partner-plan API key, curl_multi driver, raw JSON log per run under `docs/bench-logs/`; method and latest numbers in `docs/BENCHMARK.md`.
- P0-7: coverage re-measured on main (3 Dec 2026, pcov 1.0.12, PHP 8.4.28): **statements 75.54% (21,404/28,336), methods 63.49% (1,471/2,317), classes 17.92% (45/251)** over **23,316 tests / 45,310 assertions** — replacing the v0.40.0 baseline (80.00% statements, 20 Aug 2026) in `COVERAGE.md`. Statements are below the old 80% target: the codebase grew ~65% in lines since v0.40.0 while test growth did not keep pace; the CI coverage threshold (statements ≥71%) still passes. The first measurement attempt died mid-suite because `/tmp` (tmpfs 512 MB) filled up; the successful run used `TMPDIR=$HOME/tmp-p0b`. One timing flake in the run (`OAuth2E2eTest::testClientCredentialsFlowEndToEnd`, `3599` vs `3600`) passes on re-run.
- Gate-unblocking fix (pre-existing, found while running the release gate for this patch): `php siro live` on an already-occupied port could hang forever in its watch loop instead of exiting 1. `LiveCommand::startServer()` probed the port (answered by the occupier), waited a single 500 ms, then trusted the child as alive — on a loaded machine the bind-failed child had not finished PHP startup + exit within that window, so the probe was believed and the watch loop never ended. The post-probe grace is now 2 s (polled every 100 ms) when the port answered on the very first probe — the listener is then almost certainly another process — while the normal start path keeps its 500 ms check; `isProcessAlive()` also treats zombie children as dead. Covered by the existing `SmokeFixServerTest::testLiveFailsFastWhenPortAlreadyInUse` (which hung 2/2 gate attempts before the fix and passes 3/3 after it).
- Gate-unblocking fix (pre-existing timing flake): `AuthOAuth2Test::testClientCredentialsGrantIssuesToken` and `OAuth2E2eTest::testClientCredentialsFlowEndToEnd` both asserted `expires_in === 3600` exactly; `expires_in` is wall-clock derived (exp − now), so a second boundary crossed between minting and asserting legitimately yields 3599 under load — it failed in the coverage run (E2E), in gate attempt 5 (AuthOAuth2), and in a solo re-run (E2E). Both now tolerate 3599–3600. (Note: in PHPUnit 13 each `assertGreaterThanOrEqual`/`assertLessThanOrEqual` counts as 2 assertions, so each fixed test gains 3 net assertions.)

### Changed
- **BC BREAK:** `Gate::before()` hooks now receive the ability name first: `fn (string $ability, mixed $user, mixed ...$args): ?bool`. Hooks previously received `($user, ...$args)` with no ability name, so a 2-arg Laravel-style hook fataled with `ArgumentCountError` and a 1-arg hook silently received the user array. Update every hook to `($ability, $user, ...$args)`.
- **BC BREAK:** `select()` and `groupBy()` no longer accept function-like strings or keyword column expressions as plain strings: `select('COUNT(*)')`, `select('id AS user_id')`, `select('CASE WHEN … END')` and `groupBy('YEAR(created_at)')` now throw `InvalidArgumentException`. Use `DB::raw('…')`, `selectRaw('…')`, or `groupByRaw('…')` for raw SQL. Plain column names, `*`, `table.*`, and numeric literals still work, and both methods now accept `RawExpression` arguments.

## v1.6.2 (2026-12-01)

### Fixed
- Http SSRF validation now resolves AAAA records and blocks link-local IPv6 (`fe80::/10`), the IPv6 unspecified address (`::/128`), and IPv4/IPv6 multicast ranges.
- Cross-origin redirects no longer leak credential headers (`Authorization`, `Cookie`, `X-Api-Key`, `Proxy-Authorization`) on any origin change (scheme, host, or port); userinfo in redirect `Location`s is stripped.
- `Http::verify()` no longer latches on the first call; every call applies (added `Http::isSslVerificationEnabled()`).
- `Http::timeout()` now has a `Http::getTimeout()` getter; Ai providers, the MCP client, the file-search store and `WebhookDeliveryJob` restore the previous timeout instead of a hardcoded 30 (the webhook job now restores even on failure).
- `RuntimeManager::download()` validates every URL (including redirect hops) with the shared SSRF validator, follows at most 5 redirects with no https downgrade, pins DNS, ignores ambient proxies, and supports an optional SHA-256 check.
- Http pins the validated address with `CURLOPT_RESOLVE`, closing the DNS-rebinding window between validation and connect.
- `Http::get()` and `Http::stream()` now agree on multi-`Location` responses (last `Location` wins, matching curl).
- `Storage::s3Exists()` now sends its computed `Authorization` header; S3 methods gained timeouts, a response-size limit, SSRF validation, and no redirect following; S3 object URLs encode path segments.
- SVG files can no longer be uploaded (removed from the upload allowlist; stored-XSS vector).
- `WebhookTestCommand`'s private-URL hint now uses the shared Http validator (CGNAT, Alicloud metadata IP, IPv6 private ranges, and encoded literals are now detected).
- Agent now generates a unique tool-call id (`call_…`) when the provider omits one or sends an empty id, so two calls in one round can no longer collide.
- Agent and all three providers now reject list-form tool arguments (`[1,2,3]`) instead of executing them; only a JSON object (or empty `[]`) is accepted.
- MCP client now validates the JSON-RPC response envelope (`jsonrpc` must be `"2.0"`, id must match the request) and treats `result.isError:true` as a failed tool call.
- SSE `event: error` is now surfaced as an `AiException` instead of being swallowed as an empty reply, and `streamAsk()` returns the real streamed token usage when the vendor sends it.
- `StructuredOutput` now enforces `required` even without a `type: object` gate, enforces `additionalProperties:false`, and truncates embedded offending values in error messages to 200 characters.
- Agent `run()` now reports `truncated:true` when `maxRounds` is hit with a tool round still pending, and a throwing tool or approver becomes a tool error result instead of aborting the run.
- Anthropic provider now merges multiple system messages instead of keeping only the last; Gemini model names are URL-encoded in request URLs; non-numeric embedding values now throw instead of silently becoming `0.0`; Gemini `embeddings()` now reports `usageMetadata.promptTokenCount` instead of always returning zeros.
- `ChatSession` `ask()`/`streamAsk()` no longer append the user message before the provider call, so a failed call or retry can no longer duplicate it.
- Providers no longer manufacture empty-string tool-call ids (`""`), and Gemini no longer uses the tool name as the id.
- Agent tool executed/blocked/error events are now written to the redacted JSONL audit trail (`Audit::log()`) in addition to the security logger.
- `ai:test-connection` now works in a fresh app with only `AI_BASE_URL`/`AI_API_KEY`/`AI_MODEL` (or the per-vendor `AI_ANTHROPIC_*`/`AI_GEMINI_*` vars) set — `ProviderFactory` falls back to the environment when `config/ai.php` has no entry for the provider.
- `Validator` `integer` rule no longer accepts booleans (`true` passed as `1`) or floats such as `1.0`; only real integers and integer-like strings pass.
- `Validator` `required` rule no longer passes empty arrays (`[]` now fails; `false` and `0` still pass).
- `Validator` leaf wildcard rules (`tags.*`) are no longer silently ignored; every element is now validated, and a non-array base fails.
- `Validator` nested wildcard rules (`items.*.product_id`) no longer silently skip non-array items; they now fail validation on `items.N`.
- `Validator` `required_if` strict comparison no longer misses JSON-decoded numbers (`required_if:flag,1` now also fires for int `1` and float `1.0`).
- `Validator` `image` rule is no longer silently ignored; it now requires a valid uploaded image file (`UploadedFile::isImage()`, extension cross-checked against MIME type).
- `Validator` no longer silently ignores unknown rule names; an unknown rule now throws `InvalidArgumentException` (empty rule segments from a trailing `|` are still ignored).
- `Validator` `regex` rule no longer emits a raw PHP warning on uncompilable patterns; it is now a validation failure.
- `Validator` `date` rule no longer accepts relative strings (`tomorrow`), bare timestamps, or impossible dates (`2026-02-30`); only real `Y-m-d` / `Y-m-d H:i:s` dates pass.
- `Validator` `min`/`max` handling of numeric strings and booleans is now consistent; numeric strings compare numerically and booleans always fail.
- `Validator` `array`, `string`, and `boolean` rules are no longer silently ignored; they are now enforced (`boolean` accepts `true`/`false`, `1`/`0`, `'1'`/`'0'`/`'true'`/`'false'` only).
- Queue: job timeouts are now actually enforced — with the pcntl extension available, an over-running job is interrupted by SIGALRM when its timeout expires (previously the deadline was only checked before the job started and `set_time_limit()` was skipped because CLI `max_execution_time` is 0, so the timeout was never enforced). Without pcntl, the deadline is checked after the job and an overrun is logged as a warning instead.
- Queue: JSON-array payloads (e.g. `[1,2,3]`) are now dead-lettered immediately — on the Redis driver (dead-letter list `siro:queue:{queue}:dead` + `failed_jobs` row) and on the database driver (job row deleted + `failed_jobs` row) — instead of being retried until max attempts. A job payload must be a JSON object; an array is malformed. Empty `[]` job data still runs normally.
- `JWT::decode()` now accepts an optional `['aud' => '…']` option and enforces the audience only when passed; a token without an `aud` claim is rejected when an audience is required.
- JWT tokens whose `exp` is exactly `now` are now rejected as expired (`exp <= now`); the issuer (`iss`) is validated on decode only when an expected issuer is configured, via the `JWT::decode()` `iss` option or the `JWT_ISSUER` env var.
- `JWT::decode()` now verifies the token signature before checking the token `type`, closing the wrong-type-vs-bad-signature oracle.
- `Encrypter` now rejects encryption keys shorter than 16 characters.
- The CSRF stateless branch is now a working double-submit-cookie fallback — when no `csrf_token` cookie exists one is issued and the request is rejected with 419 so the client can retry; cookie and `X-CSRF-TOKEN`/`X-XSRF-TOKEN` header are compared with `hash_equals()`.
- Model `array` and `object` casts now JSON-encode on write and round-trip on read; previously an array was stored as the literal string `"Array"` and an object fatalled on save.
- The env cache never stores sensitive keys — keys matching `*_URL`, `*PASSWORD*`, `*SECRET*`, `*TOKEN*` or `*KEY*` are excluded and re-read from `.env` on load; `Env::cache()` now refuses (throws) when `APP_KEY` is shorter than 16 chars instead of writing a plaintext cache.
- CLI commands no longer surface uncaught Throwables as raw PHP fatals with stack traces and absolute paths; Console now prints a clean one-line error and exits 1.
- `db` now resolves `.env` against the application base path instead of the process working directory.
- `doctor` no longer fails a fresh app over missing `error.log`/`slow.log`; missing optional log files are warnings.
- `log:stats` and `log:tail` now read the structured request traces in `storage/logs/traces/`, the same source as `log:top`, `log:export`, `trace:list`, `debug:last` and `replay`.
- `make:crud` exits 0 when the migration and routes were written and only already-existing files were skipped; it now creates `routes/` when missing and reports an unwritable `routes/api.php` instead of printing success.
- `db:explain "SELECT ..."` now analyses the SQL via `db:why --query=` instead of treating it as a query hash.
- `log:replay` no longer tells the operator to enable `APP_DEBUG=true` when it is already on; it reports "(no headers captured in this trace)" instead.
- `test:run --filter <name>` (space form) now forwards the filter to PHPUnit instead of dropping it.
- All `make:*` generators now reject traversal names (`../`, absolute paths, backslashes) before name mangling instead of silently mangling them into a different class name.
- `log:replay` no longer auto-registers a user on a 401 by default; `--allow-register` opts in with a random per-run password printed once. The hardcoded replay password has been removed.
- `db:backup` no longer passes the MySQL password on the command line (visible in `ps`); credentials are passed via a 0600 `--defaults-extra-file` that is deleted after the dump.
- `api:test` no longer prints absolute internal file paths in error output; paths are shown relative to the project root.
- `scripts/release-check.php` now redirects PHPUnit's stdin from `/dev/null` itself, so the gate cannot hang on an open TTY-less stdin.
- Replay targets (`log:replay`, `fix`, `test:regression`) now share one host validator that allows private/local hosts but rejects encoded IP literals (`0x…`, octal, short forms) curl would resolve differently from the string in the trace.
- Routes registered on the Route facade before `App::boot()` are no longer silently dropped — `Route::setRouter()` now moves them from the auto-created router onto the App router (move, not copy, so repeated binds cannot duplicate routes).
- `Route::registerAttributes()` called before `boot()` no longer silently registers nothing — it now uses the same auto-created router as `Route::get()` and `Route::resource()`, so attribute routes survive boot.

### Changed
- Http responses are capped at 10 MB by default; raise or disable it with `Http::maxResponseSize()`, or pass a per-request override (0 = unlimited).
- Http no longer honors ambient proxy environment variables by default (explicit `Http::proxy()` opt-in).
- Scheduler: `withoutOverlapping()` now releases its mutex when the task finishes (in a `finally` block, so it is released even if the task throws) — it is true de-overlap, not a throttle. Previously the mutex lived for the full TTL after every run, so an `everyMinute` task with the default 1440-minute TTL ran at most once per 24 hours. The TTL now only remains as a crash safety net for a process that dies mid-run without releasing. This reverses the v1.6.1 statement that "the mutex is still not released when the task finishes (1440-minute TTL, unchanged)".
- `Validator` `max` rule: the special case comparing a field literally named `phone` by length is removed; use `regex` for phone length.
- `QueryBuilder::where()` and `orWhere()` now throw `InvalidArgumentException` for array values — use `whereIn()` instead; previously the array was bound as the string `"Array"` and silently matched no rows.
- `.env` files no longer overwrite variables already set in the real server environment (real env wins); the priority chain between `.env` files is unchanged.
- Documented the `Env::cache()` contract — the argument is the `.env` file and the cache is written to `dirname($path)/storage/framework/env.php`, never to the argument itself.
- The session cookie is marked `Secure` only on HTTPS requests (detected via `$_SERVER['HTTPS']`, port 443, or `X-Forwarded-Proto`), so sessions persist over plain HTTP including `php siro serve`.
- Documented that public OAuth2 clients may revoke tokens with only their `client_id` (RFC 7009 §2.1 tolerates this); no behaviour change.
- `JWT_SECRET` is validated lazily when JWT is actually used, so read-only CLI commands (e.g. `route:list`) no longer require a strong secret at boot.
- `serve` and `live` now bind `127.0.0.1` by default (was `localhost`, which resolved IPv6-only); use `--host` for LAN access.
- Empty results now exit 0 in `trace:list`, `log:tail`, `debug:last`, `replay`, `test:regression` and `db:why --slow` ("no data" is not an error).
- `make:openapi` and `make:postman --output=` refuse to write outside the project root and refuse to overwrite an existing file unless `--force` is passed. Regenerating the default spec/collection therefore now requires `--force` when the file already exists.

### Added
- The `embedding_model` setting (`config/ai.php`, `AI_EMBEDDING_MODEL` / `AI_GEMINI_EMBEDDING_MODEL` env) — `embeddings()` now posts the embedding model instead of the chat model, falling back to the chat model when unset.
- `Router::importRoutes()` and `Router::exportWhereConstraints()` (route migration API used by `Route::setRouter()`), and `Route::resetRouter()` for test isolation.
- `ONBOARDING.md` (getting-started guide) and `docs/api/Model.md` (API reference for `Model`).

## v1.6.1 (2026-11-30)

### Fixed
- AI track (G9, audit H1): the agent approval gate no longer trusts the
  tool's own `isMutating()` self-report — a tool that claimed to be
  read-only while its `handle()` wrote files ran with no approver and no
  audit entry. Mutability is now declared by the application at
  registration time (`ToolRegistry::register($tool, mutating: true)`)
  and the agent consults only that recorded flag; `Tool::isMutating()`
  is removed from the interface. Honest tools behave as before
  (read-only approval-free, mutating approval-gated). The `Ai/` track is
  EXPERIMENTAL in v1.6.0, so this contract change needs no major bump;
  any `Tool` implementation must drop its `isMutating()` method and any
  registration of a mutating tool must pass `mutating: true`
  (`make:tool --mutating` generated stubs are updated accordingly).
  Trust boundary (documented on `Tool`): a tool registered as read-only
  is trusted as read-only — only register reviewed tools as read-only;
  register third-party or unreviewed tools as mutating.
- DB migrations (audit #3 M20): `Blueprint` auto-generated index/unique
  names longer than MySQL's 64-byte identifier limit are now truncated
  with a deterministic 8-char sha256 suffix (e.g.
  `idx_very_long_table_name_for_orders_customer_account_re_a254b630`),
  and auto names are now quoted in emitted SQL. Previously a 133-char
  auto name failed live on MySQL 8.0 with `ERROR 1059 (42000)` while the
  SQLite-based suite stayed green. Short names are unchanged; explicit
  names are never renamed. A live-MySQL migration gate
  (`scripts/mysql-migration-gate.php`, now a release-check step) runs
  the repo migrations plus the M20 probes against real MySQL 8.0 so
  this class can never regress silently.
- Queue (audit #3): `Queue::push()` now rejects empty/blank/malformed
  job names and non-JSON-encodable data instead of creating a poison
  job that cycled `failed_jobs` → `retryFailed` forever;
  `retryFailed()` skips such rows and leaves them inspectable in
  `failed_jobs`. Redis `work()` no longer silently drops malformed
  payloads — it logs loudly, writes a `failed_jobs` row, and preserves
  the payload on `siro:queue:{queue}:dead`. Redis drivers are now
  fork-safe (children get a fresh connection; `lock()` returns `false`
  instead of throwing on a broken socket). Also fixed: `Database::first()`
  / `select()` / `execute()` now release the statement cursor, so a
  second SQLite connection can write immediately after queue work
  (previously "database is locked" for ~60 s).
- CLI (audit #3): all `make:*` generators now reject invalid class
  names (digit-leading like `123`/`9lives`, or PHP reserved words)
  with exit 1 and a clear error instead of writing unparseable PHP
  and exiting 0. `php siro new` no longer copies database files
  (`*.sqlite`/`*.sqlite3`/`*.db` + sidecars), `*.log` files, or
  anything under `storage/` except `storage/lang/` translations into
  a new project. The release-check composer resolver now `--version`-
  verifies every candidate, honours an explicit `$COMPOSER` or fails
  loudly, and never walks past the repository boundary.
- AI providers (audit #3): `GeminiProvider::chat()` no longer forwards
  a legacy `role:"function"` message verbatim — it translates to the
  documented `user`/`model` shape like the Agent path does (direct
  `role:"tool"` callers should still go through the Agent).
  `embeddings()` on both providers now throws `AiException` when the
  returned vector count differs from the input count (previously a
  1-vector reply to 3 texts passed silently). Provider-reported usage
  is now clamped to zero at the provider layer (negative usage no
  longer passes through). Empty tool args now encode as `"{}"` on the
  OpenAI wire (was `"[]"`).

### Changed
- AI budget: `BudgetTracker::settle()` now floors a successful call's
  actual usage at its reservation — a call whose provider reports zero
  or missing usage (Gemini embeddings always report zero; some
  OpenAI-compatible vendors omit `usage`) is now charged at least its
  estimate instead of being refunded to zero. **If you tuned
  `daily_token_budget` against the old behaviour, re-check it:** calls
  that used to be free now consume budget. Usage above the estimate is
  still charged in full; failed calls keep their reservation (they
  never reach `settle()`).
- JWT: `JWT::decode()` now rejects tokens with a missing or invalid
  `iat` claim (previously accepted). **Tokens not issued by this
  framework (or issued before this change without `iat`) will now be
  rejected** — re-issue them with `iat` set. The two remaining
  leniencies are unchanged and documented: `exp` exactly equal to `now`
  is still accepted, and `iss` is never checked on decode.
- Query builder: `ModelQueryBuilder::has()` now validates its operator
  against an allow-list (`=`, `!=`, `<>`, `>`, `>=`, `<`, `<=`, `LIKE`,
  `NOT LIKE`) and throws `RuntimeException('Unsupported SQL operator:
  ...')` for anything else. Previously every other operator was
  silently coerced to `>=`, so `has('pets', '<', 2)` compiled to
  `COUNT >= 2` and returned the wrong rows.
- JWT rotation: a weak previous secret (`JWT_PREVIOUS_SECRET` shorter
  than 32 characters, or a placeholder) is now ignored instead of
  trusted — tokens signed with it are rejected. Set a strong previous
  secret when rotating, or re-issue tokens after rotation.
- Session: `Session::regenerate()` now deletes the old session id on
  the Redis driver too (previously the old id stayed valid after
  rotation). The file driver already deleted it.
- AI tool loop (H2 wire-shape fix): multi-tool rounds now merge all
  tool results into a single message per round — Anthropic gets one
  `user` message with all `tool_result` blocks (a 2-tool round used to
  be `[user, assistant, user, user]`, which the API rejected with 400),
  and Gemini gets one `role:"user"` content with all `functionResponse`
  parts in order; the legacy `role:"function"` is never sent. Single-tool
  rounds use the same path. OpenAI behaviour is unchanged.
- Scheduler: `withoutOverlapping()` mutex keys are now stable across
  processes — derived from `->name('...')` when set, else the closure's
  source location (file + lines + bound variables), else the command
  string / callable identity. Closure keys were previously derived
  from `spl_object_id()`, which depends on allocation order, so the
  overlap lock could never match across `schedule:run` invocations.
  String (command) tasks keep their exact legacy key. Acquisition is
  now atomic (single `Cache::remember()` with a per-process token);
  the mutex is still not released when the task finishes (1440-minute
  TTL, unchanged).
- CLI: `make:auth` now generates 4 migrations on a fresh app
  (`create_users_table`, `create_refresh_tokens_table`,
  `add_auth_fields_to_users_table`, `create_jobs_table` with `jobs` +
  `failed_jobs`), merges the auth routes into `routes/api.php` instead
  of overwriting it, and skips migrations that already exist on
  re-run. Run `php siro migrate` after `make:auth`.
- CLI: `make:crud --force` route regeneration is now bounded to the
  resource's own generated block. Previously, re-generating the last
  block in `routes/api.php` consumed everything to end-of-file,
  including the `/api` group's closing `});`, leaving the file
  unparseable (`php -l`: unclosed `{`).
- Scheduler (audit #3 R1C-C1): `withoutOverlapping()` mutex keys now
  distinguish tasks that close over (or are) different objects of the
  same class, based on the objects' state. Previously all such tasks
  shared one key and only the first ran per TTL — e.g. a
  `foreach ($tenants…)` loop scheduling closures over different tenant
  objects. **If a bound object exposes no readable state (no
  properties, no `__toString`, not an enum/datetime), give the task an
  explicit `->name()` or it will still share a mutex with other tasks
  over objects of the same class.** Identically-defined tasks built in
  different processes still share one key.
- Logger (audit #3): redaction now covers 27 query keys (was 8),
  plural keys (`tokens`, `apiKeys`, `passwords`, …), `Authorization:
  Basic/Digest` and `Cookie: session=` free-text values, and
  space-separated `secret <v>` / `api_key <v>` forms (token-shaped
  values only). `request()` also sanitizes `ip`/`traceId`/`userAgent`,
  and URL fragments plus `;`-separated params are redacted. Deliberate
  non-changes: `{"code":…}` in JSON bodies is not redacted (status
  code); path-segment secrets are still not redacted.
- JWT: `JWT::rotateKey()` now validates the new secret with the same
  rule as the previous-secret check (≥ 32 chars, no placeholder) and
  throws before mutating anything — previously rotating to a weak
  secret bricked JWT entirely (old and new tokens rejected, version
  still bumped).
- AI budget: `BudgetTracker::settle()` now reconciles against the
  reservation actually made on the same tracker instance — a settle
  with no matching `reserve()` is a no-op (it previously minted
  tokens), over-claimed reservations clamp to what was reserved, and
  settling the same reservation twice cannot double-charge. Reserve
  and settle must be paired on one instance; all in-framework callers
  already do this. The N1 settle floor is unchanged.
- Queue: `Queue::push()` with an empty/blank/malformed job name or
  non-JSON-encodable data now throws `InvalidArgumentException`
  (previously a poison job). `retryFailed()` no longer re-queues such
  rows. Redis `work()` on a malformed payload now returns `true`
  (looked like an empty queue before) and dead-letters the payload.
  `Queue::push(..., timeout: N)` still raises N < 30 to 30 — now
  documented (it protects the worker's claim lock).

## v1.6.0 (2026-11-29)

### Added
- AI track (G9): new `Ai/` runtime — provider abstraction (`LlmProvider` interface + OpenAI-compatible provider by default + native Anthropic messages and Gemini adapters; `config/ai.php`; `ai:test-connection`); multi-turn chat with SSE streaming (`Http::stream()` + `Ai/SseResponse.php`) and structured output validated with `Ai\StructuredOutput::validate()` (a dedicated JSON-schema validator — not the `Validator.php` rule engine, whose rule language is flat and cannot express schemas); agent + tool registry with a mandatory approval gate before mutating tools run (max 5 tool-call rounds/session, tool calls recorded as redacted `[SECURITY]` log lines via `Logger::security()` — `ai.tool.blocked` / `ai.tool.executed` — not a JSONL audit trail and not HMAC-chained; use `Audit::log()` for a tamper-evident JSONL trail); MCP client (`Ai/Mcp/McpClient.php`) to call external MCP tools plus standardized introspection contracts (`siro-mcp-server` stays a separate package); embeddings + `SimilaritySearch` against provider-hosted vector stores (pgvector only an optional hook; embeddings use the chat model by default — there is no separate embedding-model setting in v1.6.0); conversation memory trait + sample migration and a daily token budget (`Ai/Budget/`).
- 3 new CLI commands (102 → 105): `ai:test-connection`, `make:agent`, `make:tool`.

**There are no breaking changes from v1.5.3 to v1.6.0.** The `Ai/` tree is entirely new; no existing public API signature changed. A7 image/audio + multimodal is deferred.

## v1.5.3 (2026-11-28)

### Fixed
- CLI eval §3 small items: `tinker`/`tink` now exit 1 (was 0) when
  refusing to run without an interactive TTY; `Queue::workAll()` parent
  no longer blocks in `pcntl_waitpid()` (it swallowed SIGTERM — same
  root cause as TQ-M13 — now supervises with WNOHANG + dispatch, and
  the workers<=1 drain semantic is documented, not changed);
  `queue:work --tries=N` now overrides max attempts at work-time for
  both the db and redis drivers (previously db-only via a row UPDATE,
  silently ignored for redis); `queue:work --sleep` default is now 3s
  (was 1s, matches Laravel); `api:contract` now fails (exit 1) when a
  route file cannot be loaded instead of silently skipping it (the S-07
  schedule workaround is no longer needed); `log:export` CSV no longer
  triggers the PHP 8.4 `fputcsv()` deprecation (explicit `$escape`).
- The `Cli` testsuite is now declared in `phpunit.xml`, so the 654
  tests in `tests/cli/` (including all smoke-fix regression tests) run
  in `scripts/release-check.php` instead of only standalone. The
  `Unit` testsuite was already declared and counted. Fixed the one
  environment-dependent CLI test (`env:check` warning count) to assert
  against the real environment instead of assuming redis is missing.
- phpcs (F-G): wrapped the long `usage` strings in `Console.php` (and
  one long path expression) so the file is clean under `phpcs.xml` —
  0 errors, 0 warnings (was 8 errors + 61 warnings, all lines over
  the 120/160-char limits). Usage text is unchanged; only line breaks
  moved. Whole-repo style debt outside this file is untouched.
- phpcs whole repo: auto-fix (phpcbf) + manual wrap of long lines and
  one-class-per-file splits in tests — 1,118 errors + 912 warnings
  down to 1 error + 15 warnings, all kept deliberately: 11
  `SideEffects` warnings in CLI entry-point scripts, 4 heredoc
  template lines in `MakeCrudCommand` (splitting them would change
  generator output), and 1 `MultipleClasses` in
  `LogReplayExecutionTest` (`App\Models\User` is asserted by
  `class_exists` and has no PSR-4 mapping to split into).
- Docs: `KNOWN_ISSUES.md` and `COVERAGE.md` updated to v1.5.2 (F-D item
  6) — per-release fixed-issue sections for v1.5.0/v1.5.1/v1.5.2,
  Current Limitations refreshed, coverage % kept at the v0.40.0
  baseline with an explicit not-re-measured note (no xdebug/pcov
  driver on this machine).

## v1.5.2 (2026-11-28)

### Fixed
- Boot time (F-B, re-score 27/11): `App::discoverPackageProviders()` no
  longer `json_decode`s the whole `vendor/composer/installed.json`
  (323 KB) on every boot when no package declares a provider. It now
  returns early unless the literal key `"siro"` appears in the file
  (composer always serializes `extra.siro.providers` with that exact key,
  so a false negative cannot happen; a false positive only costs one full
  parse, as before). Measured in-process re-boot min 1.72–1.83 ms → 0.39–0.57 ms
  (best case, warm OPcache; the figure is a warm re-boot minimum, not a
  cold start — a fresh-process cold start on this VM is ~85–120 ms;
  re-measured 30 Nov 2026, PHP 8.4.28). Regression tests: no-provider fixture, malformed JSON
  without the key, and a declared provider still being discovered.

## v1.5.1 (2026-11-28)

### Fixed
- OAuth2 authorize (O2, re-score 27/11): a wrong `redirect_uri` on
  `GET /oauth/authorize` no longer escapes as a 500. New bridge helper
  `AuthorizationServer::authorizationErrorResponse()` converts a League
  `OAuthServerException` into the proper OAuth error response (401
  `invalid_client`, no redirect to the unregistered URI, RFC 6749
  §4.1.2.1); the `docs/OAUTH2.md` authorize example and the
  `tests/fixtures/oauth2-app` route now wrap validate/complete in
  try/catch using it. Regression tests: unit + real-HTTP E2E.
- `make:openapi` (O3, re-score 27/11): when route files exist but nothing
  could be read (broken routes file, failed boot, empty static fallback)
  the command now exits 1 and writes no spec, instead of exiting 0 with
  an empty 0-endpoint spec. Regression test added.
- CLI command counts: `CliTest` / `CommandSmokeAllTest` asserted 96 commands;
  v1.5.0 ships 102 — updated to 102 (make: 29).
- `make:crud --seed` now generates a real `database/seeds/{Model}Seeder.php`
  (insertMany, 3 sample rows); generated migration now includes all
  `$fillable` columns, not just `name`; `db:explain` forwards to
  `DbWhyCommand` (real EXPLAIN, correct exit code) and `db:why` accepts
  `--explain` as a no-op.
- CLI usage strings list all parsed flags (`make:openapi`,
  `make:oauth-client`, `log:replay`, `make:crud --force`); `log:top` dead
  variable removed. New commands: `schedule:list`, `route:cache`
  (102 commands total). `docs/CLI.md` refreshed to all 102 commands.
- CLI smoke-test fixes (50 mismatches found by a runtime smoke test of all
  102 commands, ~500 runs): off-by-one `substr()` parsing fixed for
  `--limit=` / `--method=` (4 dead flags); `api:test` now exits non-zero on
  HTTP 4xx/5xx; `--collection-save` actually saves; bare `--login` logs in;
  `test:run` adds `--no-coverage` by default; `queue:work --tries` /
  `--daemon` honored; SIGTERM handling for `live`, `log:tail --follow`,
  `api:test --watch` / `--webhook`, `queue:work --daemon`, `benchmark`;
  `env:cache` / `optimize` refuse to write a cache without a valid APP_KEY;
  `env:switch` no longer silently reverts `.env`; `webhook:test` job
  auto-registered + opt-in SSRF bypass for private IPs; `route:rules` no
  longer leaks rules across methods; `make:openapi` fallback no longer emits
  phantom routes (`App::loadRoutes()` defines `$schedule`); `--host=` with a
  scheme no longer doubles it; `log:export <trace_id>` exports only that
  trace; `help <command>` shows that command's help.
- Flaky test fix: `PenetrationTest::testEncrypterTamperDetectionBitFlip`
  used two independent `random_int()` calls (~1/256 chance the flipped byte
  equaled the original) — now uses one shared random index.

## v1.5.0 (2026-11-27)

### Added
- OAuth2 partner authentication (G2, v1.5.0): optional bridge over
  `league/oauth2-server` 9.x (`suggest` + `require-dev`, `class_exists`
  guard — apps without OAuth2 ship zero extra vendor code). Grants:
  `authorization_code` (+PKCE), `client_credentials`, `refresh_token`
  (rotation). New: `Auth/OAuth2/` bridge (`AuthorizationServer`,
  `OAuthClient`, `ClientRepository`, `ScopeRepository`,
  `AccessTokenRepository`, `RefreshTokenRepository`, `AuthCodeRepository`,
  `Entities/*`), `Middleware/OAuthScopeMiddleware.php` (401 `invalid_token` /
  403 `insufficient_scope` per RFC 6750 §3.1),
  `Commands/MakeOAuthClientCommand.php` (`make:oauth-client`),
  `Commands/MakeOAuthKeysCommand.php` (`make:oauth-keys`),
  `config/oauth.php`, `docs/OAUTH2.md`. `Auth/JWT.php` gains a `scope` claim
  (`encodeAccess()`/`encodeRefresh()` param) plus `scopes()`/`hasScope()`
  helpers that understand both core `scope` strings and League `scopes`
  arrays; `Auth/AuthGuard.php` validates OAuth2 Bearer tokens first when the
  bridge is enabled (core JWT flow unchanged otherwise). 53 new tests:
  `tests/unit/AuthOAuth2Test.php` (28), `tests/security/OAuth2PenTest.php`
  (16), `tests/integration/OAuth2E2eTest.php` (9, real HTTP via fixture
  `tests/fixtures/oauth2-app`).
- RFC 7807 Problem Details (G4, opt-in, no BC break): `App::run()` returns a
  problem-details body when the client sends `Accept: application/problem+json`,
  when the app registers API version 2, or when config
  `api.problem_details_default` / env `SIRO_PROBLEM_DETAILS_DEFAULT` enables
  it. Stable `type` URIs under `https://siro.dev/problems/` for validation
  (422), not-found (404), forbidden (403), malformed body (400) and internal
  error (500); validation errors ride in the `errors` extension. The legacy
  `success`/`error` envelope stays the default. `Response::problem()` accepts
  an optional `$extensions` array, and `Response::send()` emits
  `Content-Type: application/problem+json` for problem responses.
- Throttle tiers (G6, opt-in, no BC break): `ThrottleMiddleware::define()`
  registers named limiters (e.g. `pos` 600/min, `partner` 60/min, `public`
  10/min) with key strategies `ip` / `user` / `api_key` / callable, usable as
  `->middleware(['throttle:pos'])`; `definePlan()` maps API-key plans to
  limiters. 429 and success responses now always carry `X-RateLimit-Limit`,
  `X-RateLimit-Remaining`, `X-RateLimit-Reset` and `Retry-After`. `rate:status`
  lists defined tiers and shows each entry's tier. The flat
  `throttle:60,1` call keeps working unchanged.
### Added (G5 — signed webhooks + retry)
- Signed webhook delivery: new `Webhook\WebhookSigner` (HMAC-SHA256,
  `X-Siro-Signature: t={ts},v1={hmac}`, 5-minute replay window,
  fail-closed verification), `Webhook\WebhookDeliveryJob` and
  `Webhook\WebhookDispatcher` (endpoint/secret/event config in
  `config/webhooks.php`, queue-based delivery with exponential backoff
  5/10/20/40/80/160s capped at 300s, dead-letter to `failed_jobs` after
  `max_attempts`). Reuses the existing `Queue`/`QueueInterface` — no
  change to queue internals. SiroERP can replace its app-level
  `WebhookRetryCommand` with this mechanism (see UPGRADE.md).
- New commands: `make:webhook <Name>` (scaffolds a webhook listener) and
  `webhook:test <event>` (queues one test delivery).
- New tests: `tests/unit/WebhookSignerTest.php` (16 tests),
  `tests/integration/WebhookDeliveryTest.php` (11 tests, incl. a real
  end-to-end delivery against a local receiver that verifies the
  signature, and retry-then-dead-letter).

### Added (G7 — OpenAPI source-of-truth in CI + Swagger UI)
- `api:contract` gains `--coverage`: fails when a registered route has no
  operation in the spec (reverse direction). `--strict` alone only checks
  spec→routes — a spec that omits routes used to pass silently.
- The committed contract fixture app (`tests/fixtures/contract-app/`)
  now includes a G3 `apiResource()` route (`ContractWidget`, autoloadable
  trial model in `tests/Integration/ContractWidget.php`), and its spec
  is the output of `make:openapi` itself — no hand edits. `ApiStabilityTest`
  asserts spec ↔ routes, and new `tests/unit/ApiContractStrictTest.php`
  (6 tests) covers the strict/coverage/regeneration/`/docs` cases.
- CI gates: `test.yml` runs `api:contract --strict --coverage` plus a
  regenerate-and-diff step on every push/PR; `contract.yml` (previously
  dead in core — its path triggers and spec path never matched this repo)
  now runs the same two checks on PRs touching the fixture or the
  contract commands.
- `make:openapi --with-swagger` now copies the UI to
  `public/docs/index.html` as well as `public/docs.html`, so
  `php -S -t public` serves Swagger UI at `/docs` by default.
- Fixed a pre-existing ordering bug in `MakeOpenApiCommand`: `copyToPublic()`
  ran BEFORE `generateSwaggerUi()`, so on a fresh run the UI file did not
  exist yet and was never copied to `public/` (only a second run copied
  the stale file from the previous run).

### Added (G3 — auto-CRUD + filter/sort)
- `Router::apiResource(Model::class, $options)` generates the 5 standard
  REST endpoints (index/show/store/update/destroy) from one line — no
  controller file, no scaffold. The routes are plain Router routes, so they
  appear in `getRoutes()`, the route cache, `api:contract` and
  `make:openapi` with no special-casing. Options: `filterable` /
  `sortable` / `includable` / `fields` whitelists, `resource` (Resource
  class), `request` (FormRequest for store/update), `abilities` (Gate
  override), `per_page`, `only` / `except` (limit actions; options win over
  the separate parameters, which are also accepted for parity with
  `resource()`).
- Query params on index: `?filter[field][op]` (ops `eq`/`ne`/`lt`/`lte`/
  `gt`/`gte`/`like`/`in`/`nin`), `?sort` (`-` = DESC, comma-separated),
  `?include` (eager-load, no nested includes in v1), `?fields` (sparse
  fieldset), `?page`/`?per_page` (1–100, default 15). Whitelist is
  mandatory — anything not listed returns 400, never 500, never leaked
  data; values are always bound parameters, so there is no SQL injection
  through filters. The index response reuses `paginate()` and adds the
  applied query to `meta`.
- Authorization defaults to DENY: every action calls
  `Gate::authorize('{table}.{verb}')` before touching the database; an
  ability never defined denies the request (403). Store/update bodies
  always pass through `$fillable` (mass-assignment safe) and validate via
  FormRequest (422).
- New tests: `tests/unit/ApiQueryFilterTest.php` (23),
  `tests/unit/ApiCrudTest.php` (34), `tests/integration/ApiCrudE2eTest.php`
  (4) — 61 tests / 130 assertions; independent security probe 50/50 PASS
  (bad filter/sort/include/fields/page → 400, injection → 0 rows, default
  DENY 403 on all 5 verbs).
- Also fixed: `Resource::makeWithFields()` dropped computed fields (e.g.
  `label`) when `?fields=` was used — it now serializes via
  `Resource::toArray()` first, then intersects.

## v1.4.2 (2026-11-26)

### Fixed
- Windows-only `2>NUL` shell redirects no longer create a literal file named
  `NUL` in the working directory on Linux: `RuntimeManager::detectExistingMySQL()`
  (`mysql`/`mysqld --version`), `DbBackupCommand::findMysqldump()` and
  `scripts/audit-supply-chain.php` (`composer audit`) now redirect to
  `/dev/null` on Linux/macOS and keep `NUL` on Windows. `findMysqldump()`
  also uses `command -v` instead of the Windows-only `where` on non-Windows
  systems. (`LiveCommand`, `RuntimeManager::stopMariaDB()` and
  `FrankenphpServeCommand` were already OS-guarded — no change needed.)
- New `tests/unit/NullDeviceTest.php` locks the behaviour: each former
  `NUL` source runs from a temp cwd and asserts no literal `NUL` file
  appears.

## v1.4.1 (2026-11-25)

### Security
- `Response::download()` / `stream()` no longer leak the requested file
  path in the JSON 404 body (was `File not found: <full path>`; now the
  generic `File not found`, matching `downloadFromStorage()`).

### Fixed
- `QueryBuilder::where('col')` with a single argument no longer silently
  becomes `IS NULL` — bare 1-arg `where()` / `orWhere()` now throw a
  `RuntimeException` with a clear message. Explicit `where('col', null)`
  still means IS NULL.
- `new Console('')` no longer poisons file-based commands: an empty
  basePath now resolves from `SIRO_BASE_PATH` (constant, then env var),
  then the working directory. This was the root cause of the pre-existing
  skeleton `testRouteRules` failure (`route:rules` looked for
  `/routes/api.php` and exited 1).
- Hardcoded `NUL` proc descriptor in `ApiTestCommandTest` (watch-mode
  test) failed on Linux, so the deleter never ran; now platform-aware
  (`/dev/null` on Linux, `NUL` on Windows).
- `symfony/filesystem` bumped v7.4.11 → v7.4.24 (dev-only, CVE-2026-135803);
  `composer audit` is clean, so the release-check audit step passes.

### Changed
- `orderByRaw()` direction precedence documented: an ASC/DESC carried by
  the expression wins over the explicit `$direction` argument (the
  compiler already behaved this way); tests lock it.
- Docs: `KNOWN_ISSUES.md` and `COVERAGE.md` version headers updated to
  v1.4.1; `docs/ADVANTAGE_PLAN_2026-09.md` no longer references the
  removed `--force-record` flag.

## v1.4.0 (2026-11-25)

### Security
- `Response::send()` escapes JSON with all 4 `JSON_HEX_*` flags (was missing
  `JSON_HEX_TAG`, allowing `</script>` breakout in JSON API responses).

### Fixed
- `orderByRaw()` no longer appends a direction blindly (was MySQL 1064).
- `migrate:fresh` re-records migrations in batch 1 (was dropping the table
  without re-inserting, leaving the migrations table empty).
- `json` cast: added the missing `case 'json'` in `ModelSerialization`
  (was falling through, so declared `json` casts never ran).
- `json` cast hardening: reading a non-JSON string now returns the string
  itself instead of silently swallowing it as `[]`; writing a plain string
  now encodes it as a JSON scalar so the value round-trips. Reading the
  string `'null'` now returns `null`.

### Added
- `Seeder` base class with `insertIgnore()` (skips only 1062 / PG 23505 /
  SQLite UNIQUE) and a rewritten `seed` command.
- Grouped `WHERE` support (`where(function ($q) { ... })`; empty group
  compiles to `(1 = 1)`).
- Explicit `QueryBuilder::whereIn()` and `QueryBuilder::toBase()`.

### Changed
- Removed `--force-record` from migrations (it recorded FAILED migrations
  as successful).
- `migrate:fresh` now refuses to run in production without an explicit
  confirmation guard.
- `Response::raw()` only sniffs the content type when none was set, and
  `sendRaw()` / `sendFile()` now share the standard security headers.
- `Response` constructor guards the status code to 100–599.
- `TestCase::tearDown()` resets the static debug state (was leaking
  `Response::enableDebug(true)` between tests).
- Command registry grew to 96 commands (`api:contract` added).

### Behaviour changes
- `json` cast read of a non-JSON string returns the string (was `[]`).
- `json` cast write of a plain string stores it JSON-encoded (was raw,
  which read back as `[]`).
- `orderByRaw()` with an explicit direction inside the expression wins
  over the appended direction.
- `Response::raw()` no longer overrides an explicitly set content type.

### Tests
- Full suite: 21,504 tests / 36,034 assertions, 0 failures; PHPStan max
  clean. Includes 25 new `ModelJsonCast` compatibility tests.

## v1.3.1 (2026-10-07)

### Fixed
- `Schema` MySQL native prepares: `hasTable()` / `getColumnListing()` now
  query `information_schema` with an exact `=` comparison instead of
  `SHOW` statements. `SHOW` does not accept bound parameters under native
  prepares (`PDO::ATTR_EMULATE_PREPARES => false`): SQLSTATE 42000 near
  `?`. Querying `information_schema` also removes `LIKE` wildcard
  concerns. `getColumnListing()` had the same disease via HY093
  (placeholder-free `SHOW` executed with bound params).

### Changed
- Docs wording unified to "Minimal runtime surface".
- Contact emails pointed to info@sirophp.com and founder@sirophp.com.
- Dropped PGP/SLA promises that had no process behind them.

## v1.3.0 (2026-10-07)

### Added
- Controller attributes (`Siro\Core\Attributes\`): repeatable `Body` /
  `QueryParam` (OpenAPI requestBody/parameters source), `Middleware`
  (class + method), `Authorize` (Gate abilities), typed `Throttle` and
  `CacheResponse`. `Route::registerAttributes()` wires them; existing
  `RouteAttribute` behavior unchanged.
- New `Middleware\AuthorizeMiddleware` (`AuthorizeMiddleware::class .
  ':ability'`) enforcing Gate abilities against `$request->user()` —
  serializable for route cache, 403 via the existing `AuthorizationException`
  path.
- `MakeOpenApiCommand` reads `#[Body]` / `#[QueryParam]` first (explicit
  type/description win); string-scanning patterns stay as fallback.
- Testing toolkit (`Siro\Core\Testing\`): seeded zero-dependency `Faker`
  (Vietnamese names/phones), abstract `Factory` base (`definition()`,
  `count()`, `with()`, `state()`, `make()`, `create()`), fluent server-less
  `TestClient` + `TestResponse` (`assertOk`, `assertJsonPath`, …) with the
  same exception-to-status mapping as `App::run()`.
- `make:factory` template now extends the `Factory` base with a Faker example.
- `ModelNotFoundException::toResponse()` (404 `not_found`) for parity with
  the other framework exceptions.

## v1.2.0 (2026-10-07)

### Added
- `QueryBuilder::from()` alias for `table()` plus `fromSub()` / `selectSub()`
  (builder, closure, or raw SQL) with collision-safe binding renames — JOIN
  and subquery reports without Models. `SqlCompiler::quoteTable()` passes
  parenthesized subqueries through unquoted (select/count/aggregate paths).
- `Container::bindValue()` scalar/config registry plus `#[Inject('key')]`
  constructor attribute. Lookup: bound values, binding closures, then Env
  (`config.jwt.ttl` → `CONFIG_JWT_TTL`, coerced to int/float/bool). Type
  mismatches throw a clear error instead of a runtime TypeError.
- `Router::resource()` / `Route::resource()` are chainable (return
  action-keyed routes) and accept `only` / `except` action filters, e.g.
  `$routes['store']->middleware('permission:products.create')`.
- `Gate` authorization primitive: `define()` / `allows()` / `denies()` /
  `authorize()` (throws `AuthorizationException` → 403 `forbidden`), `before()`
  hooks for super-admin bypass, `actingAs()` for tests, `reset()` for
  isolation. Class-based policies work as plain callables.
- `Model` warns (E_USER_WARNING, debug mode only) when `fill()` /
  `setAttribute()` discards a key missing from `$fillable` — no more silent
  lost updates when a column is added but forgotten in `$fillable`.

### Notes
- `Siro\Core\DB\SoftDeletes` already exists (since v0.35.0) with automatic
  `deleted_at IS NULL` filtering — no new trait needed.

## v1.1.0 (2026-10-06)

### Added
- `Event::on()`/`once()` return an int listener handle; `off($event, $handle)`
  or `off($event, $callable)` removes only that listener instead of the whole
  event key. `off($event)` keeps the legacy remove-all behavior.
- `Request::rawBody()` single read-once-safe body accessor plus
  `Request::resetCache()` for long-running workers; `App::run()` resets the
  body cache per request (FrankenPHP/FPM safe).
- `Router` validates middleware string params against the middleware
  `handle()` signature via reflection (`throttle:abc,1` now throws a clear
  error instead of silent coercion).
- `Siro\Core\Mail\MailProvider` contract with `SmtpMailProvider` (extracted
  transport, unchanged behavior) and `NullMailProvider`; `Mail::setProvider()`,
  `MAIL_PROVIDER=smtp|null` env, and never-throw `Mail::trySend()`.
- Static-registry resets for test isolation: `Router::resetStatic()`,
  `Route::resetNamedRoutes()`, `Validator::resetCustomizations()`,
  `Metrics::reset()`, `VersionMiddleware::reset()`.
- `MalformedBodyException` (400, code `malformed_body`): invalid JSON bodies
  now report a parse error instead of a misleading "field is required".
- New `docs/TESTING.md` global-state reset discipline for contributors.
- `Validator` phone `max` rule validates by string length, not numeric value
  (carried over from worktree).

### Changed
- Throttle `fail_closed` fallback without Redis now returns **503** with
  `X-RateLimit-Backend: unavailable` and code `throttle_backend_unavailable`
  instead of 429, so backend outages are never mistaken for limit breaches.
- `Mail::send()` delivers through the resolved provider; transport failure
  still throws as before.
- `Model` identity-map write for provided keys only registers int|string keys
  (also fixes a PHPStan level-max cast error).

## v1.0.14 (2026-09-18)

### Fixed
- `Http::request()` now honours the declared `Content-Type` when encoding an
  array body. An explicit `application/x-www-form-urlencoded` previously
  forced JSON encoding, so form-based integrations (e.g. Cloudflare Turnstile
  `siteverify`) were rejected with `missing-input-secret`. Encoding rules are
  extracted to `Http::encodeBody()` and covered by offline unit tests.
- `HttpEncodeBodyTest` added (4 tests): form-urlencoded default, explicit
  form Content-Type, JSON Content-Type, and non-array passthrough.

## v1.0.13 (2026-09-18)

### Added
- `make:crud --simple` now generates the documented direct Model-to-Controller
  shape without unused service and repository classes.
- Full CRUD scaffolding now includes update/delete success and not-found feature
  test coverage.
- Added reusable release, diagnostics, and soak tooling under `tools/`.

### Documentation
- Documented CRUD generation modes and opt-out flags.
- Added release hygiene checks for secrets and generated artifacts.
- Refreshed MCP integration and performance documentation.

## v1.0.12 (2026-09-15)

### Added
- Add `Schema::hasForeignKey()` with MySQL, MariaDB, PostgreSQL, and SQLite support.
- Make foreign-key introspection reusable by idempotent application migrations.

### Fixed
- Preserve the official `ThrottleMiddleware` downstream-exception rethrow fix in the 1.0.x release line.

## v1.0.11 (2026-09-15)

### Added
- Add `TRACE_ENABLED=true` for production trace capture without enabling debug responses.
- Keep request, response, query, and middleware trace data available to safe replay workflows.

## v1.0.10 (2026-09-15)

### Fixed
- Remove deprecated `openssl_free_key()` calls from RS256 JWT signing and verification.
- Avoid missing database-config warnings when booting temporary or diagnostic projects.
- Make storage symlink failures quiet on Windows where symlink privileges are unavailable.
- Make test fixture cleanup and setup cross-platform and deterministic.

## v1.0.9 (2026-09-15)

### Fixed
- `siro new` no longer copies the framework's `composer.lock` into a new
  application, avoiding a corrupted lock file after project-name substitution.

## v1.0.8.1 (2026-09-14)

### Fixed
- Contract verification skips scheduler-only route files instead of aborting
  the API contract check.

## v1.0.8 (2026-09-14)

### Added
- `Blueprint::dropForeignByColumn()` resolves physical foreign-key names.
- Query-capture N+1 diagnostics via `Database::getNPlusOneQueries()`.

### Fixed
- Model `$with` eager loading now applies consistently to `get()`, `paginate()`,
  and `cursorPaginate()`.
- Cursor pagination hydrates raw rows before eager loading.

## v1.0.7 (2026-09-13)

Production-hardening batch (found via ERP Lite prod traffic):

- `JsonMiddleware` lets `multipart/form-data` through (file uploads got a
  blanket 415 before). `SIRO_JSON_STRICT=1` restores the old behavior.
- `whereDate/whereMonth/whereDay/whereYear/whereTime` bind through generated
  *named* placeholders — no more HY093 "mixed named and positional
  parameters" when combined with other `where()` calls.
- `Model::save()` normalizes `bool`-cast attributes to 0/1 for the driver
  (PHP `false` binds as `''` and fails MySQL strict mode with 1366).
- New `ModelQueryBuilder::firstArray()/getArray()` — plain-array variants
  of `first()/get()` for repositories (extra keys on Model objects are
  silently swallowed by `$fillable`).

## v1.0.6 (2026-09-11)

- Sync version strings with tag (v1.0.4 tag ref was superseded by v1.0.5
  during the Packagist metadata fight; no code changes).

## v1.0.4 (2026-09-11)

- ThrottleMiddleware file fallback rethrows downstream errors instead of
  masking them as `429 Rate limiter fallback processing failed` (same rule
  the Redis path already had: only own counter-state failures degrade).

## v1.0.3 (2026-09-11)

- OPTIONS preflight runs only `CorsMiddleware` with the already-built request.
  The group pipeline is empty at dispatch time and returned a bare 204 with
  no `Access-Control-Allow-Origin` (broke browsers on FrankenPHP).
- `Request::parseHeaders()` supplements empty `getallheaders()` from
  `$_SERVER` so `Origin` survives FrankenPHP workers.

## v1.0.0 (2026-09-07)

First stable release — API stability promise in effect. **No breaking changes from
v0.41.0**: all code written against v0.41.x continues to work unchanged.

### 🛡️ Production Hardening (Phase B)
- **Cache stampede protection**: `Cache::remember()` uses per-key locking so exactly one
callback executes under concurrent cache-miss load (26 tests; in-memory verified, Redis caveat documented)
- **48-hour production soak PASS**: 30,453,532 requests / 0 framework fatals / 0 unexpected 5xx
(~40 real errors per 30.45M = 0.00013%) / FPM RSS drift +0.03MB over 48h — flat memory, no leak (`B2_SOAK_REPORT.md`)
- **Queue hardening**: poison-job resilience + exponential retry backoff verified; 72 tests, 266 assertions;
long-run 1,000 jobs with 0KB memory growth

### 📜 Release Contract (Phase C)
- **API surface freeze**: 208 public classes classified STABLE/INTERNAL/EXPERIMENTAL in `API_SURFACE.md`,
guarded by `ApiStabilityTest` — breaking changes now require a major version bump
- **Delivery semantics (ADR-013)**: DB queue = at-least-once, Redis queue = at-most-once, with documented
application idempotency requirement
- **Trace/Replay contract**: risk-aware replay (`--force` for side-effect traces), explicitly documented limits
- **Upgrade guide**: v0.27 → v0.35 → v0.40 → v0.41 → v1.0 with zero migration steps

### 🏗️ Release Engineering
- **Cross-platform CI**: PHP 8.2/8.3/8.4 × Linux/Windows/macOS matrix (33 check-runs);
all 95 CLI commands smoke-tested on every combination
- **Mutation testing gate**: Infection MSI floor in CI (baseline 21%, ratchet target 80%)
- **Security gates**: `composer audit`, gitleaks, 42 security unit tests — 0 known advisories
- **Version plan**: no v0.42/v0.43; next stops v1.0.1 (patch) and v1.1.0 (Model Events, Accessors, Enum casting)

---

## v0.41.0 (2026-08-25)

### 🔍 Trace/Replay Level-2: Captured Execution Context + Risk-Aware Replay
- **Outbound HTTP tracing**: `Http::getCapturedCalls()` captures method, sanitized URL, status, duration, error for all requests through `Siro\Core\Http`
- **Queue trace correlation**: `Queue::push()` attaches `_source_trace_id` from current request to job data
- **TraceData**: New `outbound_http[]` and `queue_jobs[]` fields in trace JSON (optional, backward-compatible)
- **Side-effect detection**: `LogReplayCommand::analyzeAndDisplayRisks()` scans SQL queries for write operations, counts outbound HTTP and queue jobs
- **Safe-by-default guard**: Risky traces (DB writes, outbound HTTP, queue jobs) require `--force` to replay; non-idempotent methods (POST/PUT/DELETE/PATCH) also require `--force`
- **Capture lifecycle cleanup**: `Http::setCaptureEnabled(false)` + `Http::clearCapturedCalls()` always run in `finally` block of `App::run()`
- **MakeTestCommand**: Generated tests include source trace provenance + side-effect warnings; auth always via `$this->authenticate()` abstraction
- **Response::getRequestTraceId()**: New getter for current request trace ID
- 48 new tests, 192 assertions, 0 regressions

---

## v0.40.0 (2026-08-20)

### 🏢 Enterprise Quality
- Line coverage **80%** statements (14,294 / 17,867)
- Mutation Score Indicator (Infection): **Auth 82%**, **Middleware 83%** — combined **~83%**
- Test suite: **406 tests passing** (+117 enterprise tests: JWT RS256/rotation/blacklist, ApiKey bcrypt, CSRF double-submit, Redis throttle, CORS/CSP/ETag/Idempotency)

### 🧪 Testing Infrastructure
- `infection-auth.json` + `phpunit-auth.xml` — isolated Auth mutation profile
- `infection-middleware.json` + `phpunit-middleware.xml` — Middleware mutation profile
- Coverage pipeline: clover/XML/junit pre-generation + `infection --skip-initial-tests`

> v0.36–v0.39 were internal QA iterations toward the 80%/MSI targets above (no public API changes).

## v0.35.1 (2026-08-01)

### Security (enterprise hardening)
- Immutable audit trail: `Audit` HMAC-SHA256 chained JSONL log; `audit:verify` detects modification/deletion, `audit:log` appends manual entries
- AuditMiddleware now writes 401/403/429/sensitive events to the tamper-evident trail
- Encrypted credentials: `.siro_auth.json` and `api-test-auth.json` tokens encrypted with APP_KEY (`enc:` prefix, legacy plaintext readable)
- Replay SSRF hardening: `log:replay`/`fix` validate host (host[:port]/[ipv6]) and reject path control chars
- `key:generate` refuses to rotate existing/production JWT_SECRET without `--force`
- `siro new` no longer leaks `.env` secrets / debug artifacts into new projects; regenerates `.env` from `.env.example`
- `.gitignore`: `.siro_auth.json`, audit/trace logs, `deploy.json`

### Killer feature — Debug workflow (Why → Replay → Fix → Test → Regression)
- `api:test` now writes request traces (in-process dispatch previously bypassed the trace hook) so `debug:last`/`why` can analyze failures
- `fix --last` reconstructs the last test from history schema (was expecting a nonexistent `command` key)
- `fix` watcher runs the last test via the Siro CLI (was executing a bare command)
- `log:replay --set key=val` (space syntax) now works alongside `--set=key=val`
- `db:why` suggests indexes for SQLite `EXPLAIN QUERY PLAN` (`SCAN <table>`, `USE TEMP B-TREE FOR ORDER BY`)
- `replay --test` generates a PHPUnit regression test from any trace

### Reliability
- `benchmark` validates `--iterations`/`--warmup` (no DivisionByZero); `--json` output is clean (no banner pollution)
- `config:cache` reports write failures instead of false success
- `db:backup`/`db:restore` no longer stubs: real `VACUUM INTO` snapshot + integrity-validated restore (`.gz` supported)
- `db:seed` wraps seeder execution (friendly errors, no stack trace); ProductSeeder idempotent
- `db:backup`/`db:health`/`db:check`/`db:stats`/`db:optimize` now support MySQL in addition to SQLite
- `make:crud --simple` generates the Resource file (was referencing a non-existent class)
- `make:migration` derives the table name from the migration name
- `siro new` keeps a valid composer `name` (`sirosoft/api`)
- `make:*` sanitize non-ASCII class names; reject empty-after-sanitize
- `env:switch` restores `.env` from `.env.backup` when the profile is missing
- `new:project` no longer emits output from its constructor
- `live` watcher no longer kills all `php.exe` on Windows (targeted PID kill via netstat)
- `help` lists all 93 commands (was a hardcoded subset of ~60)
- English messages replace hardcoded Vietnamese in `env:check` and comments

### Performance
- `trace:list` uses a bounded scan (O(limit) memory) — 505ms → ~161ms at 1000 traces

### PHPUnit 12 readiness
- 76 doc-comment metadata (`@dataProvider`, `@test`) migrated to PHP 8 attributes (`#[DataProvider]`, `#[Test]`)
- Fixed test-isolation leaks: ConfigTest/SecurityFixesTest/PenetrationTest now restore `$_ENV['APP_KEY']`/`getenv`
- EnvTest captures the intentional SIRO_ENV notice
- Result: **2870+ tests / 5000+ assertions, 0 failures**
# Changelog — siro-core

## v0.35.0 (2026-06-07)

### 🚀 Features
- Redis queue driver: `Queue::driver('redis')` and `QUEUE_DRIVER=redis` for high-throughput background jobs
- Mercure/WebSocket integration: `Mercure::publish()` for Server-Sent Events, auto-publish on Model create/update
- Mercure CLI: `php siro mercure:subscribe <topic>` for subscribing to topics from the terminal
- Redis rate limiter driver: `ThrottleMiddleware` now supports `redis` driver for high-traffic production
- Email verification flow: built-in token generation, confirmation endpoint, and resend support
- Demo workflow mode: `php siro demo` scaffolds a sample API for client presentations

### 🔧 Debug & Observability
- Enhanced trace filtering: `log:trace --query`, `--error-type`, `--duration` filters added
- Replay diff highlighting: color-coded before/after comparison in terminal
- Structured error output: `--json` flag on error commands for CI integration

### 🧪 Testing
- 19,200+ tests, 0 errors, 0 failures
- PHPStan level max: 0 errors
## v0.34.0 (2026-06-03)

### 🚀 Performance
- Route matching: **14,971 ops/sec** (17x vs v0.29)
- Validator: cached `explode('|', $ruleLine)` results
- ThrottleMiddleware: replaced atomic rename with direct ftruncate+fwrite (Windows fix)

### 🛡️ Security
- Auth header redacted in trace/debug output ([`TraceData`])
- `Response::error()` now returns consistent `meta` envelope (matching `success()`)
- `db:health/check/stats/backup/restore/optimize/benchmark` — marked SQLite-only restriction
- `idempotency UPSERT` — driver-specific syntax (MySQL/PgSQL/SQLite)

### 🐛 Bug Fixes
- **DatabaseInstance::purgeAll()**: clear `$preparedStatements` (stale PDO statements leaked between test classes)
- **Schema::resetPdo()**: purgeAll now resets Schema's static PDO cache
- **SoftDeletes**: direct `$this->attributes[]` access (bypass fillable — broke soft-delete on real models)
- **Model**: `$attributes`, `$original`, `$exists`, `$relations` changed from `private` → `protected` (trait access)
- **QueryBuilder::upsert()**: added driver-specific UPSERT syntax (`ON CONFLICT` for SQLite/PgSQL)
- **ThrottleMiddleware**: Windows `rename()` → `ftruncate`+`fwrite` with `LOCK_EX`
- **Idempotency::storeResponse()**: driver-specific UPSERT (was MySQL-only `ON DUPLICATE KEY UPDATE`)
- **Router::saveToCache()**: `<?php exit; ?>` + JSON format (was `<?php return var_export(...)`)
- **LoggerInstance::boot()**: create subdirectories eagerly (daily, main, traces)
- **App::validateSecurityConfig()**: descriptive exception message (specific, not generic)
- **Mail**: use `Console::VERSION` instead of stale `'0.8.4'` fallback

### 🧪 Testing
- 19,190 tests, 0 errors, 0 failures
- PHPStan level max: 0 errors
- Migration recording: failed migrations no longer recorded (allows retry)
- TestCase: remove `jobs` table pre-creation (migration creates it with different schema)
- ProductTest: `static::$adminHeaders` — authenticate once per class, stale DB cleanup

### 📦 Dependencies
- `phpstan/phpstan`: `*` → `^2.1`
- `cyclonedx/cyclonedx-php-composer`: `*` → `^6.0`
- `phpunit/phpunit`: exact `11.5.55` → `^11.5.55`
- `infection/infection`: `^0.29` → `^0.29 || ^0.30`

### 🗑️ Deprecated / Removed
- `Router::saveToCache()`: old `<?php return var_export(...)` format removed
- `ThrottleMiddleware`: tmp file + rename pattern removed (direct write with LOCK_EX)

### 🔧 CLI
- `serve`: default port 8080 (was 8000 — help said 8080)
- `live`: default port 9090 (was 8080 — help said 9090)
- `make:job`: removed `--delay=60` from doc (not implemented)
- `test`: `$filter`/`$coverage` variable un-overloaded
- `db:show/deploy/log:replay/log:export/make:openapi`: registry usage strings synced with actual flags
- All `db:*` commands: documented SQLite-only restriction
