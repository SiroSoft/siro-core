# API Surface — v1.6.1

**Version:** 1.6.1
**Date:** 2026-11-30
**Purpose:** Define the public API contract for SemVer compliance from v1.0 onward.

---

## Classification Legend

| Tag | Meaning | v1.0 Policy |
|-----|---------|-------------|
| **STABLE** | Public API, backward-compatible across 1.x | Will not break without major version |
| **INTERNAL** | May change without notice | Not part of public contract |
| **EXPERIMENTAL** | Shipped but may be removed/changed | Clearly marked, may break in minor |
| **DEPRECATED** | Will be removed in 2.0 | Warning in docs + runtime |

---

## 1. Core Classes (STABLE)

These are the primary developer-facing APIs.

### Application

| Class | Namespace | Public Methods | Classification |
|-------|-----------|---------------|----------------|
| `App` | `Siro\Core` | 7 | STABLE |
| `Console` | `Siro\Core` | 5 | STABLE |
| `Config` | `Siro\Core` | — | STABLE |
| `Env` | `Siro\Core` | — | STABLE |

### HTTP

| Class | Namespace | Public Methods | Classification |
|-------|-----------|---------------|----------------|
| `Request` | `Siro\Core` | 42 | STABLE |
| `Response` | `Siro\Core` | 28 | STABLE |
| `Router` | `Siro\Core` | 27 | STABLE |
| `Route` | `Siro\Core` | — | STABLE |
| `ApiCrudController` | `Siro\Core` | 8 | EXPERIMENTAL (v1.5.0: runtime auto-CRUD) |
| `FormRequest` | `Siro\Core` | — | STABLE |
| `UploadedFile` | `Siro\Core` | — | STABLE |
| `Http` | `Siro\Core` | — | STABLE |

### AI (G9, v1.6.0)

New in v1.6.0, all EXPERIMENTAL. Zero extra dependencies: providers talk
over the existing `Http` client, keys are encrypted via `Encrypter`.

| Class | Namespace | Public Methods | Classification |
|-------|-----------|---------------|----------------|
| `LlmProvider` (interface) | `Siro\Core\Ai` | 5 | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `AiException` | `Siro\Core\Ai` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `AbstractProvider` | `Siro\Core\Ai` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `OpenAiCompatibleProvider` | `Siro\Core\Ai` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `AnthropicProvider` | `Siro\Core\Ai` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `GeminiProvider` | `Siro\Core\Ai` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `ProviderFactory` | `Siro\Core\Ai` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `ChatSession` | `Siro\Core\Ai` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `SseResponse` | `Siro\Core\Ai` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `StructuredOutput` | `Siro\Core\Ai` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `Agent` | `Siro\Core\Ai` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `Tool` (interface) | `Siro\Core\Ai` | 4 | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `ToolRegistry` | `Siro\Core\Ai` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `Embeddings` | `Siro\Core\Ai` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `VectorStore` (interface) | `Siro\Core\Ai` | 1 | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `SimilaritySearch` | `Siro\Core\Ai` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `OpenAiFileSearchStore` | `Siro\Core\Ai` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `McpClient` | `Siro\Core\Ai\Mcp` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `IntrospectionContract` | `Siro\Core\Ai\Mcp` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `BudgetTracker` | `Siro\Core\Ai\Budget` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `ConversationStore` (interface) | `Siro\Core\Ai` | 3 | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `SqliteConversationStore` | `Siro\Core\Ai` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |
| `ProcessConversationJob` | `Siro\Core\Ai\Jobs` | — | EXPERIMENTAL (v1.6.0: G9 AI track) |

### Database

| Class | Namespace | Public Methods | Classification |
|-------|-----------|---------------|----------------|
| `Database` | `Siro\Core` | — | STABLE |
| `DB` | `Siro\Core` | — | STABLE |
| `Model` | `Siro\Core` | — | STABLE |
| `QueryBuilder` | `Siro\Core` | — | STABLE |
| `ApiQueryFilter` | `Siro\Core\DB` | 3 | EXPERIMENTAL (v1.5.0: auto-CRUD query params) |
| `Schema` | `Siro\Core` | — | STABLE |
| `Collection` | `Siro\Core` | — | STABLE |
| `Resource` | `Siro\Core` | — | STABLE |

