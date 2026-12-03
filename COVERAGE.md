# Code Coverage Baseline — siro-core

## Tổng quan (đo lại 3 Dec 2026, P0-7)

> **Đo lại 3 Dec 2026 — các % dưới đây là số đo mới trên main hiện tại
> (70b89a35 + P0-6/P0-8), thay thế baseline v0.40.0 (2026-08-20).**
> Driver: pcov 1.0.12, PHP 8.4.28, VM chia sẻ (load ~4–17 trong lúc đo).
> Lệnh đo: `TMPDIR=$HOME/tmp-p0b php -d memory_limit=2048M vendor/bin/phpunit --coverage-text --coverage-clover=coverage/clover.xml --no-progress < /dev/null`
> (TMPDIR trỏ sang home disk vì `/tmp` tmpfs 512 MB đầy trong lần đo đầu
> — lần 1 chết giữa suite, không ra `clover.xml`; xem ghi chú ở
> `FIX-P0-LANE-B-O4-COVERAGE-BENCH.md` trong thư mục audit.)
>
> Full suite (gate cuối 03/12/2026): **23.335 tests / 45.401 assertions**,
> 0 failures, 12 warnings có sẵn, 128 skipped. Gate này chạy sau 2 fix
> gate-unblocking (`LiveCommand` busy-port hang + `expires_in` 3599/3600).
> Lần đo coverage (pcov, 9:47) báo 45.310 assertions; tổng assertions dao
> động ±~50 giữa các lần chạy do số lần lặp phụ thuộc thời gian trong vài
> test (poll loops) và tốc độ chạy khác nhau (pcov vs không pcov) — số test
> 23.335 ổn định qua mọi lần chạy. 1 failure trong lần đo coverage
> (`OAuth2E2eTest::testClientCredentialsFlowEndToEnd`, `3599` vs `3600` —
> biên giây khi đo thời gian hết hạn token dưới load); chạy lại riêng test
> đó lần đầu: OK (1 test, 7 assertions) — flake do load, không phải lỗi code
> (đã fix bằng tolerance 3599–3600 trong gate cuối).

| Metric | Giá trị (3 Dec 2026) | Baseline v0.40.0 (20 Aug 2026) |
|--------|---------|---------|
| **Statements** | **75.54%** (21,404 / 28,336) | 80.00% (14,294 / 17,867) |
| **Methods** | **63.49%** (1,471 / 2,317) | ~75% (ước, không đếm chính xác) |
| **Classes** | **17.92%** (45 / 251) | ~70% (ước, không đếm chính xác) |
| **Lines** | **75.53%** (21,404 / 28,336) | — |

> Statements ≈ lines ở đây vì clover đếm statements theo dòng thực thi.
> Classes 17.92% đếm class có ≥1 method được cover (báo cáo text của
> PHPUnit); clover ghi `coveredclasses=0` vì nó chỉ đếm class được cover
> 100%. Phạm vi đo: toàn bộ source theo `phpunit.xml` (`<source>` include
> `.`, trừ `tests/`, `vendor/`, `scripts/`, `coverage/`) — gồm cả `tools/`,
> vốn không được test trực tiếp, nên classes/methods thấp hơn statements.
> Ngưỡng CI (`.github/workflows/test.yml`, job coverage): statements ≥71% —
> **75.54% đạt**. Statements giảm 4,46 điểm so với baseline v0.40.0 trong
> khi codebase tăng ~65% số dòng — test mới chưa bắt kịp tốc độ tăng code.

## Thay đổi từ baseline (v0.40.0 → v1.5.2)

Số test mới thêm từ sau baseline (lấy từ CHANGELOG, không phải số coverage):

| Nhóm | Test mới |
|------|----------|
| OAuth2 bridge (G2, v1.5.0) | 53 (28 unit + 16 security + 9 E2E) |
| Auto-CRUD + filter/sort (G3, v1.5.0) | 61 tests / 130 assertions |
| Signed webhooks (G5, v1.5.0) | 27 (16 unit + 11 integration) |
| CLI smoke fixes (v1.5.1) | 132 regression tests; `tests/cli/` (654 tests) nay chạy trong gate qua testsuite `Cli` mới trong `phpunit.xml` |
| Boot fix (v1.5.2) | 3 regression tests |
| O2/O3 fixes (v1.5.1) | unit + E2E + 1 regression test |
| `json` cast compatibility (v1.4.0) | 25 `ModelJsonCast` tests |
| **Full suite** | **21.504 tests (v1.4.0) → 22.462 tests (v1.5.2)** |

## Tiến độ cải thiện

> Bảng dưới là từ baseline v0.40.0, giữ nguyên để đối chiếu — và cột mới là
> số đo lại 3 Dec 2026 (từ `coverage/clover.xml` của lần đo P0-7).

