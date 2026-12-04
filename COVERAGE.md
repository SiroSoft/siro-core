# Code Coverage Baseline — siro-core

## Tổng quan (đo lại 4 Dec 2026, coverage round)

> **Đo lại 4 Dec 2026 — các % dưới đây là số đo mới trên main hiện tại
> (27927e3, sau 4 PR của coverage round #125–#128), thay thế số đo 3 Dec 2026
> (75.54% statements).**
> Driver: pcov 1.0.12, PHP 8.4.28, VM chia sẻ.
> Lệnh đo: `TMPDIR=$HOME/tmp-coverage php8.4 -d memory_limit=2048M vendor/bin/phpunit --coverage-text --coverage-clover=coverage/clover.xml --no-progress < /dev/null`
> (TMPDIR trỏ sang home disk vì `/tmp` tmpfs 512 MB có thể đầy giữa suite;
> xem ghi chú ở `FIX-P0-LANE-B-O4-COVERAGE-BENCH.md` trong thư mục audit.)
>
> Full suite (lần đo coverage 04/12/2026, trùng số gate cuối): **24.158 tests / 48.298 assertions**,
> 0 failures, 12 warnings có sẵn, 90 skipped. Tổng assertions dao
> động ±~50 giữa các lần chạy do số lần lặp phụ thuộc thời gian trong vài
> test (poll loops) và tốc độ chạy khác nhau (pcov vs không pcov) — số test
> 24.158 ổn định qua mọi lần chạy (gate cuối PR #128: 24.158 / 48.298).
> Không có failure trong lần đo này (flake `expires_in` 3599/3600 đã fix
> bằng tolerance trong gate P0).
>
> Số đo 3 Dec 2026 (P0-7) để đối chiếu: statements 75.54% (21.404/28.336),
> methods 63.49% (1.471/2.317), classes 17.92% (45/251), lines 75.53%.

| Metric | Giá trị (4 Dec 2026) | 3 Dec 2026 (P0-7) | Baseline v0.40.0 (20 Aug 2026) |
|--------|---------|---------|---------|
| **Statements** | **83.91%** (23,934 / 28,524) | 75.54% (21,404 / 28,336) | 80.00% (14,294 / 17,867) |
| **Methods** | **76.23%** (1,771 / 2,323) | 63.49% (1,471 / 2,317) | ~75% (ước, không đếm chính xác) |
| **Classes** | **35.45%** (89 / 251) | 17.92% (45 / 251) | ~70% (ước, không đếm chính xác) |
| **Lines** | **83.90%** (23,934 / 28,524) | 75.53% (21,404 / 28,336) | — |

> Statements ≈ lines ở đây vì clover đếm statements theo dòng thực thi.
> Classes 35.45% đếm class có ≥1 method được cover (báo cáo text của
> PHPUnit); clover ghi `coveredclasses=0` vì nó chỉ đếm class được cover
> 100%. Phạm vi đo: toàn bộ source theo `phpunit.xml` (`<source>` include
> `.`, trừ `tests/`, `vendor/`, `scripts/`, `coverage/`) — gồm cả `tools/`,
> vốn không được test trực tiếp, nên classes/methods thấp hơn statements.
> `tools/soak/` (1.386 dòng), `tools/release/` (90) và `tools/diagnostics/`
> (49) vẫn 0% — là script chạy tay, không phải code library; dù tính cả
> chúng trong mẫu số, statements vẫn đạt 83.91%.
> Ngưỡng CI (`.github/workflows/test.yml`, job coverage): statements ≥71% —
> **83.91% đạt**. Statements tăng 8,37 điểm so với 3 Dec 2026 (+2.412
> statements được cover, mẫu số chỉ +188) nhờ 823 test hành vi mới
> (PR #125–#128); không loại file khỏi config, không test rỗng assertion,
> không xóa code để thu nhỏ mẫu số.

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
> số đo lại 4 Dec 2026 (từ `coverage/clover.xml` của lần đo coverage round;
> cột 3 Dec 2026 giữ lại để thấy tiến độ).

| Class | Trước (v0.40.0) | Sau (v0.40.0) | Đo lại 3 Dec 2026 (lines) | Đo lại 4 Dec 2026 (lines) | Test mới |
|-------|-------|-------|-------|-------|----------|
| `Response` | 21.77% lines | **56.05%** | **70.72%** (244/345) | **73.25%** (282/385) | ResponseApiTest |
| `Queue` | 3.78% | **20.64%** | **65.70%** (316/481) | **86.86%** (443/510) | QueueDatabaseTest |
| `Storage` | 11.31% | **40.64%** | **88.54%** (286/323) | **89.61%** (319/356) | StorageDiskTest |
| `Model` | 32.43% | **61.56%** | **81.60%** (306/375) | **83.56%** (366/438) | ModelDatabaseTest |
| `Schema` | 25.61% | **74.12%** | **62.18%** (74/119) | **60.74%** (99/163) | SchemaDatabaseTest |
| `Cache` | (chưa đo) | **78.95%** | **100%** (19/19) | **100%** (32/32) | CacheExtendedTest |
| `Mail` | (chưa đo) | **35.96%** | **94.59%** (105/111) | **95.56%** (129/135) | MailTest |
| `Session` | 57.53% | **69.35%** | **73.93%** (156/211) | **95.85%** (231/241) | SessionFlashTest |
| `QueryBuilder` | 17.84% | **32.76%** | **91.36%** (719/787) | **98.08%** (869/886) | QueryBuilderExecuteTest |
| `LogReplayCommand` | 2.33% | **19.25%** | **80.51%** (814/1011) | **80.89%** (838/1036) | LogReplayTest |
| `Blueprint` | 0% | **94.2%** | **88.82%** (270/304) | **98.02%** (346/353) | BlueprintMutationTest |
| `Column` | 0% | **100%** | **100%** (21/21) | **100%** (28/28) | ColumnMutationTest |
| `JoinClause` | 0% | **100%** | **100%** (32/32) | **100%** (37/37) | JoinClauseMutationTest |
| `ForeignKey` | 0% | **100%** | **100%** (9/9) | **100%** (14/14) | ForeignKeyMutationTest |

> `Schema` giảm % dù số dòng cover tăng 74 → 99: mẫu số tăng 119 → 163 vì
> fix `renameColumn()` trên MySQL thêm helper `mysqlColumnDefinition()`.
> `Cache` 19/19 (3 Dec) → 32/32 (4 Dec): cùng file `Cache.php`, mẫu số tăng
> do code mới. Các class khác đo theo file cùng tên ở cả hai lần đo.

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
- [x] Tổng statements ≥ 80% (baseline 80.00%; đo lại 3 Dec 2026: 75.54% — CHƯA ĐẠT; **đo lại 4 Dec 2026: 83.91% — ĐẠT** sau coverage round PR #125–#128)