### Auth & Security

| Class | Namespace | Public Methods | Classification |
|-------|-----------|---------------|----------------|
| `Auth` | `Siro\Core\Auth` | — | STABLE |
| `JWT` | `Siro\Core\Auth` | — | STABLE |
| `AuthorizationServer` | `Siro\Core\Auth\OAuth2` | — | STABLE |
| `OAuthClient` | `Siro\Core\Auth\OAuth2` | — | STABLE |
| `ClientRepository` | `Siro\Core\Auth\OAuth2` | — | STABLE |
| `ScopeRepository` | `Siro\Core\Auth\OAuth2` | — | STABLE |
| `AccessTokenRepository` | `Siro\Core\Auth\OAuth2` | — | STABLE |
| `RefreshTokenRepository` | `Siro\Core\Auth\OAuth2` | — | STABLE |
| `AuthCodeRepository` | `Siro\Core\Auth\OAuth2` | — | STABLE |
| `ClientEntity` / `ScopeEntity` / `AccessTokenEntity` / `RefreshTokenEntity` / `AuthCodeEntity` / `UserEntity` | `Siro\Core\Auth\OAuth2\Entities` | — | STABLE |
| `Encrypter` | `Siro\Core` | — | STABLE |
| `Hash` | `Siro\Core` | — | STABLE |
| `Gate` | `Siro\Core` | 9 | STABLE |

`Gate::before()` hooks receive the ability name first: `fn (string $ability, mixed $user, mixed ...$args): ?bool`
(return `true` to grant, `false` to veto, `null` to continue). **BC BREAK (v2.0.0):** hooks used to
receive `($user, ...$args)` with no ability name; every hook must be updated to `($ability, $user, ...$args)`.

### Services

| Class | Namespace | Public Methods | Classification |
|-------|-----------|---------------|----------------|
| `Cache` | `Siro\Core` | — | STABLE |
| `Mail` | `Siro\Core` | — | STABLE |
| `Queue` | `Siro\Core` | — | STABLE |
| `Event` | `Siro\Core` | — | STABLE |
| `Storage` | `Siro\Core` | — | STABLE |
| `Session` | `Siro\Core` | — | STABLE |
| `Lang` | `Siro\Core` | — | STABLE |
| `Logger` | `Siro\Core` | — | STABLE |

### Utilities

| Class | Namespace | Public Methods | Classification |
|-------|-----------|---------------|----------------|
| `Str` | `Siro\Core` | — | STABLE |
| `Validator` | `Siro\Core` | — | STABLE |
| `URL` | `Siro\Core` | — | STABLE |
| `Helpers` | `Siro\Core` | — | STABLE |

### Observability

| Class | Namespace | Public Methods | Classification |
|-------|-----------|---------------|----------------|
| `Metrics` | `Siro\Core` | — | STABLE |
| `Audit` | `Siro\Core` | — | STABLE |
| `Mercure` | `Siro\Core` | — | STABLE |

### Scheduling

| Class | Namespace | Public Methods | Classification |
|-------|-----------|---------------|----------------|
| `Schedule` | `Siro\Core` | — | STABLE |
| `ScheduleTask` | `Siro\Core` | — | STABLE |

### Exceptions

| Class | Namespace | Classification |
|-------|-----------|----------------|
| `ValidationException` | `Siro\Core` | STABLE |
| `ModelNotFoundException` | `Siro\Core` | STABLE |
| `ExceptionHandlerInterface` | `Siro\Core` | STABLE |

---

## 2. Interfaces (STABLE)

| Interface | Namespace | Classification |
|-----------|-----------|----------------|
| `CommandInterface` | `Siro\Core\Commands` | STABLE |
| `MiddlewareInterface` | `Siro\Core\Middleware` | STABLE |
| `QueueInterface` | `Siro\Core` | STABLE |