| Class | Trước (v0.40.0) | Sau (v0.40.0) | Đo lại 3 Dec 2026 (lines) | Test mới |
|-------|-------|-------|-------|----------|
| `Response` | 21.77% lines | **56.05%** | **70.72%** (244/345) | ResponseApiTest |
| `Queue` | 3.78% | **20.64%** | **65.70%** (316/481) | QueueDatabaseTest |
| `Storage` | 11.31% | **40.64%** | **88.54%** (286/323) | StorageDiskTest |
| `Model` | 32.43% | **61.56%** | **81.60%** (306/375) | ModelDatabaseTest |
| `Schema` | 25.61% | **74.12%** | **62.18%** (74/119) | SchemaDatabaseTest |
| `Cache` | (chưa đo) | **78.95%** | **100%** (19/19) | CacheExtendedTest |
| `Mail` | (chưa đo) | **35.96%** | **94.59%** (105/111) | MailTest |
| `Session` | 57.53% | **69.35%** | **73.93%** (156/211) | SessionFlashTest |
| `QueryBuilder` | 17.84% | **32.76%** | **91.36%** (719/787) | QueryBuilderExecuteTest |
| `LogReplayCommand` | 2.33% | **19.25%** | **80.51%** (814/1011) | LogReplayTest |
| `Blueprint` | 0% | **94.2%** | **88.82%** (270/304) | BlueprintMutationTest |
| `Column` | 0% | **100%** | **100%** (21/21) | ColumnMutationTest |
| `JoinClause` | 0% | **100%** | **100%** (32/32) | JoinClauseMutationTest |
| `ForeignKey` | 0% | **100%** | **100%** (9/9) | ForeignKeyMutationTest |

## Mutation Testing

> Số dưới là từ baseline v0.40.0, chưa đo lại ở v1.5.2.

| Scope | Mutants | Killed | Escaped | Not Covered | MSI |
|-------|:-------:|:------:|:-------:|:-----------:|:---:|
| Auth | 152 | 125 | 20 | 7 | **82%** |
| Middleware | 112 | 93 | 7 | 12 | **83%** |
| **Combined** | **264** | **218** | **27** | **19** | **~83%** |

> MSI target ≥80% achieved. Harmless mutators excluded (ArrayItemRemoval, Cast, Concat, LogicalOr/And, PregMatch anchors, Throw_, MethodCallRemoval, etc.).

## Cách chạy coverage

```bash
# Driver đo lại 3 Dec 2026: pcov 1.0.12 (PHP 8.4, cài qua sury — xem ghi chú
# ở "Tổng quan": cần php-common sury 2:108 vì php-common Ubuntu 2:93 không
# thỏa depend của gói sury; nếu apt kẹt thì cài trực tiếp file .deb).
# Nếu máy chưa có pcov:
sudo apt-get install -y php8.4-pcov
# hoặc xdebug: sudo apt-get install -y php8.4-xdebug

# Chạy coverage (lệnh đã dùng cho số đo 3 Dec 2026; TMPDIR sang disk lớn
# vì /tmp tmpfs 512 MB có thể đầy giữa suite)
TMPDIR=$HOME/tmp-p0b php -d memory_limit=2048M vendor/bin/phpunit \
  --coverage-text --coverage-clover=coverage/clover.xml --no-progress < /dev/null

# Báo cáo HTML
php vendor/bin/phpunit --coverage-html coverage/html

# Mutation testing
php vendor/bin/infection --min-msi=80 --threads=4
```

## Mục tiêu v1.0

> Đạt ở baseline v0.40.0; cột "đo lại" là số 3 Dec 2026.

- [x] `Queue` ≥ 20% lines (baseline 20.64%; đo lại 65.70%)
- [x] `Storage` ≥ 40% lines (baseline 40.64%; đo lại 88.54%)
- [x] `Response` ≥ 45% lines (baseline 56.05%; đo lại 70.72%)
- [x] `Model` ≥ 40% lines (baseline 61.56%; đo lại 81.60%)
- [x] `Schema` ≥ 40% lines (baseline 74.12%; đo lại 62.18%)
- [x] `Cache` ≥ 50% lines (baseline 78.95%; đo lại 100%)
- [x] `Session` ≥ 50% lines (baseline 69.35%; đo lại 73.93%)
- [x] `QueryBuilder` ≥ 50% lines (baseline 32.76% — chưa đạt lúc đó; đo lại 91.36%)
- [ ] Tổng statements ≥ 80% (baseline 80.00%; **đo lại 3 Dec 2026: 75.54% — CHƯA ĐẠT**, giảm 4,46 điểm trong khi codebase tăng ~65% số dòng)
