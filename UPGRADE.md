# Upgrade Guide — SiroPHP v1.0

## Overview

v1.0.0 is the first stable release with an **API stability promise**. From this
version forward, public API changes that break compatibility require a major
version bump. The public method surface is guarded by `ApiStabilityTest`.

**There are no breaking changes from v0.41.0 to v1.0.0.** All code written
against v0.41.x continues to work unchanged.

---

## Unreleased (v2.0.0 major)

This is a **major version**: it contains two breaking changes on the stable track. Everything else in this release is behaviour fixes only.

### Gate `before()` hooks now receive the ability name first (BC break)

Before (v1.x):

```php
Gate::before(fn (?array $user): ?bool => ($user['role'] ?? '') === 'super-admin' ? true : null);
```

After (v2.0.0):

```php
Gate::before(fn (string $ability, mixed $user): ?bool => ($user['role'] ?? '') === 'super-admin' ? true : null);
```

Every hook that declares parameters must be updated: under the new call a 1-arg hook would silently receive the ability string as `$user`. Hooks that declare no parameters are unaffected (extra arguments are ignored).

### `select()` / `groupBy()` no longer accept function-like strings (BC break)

Before (v1.x) — throws `InvalidArgumentException` in v2.0.0:

```php
DB::table('orders')->select('COUNT(*) AS total')->get();
DB::table('orders')->select('id AS user_id')->get();
DB::table('orders')->groupBy('YEAR(created_at)')->get();
```

After (v2.0.0):

```php
DB::table('orders')->selectRaw('COUNT(*) AS total')->get();
// or: DB::table('orders')->select(DB::raw('COUNT(*) AS total'))->get();
DB::table('orders')->selectRaw('id AS user_id')->get();
DB::table('orders')->groupByRaw('YEAR(created_at)')->get();
// or: DB::table('orders')->groupBy(DB::raw('YEAR(created_at)'))->get();
```

Plain column names, `*`, `table.*`, and numeric literals still work unchanged.

---

## v1.6.7 → v1.6.8 (2027-01-01)

No breaking changes and no stable public API signature changes.

- **Trusted proxies:** `APP_TRUSTED_PROXIES` CIDR entries (IPv4 + IPv6) are
  now honoured instead of silently dropped, and `X-Forwarded-For` is
  resolved from the rightmost untrusted entry. Keep the trusted list as
  narrow as your real proxy hop — do not trust whole private ranges unless
  every host in them is a proxy you control.
- **Tracing cost:** retention cleanup is throttled across processes to once
  per `LOG_CLEAN_INTERVAL_SECONDS` (default `3600`; `0` restores per-write
  cleanup), and the new `TRACE_SAMPLE_RATE` (default `1.0`, clamped to
  `[0, 1]`) samples production tracing per request. Defaults preserve the
  previous full-fidelity behaviour apart from the cleanup throttle.
- **Contact email:** public contact / `support.email` is now
  `founder@sirophp.com`.

---

## Unreleased (v1.6.x patch)

Behaviour fixes and small additive features only — no stable public API
signature changes, no breaking changes.

### Validator strictness (shipped in 1.6.2, present in 1.6.3) + `bool` / `size` / `date_format` aliases (issue #134)

The post-1.6.1 enforcement round changed Validator behaviour in ways
that can break a consumer upgrading across it (e.g. 1.3.1 → 1.6.3),
even though the 1.6.3 release notes listed only bug fixes:

- **Unknown rule names now throw** `InvalidArgumentException`
  instead of being silently ignored. A typo in a rule string — or a
  rule name core does not implement — is now a loud programmer
  error, never a skipped check. (Empty segments from a trailing
  `|` are still ignored.)
- **`array`, `string`, `boolean` and `image` are now enforced.**
  They were previously unregistered names, silently ignored like
  any unknown rule. Code that validated with e.g. `nullable|array`
  and then ran its own `is_array()` check returning 422 now gets a
  `ValidationException` from `$request->validate()` before its own
  check runs — through the HTTP kernel that is still a 422, but
  direct controller calls (tests) will see the exception escape.

To keep Laravel-style rule strings working under the strict check,
core now implements the three names consumers were actually using:

- **`bool`** — alias of `boolean`, identical semantics
  (`true`/`false`, `1`/`0`, `'1'`/`'0'`/`'true'`/`'false'`).
- **`size:N`** — exact equality, measured with the same uniform
  rule as `min`/`max`: numbers and numeric strings by numeric
  value (`'123'` has size 123, **not** length 3 — this differs
  from Laravel, which measures length unless a numeric rule is
  present), non-numeric strings by trimmed length (`'VND'` passes
  `size:3`), arrays by element count, valid uploaded files by
  ceil KB. Booleans always fail.
- **`date_format:FMT`** — the value must be a string that parses
  under the PHP date format `FMT` and round-trips exactly
  (`date_format:Y-m-d` accepts `2026-12-05`, rejects `05/12/2026`,
  `2026-02-30` and `2026-2-3`). A wrong-format value is a normal
  validation failure, never an exception.

A missing or invalid parameter (`size` with no `:N`, `date_format`
with no `:FMT`) throws `InvalidArgumentException`: that is a
programmer error in the rule string, and both names threw as
unknown rules before this change, so nothing that worked before
breaks. No consumer code changes are required for `bool`/`size`/
`date_format` — upgrading core is enough.

### DB/relations bug fixes (4 Dec 2026)

- **`withCount()` counts now land on the model.** Previously the computed
  `*_count` was silently discarded for any model with non-empty
  `$fillable`. It is now written via `Model::setInternalAttribute()`.
  Also fixed: an explicit alias is now the attribute name as documented —
  `withCount('posts as post_count')` yields `post_count` (previously
  `post_count_count`).
- **`JoinClause::where()` now binds its value.** Previously it emitted
  literal `? = ?` with bindings that were never substituted, silently
  returning 0 rows. Join value conditions now compile to named
  `:join_N` placeholders bound in SQL order. New symmetric
  `orWhere()` and `JoinClause::compileWithBindings()` /
  `SqlCompiler::compileJoinsWithBindings()`.
- **`Blueprint::foreignId()` now matches `id()`.** It compiles to
  `BIGINT UNSIGNED` (MySQL), `BIGINT` (PostgreSQL), `INTEGER` (SQLite)
  instead of `VARCHAR(36)`/`TEXT`, so a foreign key against `id()` no
  longer fails on MySQL with error 3780. Existing tables are unaffected;
  only newly generated DDL changes.
- **`QueryBuilder::upsert()` gains an optional conflict target.**
  `upsert($data, $update, $conflict = null)`: on SQLite/PostgreSQL the
  third argument is the `ON CONFLICT` target, separate from the `SET`
  columns — e.g. `upsert(['code' => 'A', 'val' => 'y'], ['val'], ['code'])`
  now updates the value instead of failing with `ON CONFLICT clause does
  not match any PRIMARY KEY or UNIQUE constraint`. Omitting it preserves
  the old behaviour (`$update` doubles as the conflict target). MySQL
  ignores the third argument.

### API-key rate-limit plans now persist (P0-6 / O4)

The `api_keys` table gains a `plan` column (`VARCHAR(50) NOT NULL DEFAULT
'free'`). Plan tiering finally works end to end from the database:

- New keys take a plan: `ApiKey::create('Partner', 'read,write', 1, 0, 'partner')`
  or `php siro make:apikey "Partner" "read,write" 365 partner`.
- `ApiKey::setPlan($token, $plan)` changes the plan of an existing key.
- `ApiKey::validate()` and `ApiKey::listForUser()` now return the stored
  `plan`; `ApiKeyMiddleware` forwards it to `ThrottleMiddleware`, so
  `ThrottleMiddleware::definePlan('partner', 'partner')` fires from the
  stored plan — previously it only fired when the key data already carried
  a `plan` (in-memory only).

Migration required for existing installs — pick one:

- `php siro migrate` (migration `2026_12_03_130000_add_plan_to_api_keys`
  adds the column to an existing table; existing keys get `'free'`), or
- re-run `php siro make:apikey-table`: `Auth\ApiKey::createTable()` now
  adds a missing `plan` column to a pre-existing table in place.

Fresh installs get the column from `createTable()` directly. Plan names are
normalized (lowercase, trimmed, at most 50 characters); empty falls back
to `'free'`.