---

## 3. Traits (INTERNAL)

| Trait | Namespace | Classification |
|-------|-----------|----------------|
| `CommandSupport` | `Siro\Core\Commands` | INTERNAL |
| `ModelRelations` | `Siro\Core` | INTERNAL |
| `ModelSerialization` | `Siro\Core` | INTERNAL |

---

## 4. CLI Commands (105 total)

### Classification

| Type | Count | Examples |
|------|-------|---------|
| STABLE | 92 | All `make:*`, `migrate*`, `db:*`, `log:*`, `test*`, `route:*`, `queue:*`, `config:*`, `env:*`, `serve`, `test` |
| EXPERIMENTAL | 8 | `tinker`, `demo`, `mercure:subscribe`, `runtime`, `db`, `ai:test-connection`, `make:agent`, `make:tool` |
| INTERNAL | 5 | `debug:health`, `fix`, `optimize`, `doctor`, `new:project` |

### All 105 Commands

| # | Command | Classification |
|---|---------|----------------|
| 1 | `api:test` | STABLE |
| 2 | `api:why` | STABLE |
| 3 | `audit:log` | STABLE |
| 4 | `audit:verify` | STABLE |
| 5 | `benchmark` | STABLE |
| 6 | `config:cache` | STABLE |
| 7 | `config:clear` | STABLE |
| 8 | `db` | EXPERIMENTAL |
| 9 | `db:backup` | STABLE |
| 10 | `db:benchmark` | STABLE |
| 11 | `db:check` | STABLE |
| 12 | `db:explain` | STABLE |
| 13 | `db:health` | STABLE |
| 14 | `db:optimize` | STABLE |
| 15 | `db:restore` | STABLE |
| 16 | `db:seed` | STABLE |
| 17 | `db:show` | STABLE |
| 18 | `db:stats` | STABLE |
| 19 | `db:why` | STABLE |
| 20 | `debug:health` | INTERNAL |
| 21 | `debug:last` | STABLE |
| 22 | `demo` | EXPERIMENTAL |
| 23 | `deploy` | STABLE |
| 24 | `doctor` | INTERNAL |
| 25 | `down` | STABLE |
| 26 | `env:cache` | STABLE |
| 27 | `env:check` | STABLE |
| 28 | `env:switch` | STABLE |
| 29 | `fix` | INTERNAL |
| 30 | `frankenphp:serve` | STABLE |
| 31 | `key:generate` | STABLE |
| 32 | `live` | STABLE |
| 33 | `log:cleanup` | STABLE |
| 34 | `log:export` | STABLE |
| 35 | `log:replay` | STABLE |
| 36 | `log:slow` | STABLE |
| 37 | `log:stats` | STABLE |
| 38 | `log:tail` | STABLE |
| 39 | `log:top` | STABLE |
| 40 | `log:trace` | STABLE |
| 41 | `make:apikey` | STABLE |
| 42 | `make:apikey-table` | STABLE |
| 43 | `make:auth` | STABLE |
| 44 | `make:controller` | STABLE |
| 45 | `make:crud` | STABLE |
| 46 | `make:event` | STABLE |
| 47 | `make:factory` | STABLE |
| 48 | `make:idempotency-table` | STABLE |
| 49 | `make:job` | STABLE |
| 50 | `make:lang` | STABLE |
| 51 | `make:listener` | STABLE |
| 52 | `make:mail` | STABLE |
| 53 | `make:middleware` | STABLE |
| 54 | `make:migration` | STABLE |
| 55 | `make:model` | STABLE |
| 56 | `make:observer` | STABLE |
| 57 | `make:oauth-client` | STABLE |
| 58 | `make:oauth-keys` | STABLE |
| 59 | `make:openapi` | STABLE |
| 60 | `make:postman` | STABLE |
| 61 | `make:queue-table` | STABLE |
| 62 | `make:repository` | STABLE |
| 63 | `make:request` | STABLE |
| 64 | `make:resource` | STABLE |
| 65 | `make:rule` | STABLE |
| 66 | `make:seeder` | STABLE |
| 67 | `make:service` | STABLE |
| 68 | `make:test` | STABLE |
| 69 | `mercure:subscribe` | EXPERIMENTAL |
| 70 | `migrate` | STABLE |
| 71 | `migrate:fresh` | STABLE |
| 72 | `migrate:refresh` | STABLE |
| 73 | `migrate:reset` | STABLE |
| 74 | `migrate:rollback` | STABLE |
| 75 | `migrate:status` | STABLE |
| 76 | `new` | STABLE |
| 77 | `new:project` | INTERNAL |
| 78 | `optimize` | INTERNAL |
| 79 | `queue:flush` | STABLE |
| 80 | `queue:retry` | STABLE |
| 81 | `queue:status` | STABLE |
| 82 | `queue:work` | STABLE |
| 83 | `rate:status` | STABLE |
| 84 | `replay` | STABLE |
| 85 | `route:list` | STABLE |
| 86 | `route:rules` | STABLE |
| 87 | `route:search` | STABLE |
| 88 | `runtime` | EXPERIMENTAL |
| 89 | `schedule:run` | STABLE |
| 90 | `serve` | STABLE |
| 91 | `storage:link` | STABLE |
| 92 | `test` | STABLE |
| 93 | `test:regression` | STABLE |
| 94 | `test:run` | STABLE |
| 95 | `tinker` | EXPERIMENTAL |
| 96 | `trace:list` | STABLE |
| 97 | `up` | STABLE |

