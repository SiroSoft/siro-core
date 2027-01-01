# ⚡ Siro Framework

**A zero-dependency PHP API framework** — built-in JWT auth, API keys, rate limiting, CRUD generator, PHPStan level max in CI. Measured benchmark numbers (with dates and caveats) live in BENCHMARK.md.

```bash
composer create-project sirosoft/api my-api
cd my-api
cp .env.example .env
php siro key:generate
php siro migrate
php siro serve
# 🚀 API ready at http://localhost:8080
```

## Why Siro?

| Feature | Siro | Laravel | Slim |
|---------|:----:|:-------:|:----:|
| ⚡ Performance | See BENCHMARK.md (measured, dated) | — | — |
| 💾 Memory | **4MB** | 12MB | 2MB |
| 📦 Dependencies | **3** | 50+ | 2 |
| 🔐 JWT Auth | **Built-in** | 3rd party | 3rd party |
| 🔑 API Keys | **Built-in** | ❌ | ❌ |
| 🛡️ Rate Limiting | **Built-in** | ✅ | ❌ |
| 🔄 Idempotency | **Built-in** | ❌ | ❌ |
| 🏗️ CRUD Generator | **✅** | ❌ | ❌ |
| 🧪 Tests | PHPUnit + security/attack suites in CI | — | — |
| 🎯 PHPStan | **level max, CI-gated** | varies | varies |

## Repositories

- [**siro-core**](https://github.com/SiroSoft/siro-core) — Framework core (PHP library)
- [**SiroPHP**](https://github.com/SiroSoft/SiroPHP) — Application skeleton with CRUD, auth, CLI

## Quick Links

- [🌐 Website](https://sirophp.com)
- [📦 Packagist: sirosoft/core](https://packagist.org/packages/sirosoft/core)
- [📦 Packagist: sirosoft/api](https://packagist.org/packages/sirosoft/api)
- [📖 Documentation](https://github.com/SiroSoft/siro-core#readme)
- [🐛 Report Issue](https://github.com/SiroSoft/siro-core/issues)

## Stats

![CI](https://github.com/SiroSoft/siro-core/actions/workflows/test.yml/badge.svg)
![PHPStan](https://img.shields.io/badge/phpstan-level%20max-brightgreen)
![License](https://img.shields.io/badge/license-MIT-blue)