### HTTP bench suite (P0-8)

`php scripts/bench-http.php` (or `composer bench:http`) runs a reproducible
HTTP benchmark — hello / CRUD / auth workloads against a real `php -S`
server — and writes a raw JSON log under `docs/bench-logs/`. See
`docs/BENCHMARK.md` for the method and the latest numbers.

---

## v1.6.1 → v1.6.2 (2026-12-01)

Behaviour fixes only — no stable public API signature changes. The items
below change behaviour that was previously broken or silently wrong; read
them if you relied on the old behaviour.

- **Scheduler `withoutOverlapping()` is true de-overlap again.** The mutex
  is released when the task finishes (in a `finally` block), so an
  `everyMinute` task runs every minute again. The TTL remains only as a
  crash safety net for a process that dies mid-run. This reverses the
  v1.6.1 wording ("the mutex is still not released after a run
  (1440-minute TTL, unchanged)").
- **Http ignores ambient proxy variables by default.** `http_proxy` /
  `https_proxy` / `no_proxy` are no longer honoured unless you opt in
  with `Http::proxy(...)`. If your app relied on the ambient proxy, set
  it explicitly. The SSRF validator now assumes a direct connection.
- **Http responses are capped at 10 MB by default.** Raise or disable it
  with `Http::maxResponseSize()`, or pass a per-request override
  (0 = unlimited). `RuntimeManager::download()` is uncapped.
- **Validator now enforces documented rules.** `integer`, `required`,
  wildcards (`tags.*`, `items.*.product_id`), `required_if`, `image`,
  `array`, `string`, `boolean`, `min`/`max` and `date` were silently
  ignored or lax in places; they now validate (or fail) as documented.
  Consequences: an unknown rule name now throws `InvalidArgumentException`
  (so `pdf`/`extensions` must go through `Request::validateFile()`, not
  `validate()`); `date` accepts only real `Y-m-d` / `Y-m-d H:i:s` dates
  (no relative strings like `tomorrow`); the `max` rule's special case
  for a field literally named `phone` is removed (use `regex`).
- **Real server environment wins over `.env`.** Variables already set in
  the real environment are no longer overwritten by `.env` files.
  Read precedence in `Env::get()` is `$_ENV` > `getenv()` > default, so a
  stale `$_ENV` value shadows a later `putenv()` for the same key — in
  tests and on long-running workers, set and restore both channels (see
  the hermetic swap helper in `docs/TESTING.md`).
- **JWT tightening.** Tokens whose `exp` is exactly `now` are now expired
  (`exp <= now`). `iss` is validated on decode only when an expected
  issuer is configured (`JWT::decode(..., ['iss' => '…'])` or
  `JWT_ISSUER`). `aud` is enforced only when passed to `decode()`
  (`['aud' => '…']`). `Encrypter` rejects keys shorter than 16 chars.
- **Session `Secure` cookie is scheme-based.** The cookie is `Secure`
  only on HTTPS requests, so sessions persist over plain HTTP
  (including `php siro serve`).
- **Queue timeouts are enforced.** With pcntl available an over-running
  job is interrupted by SIGALRM at its timeout; without pcntl the
  overrun is logged as a warning after the job. JSON-array job payloads
  are dead-lettered immediately instead of being retried.
- **`QueryBuilder::where()` / `orWhere()` reject array values** with
  `InvalidArgumentException`; use `whereIn()`.
- **`serve` / `live` bind `127.0.0.1` by default** (was `localhost`);
  use `--host` for LAN access.
- **Empty results exit 0** in `trace:list`, `log:tail`, `debug:last`,
  `replay`, `test:regression` and `db:why --slow`.
- **`make:openapi` / `make:postman` refuse to overwrite** an existing
  spec/collection unless `--force` is passed; regenerating the default
  files therefore now requires `--force` on repeat runs.
- **`log:replay` no longer auto-registers a user on a 401**; pass
  `--allow-register` to opt in (a random per-run password is printed
  once). The hardcoded replay password is removed.
- **SVG uploads are removed** from the upload allowlist (stored-XSS
  vector).
- **Env cache hardening.** Sensitive keys (`*_URL`, `*PASSWORD*`,
  `*SECRET*`, `*TOKEN*`, `*KEY*`) are never cached; `Env::cache()`
  refuses when `APP_KEY` is shorter than 16 chars.
- **Ai/ track (EXPERIMENTAL):** `Agent::run()` gains a `truncated` key;
  `streamAsk()` now throws on SSE error events instead of returning an
  empty reply; Gemini tool-call ids are generated (`call_…`) instead of
  the tool name — match on `name`, not `id`. The new `embedding_model`
  setting (`config/ai.php`, `AI_EMBEDDING_MODEL` /
  `AI_GEMINI_EMBEDDING_MODEL`) makes `embeddings()` post the embedding
  model instead of the chat model.

## v1.6.0 → v1.6.1 (2026-11-30)

**Breaking change inside the EXPERIMENTAL `Ai/` track only (audit H1
fix); no changes to any stable API.** `Tool::isMutating()` is removed:
mutability is no longer self-reported by the tool — it is declared by
the application at registration time,
`$registry->register($tool, mutating: true)`. If you implemented `Tool`,
delete your `isMutating()` method. If you registered a mutating tool,
pass `mutating: true` at registration (previously the tool reported
it). Read-only tools still run without approval; mutating tools still
require an approver. `make:tool --mutating` now generates the
registration snippet with `mutating: true` instead of an `isMutating()`
stub. A tool registered as read-only is trusted as read-only — register
third-party or unreviewed tools as mutating.

### Other behaviour changes in v1.6.1 (PR #116)

**Silent changes — check before deploying:**

- **AI budget settle floor.** A successful AI call is now charged at
  least its reserved estimate, even when the provider reports zero or
  missing usage (Gemini embeddings always report zero; some
  OpenAI-compatible vendors omit `usage`). Previously such calls were
  refunded to zero, so the daily token budget was unenforceable
  against them. If you tuned `daily_token_budget` against the old
  behaviour, re-check it — calls that used to be free now consume
  budget. Usage above the estimate is still charged in full; failed
  calls keep their reservation.
- **JWT `iat` now required.** Tokens without an `iat` claim (or with a
  non-numeric / non-positive `iat`) are now rejected. Tokens issued by
  other issuers without `iat` will stop working — re-issue them with
  `iat` set. (`exp` exactly equal to `now` is still accepted; `iss`
  is still never checked on decode.)

**Other changes:**

- `ModelQueryBuilder::has()` throws `RuntimeException('Unsupported SQL
  operator: ...')` for operators outside `= != <> > >= < <= LIKE NOT
  LIKE` instead of silently coercing them to `>=` (which returned
  wrong rows, e.g. `has('pets', '<', 2)` compiled to `COUNT >= 2`).
- A weak `JWT_PREVIOUS_SECRET` (< 32 chars or a placeholder) is now
  ignored on rotation instead of trusted — tokens signed with it are
  rejected. Use a strong previous secret, or re-issue tokens after
  rotating.
- `Session::regenerate()` now deletes the old session id on the Redis
  driver too (previously the old id stayed valid after rotation).
- AI multi-tool rounds: Anthropic tool results merge into one `user`
  message and Gemini `functionResponse` parts into one `role:"user"`
  content per round (previously a 2-tool round produced an invalid
  message sequence the provider rejected with 400); the legacy
  `role:"function"` is never sent. OpenAI behaviour is unchanged.
- Scheduler `withoutOverlapping()` mutex keys are now stable across
  processes (from `->name('...')`, else the closure's source location,
  else the command string); closure keys were previously derived from
  `spl_object_id()`, so the lock could never match across
  `schedule:run` invocations. String tasks keep their legacy key.
  Acquisition is now atomic; the mutex is released when the task finishes (in a `finally` block), so `withoutOverlapping()` is true de-overlap — an `everyMinute` task runs every minute again. The TTL remains only as a crash safety net for a process that dies mid-run.
- `make:auth` now generates 4 migrations (see `docs/CLI.md`,
  "make:auth") and merges auth routes into `routes/api.php` instead of
  overwriting it. Run `php siro migrate` after `make:auth`.
- `make:crud --force` no longer corrupts `routes/api.php` when the
  regenerated block is the last one (it previously consumed the `/api`
  group's closing `});`, leaving the file unparseable).

### Audit #3 fixes in v1.6.1

- **Scheduler mutex keys now distinguish objects by state.** If you
  schedule closures over objects in a loop (e.g. per-tenant tasks)
  without `->name()`, each task now correctly gets its own mutex —
  previously only the first ran. If a bound object exposes no readable
  state, give the task an explicit `->name()` or it will still share a
  mutex with other tasks over objects of the same class.
- **`BudgetTracker::settle()` must pair with `reserve()` on the same
  instance.** A settle with no matching reservation is now a no-op and
  over-claims clamp to what was reserved. All in-framework callers
  already pair them; only custom callers that reserve on one instance
  and settle on another are affected.
- **`JWT::rotateKey()` rejects weak new secrets.** Rotating to a
  < 32-char or placeholder secret now throws instead of bricking auth.
- **`Queue::push()` validates job names.** Empty/blank/malformed job
  names and non-JSON-encodable data now throw `InvalidArgumentException`
  at push time. `Queue::push(..., timeout: N)` still raises N < 30 to
  30 (now documented).
- **`make:*` generators reject invalid class names** (digit-leading or
  PHP reserved words) with exit 1 instead of writing unparseable PHP.
- **Blueprint auto index names are capped at 64 bytes** (deterministic
  hash suffix). Use `Blueprint::autoIndexName()` to compute the name
  for `dropIndex()`/`dropUnique()` on a long auto-named index created
  after this change.
- **Embeddings count mismatch now throws.** `embeddings()` throws
  `AiException` when the provider returns fewer/more vectors than the
  input count; `GeminiProvider::chat()` translates legacy
  `role:"function"` messages to the documented `user`/`model` shape.
  Empty tool args now encode as `"{}"` on the OpenAI wire.

---

## v1.5.3 → v1.6.0 (2026-11-29)

**There are no breaking changes from v1.5.3 to v1.6.0.** This is a
feature release: the new `Ai/` runtime (G9) — provider abstraction with
OpenAI-compatible/Anthropic/Gemini providers, chat + SSE streaming +
structured output, agent + tool registry with a mandatory approval gate,
MCP client, embeddings + similarity search, conversation memory + daily
token budget — plus 3 new CLI commands (`ai:test-connection`,
`make:agent`, `make:tool`; 102 → 105). No API changes to existing code;
no migration needed unless you use the new AI features (a sample
migration is included for conversation memory).

---

## v1.5.2 → v1.5.3 (2026-11-28)

**There are no breaking changes from v1.5.2 to v1.5.3.** This is a
bug-fix + cleanup release: six small CLI behaviour fixes from the CLI
eval (§3 — `tinker` TTY exit code, `queue:work --tries`/`--sleep`,
`api:contract` strictness, `log:export` CSV deprecation), the `Cli`
testsuite is now part of the release gate, and a whole-repo phpcs
cleanup (1,118 errors + 912 warnings → 1 error + 15 warnings kept
deliberately). No API changes; no migration needed.

---

## v1.5.1 → v1.5.2 (2026-11-28)

**There are no breaking changes from v1.5.1 to v1.5.2.** This is a
performance patch: `App::discoverPackageProviders()` no longer parses the
whole `vendor/composer/installed.json` on every boot when no package declares
a provider (in-process re-boot min 1.72–1.83 ms → 0.39–0.57 ms, best case with
warm OPcache; a fresh-process cold start is ~85–120 ms — re-measured 30 Nov 2026,
PHP 8.4.28). No API changes; no
migration needed.

---

## v1.5.0 → v1.5.1 (2026-11-28)

**There are no breaking changes from v1.5.0 to v1.5.1.** This is a bug-fix
patch: OAuth2 authorize error handling (O2), `make:openapi` empty-spec exit
code (O3), CLI command-count assertions, `make:crud` seeder/migration fixes,
`db:explain` forwarding, two new commands (`schedule:list`, `route:cache`),
and 50 CLI runtime fixes from the full smoke test. No API changes; no
migration needed.

---

## v1.4.2 → v1.5.0 (2026-11-27)

**There are no breaking changes from v1.4.2 to v1.5.0.** All features below
are opt-in: the legacy error envelope stays the default, the old flat
`throttle` signature keeps working unchanged, and OAuth2, webhooks and the
contract gate add nothing unless explicitly enabled/used.

### OAuth2 partner authentication (opt-in)

G2 adds optional OAuth2 partner authentication (`docs/OAUTH2.md`):
`league/oauth2-server` is a `suggest` dependency only — existing apps install
nothing new and boot unchanged. To enable it, run `composer require
league/oauth2-server laminas/laminas-diactoros`, `php siro make:oauth-keys`,
then `php siro make:oauth-client`. `Auth/JWT.php` gains an optional `scope`
claim; existing JWTs without a scope keep working exactly as before.

### RFC 7807 Problem Details (opt-in)

`Response::problem()` already existed but had no callers. v1.5.0 wires it up:
`App::run()` now returns a problem-details body when the client asks for it.

| How to opt in | Effect |
|---|---|
| `Accept: application/problem+json` | That request's errors come back as RFC 7807 (`type`/`title`/`status`/`detail`/`instance`, plus `errors` for validation) with `Content-Type: application/problem+json`. |
| Register API version 2 (`VersionMiddleware::register(2)`) | Problem details become the default error format for that app. |
| Config `api.problem_details_default = true` or env `SIRO_PROBLEM_DETAILS_DEFAULT=1` | Problem details become the default app-wide. |

Stable `type` URIs: `https://siro.dev/problems/validation-failed` (422),
`.../not-found` (404), `.../forbidden` (403), `.../malformed-body` (400),
`.../internal-server-error` (500). The 500 `detail` is always the generic
`Internal Server Error` — the exception message is never leaked.

Migration required: none, unless you want the new format (pick one row above).

### Throttle tiers (opt-in)

`ThrottleMiddleware::define('pos', 600, 1, 'user')` registers a named limiter;
routes use it with `->middleware(['throttle:pos'])`. Key strategies: `'ip'`
(default), `'user'`, `'api_key'`, or a callable `(Request): string`. Plans from
API keys map to limiters with `ThrottleMiddleware::definePlan('partner', 'partner')`.

`rate:status` now lists defined tiers and shows each entry's tier. The old
call `->middleware(['throttle:60,1'])` (flat limit) keeps working unchanged.

Migration required: run `php siro migrate` (migration
`2026_12_03_130000_add_plan_to_api_keys` adds a `plan` column, default
`'free'`, to an existing `api_keys` table — see "Unreleased (v1.6.x patch)"
above) or re-run `php siro make:apikey-table`. `ApiKeyMiddleware` forwards
the stored plan to `ThrottleMiddleware`, so `definePlan()` now fires from
the database.
### G5 — signed webhooks (new, opt-in)

Configure endpoints in `config/webhooks.php` (copy the shape from the
core repo's `config/webhooks.php`):

```php
return [
    'endpoints' => [
        ['url' => 'https://partner.example/hook', 'secret' => env('WEBHOOK_SECRET'), 'events' => ['order.created']],
    ],
    'default_secret' => env('WEBHOOK_SECRET', ''),
    'max_attempts' => 3,
    'timeout' => 10,
];
```

```php
use Siro\Core\Webhook\WebhookDispatcher;
use Siro\Core\Webhook\WebhookSigner;

// Dispatch (queues one delivery job per matching endpoint):
(new WebhookDispatcher())->dispatch('order.created', ['order_id' => 42]);

// Verify on the receiving side:
WebhookSigner::verify($rawBody, $request->header('X-Siro-Signature'), $secret);
```

Signature format: `X-Siro-Signature: t={unix_ts},v1={hmac_sha256(ts . '.' . body, secret)}`.
Replays older than 300s are rejected. Delivery retries with exponential
backoff (5/10/20/40/80/160s, capped at 300s) and dead-letters to
`failed_jobs` after `max_attempts`. Run `php siro queue:work` to deliver.

**Replacing SiroERP's `WebhookRetryCommand`:** the app command retried
failed deliveries from its own table. With core G5, dispatch through
`WebhookDispatcher` instead of writing your own delivery rows — retries
and dead-lettering are handled by the queue. Keep the app command (or a
thin wrapper) only for listing/replaying rows already in `failed_jobs`;
new deliveries should go through the dispatcher so the signature,
backoff and dead-letter behaviour are the same everywhere. No change to
the wire format is required on the receiving side beyond verifying
`X-Siro-Signature` (receivers that ignored signatures keep working).

### G7 — OpenAPI contract gate (new, CI only)

- `php siro api:contract --strict --coverage` now fails when a route has
  no spec operation (previously `--strict` alone passed in that case).
  Run it in CI on every PR; keep the committed spec regenerated by
  `make:openapi --force` — hand edits will fail the regenerate-and-diff
  step.
- `make:openapi --with-swagger` now also writes `public/docs/index.html`,
  so the UI is served at `/docs` (`/docs.html` still works).

### G3 — auto-CRUD (new, opt-in)

One line registers a model and gets the 5 standard REST endpoints — no
controller file, no scaffold (see `docs/ROUTER.md`, "Auto-CRUD"):

```php
$router->apiResource(Product::class, [
    'filterable' => ['status', 'category_id'],
    'sortable'   => ['created_at', 'price'],
    'includable' => ['category'],
    'fields'     => ['id', 'name', 'price', 'status'],
    'per_page'   => 15,
]);
```

**Whitelist is mandatory.** Every field/relation used in `filter` / `sort` /
`include` / `fields` must be listed in the matching option. Anything else
returns 400. An option left unset (or empty) means that param is rejected
outright — there is no "allow everything" mode.

**Authorization defaults to DENY.** Every action authorizes through `Gate`
before touching the database. The ability is `abilities[action]` when
configured, otherwise `{table}.{verb}` (`products.view`, `products.create`,
`products.update`, `products.delete`). An ability that was never defined
denies the request (403) — define your abilities (or pass `abilities`)
before exposing an `apiResource()` route, or every call will 403.
Row-level ownership is NOT enforced by auto-CRUD: it authorizes at the
ability level only, so add your own ownership check when a user must only
see their own rows (see `docs/SECURITY.md`).

Migration required: none — nothing changes unless you call `apiResource()`.

### 'json' cast — migration note (changed in v1.4.0, still applies)

v1.4.0 (PR #101) added the missing `case 'json'` in
`ModelSerialization::castAttribute()`: reading a `json`-cast attribute now
returns the **decoded native value** (array, scalar, or `null` for the
literal `'null'`); a stored string that is not valid JSON is returned
untouched instead of being silently swallowed into `[]`. Writing a plain
string now stores it JSON-encoded, so it round-trips. Before v1.4.0 the
declared `json` cast silently never ran, so apps often decoded by hand.

**Action required if you upgrade from ≤1.3.x: remove any hand-decoding of
`json`-cast attributes** — e.g. `json_decode($model->attr)`,
`json_decode((string) $model->attr)`, or a helper like
`Cast::decodeJsonValue($model->attr)`. The attribute is already decoded;
decoding it a second time returns `null` (`json_decode()` on an array
triggers "Array to string conversion"; on a plain non-JSON string it
returns `null`). Search the app for `json_decode(` applied to model
attributes declared with a `json` cast and delete the extra decode.

Found in SiroERP's trial upgrade to 1.5.0-dev (QC1): three tests failed
only because the app decoded twice — variant CRUD and draft-finalize
shipping-address read-back. The fix is app-side (drop the second decode);
nothing in core needs changing.

---

## v0.41.x → v1.0.0

### What changed (non-breaking)

| Area | Change | Migration required |
|------|--------|-------------------|
| **Cache** | `Cache::remember()` now has stampede protection (internal locking) | None — public API unchanged |
| **Queue** | DB queue delivery semantics documented as at-least-once | None — behavior unchanged, documentation clarified |
| **Queue** | Redis queue delivery semantics documented as at-most-once | None — behavior unchanged, documentation clarified |
| **Trace/Replay** | Risky replay requires `--force` (was already in v0.41) | None |
| **CLI** | Command count corrected from 99 to 95 | None — docs updated |
| **Security** | Shell escaping hardened in `serve`, `live`, `fix` commands | None — behavior unchanged |
| **Security** | Deploy `post_deploy` documented as trusted arbitrary shell | None |

### New in v1.0.0 (from v0.41)

| Feature | Description |
|---------|-------------|
| Cache stampede protection | `Cache::remember()` prevents duplicate callback execution under concurrent load |
| Production soak harness | 48-hour soak test infrastructure for runtime validation |
| Cross-platform CI | PHP 8.2/8.3/8.4 × Linux/Windows/macOS matrix |
| CLI smoke tests | All 95 commands verified with data-driven test suite |
| API surface freeze | 208 public classes classified as STABLE/INTERNAL/EXPERIMENTAL |

### Upgrade steps

```bash
# 1. Update the framework
composer update sirosoft/core

# 2. Run the test suite
php siro test

# 3. No migration needed — all public APIs unchanged
```

---

## v0.40.x → v0.41.0

### What changed

| Area | Change | Migration required |
|------|--------|-------------------|
| **Trace/Replay** | Outbound HTTP tracing via `Http::getCapturedCalls()` | None |
| **Trace/Replay** | Queue trace correlation (`_source_trace_id`) | None |
| **Trace/Replay** | Side-effect detection + `--force` for risky replay | Update any automation that replays without `--force` |
| **Trace/Replay** | Generated tests include trace provenance | None |
| **Capture lifecycle** | `Http` capture always cleaned up in `finally` block | None |

### Breaking changes

**`--force` required for risky replays.** If you have scripts that run
`php siro replay <trace>` on traces containing DB writes, outbound HTTP,
or queue jobs, they now require `--force`:

```bash
# Before (v0.40)
php siro replay abc123

# After (v0.41+)
php siro replay abc123 --force   # if trace has side-effect risks
```

GET requests with no detected risks still auto-execute without `--force`.

---

## v0.35.x → v1.0.0

### What changed

| Area | Change |
|------|--------|
| **Security** | HMAC-chained audit trail (`Audit`, `audit:verify`, `audit:log`) |
| **Credentials** | Replay auth tokens encrypted on disk |
| **db:backup/restore** | Real implementation with `.gz` compression |
| **MySQL** | `db:backup/health/check/stats/optimize` support |
| **CLI** | All 95 commands listed in `help` |
| **Quality** | PHPUnit attributes, PHPStan level=max, MSI ~83% |

### Upgrade steps

```bash
composer update sirosoft/core
php siro key:generate --force   # if you rotated APP_KEY
php siro test
php siro audit:verify
```

---

## v0.27.x → v1.0.0

### Behavioral changes

#### Log directory restructured

```
storage/logs/
  daily/2026-05/     ← month-partitioned daily files
  main/              ← cumulative files (rotated at 50MB)
  traces/2026/05/18/ ← date + hash-prefix partitioned
```

**Impact**: Existing log files in the old flat structure are no longer
read by CLI commands (`log:tail`, `log:stats`, etc.).

```bash
# Update custom scripts:
# storage/logs/error-*.log → storage/logs/daily/*/error-*.log
# storage/logs/slow.log → storage/logs/main/slow.log
# storage/logs/traces/*.json → storage/logs/traces/*/*/*/*.json
```

#### Database::execStatement()

```php
// Before
$pdo = Database::connection();
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');

// After (v1.0)
Database::execStatement('SET FOREIGN_KEY_CHECKS = 0');
```

### New environment variables

```env
LOG_LEVEL=error           # Suppress debug logs in production (default: debug)
LOG_MAX_SIZE_MB=2048      # Total log storage limit in MB (default: 1024)
```

---

## v0.26.x → v0.27.x

- `JWT::encodeAccess()` and `JWT::encodeRefresh()` signatures changed
- `Siro\Core\Auth\JWT` now requires `JWT_SECRET` env var
- `ModelQueryBuilder::where()` signature corrected
- Log directory restructured

---

## API Stability Policy (v1.0+)

- **Patch (1.0.x)**: bug fixes, no public API changes
- **Minor (1.1.x)**: additive public API only (new methods/classes, no removals)
- **Major (2.0)**: breaking public API changes
- Deprecated APIs: documented first, remain functional for one minor version, removed in next major

## Known Limitations (v1.0)

- Redis cache locking: designed but not verified in production Redis environment
- Redis queue: at-most-once delivery (documented, not a bug)
- `pcntl_fork()` multi-worker: Linux/Unix only, Windows falls back to single-process
- `set_time_limit()` timeout: CLI-only, SAPI-dependent