### Added in v1.5.x

The v1.5.x additions fill rows 98–102 (they were missing from this table
before the v1.6.1 recount, which verified all 105 commands against the
`Console::commandRegistry()` on main).

| # | Command | Classification |
|---|---------|----------------|
| 98 | `api:contract` | STABLE |
| 99 | `make:webhook` | STABLE |
| 100 | `route:cache` | STABLE |
| 101 | `schedule:list` | STABLE |
| 102 | `webhook:test` | STABLE |

### Added in v1.6.0 (G9)

| # | Command | Classification |
|---|---------|----------------|
| 103 | `ai:test-connection` | EXPERIMENTAL (v1.6.0: G9 AI track) |
| 104 | `make:agent` | EXPERIMENTAL (v1.6.0: G9 AI track) |
| 105 | `make:tool` | EXPERIMENTAL (v1.6.0: G9 AI track) |

### Aliases (3)

The alias registry is `Console::aliases()` — exactly 3 entries, verified
against `Console.php` on main. (An earlier draft of this document counted 7
by mixing in shortcuts and hardcoded special cases; those are separate
mechanisms, listed below for completeness, not aliases.)

| Alias | Target | Classification |
|-------|--------|----------------|
| `slow` | `log:slow` | STABLE |
| `why` | `debug:last` | STABLE |
| `traces` | `trace:list` | STABLE |

Not aliases: shortcuts `t` → `api:test` and `tink` → `tinker` (resolved
before aliases in `Console::run()`), and hardcoded special cases in
`Console::run()` — `make:docs` → `make:openapi --with-swagger`,
`open:postman` → `log:export --postman`, `start` → the start screen
(`printStart()`).

---

## 5. Environment Variables (71)

### STABLE (application config)

| Variable | Purpose |
|----------|---------|
| `APP_NAME` | Application name |
| `APP_ENV` | Environment (production/testing/local) |
| `APP_DEBUG` | Debug mode |
| `APP_KEY` | Encryption key |
| `APP_URL` | Application URL |
| `APP_TRUSTED_PROXIES` | Comma-separated trusted proxy IPs |
| `DB_CONNECTION` | Database driver (mysql/pgsql/sqlite) |
| `DB_HOST` | Database host |
| `DB_PORT` | Database port |
| `DB_DATABASE` | Database name |
| `DB_USERNAME` | Database username |
| `DB_PASSWORD` | Database password |
| `JWT_SECRET` | JWT signing secret |
| `JWT_ALGORITHM` | JWT algorithm (HS256/RS256) |
| `JWT_EXPIRY` | JWT token expiry (seconds) |
| `JWT_REFRESH_EXPIRY` | JWT refresh token expiry |
| `QUEUE_CONNECTION` | Queue driver (database/redis) |
| `REDIS_HOST` | Redis host |
| `REDIS_PORT` | Redis port |
| `MAIL_DRIVER` | Mail driver |
| `MAIL_HOST` | SMTP host |
| `MAIL_PORT` | SMTP port |
| `MAIL_USERNAME` | SMTP username |
| `MAIL_PASSWORD` | SMTP password |
| `MAIL_FROM_ADDRESS` | Sender email |
| `MAIL_FROM_NAME` | Sender name |
| `CORS_ALLOWED_ORIGINS` | CORS origins |
| `SESSION_DRIVER` | Session driver |
| `CACHE_DRIVER` | Cache driver |
| `LOG_LEVEL` | Log level |
| `LOG_MAX_SIZE_MB` | Max log size |
| `LOG_RETENTION_DAYS` | Log retention |
| `DB_SLOW_QUERY_THRESHOLD` | Slow query threshold (ms) |
| `RATE_LIMIT` | Requests per minute |
| `SIRO_OPENAPI_ENABLED` | Enable OpenAPI generation |
| `SIRO_JSON_STRICT` | `1`/`true` restores pre-1.0.7 JsonMiddleware (reject multipart) |
| `MERCURE_HUB_URL` | Mercure hub URL |
| `MERCURE_JWT_SECRET` | Mercure JWT secret |
| `OAUTH_PRIVATE_KEY_PATH` | OAuth2 RSA private key path |
| `OAUTH_PUBLIC_KEY_PATH` | OAuth2 RSA public key path |
| `OAUTH_ENCRYPTION_KEY` | OAuth2 defuse encryption key |

### INTERNAL (framework config)

| Variable | Purpose |
|----------|---------|
| `SIRO_BASE_PATH` | Base path override |
| `SIRO_FIX_MAX_ITERATIONS` | Fix command max iterations |
| Various `SIRO_*` | Framework-internal config |

---

## 6. Config Files

| File | Classification |
|------|----------------|
| `config/app.php` | STABLE |
| `config/database.php` | STABLE |
| `config/cache.php` | STABLE |
| `config/mail.php` | STABLE |
| `config/queue.php` | STABLE |
| `config/session.php` | STABLE |
| `config/logging.php` | STABLE |
| `routes/api.php` | STABLE |
| `config/oauth.php` | STABLE |

---

## 7. Middleware Contracts

| Middleware | Classification |
|-----------|----------------|
| `AuthMiddleware` | STABLE |
| `ThrottleMiddleware` | STABLE |
| `CorsMiddleware` | STABLE |
| `CsrfMiddleware` | STABLE |
| `JsonMiddleware` | STABLE |
| `MaintenanceMiddleware` | STABLE |
| `IdempotencyMiddleware` | STABLE |
| `OAuthScopeMiddleware` | STABLE |

---

## 8. Total Surface

| Category | Count | STABLE | INTERNAL | EXPERIMENTAL |
|----------|-------|--------|----------|--------------|
| Classes | 224 | ~196 | ~20 | ~8 |
| Interfaces | 9 | 9 | 0 | 0 |
| Traits | 6 | 0 | 6 | 0 |
| CLI Commands | 105 | 92 | 5 | 8 |
| Aliases | 3 | 3 | 0 | 0 |
| Env Variables | 71 | ~43 | ~28 | 0 |
| Config Files | 9 | 9 | 0 | 0 |
| Middleware | 8 | 8 | 0 | 0 |

---

## 9. SemVer Policy (v1.0+)

- **Patch (1.0.x):** Bug fixes only. No public API changes.
- **Minor (1.1.x):** Additive public API only (new methods/classes). No removals.
- **Major (2.0):** Breaking public API changes.
- **EXPERIMENTAL** items may change or be removed in minor versions with deprecation notice.
- **INTERNAL** items may change without notice.
