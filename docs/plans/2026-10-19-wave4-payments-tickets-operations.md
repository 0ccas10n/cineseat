# Wave 4 — Payments + Tickets + Operations (Implementation Plan, r2)

> **For agentic workers:** Plan chờ người dùng duyệt (phiên 13, ngày 19/10/2026, bản r2 sau phản hồi). Bản r2 chỉnh theo 8 quyết định chốt của người dùng (xem mục "Quyết định đã chốt"). Khi được duyệt, thực thi kiểu "Native" (agent chính làm từng task theo step) — KHÔNG tuyên bố dùng `superpowers:executing-plans` (skill chưa cài). Dựng theo cấu trúc `tests-first / red → green / commit` của skill `tdd` đã cài. Plan **chưa commit**, chờ người dùng duyệt.

**Goal:** Triển khai 9 bảng nghiệp vụ đợt 4 theo `docs/database-design.md` mục 5 (`payment_transactions`, `payment_notifications`, `payment_reviews`, `refunds`, `tickets`, `booking_access_tokens`, `outbox_messages`, `idempotency_keys`, `audit_logs`) + 1 FK ngược `bookings.confirmed_payment_id → payment_transactions(id, booking_id)`. Phạm vi dừng ở **DDL + FK ngược + integration test trên `cinema_booking_test`**. **KHÔNG** seed (theo quyết định #2), **KHÔNG** Model PHP (theo quyết định #3), **KHÔNG** service/Controller/Route/View/PaymentService/IPN adapter/email/check-in/refund UI/TMDB import. **KHÔNG** triển khai task 3.1.5 (partial-failure detection) hay đề xuất DDL chưa được duyệt. **KHÔNG** đụng `active_session_id` (đợt 3 hoãn — theo quyết định #1, migration bổ sung riêng trước `HoldService`, ngoài phạm vi đợt 4).

**Architecture:**

- 1 file migration `database/migrations/2026_10_19_004_payments_tickets_operations.{up,down}.sql` (theo quyết định #8) chứa DDL 9 bảng mới + 1 FK ngược, chạy qua `bin/migrate.php` (đã có ở đợt 1; regex `^(\d{4}(?:_\d{2}){2}_\d{3}_[a-z0-9_]+)\.(up|down)\.sql$` đã xác minh — version `2026_10_19_004` khớp).
- Thứ tự tạo bảng theo phụ thuộc FK (cha trước, con sau; xem mục "Thứ tự migration"). **FK ngược** (`bookings.confirmed_payment_id`) là `ALTER TABLE` cuối file up, sau khi `payment_transactions` đã tồn tại — tránh phụ thuộc vòng.
- **KHÔNG thêm** `runWave4()` vào `seed_runner.php` (theo quyết định #2 — xem mục "Giải quyết seed" điểm B).
- 1 file test mới: `tests/Integration/Database/Wave4Test.php` (DDL/FK/UQ/CHECK + FK ngược). **KHÔNG** thêm `Wave4SeedTest.php` (theo quyết định #2). **KHÔNG** thêm `Wave4ModelTest.php` (theo quyết định #3).
- 1 chỉnh sửa tối thiểu trên `tests/Integration/Database/Wave3Test.php` (xem điểm E): đổi `EXPECTED_TOTAL_TABLES = 20` thành kiểm tra subset/giới hạn dưới, để schema mở rộng (29 bảng sau đợt 4) không phá test đợt 3 mà vẫn giữ kiểm chứng "5 bảng đợt 3 tồn tại + `schema_migrations` còn".
- **Tổng file mới: 2** (up.sql + down.sql) + 1 plan (`docs/plans/2026-10-19-wave4-payments-tickets-operations.md`, file này, **chưa commit**) + 1 file sửa tối thiểu (`Wave3Test.php`). KHÔNG tạo service/Controller/Route/View ở đợt 4. Đề xuất ngoài phạm vi (PaymentService, IPN adapter, ticket, email, refund UI) ghi ở cuối plan.

**Tech Stack:**

- PHP 8.4.13 CLI trong container `cinema_booking_app`.
- MySQL 8.4.11 trong container `cinema_booking_db`; DB test `cinema_booking_test`.
- `App\Core\Database` (signature `__construct(?array $config = null, ?PDO $pdoInject = null)`).
- PHPUnit 10.5.66 với 2 testsuite `unit` + `integration` (`phpunit.xml` đã có).
- Composer PSR-4: `App\\` → `app/`, `App\Tests\\` → `tests/`.

**Spec files (nguồn sự thật):**

- `docs/database-design.md` mục 5 dictionary (9 bảng đợt 4 dòng 86–100) + mục 6 "Chuẩn khóa và phạm vi transaction" (dòng 110–120) + mục D–H (dòng 142–200) + mục 8 "Ví dụ kiểm chứng thiết kế" (ca P01–P21, R01–R08, E01–E04).
- `docs/integration-plan.md` mục 1 (phạm vi database & migration) + mục 2 bước 2 "Database foundation" đợt 4 (dòng 32) + mục 4 ca P01–P21, R01–R08, E01–E04 (dòng 96–145) + mục 7 điều kiện triển khai.
- `docs/architecture.md` mục 3 (kiến trúc) + mục 5 invariant.
- `TASKS.md` 3.4.1, 3.4.2, 3.4.3, 3.4.4, 3.4.5.
- `AGENTS.md` mục 3.4 (DB) + mục 5.2 (lệnh container).
- File đã commit: `docs/plans/2026-10-18-wave3-holds-bookings-concessions.md` (cấu trúc tham chiếu).
- Cơ chế migrator: `bin/migrate.php` dòng 142 (regex), 235 (runUp idempotent ở level metadata), 265 (runDown theo thứ tự ngược), 305 (applyOne không ghi metadata nếu DDL fail), 340 (rollbackOne).

---

## Quyết định đã chốt (từ phản hồi người dùng phiên 13)

| # | Quyết định | Ảnh hưởng tới plan |
|---|---|---|
| 1 | `active_session_id` (generated + UQ) trên `seat_holds` (đợt 3 hoãn): migration bổ sung riêng, **ngoài phạm vi đợt 4**. | Bỏ điểm chốt #1 ở r1. Ghi "ngoài phạm vi" ở mục "Đề xuất ngoài phạm vi". |
| 2 | **Không thêm dữ liệu seed đợt 4.** | Bỏ `runWave4()` + `Wave4SeedTest.php`. Runner hiện tại chạy độc lập với số bảng; KHÔNG cần điều chỉnh (xem điểm B). |
| 3 | **Model PHP để sang bước nghiệp vụ tương ứng** (`integration-plan.md` bước 6+). **Không đánh dấu task Model hoàn thành bằng công việc DDL.** | Bỏ `Wave4ModelTest.php`. `TASKS.md` 3.4.4 + 3.4.5 vẫn ⬜; sẽ chuyển từ "đợt 4" sang "bước nghiệp vụ" ở phiên sync docs. |
| 4 | Giữ `qr_token_ciphertext` BLOB + `qr_key_id` VARCHAR(64) theo dictionary đã duyệt (`database-design.md` dòng 92). | Bỏ điểm chốt #4 ở r1 (mâu thuẫn M1 đã chốt). |
| 5 | Không seed `tickets`. | Đã bao hàm trong quyết định #2. |
| 6 | **`outbox_messages.attempts` cap = 100 KHÔNG có nguồn yêu cầu trong `database-design.md` dòng 94** (chỉ ghi `attempts;`, không cap). **Bỏ CHECK cap này** — Ponytail: không thêm ràng buộc tùy ý. | Xóa `attempts <= 100` khỏi CHECK đề xuất; chỉ giữ dictionary. |
| 7 | **`audit_logs.created_at` clock skew CHECK 1 giây KHÔNG có nguồn yêu cầu** trong `database-design.md` dòng 96 (chỉ ghi `created_at;`, không CHECK cap). `database-design.md` mục 1 dòng 9 chỉ ghi "Connection MySQL đặt UTC" (chính sách connection, không phải CHECK). **Bỏ CHECK clock skew này.** | Xóa `created_at <= UTC_TIMESTAMP(6) + INTERVAL 1 SECOND`; giữ dictionary. |
| 8 | Giữ 1 cặp migration up/down theo quy ước repo. | Bỏ điểm chốt #8 ở r1 (B = tách 2 file). |

**Tổng 6 quyết định chốt còn lại từ r1 bị bỏ** (#1, #4, #5, #6, #7, #8). **2 quyết định chốt mới từ phản hồi** (#2, #3) thay thế 2 quyết định cũ tương ứng.

---

## Global Constraints

(Trích nguyên văn hoặc diễn giải chính xác từ tài liệu dự án — mọi task tự động kế thừa.)

- **Nguồn sự thật schema:** `docs/database-design.md`. Mọi cột/kiểu/FK/UQ/CHECK/index phải khớp dictionary dòng 86–100. Nếu cần thêm/bớt, phải cập nhật `docs/database-design.md` trước rồi mới đổi migration.
- **MySQL DDL implicit commit:** `CREATE TABLE` / `ALTER TABLE` / `DROP TABLE` / `RENAME` chạy ngoài transaction ngầm; **không thể rollback bằng `ROLLBACK` SQL**. Mọi down-script viết tay theo thứ tự ngược phụ thuộc, **drop FK ngược `bookings.confirmed_payment_id` TRƯỚC khi drop `payment_transactions`**.
- **Cơ chế migrator hiện có:**
  - **Idempotent ở level metadata** (`bin/migrate.php` dòng 235): nếu version đã có trong `schema_migrations`, `runUp` skip. **KHÔNG dựa vào SQL tự idempotent** (`CREATE TABLE IF NOT EXISTS` chỉ là fallback; pattern đợt 1+2+3 đều dùng SQL không `IF NOT EXISTS`).
  - **DDL lỗi giữa chừng**: `applyOne` (dòng 305) chạy `$pdo->exec($sql)` trên cả khối; nếu câu DDL sau fail, các câu trước đã implicit commit. `fail()` in lỗi + exit 9; **KHÔNG ghi metadata** → version ở trạng thái `pending`, đối tượng DDL đã tạo vẫn còn. **KHÔNG tự thêm** cơ chế snapshot DDL / `ddl_objects` / `schema_migration_ddl_log` (task 3.1.5 chỉ tham khảo).
  - **Down**: `rollbackOne` (dòng 340) tương tự; nếu down.sql lỗi, fail exit 9, KHÔNG xóa metadata. Khi đó user phải sửa down.sql rồi chạy lại `down` (chỉ áp dụng với version chưa xóa metadata).
- **Database test bắt buộc** cho mọi thử nghiệm: tên `cinema_booking_test`, tách khỏi dev `cinema_booking`. Guardrail kế thừa `bin/migrate.php` (`FORBIDDEN_DATABASES`) và `seed_runner.php::assertSeedEnv`. `bin/migrate.php` và `bin/seed.php` KHÔNG sửa.
- **Tách DDL/DML:** file migration chỉ `CREATE/ALTER/DROP TABLE`; file seed chỉ `INSERT`. **Đợt 4 KHÔNG thêm seed** (quyết định #2).
- **Mật khẩu seed:** KHÔNG liên quan đợt 4 (không seed).
- **Test có dùng MySQL thật thuộc nhóm `integration`** (PHPUnit `@group integration`). Mọi test DML chạy trong transaction, ROLLBACK trong `finally`. Dùng prefix `w4test-` cho mọi giá trị do test tạo tránh xung đột với seed đợt 1+2+3.
- **Tiêu chí nghiệm thu theo hành vi dữ liệu** (FK/UQ/CHECK bị vi phạm → `PDOException` đúng loại; `down` phục hồi đúng; idempotent re-run; FK ngược chặn `confirmed_payment_id` không khớp `payment_transactions(id, booking_id)`), **không đặt số lượng test cố định**.
- **Bảng vật lý sau đợt 4:** `docs/database-design.md` định nghĩa **28 bảng nghiệp vụ**; cộng 1 bảng metadata `schema_migrations` = **29 bảng vật lý**. Sau đợt 4: 19 (đợt 1+2+3) + 9 (đợt 4) = **28 bảng nghiệp vụ** + 1 `schema_migrations` = **29 bảng vật lý** trên `cinema_booking_test`.
- **Không tắt `foreign_key_checks` để che sai thứ tự FK** (đã ràng buộc ở `database-design.md` dòng 80).
- **Không** dùng `docker compose down -v`; reset = `migrate down` → `migrate up` trên DB rỗng phụ. Không commit `.env` hay mật khẩu.
- **Không** triển khai task 3.1.5 (partial-failure detection) hay đề xuất DDL chưa được duyệt.
- **Không** tạo `web.php` route / Controller / View / UI / service / `PaymentService` / `RefundService` / `TicketService` / `OutboxWorker` ở đợt 4.
- **Không** sửa `HANDOFF.md`, `TASKS.md` trong đợt 4 (phiên sync docs đã commit ở `47c5760`).
- **Giữ nguyên** `scripts/create_phase2.php` + `docs/plans/2026-10-18-wave1-seed.md` + `docs/plans/2026-10-18-wave3-holds-bookings-concessions.md` — KHÔNG xóa, KHÔNG sửa, KHÔNG stage.
- **Đợt 4 = DDL (9 bảng mới + 1 FK ngược) + integration test, KHÔNG seed, KHÔNG Model, KHÔNG service.** Service/Payment adapter/IPN/email/check-in/refund UI — ghi rõ là **đề xuất ngoài phạm vi** ở cuối plan, CHƯA được duyệt.

---

## Phạm vi đợt 4 đối chiếu tài liệu

| # | Việc | Tài liệu tham chiếu | Trong phạm vi đợt 4? |
|---|---|---|---|
| Migration DDL 9 bảng đợt 4 + FK ngược `bookings.confirmed_payment_id` | `database-design.md` dòng 86–100 + dòng 66 + `TASKS.md` 3.4.1 + `integration-plan.md` bước 2 dòng 32 | **CÓ** (task 3.4.1) |
| Seed đợt 4 | `TASKS.md` 3.4.2 | **KHÔNG** (quyết định #2) — task 3.4.2 chuyển sang "đề xuất ngoài phạm vi" |
| Integration test DDL/FK/UQ/CHECK + FK ngược | `TASKS.md` 3.4.3 + `integration-plan.md` mục 4 ca P01–P21, R01–R08, E01–E04 (dòng 96–145) | **CÓ** (task 3.4.3, scope test ở mức schema — race/IPN/email test thuộc service) |
| Model PHP tương ứng 9 bảng đợt 4 | `TASKS.md` 3.4.4 + 3.4.5 | **KHÔNG** (quyết định #3) — chuyển sang bước nghiệp vụ |
| Sửa `Wave1Test`/`Wave2Test`/`Wave3Test` để chấp nhận tổng 29 bảng | `database-design.md` mục 7 + `integration-plan.md` mục 1 | **CÓ, tối thiểu** — chỉ chỉnh `Wave3Test::EXPECTED_TOTAL_TABLES` để không phá test (xem điểm E) |
| Triển khai `PaymentService` / IPN adapter / VNPay / MoMo / email / check-in / refund UI / TMDB import | `integration-plan.md` bước 6–12 | **KHÔNG** — thuộc bước sau đợt 4 |
| Triển khai `HoldService` (đợt 3) | `integration-plan.md` bước 6 | **KHÔNG** — vẫn chờ `active_session_id` (quyết định #1) |
| Triển khai task 3.1.5 (partial-failure detection) | `HANDOFF.md` mục "Xác minh partial failure" | **KHÔNG** — vẫn tham khảo, chưa duyệt |

---

## Tổng quan 9 bảng đợt 4 (chi tiết theo `database-design.md` mục 5)

Tất cả giá trị dưới đây lấy **nguyên văn** từ dictionary dòng 86–100. Mọi CHECK/UQ/index **phải khớp** dictionary; nếu khác, cần cập nhật `database-design.md` trước rồi mới đổi migration (ràng buộc Global Constraints).

### Bảng 1: `payment_transactions` (lõi payment, ledger capture)

**Dictionary (dòng 88):** `id PK BIGINT UNSIGNED`; `public_code VARCHAR(48)`; `booking_id FK bookings`; `provider VARCHAR(16)` (allowlist `momo`/`vnpay`); `merchant_account_code VARCHAR(64)`; `protocol_version VARCHAR(16)`; `merchant_ref VARCHAR(80)`; `gateway_transaction_id VARCHAR(80) NULL`; `amount_vnd BIGINT UNSIGNED`; `captured_amount_vnd BIGINT UNSIGNED NULL`; `currency CHAR(3)`; `status VARCHAR(20)` (allowlist `creating/pending/unknown/succeeded/failed/expired`); `gateway_expires_at DATETIME(6) NULL`; `local_closed_at DATETIME(6) NULL`; `request_id VARCHAR(80)`; `provider_created_at DATETIME(6)`; `provider_created_at_raw VARCHAR(40)`; `payment_url_ciphertext BLOB NULL`; `encryption_key_id VARCHAR(64)`; `provider_paid_at DATETIME(6) NULL`; `captured_observed_at DATETIME(6) NULL`; `last_queried_at DATETIME(6) NULL`; `next_reconcile_at DATETIME(6) NULL`; `reconciliation_state VARCHAR(20)` (allowlist `pending/settled/manual_review`); `reconcile_locked_until DATETIME(6) NULL`; `reconcile_locked_by VARCHAR(80) NULL`; `failure_code VARCHAR(40) NULL`; `version BIGINT UNSIGNED DEFAULT 0`; `created_at`, `updated_at DATETIME(6) NULL`.

**Ràng buộc/index (theo dictionary):**
- UQ: `public_code`; `(provider, merchant_account_code, merchant_ref)`; `(provider, merchant_account_code, gateway_transaction_id)`; `request_id`; `(id, booking_id)`.
- FK: `booking_id → bookings(id) ON DELETE RESTRICT ON UPDATE RESTRICT` (chứng từ KHÔNG được cascade xóa; xem `database-design.md` dòng 11 "Xóa danh mục đã có giao dịch... không cascade xóa chứng từ").
- CHECK: `amount_vnd > 0`; `currency = 'VND'`; `captured_amount_vnd IS NULL OR captured_amount_vnd > 0`; `status IN ('creating','pending','unknown','succeeded','failed','expired')`; `reconciliation_state IN ('pending','settled','manual_review')`; `status = 'succeeded' → captured_amount_vnd IS NOT NULL` (dùng `status <> 'succeeded' OR captured_amount_vnd IS NOT NULL`); `status IN ('failed','expired') → captured_amount_vnd IS NULL` (dùng `status NOT IN ('failed','expired') OR captured_amount_vnd IS NULL` — yêu cầu từ dictionary "status succeeded bắt buộc captured khác NULL, failure/expired không chứng minh capture bằng 0").
- Index: `(booking_id, created_at)`, `(reconciliation_state, next_reconcile_at)`.
- **Generated column `active_booking_id` (chốt phiên 12 đợt 3 — chưa có schema, đợt 4 cũng KHÔNG thêm theo quyết định #1).** Dictionary dòng 98 định nghĩa: `active_booking_id = booking_id` khi `status IN ('creating','pending','unknown')`, ngược lại NULL; UQ `active_booking_id`. **Đây là migration bổ sung riêng**, không thuộc đợt 4.

### Bảng 2: `payment_notifications` (IPN/query event log)

**Dictionary (dòng 89):** `id PK`; `provider VARCHAR(16)`; `event_key BINARY(32)`; `merchant_ref VARCHAR(80)`; `transaction_id FK payment_transactions NULL`; `source VARCHAR(10)` (allowlist `ipn/query`); `observed_amount_vnd BIGINT UNSIGNED NULL`; `signature_valid BOOL`; `payload_hash BINARY(32)`; `safe_payload JSON`; `received_at DATETIME(6)`; `processed_at DATETIME(6) NULL`; `result_code VARCHAR(40) NULL`; `created_at`, `updated_at`.

**Ràng buộc/index:**
- UQ: `(provider, event_key)`.
- FK: `transaction_id → payment_transactions(id) ON DELETE SET NULL` (giữ lịch sử IPN khi attempt bị xóa trong admin workflow; ngược lại với `payment_transactions.booking_id`).
- Index: `(transaction_id, received_at)`.
- CHECK: `source IN ('ipn', 'query')`; `signature_valid IN (0, 1)`; `provider IN ('momo','vnpay')`.

### Bảng 3: `payment_reviews` (điều tra late/duplicate/amount_mismatch)

**Dictionary (dòng 90):** `id PK`; `transaction_id FK payment_transactions`; `reason VARCHAR(20)` (allowlist `late_capture/duplicate_capture/amount_mismatch/unknown_outcome`); `status VARCHAR(20)` (allowlist `open/investigating/refund_required/resolved`); `resolution_code VARCHAR(40) NULL`; `action_reference VARCHAR(120) NULL`; `notes TEXT`; `resolved_by FK users NULL`; `resolved_at DATETIME(6) NULL`; `created_at`, `updated_at`.

**Ràng buộc/index:**
- UQ: `(transaction_id, reason)` — mỗi attempt chỉ có 1 review mỗi loại.
- FK: `transaction_id → payment_transactions(id) ON DELETE RESTRICT ON UPDATE RESTRICT`; `resolved_by → users(id) ON DELETE SET NULL`.
- Index: `(status, created_at)`.
- CHECK: `reason IN (...)`; `status IN (...)`; `status = 'resolved' → resolved_at IS NOT NULL` (dùng `status <> 'resolved' OR resolved_at IS NOT NULL`).

### Bảng 4: `refunds` (ledger hoàn tiền — tách khỏi `payment_*`)

**Dictionary (dòng 91):** `id PK`; `public_code VARCHAR(48)`; `transaction_id FK payment_transactions`; `review_id FK payment_reviews NULL`; `amount_vnd BIGINT UNSIGNED`; `currency CHAR(3)`; `refund_ref VARCHAR(80)`; `provider VARCHAR(16)`; `merchant_account_code VARCHAR(64)`; `provider_refund_id VARCHAR(80) NULL`; `execution_mode VARCHAR(20)` (allowlist `manual`); `reason VARCHAR(500)`; `status VARCHAR(20)` (allowlist `requested/approved/processing/unknown/succeeded/failed/rejected/cancelled`); `requested_by FK users NULL`; `approved_by FK users NULL`; `executed_by FK users NULL`; `evidence_reference VARCHAR(200) NULL`; `provider_result_code VARCHAR(40) NULL`; `provider_refunded_at DATETIME(6) NULL`; `confirmed_at DATETIME(6) NULL`; `lease_until DATETIME(6) NULL`; `next_check_at DATETIME(6) NULL`; `version BIGINT UNSIGNED DEFAULT 0`; `created_at`, `updated_at`.

**Ràng buộc/index:**
- UQ: `public_code`; `refund_ref`; `(provider, merchant_account_code, provider_refund_id)`.
- FK: `transaction_id → payment_transactions(id) ON DELETE RESTRICT`; `review_id → payment_reviews(id) ON DELETE SET NULL`; 3 cột actor FK `users(id) ON DELETE SET NULL`.
- Index: `(transaction_id, status)`, `(status, next_check_at)`.
- CHECK: `amount_vnd > 0`; `currency = 'VND'`; `execution_mode = 'manual'`; `status IN (...)`; `provider IN ('momo','vnpay')`.
- **Tổng refund ≤ captured_amount_vnd** (dictionary: "Số tiền đang cam kết/đã hoàn bị chặn ở tổng cấp transaction, không chỉ CHECK mỗi dòng"): KHÔNG thể hiện bằng CHECK (phụ thuộc nhiều hàng cùng transaction) — đây là **ràng buộc nghiệp vụ** do `RefundService` bảo vệ dưới khóa, theo `database-design.md` mục H. **KHÔNG thêm CHECK** — chỉ test ở service layer (bước 8+, ngoài phạm vi đợt 4).

### Bảng 5: `tickets` (vé đã phát, QR token)

**Dictionary (dòng 92):** `id PK`; `public_code VARCHAR(48)`; `booking_item_id`; `booking_id`; `showtime_id`; `seat_id`; `qr_token_hash BINARY(32)`; `qr_token_ciphertext BLOB`; `state VARCHAR(20)` (allowlist `issued/checked_in/void`); `qr_key_id VARCHAR(64)`; `issued_at DATETIME(6)`; `checked_in_at DATETIME(6) NULL`; `checked_in_by FK users NULL`; `created_at`, `updated_at`.

**Ràng buộc/index (theo quyết định #4):**
- UQ: `public_code`; `booking_item_id`; `(showtime_id, seat_id)`; `qr_token_hash`.
- FK: **composite FK** `(booking_item_id, booking_id, showtime_id, seat_id) → booking_items(id, booking_id, showtime_id, seat_id)` (UQ đích đã có ở đợt 3, xem `database-design.md` dòng 67); `checked_in_by → users(id) ON DELETE SET NULL`.
- Index: (không có trong dictionary — để trống).
- CHECK: `state IN ('issued', 'checked_in', 'void')`; `state = 'checked_in' → checked_in_at IS NOT NULL` (dùng `state <> 'checked_in' OR checked_in_at IS NOT NULL`).
- `qr_token_ciphertext BLOB` (giữ theo quyết định #4): payload mã hóa, khôi phục khi cần resend. Lưu raw token KHÔNG được phép; chỉ hash để tra DB.
- `qr_key_id VARCHAR(64)` (giữ theo quyết định #4): identifier khóa mã hóa, hỗ trợ xoay khóa. Schema không enforce rotation; service xử lý.
- **MVP không hủy/resell vé paid** (dictionary): `state='void'` dành mở rộng sau, KHÔNG có workflow chuyển `issued`/`checked_in` sang `void` ở MVP.

### Bảng 6: `booking_access_tokens` (guest link email)

**Dictionary (dòng 93):** `id PK`; `booking_id FK bookings`; `token_hash BINARY(32)`; `purpose VARCHAR(40)` (allowlist `view_booking`); `expires_at DATETIME(6)`; `revoked_at DATETIME(6) NULL`; `created_at`, `updated_at`.

**Ràng buộc/index:**
- UQ: `token_hash`.
- FK: `booking_id → bookings(id) ON DELETE CASCADE` (token thuộc booking, xóa booking xóa token).
- Index: `(booking_id, purpose)`.
- CHECK: `purpose = 'view_booking'`.
- **KHÔNG seed** (quyết định #2).

### Bảng 7: `outbox_messages` (event outbox, at-least-once)

**Dictionary (dòng 94):** `id PK`; `event_type VARCHAR(60)`; `aggregate_type VARCHAR(40)`; `aggregate_id BIGINT UNSIGNED`; `dedupe_key VARCHAR(120)`; `payload_ciphertext BLOB`; `key_id VARCHAR(64)`; `status VARCHAR(20)` (allowlist `pending/processing/sent/dead`); `attempts INT UNSIGNED DEFAULT 0`; `available_at DATETIME(6)`; `locked_until DATETIME(6) NULL`; `locked_by VARCHAR(80) NULL`; `provider_message_id VARCHAR(120) NULL`; `last_error TEXT NULL`; `created_at`; `sent_at DATETIME(6) NULL`.

**Ràng buộc/index:**
- UQ: `dedupe_key`.
- Index: `(status, available_at)`, `(status, locked_until)`.
- CHECK: `status IN ('pending','processing','sent','dead')`; `attempts >= 0`.
- **`attempts` KHÔNG cap** (quyết định #6): dictionary chỉ ghi `attempts;` không cap; thêm `attempts <= ?` là tùy ý, KHÔNG có nguồn yêu cầu. Bỏ CHECK cap 100 đã đề xuất ở r1.
- **KHÔNG FK nghiệp vụ** — outbox tham chiếu aggregate generic, không có FK cứng (theo dictionary).
- **KHÔNG seed** (quyết định #2).

### Bảng 8: `idempotency_keys` (chống trùng POST)

**Dictionary (dòng 95):** `id PK`; `actor_scope_hash BINARY(32)`; `route VARCHAR(100)`; `key_hash BINARY(32)`; `request_hash BINARY(32)`; `status VARCHAR(20)` (allowlist `processing/completed/failed`); `resource_type VARCHAR(40) NULL`; `resource_id BIGINT UNSIGNED NULL`; `lease_until DATETIME(6) NULL`; `expires_at DATETIME(6)`; `http_status SMALLINT UNSIGNED NULL`; `created_at`, `updated_at`.

**Ràng buộc/index:**
- UQ: `(actor_scope_hash, route, key_hash)`.
- Index: `(route, expires_at)`.
- CHECK: `status IN ('processing','completed','failed')`; `http_status IS NULL OR (http_status >= 100 AND http_status < 600)`.
- **KHÔNG FK** — chỉ tham chiếu resource generic qua `resource_type`/`resource_id`.
- **KHÔNG seed** (quyết định #2).
- **Phân biệt với idempotent test của seed runner:** seed runner dùng `INSERT ... WHERE NOT EXISTS` ở tầng SQL trong từng hàm (`run()`, `runWave2()`, `runWave3()`); `idempotency_keys` là bảng lưu dấu vết idempotency ở tầng HTTP/service. Hai cơ chế khác nhau; **KHÔNG có quan hệ kỹ thuật** (xem điểm B).

### Bảng 9: `audit_logs` (append-only)

**Dictionary (dòng 96):** `id PK BIGINT UNSIGNED`; `actor_user_id FK users NULL`; `actor_kind VARCHAR(20)` (allowlist `guest/user/staff/system`); `action VARCHAR(80)`; `entity_type VARCHAR(40)`; `entity_id BIGINT UNSIGNED`; `before_safe JSON NULL`; `after_safe JSON NULL`; `request_id VARCHAR(80)`; `ip_truncated VARCHAR(45) NULL`; `created_at DATETIME(6)`.

**Ràng buộc/index:**
- FK: `actor_user_id → users(id) ON DELETE SET NULL`.
- Index: `(entity_type, entity_id, created_at)`, `(actor_user_id, created_at)`.
- CHECK: `actor_kind IN ('guest','user','staff','system')`; `created_at > '1970-01-01'` (chỉ để bắt giá trị NULL/uninitialized; KHÔNG cap clock skew — quyết định #7).
- **KHÔNG CHECK clock skew** (quyết định #7): `database-design.md` không yêu cầu. Mục 1 dòng 9 chỉ ghi chính sách "connection MySQL đặt UTC" — đó là cấu hình runtime, không phải ràng buộc schema. Clock skew thuộc về giám sát/alert ở service, không phải DB constraint.
- **Append-only** (theo dictionary dòng 96): KHÔNG có `updated_at`; service KHÔNG cho UPDATE/DELETE; quy định ở policy service, KHÔNG dùng trigger MySQL (xem mâu thuẫn M2).
- **KHÔNG seed** (quyết định #2).

---

## FK ngược: `bookings.confirmed_payment_id → payment_transactions(id, booking_id)`

**Nguồn dictionary:** `database-design.md` dòng 66 (bookings) ghi `FK(confirmed_payment_id,id) → payment_transactions(id,booking_id), thêm sau khi cả hai bảng có`. Dòng 80 nhấn mạnh: "Chỉ FK confirmed_payment_id của bookings tạo phụ thuộc ngược tới payment_transactions; thêm FK này sau cùng".

**Cột bên nguồn (bookings):** `confirmed_payment_id BIGINT UNSIGNED NULL` (nullable, đã có ở đợt 3). Cột bên đích (payment_transactions): `id BIGINT UNSIGNED PK` + `booking_id BIGINT UNSIGNED FK bookings`.

**Composite FK chính xác** (theo `database-design.md` dòng 66 + mục tiêu người dùng chốt phiên 13):
```sql
ALTER TABLE bookings
  ADD CONSTRAINT fk_bookings_confirmed_payment
  FOREIGN KEY (confirmed_payment_id, id)
  REFERENCES payment_transactions (id, booking_id);
```

**Lưu ý quan trọng — sửa lỗi báo cáo r2:** Bản r2 trước đây đã viết sai cặp cột thành `(confirmed_payment_id, showtime_id) → (id, booking_id)`. Đúng theo dictionary dòng 66 là `(confirmed_payment_id, **id**) → (id, booking_id)`. Migration sẽ dùng cặp này.

**Lý do dùng composite:** `payment_transactions` có UQ `(id, booking_id)` (dictionary dòng 88). Khi 1 booking xác nhận thanh toán, `confirmed_payment_id` trỏ tới 1 attempt; attempt đó thuộc đúng booking (`payment_transactions.booking_id = bookings.id`). Composite FK đảm bảo attempt được trỏ phải thuộc cùng booking — **không thể** `confirmed_payment_id` trỏ tới attempt của booking khác. Cột nguồn thứ 2 là `id` (KHÔNG phải `showtime_id`) vì dictionary dòng 66 quy định rõ. Cột `id` là PK nội bộ ổn định của booking; cột `showtime_id` chỉ là FK showtime và KHÔNG cần thiết cho invariant "cùng booking".

**Khả năng NULL trước khi xác nhận thanh toán:**
- `bookings.status = 'pending_payment' | 'expired' | 'cancelled'` → `confirmed_payment_id` PHẢI NULL (CHECK `status IN (...) → confirmed_payment_id IS NULL` đã có ở đợt 3, xem `database-design.md` dòng 66 cuối: "Booking confirmed bắt buộc confirmed_payment_id khác NULL, còn pending_payment/expired/cancelled phải NULL bằng CHECK").
- `bookings.status = 'confirmed'` → `confirmed_payment_id` PHẢI NOT NULL.
- Trước khi `payment_transactions` tồn tại, FK này không được apply (FK ngược — dictionary dòng 80 "thêm FK này sau cùng").

**Test ngăn booking tham chiếu payment của booking khác** (xem `Wave4Test.php` mục "Test đợt 4"):
- Tạo booking A, payment_transactions cho booking A.
- Tạo booking B (khác showtime_id với booking A; khác `id`; `confirmed_payment_id` NULL).
- Thử set `bookings(B).confirmed_payment_id = payment_transactions(booking_id = A).id`.
- Kỳ vọng: composite FK fail vì `payment_transactions(id, booking_id) = (bookings(B).confirmed_payment_id, payment_transactions.booking_id)` ≠ `(bookings(B).id, bookings(B).id)` — `payment_transactions.booking_id` (giá trị A.id) ≠ `bookings(B).id`. SQLSTATE 23000 driver 1452.
- **Lưu ý chủ động tránh ID trùng tình cờ:** fixture phải dùng `bookings(B).id` rõ ràng khác `bookings(B).showtime_id` (và khác cả A.id). Nếu dùng ID ngẫu nhiên có thể trùng → test pass sai. Trong `Wave4Test`, sẽ tạo booking với `confirmed_payment_id` NULL ban đầu, sau đó update; query `bookings.id` và `bookings.showtime_id` qua SELECT để xác minh khác nhau.

**Down:** drop FK ngược trước (sau khi drop, các row `confirmed_payment_id` vẫn còn nhưng không có ràng buộc):
```sql
ALTER TABLE bookings DROP FOREIGN KEY fk_bookings_confirmed_payment;
```
Sau đó drop `payment_transactions` cuối cùng (xem thứ tự down mục "Thứ tự migration").

---

## Thứ tự migration (1 file lớn, theo quyết định #8)

Pattern đợt 1+2+3: 1 file `.up.sql` cho cả đợt. Đợt 4 giữ pattern: `2026_10_19_004_payments_tickets_operations.up.sql` chứa toàn bộ 9 bảng + 1 FK ngược.

**Thứ tự tạo bảng (FK cha trước, con sau):**

1. `payment_transactions` (FK → `bookings` đã có từ đợt 3; KHÔNG FK đến bảng đợt 4 khác).
2. `payment_notifications` (FK → `payment_transactions`).
3. `payment_reviews` (FK → `payment_transactions` + `users` đã có từ đợt 1).
4. `refunds` (FK → `payment_transactions` + `payment_reviews` + `users`).
5. `tickets` (composite FK → `booking_items` đã có từ đợt 3 + `users`).
6. `booking_access_tokens` (FK → `bookings` đã có từ đợt 3).
7. `outbox_messages` (không FK nghiệp vụ).
8. `idempotency_keys` (không FK nghiệp vụ).
9. `audit_logs` (FK → `users` đã có từ đợt 1).
10. `ALTER TABLE bookings ADD CONSTRAINT fk_bookings_confirmed_payment ...` (FK ngược — cuối file).

**Thứ tự down (ngược lại, FK ngược drop trước):**

1. `ALTER TABLE bookings DROP FOREIGN KEY fk_bookings_confirmed_payment;` (FK ngược).
2. `DROP TABLE audit_logs;` (FK → `users`; drop trước để `users` còn).
3. `DROP TABLE idempotency_keys;` (không FK).
4. `DROP TABLE outbox_messages;` (không FK).
5. `DROP TABLE booking_access_tokens;` (FK → `bookings`).
6. `DROP TABLE tickets;` (FK → `booking_items` + `users`).
7. `DROP TABLE refunds;` (FK → `payment_transactions` + `payment_reviews` + `users`).
8. `DROP TABLE payment_reviews;` (FK → `payment_transactions` + `users`).
9. `DROP TABLE payment_notifications;` (FK → `payment_transactions`).
10. `DROP TABLE payment_transactions;` (cuối cùng).

**KHÔNG drop `schema_migrations`** (giữ pattern từ đợt 1).

---

## Giải quyết seed (điểm B — quyết định #2)

**Quyết định: KHÔNG thêm dữ liệu seed đợt 4.**

### Phân tích: có thực sự cần `runWave4()` + `Wave4SeedTest.php` không?

**KHÔNG.** Cấu trúc runner hiện tại (`database/seeds/dev/seed_runner.php`) gồm 3 hàm `run()` + `runWave2()` + `runWave3()`, mỗi hàm:
- Chạy guardrail `assertSeedEnv()` (env ∈ {dev,test}, dbName không cấm, `SELECT DATABASE() === 'cinema_booking_test'`).
- Mở 1 transaction; INSERT `INSERT ... SELECT ... WHERE NOT EXISTS` theo UQ thực tế.
- Trả 0 nếu OK, 1 nếu PDOException (sau rollback).

Nếu đợt 4 KHÔNG seed gì cả → KHÔNG cần `runWave4()`. `Wave4SeedTest` cũng vô nghĩa (test no-op chỉ xác nhận hàm không làm gì — Ponytail: "no abstraction, wrapper, type conversion, option, config, boilerplate or 'for later' code nobody asked for").

### Runner hiện tại có cần điều chỉnh để chạy an toàn sau đợt 4 không?

**KHÔNG cần điều chỉnh.** `run()` / `runWave2()` / `runWave3()` chỉ INSERT vào bảng đã có từ đợt tương ứng; KHÔNG phụ thuộc schema đợt 4. Cơ chế:

- `assertSeedEnv()` kiểm tra `appEnv`, `dbName`, `SELECT DATABASE()` — KHÔNG đụng đến số bảng hay schema đợt 4.
- `run()` chỉ INSERT vào 8 bảng nghiệp vụ đợt 1 (`roles`, `cinemas`, `seat_types`, `genres`, `rooms`, `movies`, `movie_genres`, `seats`). KHÔNG tham chiếu bảng đợt 2/3/4.
- `runWave2()` chỉ INSERT vào 3 bảng đợt 2 (`showtimes`, `price_rules`, `showtime_seats`) — phụ thuộc `movies`, `rooms`, `cinemas`, `seat_types` (đợt 1). KHÔNG tham chiếu đợt 3/4.
- `runWave3()` chỉ INSERT vào 5 bảng đợt 3 (`concessions`, `seat_holds`, `bookings`, `booking_items`, `booking_concessions`) — phụ thuộc `bookings` tự tham chiếu `users`, `user_sessions`, `showtimes` (đợt 1+2). KHÔNG tham chiếu đợt 4.

Sau đợt 4, runner gọi `run() + runWave2() + runWave3()` vẫn idempotent — thêm 9 bảng đợt 4 vào schema KHÔNG phá runner hiện tại.

**Test idempotency của seed runner vs. constraint bảng `idempotency_keys`** (điểm B yêu cầu phân biệt):

| Đặc tính | Seed runner (`run()`/`runWave2()`/`runWave3()`) | Bảng `idempotency_keys` |
|---|---|---|
| Mục đích | Dữ liệu fixture dev/test cho DB, idempotent qua `WHERE NOT EXISTS` ở tầng SQL | Lưu dấu vết idempotency ở tầng HTTP/service, chống trùng POST |
| Lớp | DML trong 1 transaction, fail thì rollback | HTTP request lifecycle, có lease, có expiry |
| Trigger | Gọi thủ công qua `bin/seed.php seed` hoặc test inject PDO | Service xử lý HTTP POST, ghi row, đọc lại khi replay |
| Cleanup | KHÔNG xóa row; chỉ `WHERE NOT EXISTS` skip khi trùng UQ | Auto expire bởi `expires_at`; có thể purge định kỳ |
| Test | `Wave1SeedTest` / `Wave2SeedTest` / `Wave3SeedTest` (xác minh fixture + idempotency) | Test ở bước service (`integration-plan.md` bước 6+), ngoài phạm vi đợt 4 |
| Liên quan đến nhau | KHÔNG — 2 cơ chế hoàn toàn độc lập | KHÔNG — 2 cơ chế hoàn toàn độc lập |

**Hành vi cần test ở đợt 4** (không phải runner, mà là schema):
- `Wave4Test::testIdempotencyKeysConstraint` (xem mục "Test đợt 4"): insert `(actor_scope_hash, route, key_hash)` trùng → SQLSTATE 23000 driver 1062; `key_hash` khác nhưng `(actor_scope_hash, route)` trùng → fail.
- KHÔNG test chức năng idempotency ở tầng service (ngoài phạm vi).

---

## Tiêu chí migration (điểm D)

### Phân biệt runner up lần hai là no-op với SQL tự idempotent

**Migrator idempotent ở level metadata, KHÔNG dựa vào SQL tự idempotent.** Xem `bin/migrate.php` dòng 235:

```php
if (isset($applied[$version])) {
    continue;  // skip, không chạy lại
}
```

Khi `bin/migrate.php up` chạy lần 2:
1. Migrator đọc `schema_migrations` → version `2026_10_19_004_payments_tickets_operations` đã có.
2. Migrator skip version đó; KHÔNG chạy lại DDL.
3. `echo "[up] done.\n"` không có dòng "applied".

**KHÔNG cần `CREATE TABLE IF NOT EXISTS` trong up.sql.** Pattern đợt 1+2+3 đều dùng SQL không `IF NOT EXISTS`. Tuy nhiên, nếu file đã được apply thành công nhưng bị sửa (checksum mismatch), migrator KHÔNG re-apply mà chỉ in cảnh báo ở `status` (`bin/migrate.php` dòng 213). **KHÔNG tự thêm** cơ chế phát hiện sửa file đã apply.

### DDL lỗi giữa chừng theo cơ chế hiện có

Xem `bin/migrate.php` `applyOne()` dòng 305–334:
1. Migrator chạy `$pdo->exec($sql)` trên cả khối (multi-statement, MySQL DDL implicit commit từng câu).
2. Nếu câu DDL giữa chừng fail (vd. CHECK vi phạm existing data, FK sai, syntax):
   - Các câu trước đã implicit commit → đối tượng DDL tồn tại.
   - `applyOne` catch `PDOException`, in `fail("UP failed for ... PDOException code=...", 9)`.
   - **KHÔNG ghi metadata** → `schema_migrations` không có version đó.
3. Lần gọi `up` tiếp theo: migrator thấy version `pending` (không có trong metadata) → chạy lại từ đầu.
4. Vì các câu DDL trước đã commit, lần chạy lại sẽ **fail ngay câu đầu tiên** với SQLSTATE 42S01 (bảng đã tồn tại) hoặc 1060 (cột đã tồn tại).

**Đây là giới hạn đã xác minh ở `HANDOFF.md` mục "Xác minh partial failure".** Plan này **KHÔNG** thêm cơ chế mới (task 3.1.5 chỉ tham khảo, chưa duyệt).

**Khi xảy ra DDL lỗi giữa chừng ở đợt 4**, quy trình xử lý thủ công (Ponytail — không tự động):
1. Đọc lỗi PDOException code (exit 9 in ra code).
2. Xác minh DB thật: `SHOW TABLES` + `information_schema.tables` để biết bảng nào đã tạo.
3. Sửa up.sql (vd. CHECK sai, FK sai).
4. **KHÔNG** tự drop bảng đã tạo; sửa theo 2 phương án:
   - **Phương án A (ít bảng đã tạo):** viết down.sql thủ công cho phần đã tạo, chạy `down`, sửa up.sql, chạy `up` lại.
   - **Phương án B (nhiều bảng đã tạo, khó rollback thủ công):** đề xuất người dùng tạo DB test mới (xem mục "Môi trường cô lập" bên dưới).
5. KHÔNG `docker compose down -v` (mất dữ liệu dev). KHÔNG `DROP DATABASE cinema_booking_test` (mất schema đợt 1+2+3 đã verify).

### Down/up chỉ được kiểm thử trong môi trường cô lập được phép

**Quy ước người dùng (phiên 12/13):** KHÔNG drop/reset DB test đang dùng, KHÔNG tạo DB mới nếu chưa được phép.

**Cơ chế kiểm thử down/up KHÔNG cần DB mới** trong đợt 4:
- `bin/migrate.php down` chỉ chạy khi `cinema_booking_test` đang ở trạng thái "đã apply đợt 4" + KHÔNG có constraint FK ngược từ bảng nghiệp vụ khác ngăn drop.
- Nếu `cinema_booking_test` đã có dữ liệu nghiệp vụ (vd. bookings, booking_items từ đợt 3) → drop `tickets` có thể fail nếu có row `tickets` tham chiếu `booking_items` (FK RESTRICT).
- **Vì đợt 4 KHÔNG seed `tickets` (quyết định #5)** + `Wave4Test` chạy DML trong transaction ROLLBACK trong `finally` → `tickets` rỗng sau test. Down OK.

**Tuy nhiên**, nếu người dùng yêu cầu verify down/up cycle đầy đủ (đợt 1+2+3+4 down → schema rỗng → up lại từ đầu), cần môi trường cô lập. **Phương án đề xuất (chưa duyệt):**

**Phương án A: tạo DB mới `cinema_booking_w4test` (KHÔNG khuyến nghị ở phiên này):**
- Yêu cầu root MySQL (1 lần): `CREATE DATABASE cinema_booking_w4test; GRANT ... ON cinema_booking_w4test.* TO 'cinema_app'@'%';`.
- Rủi ro: lệnh này yêu cầu `MYSQL_ROOT_PASSWORD` từ `.env` (đã có), nhưng tạo DB mới cần duyệt trước.
- Dùng cho: kiểm tra down/up cycle nguyên vẹn.
- Xóa DB sau khi verify: `DROP DATABASE cinema_booking_w4test;`.

**Phương án B: dùng schema name trong cùng DB (PostgreSQL-style, MySQL KHÔNG hỗ trợ đầy đủ):**
- MySQL 8.0+ có `CREATE SCHEMA` (alias cho `CREATE DATABASE`) nhưng KHÔNG có schema namespace như PostgreSQL. KHÔNG khả thi.
- **BỎ.**

**Phương án C: dùng transaction dài cho down/up cycle test (không khả thi với DDL):**
- MySQL DDL implicit commit. KHÔNG thể wrap down/up trong 1 transaction.
- **BỎ.**

**Phương án D: KHÔNG test down/up cycle đầy đủ ở đợt 4, chỉ test partial:**
- `Wave4Test` test down riêng từng bảng: tạo row test → down version đó (drop bảng) → up lại. KHÔNG test full cycle.
- Đợt 4 chấp nhận giới hạn này (giống đợt 1+2+3 — `Wave1Test::testDownAndUpCycleRequiresEmptyDatabase` skipped).
- **ĐỀ XUẤT** (Ponytail: đơn giản nhất, không cần DB mới).

**Quyết định: Phương án D** trừ khi người dùng yêu cầu khác.

### Nếu cần môi trường mới, trình bày phương án trước

Phương án A (DB mới) — xem mô tả ở trên. **Chưa chốt**, cần người dùng duyệt trước khi chạy lệnh `CREATE DATABASE`.

---

## Tương thích test đợt trước (điểm E)

### Khảo sát ở mức đọc code (không chạy test)

| Test file | Method | Assertion hiện tại | Tương thích đợt 4? |
|---|---|---|---|
| `tests/Integration/Database/Wave1Test.php` | `testWave1TablesAreSubsetOfCurrentSchema` (dòng 103) | `assertContains` cho 11 bảng đợt 1 + `assertGreaterThanOrEqual(12, count($actual))` | **OK** — `>= 12` thỏa với 29. KHÔNG cần sửa. |
| `tests/Integration/Database/Wave2Test.php` | `testWave2TablesAreSubsetOfCurrentSchema` (dòng 151) | `assertGreaterThanOrEqual(3, count($actual))` + `assertContains` 3 bảng đợt 2 | **OK** — `>= 3` thỏa với 29. KHÔNG cần sửa. |
| `tests/Integration/Database/Wave3Test.php` | `testWave3TablesAreSubsetAndTotalIs20` (dòng 170) | **`assertCount(20, $actual)`** với `private const EXPECTED_TOTAL_TABLES = 20;` (dòng 51) | **FAIL** khi đợt 4 apply — schema có 29 bảng, không phải 20. |
| `tests/Integration/Database/Wave3Test.php` | `testWave3TablesExist` (dòng 148) | `assertContains` cho 5 bảng đợt 3 | **OK** — `assertContains` subset. |

### Đề xuất chỉnh tối thiểu (điểm E)

**Chỉ sửa `Wave3Test.php`** (1 file, 2 chỗ):
- Dòng 51: đổi `private const EXPECTED_TOTAL_TABLES = 20;` → comment hoặc xóa const.
- Dòng 170: đổi `testWave3TablesAreSubsetAndTotalIs20` → `testWave3TablesAreSubsetAndTotalIsAtLeast20`:
  - Đổi `assertCount(self::EXPECTED_TOTAL_TABLES, $actual)` → `assertGreaterThanOrEqual(20, count($actual), 'Sau đợt 1+2+3 phải có ≥ 20 bảng vật lý. Sau đợt 4: ≥ 29. Actual: ' . count($actual))`.
  - Giữ nguyên `assertContains` cho 5 bảng đợt 3 + `schema_migrations`.
  - Comment cập nhật: giải thích "Sau đợt 1+2+3 = 20; sau đợt 4 = 29. Test chỉ assert giới hạn dưới."

**KHÔNG sửa** Wave1Test, Wave2Test (đã OK).

**KHÔNG bỏ assertion** "bảng đợt 3 tồn tại + `schema_migrations` còn" — đây là kiểm chứng bảng và constraint của từng đợt (Ponytail: "Không bỏ assertion chỉ để suite xanh").

**Tương tự ở `Wave4Test.php`** (mới, đợt 4):
- `testWave4TablesAreSubsetAndTotalIsAtLeast29` — assert `>= 29` (giống Wave3Test sau chỉnh).

---

## Test đợt 4

### `tests/Integration/Database/Wave4Test.php` (mới)

**Tập bảng kiểm tra:** 9 bảng nghiệp vụ đợt 4 + verify tổng `>= 29` bảng vật lý + 1 FK ngược `bookings.confirmed_payment_id`.

**Coverage (đề xuất, không cố định số):**

- `SHOW TABLES >= 29` (28 nghiệp vụ + 1 `schema_migrations`).
- 9 bảng nghiệp vụ đợt 4 phải có mặt (`assertContains`).
- `schema_migrations` ghi version `2026_10_19_004_payments_tickets_operations` + checksum SHA-256.
- `bin/migrate.php up` idempotent: re-run no-op (không in "applied"; dòng 235 skip).
- **FK 8 bảng có FK nghiệp vụ** (1–3 FK/bảng, tổng ~12 FK): vi phạm → SQLSTATE 23000 driver 1452.
- **Composite FK `tickets(booking_item_id, booking_id, showtime_id, seat_id) → booking_items(...)`**: vi phạm composite → SQLSTATE 23000 driver 1452.
- **FK ngược `bookings.confirmed_payment_id → payment_transactions(id, booking_id)`**: vi phạm composite → SQLSTATE 23000 driver 1452; **test ngăn booking tham chiếu payment của booking khác** (xem mục "FK ngược" ở trên).
- **UQ trên mỗi bảng** (≈ 15 UQ tổng): vi phạm → SQLSTATE 23000 driver 1062.
- **CHECK trên mỗi bảng** (≈ 15 CHECK tổng): vi phạm → SQLSTATE HY000 driver 3819.
- **Idempotency keys** constraint (xem mục "Giải quyết seed"): insert `(actor_scope_hash, route, key_hash)` trùng → SQLSTATE 23000 driver 1062.
- Positive insert: 1 happy path cho mỗi bảng (9 ca) + 1 happy path cho FK ngược (`confirmed_payment_id` trỏ đúng attempt thuộc cùng booking).
- `down` xoá sạch 9 bảng đợt 4 + FK ngược; `up` lại OK; `SHOW TABLES` còn 20 + 1 = 21.
- Tổng cuối: 29 bảng vật lý = 28 nghiệp vụ + 1 `schema_migrations` (xác minh bằng `information_schema.tables`).

**`setUp`:** verify `SELECT DATABASE() === 'cinema_booking_test'`; fallback gọi `run() + runWave2() + runWave3()` nếu schema đợt 1+2+3 chưa có (pattern y hệt `Wave3Test`).

**KHÔNG sửa** Wave1Test, Wave2Test, Wave3Test (ngoài 1 chỉnh tối thiểu ở Wave3Test điểm E).

---

## Bảng tóm tắt 9 bảng (khóa, FK, UQ, CHECK, index quan trọng)

| # | Bảng | PK | FK nghiệp vụ | UQ quan trọng | CHECK quan trọng | Index quan trọng |
|---|---|---|---|---|---|---|
| 1 | `payment_transactions` | `id` | `booking_id → bookings` RESTRICT | `public_code`; `(provider,merchant_account_code,merchant_ref)`; `(provider,merchant_account_code,gateway_transaction_id)`; `request_id`; `(id,booking_id)` | `amount_vnd > 0`; `currency = 'VND'`; `status='succeeded' → captured_amount_vnd IS NOT NULL`; `status IN ('failed','expired') → captured_amount_vnd IS NULL` | `(booking_id, created_at)`; `(reconciliation_state, next_reconcile_at)` |
| 2 | `payment_notifications` | `id` | `transaction_id → payment_transactions` SET NULL | `(provider, event_key)` | `source IN ('ipn','query')`; `signature_valid IN (0,1)` | `(transaction_id, received_at)` |
| 3 | `payment_reviews` | `id` | `transaction_id → payment_transactions` RESTRICT; `resolved_by → users` SET NULL | `(transaction_id, reason)` | `reason IN (...)`; `status='resolved' → resolved_at IS NOT NULL` | `(status, created_at)` |
| 4 | `refunds` | `id` | `transaction_id → payment_transactions` RESTRICT; `review_id → payment_reviews` SET NULL; 3 actor FK `users` SET NULL | `public_code`; `refund_ref`; `(provider,merchant_account_code,provider_refund_id)` | `amount_vnd > 0`; `currency = 'VND'`; `execution_mode = 'manual'` | `(transaction_id, status)`; `(status, next_check_at)` |
| 5 | `tickets` | `id` | Composite FK `(booking_item_id, booking_id, showtime_id, seat_id) → booking_items`; `checked_in_by → users` SET NULL | `public_code`; `booking_item_id`; `(showtime_id, seat_id)`; `qr_token_hash` | `state IN ('issued','checked_in','void')`; `state='checked_in' → checked_in_at IS NOT NULL` | (không có trong dictionary) |
| 6 | `booking_access_tokens` | `id` | `booking_id → bookings` CASCADE | `token_hash` | `purpose = 'view_booking'` | `(booking_id, purpose)` |
| 7 | `outbox_messages` | `id` | (không FK nghiệp vụ) | `dedupe_key` | `status IN ('pending','processing','sent','dead')`; `attempts >= 0` | `(status, available_at)`; `(status, locked_until)` |
| 8 | `idempotency_keys` | `id` | (không FK) | `(actor_scope_hash, route, key_hash)` | `status IN (...)`; `http_status IS NULL OR (100 ≤ http_status < 600)` | `(route, expires_at)` |
| 9 | `audit_logs` | `id` | `actor_user_id → users` SET NULL | (không có) | `actor_kind IN ('guest','user','staff','system')`; `created_at > '1970-01-01'` | `(entity_type, entity_id, created_at)`; `(actor_user_id, created_at)` |
| 10 | **FK ngược**: `bookings.confirmed_payment_id → payment_transactions(id, booking_id)` | (không phải bảng) | Composite FK `(confirmed_payment_id, id) → payment_transactions(id, booking_id)` (cột nguồn thứ 2 là `id`, theo dictionary dòng 66; xem mục "FK ngược" ở trên để biết lý do sửa từ bản r2 sai) | (UQ đích: `payment_transactions(id, booking_id)` đã có ở bảng 1) | (CHECK `bookings.status='confirmed' ↔ confirmed_payment_id IS NOT NULL` đã có ở đợt 3) | (theo FK) |

**Tổng:** 9 bảng + 1 FK ngược = 10 cấu trúc. ~15 UQ + ~15 CHECK + 8 FK nghiệp vụ + 1 composite FK đặc biệt trên `tickets` + 1 composite FK ngược trên `bookings`.

---

## Định nghĩa xong (DoD) đợt 4

Đợt 4 hoàn tất khi **TẤT CẢ** điều kiện sau đạt:

1. ✅ Migration `2026_10_19_004_payments_tickets_operations.{up,down}.sql` apply thành công trên `cinema_booking_test` (đã có schema đợt 1+2+3).
2. ✅ `SHOW TABLES >= 29` (28 nghiệp vụ + 1 `schema_migrations`) trên `cinema_booking_test`.
3. ✅ `schema_migrations` có 4 dòng: `2026_10_17_001_init_identity_catalog` + `2026_10_18_002_scheduling_inventory` + `2026_10_18_003_holds_bookings_concessions` + `2026_10_19_004_payments_tickets_operations`; 4 checksum SHA-256 khớp giá trị file.
4. ✅ FK ngược `bookings.confirmed_payment_id → payment_transactions(id, booking_id)` xuất hiện trong `information_schema.key_column_usage`; vi phạm composite (test ngăn booking tham chiếu payment của booking khác) → SQLSTATE 23000 driver 1452.
5. ✅ `bin/migrate.php down` drop sạch 9 bảng đợt 4 + drop FK ngược; `SHOW TABLES` còn 20 + 1 = 21; `up` lại thành công.
6. ✅ `bin/migrate.php up` idempotent: re-run no-op (không in "applied").
7. ✅ `Wave4Test` pass trên `cinema_booking_test`; KHÔNG phá `Wave1Test` (vẫn OK), `Wave2Test` (vẫn OK), `Wave3Test` (sau chỉnh tối thiểu điểm E).
8. ✅ Chỉnh tối thiểu `Wave3Test::testWave3TablesAreSubsetAndTotalIs20` → `testWave3TablesAreSubsetAndTotalIsAtLeast20` (đổi `assertCount(20)` → `assertGreaterThanOrEqual(20)`).
9. ✅ DB dev `cinema_booking` KHÔNG bị ảnh hưởng (`SHOW TABLES` = 0).
10. ✅ `git diff --check` PASS; `git diff --cached --check` PASS.
11. ✅ Commit riêng (không gộp với code nghiệp vụ), message `feat: add wave four payments tickets and operations schema`.
12. ✅ `HANDOFF.md` + `TASKS.md` cập nhật ở phiên riêng (KHÔNG trong đợt 4).
13. ✅ KHÔNG sửa `scripts/create_phase2.php` + `docs/plans/2026-10-18-wave1-seed.md` + `docs/plans/2026-10-18-wave3-holds-bookings-concessions.md` + `docs/plans/2026-10-19-wave4-payments-tickets-operations.md` (file này — commit ở phiên sau khi đợt 4 xong).
14. ✅ KHÔNG thêm `runWave4()` + `Wave4SeedTest` + `Wave4ModelTest` (quyết định #2, #3).
15. ✅ KHÔNG sửa `bin/migrate.php` + `bin/seed.php` + `seed_runner.php` (runner hiện tại đã an toàn với schema đợt 4).

---

## Danh sách file dự kiến thay đổi sau khi duyệt

| File | Hành động | Lý do |
|---|---|---|
| `database/migrations/2026_10_19_004_payments_tickets_operations.up.sql` | Tạo mới | DDL 9 bảng + 1 FK ngược |
| `database/migrations/2026_10_19_004_payments_tickets_operations.down.sql` | Tạo mới | Drop 9 bảng + 1 FK ngược (thứ tự ngược) |
| `tests/Integration/Database/Wave4Test.php` | Tạo mới | Integration test DDL/FK/UQ/CHECK + FK ngược |
| `tests/Integration/Database/Wave3Test.php` | Sửa tối thiểu (1 method, 1 const) | Đổi `EXPECTED_TOTAL_TABLES=20` thành `>= 20` (điểm E) |
| `docs/plans/2026-10-19-wave4-payments-tickets-operations.md` | KHÔNG commit ở đợt 4 (file này, chờ duyệt) | Plan r2 chờ duyệt |
| `database/seeds/dev/seed_runner.php` | KHÔNG sửa | Quyết định #2 (không seed) |
| `bin/migrate.php`, `bin/seed.php` | KHÔNG sửa | Cơ chế hiện có đã đủ |
| `tests/Integration/Seed/Wave1SeedTest.php`, `Wave2SeedTest.php`, `Wave3SeedTest.php` | KHÔNG sửa | KHÔNG thêm `Wave4SeedTest` (quyết định #2) |
| `app/Models/*.php` | KHÔNG tạo | Quyết định #3 |
| `HANDOFF.md`, `TASKS.md` | KHÔNG sửa ở đợt 4 | Sync docs ở phiên riêng sau commit |
| `scripts/create_phase2.php`, `docs/plans/2026-10-18-wave1-seed.md` | KHÔNG đụng | Lệnh cũ |

**Tổng: 3 file mới + 1 file sửa tối thiểu = 4 file thay đổi (commit đợt 4).**

---

## Mâu thuẫn tài liệu M1–M7 (điểm A — yêu cầu trình bày đầy đủ)

Mỗi mâu thuẫn ghi rõ: (1) hai nội dung đang mâu thuẫn + đường dẫn + mục nguồn; (2) ảnh hưởng cụ thể tới đợt 4; (3) đề xuất xử lý; (4) đã giải quyết bằng quyết định nào (nếu có), vẫn cần duyệt nếu chưa.

### M1: `payment_transactions.encryption_key_id` vs `tickets.qr_key_id` — cùng domain hay tách?

- **Nguồn 1:** `docs/database-design.md` dòng 88 (payment_transactions): `encryption_key_id VARCHAR(64);` — xác minh bằng `grep` dòng 88.
- **Nguồn 2:** `docs/database-design.md` dòng 92 (tickets): `qr_key_id VARCHAR(64);` — xác minh bằng `grep` dòng 92.
- **Mâu thuẫn:** Dictionary không ghi rõ 2 cột này có cùng key store hay tách biệt. Cùng tên gần (`encryption_key_id` vs `qr_key_id`), cùng kiểu `VARCHAR(64)`, cùng mục đích "xoay khóa mã hóa" (`database-design.md` dòng 210 "Secret mã hóa QR/outbox phải được backup/quản lý tách DB để có thể khôi phục, có key_id cho xoay khóa").
- **Ảnh hưởng đợt 4:** Đợt 4 chỉ tạo schema. Không ảnh hưởng trực tiếp. Ảnh hưởng ở giai đoạn service: service mã hóa payment URL (dùng `encryption_key_id`) vs QR token (dùng `qr_key_id`) — cần quyết định 1 key store hay 2.
- **Đề xuất xử lý:** Giữ 2 cột tách biệt ở schema (đề xuất r1 đã đúng). Chốt cùng/tách key store ở giai đoạn service.
- **Trạng thái:** ✅ **ĐÃ GIẢI QUYẾT** bằng quyết định #4 (giữ `qr_token_ciphertext` + `qr_key_id` theo dictionary). Không còn cần chốt ở đợt 4.

### M2: `audit_logs` "append-only" — ở policy hay ở schema (trigger)?

- **Nguồn 1:** `docs/database-design.md` dòng 96 (audit_logs): "Append-only qua app, redaction PII/secret" — ghi rõ "qua app" (qua ứng dụng), không qua trigger.
- **Nguồn 2:** Dictionary không có cột `updated_at` ở `audit_logs` (chỉ `created_at` ở dòng 96). Điều này ngầm định "không update". Tuy nhiên, một số bảng khác (vd. `payment_reviews`) có `resolved_by` cập nhật được — tạo tiền lệ UPDATE trên các bảng nghiệp vụ.
- **Mâu thuẫn:** "Append-only" là policy app hay ràng buộc DB? Dictionary nói "qua app" nhưng không có cơ chế DB enforce (trigger `BEFORE UPDATE` raise error). Nếu service quên policy, có thể UPDATE/DELETE audit_logs.
- **Ảnh hưởng đợt 4:** Schema đợt 4 KHÔNG thêm trigger. Nếu sau này muốn enforce, cần `BEFORE UPDATE` trigger hoặc tách audit_logs sang DB riêng (read-only).
- **Đề xuất xử lý:** Giữ ở policy service (đề xuất r1 đã đúng). Ở giai đoạn service, quy định rõ "audit_logs KHÔNG UPDATE/DELETE trong code PHP". Trigger MySQL bỏ qua (Ponytail: thêm abstraction tùy ý).
- **Trạng thái:** ⚠️ **CÒN CẦN DUYỆT** — quy định policy service ở giai đoạn sau. Đợt 4 KHÔNG cần chốt.

### M3: `tickets` có cần `version BIGINT` như `payment_transactions`/`refunds` không?

- **Nguồn 1:** `docs/database-design.md` dòng 88 (payment_transactions): `version BIGINT` — có.
- **Nguồn 2:** `docs/database-design.md` dòng 91 (refunds): `version BIGINT` — có.
- **Nguồn 3:** `docs/database-design.md` dòng 92 (tickets): KHÔNG có `version` — chỉ có `state VARCHAR(20) issued/checked_in/void` + `issued_at`, `checked_in_at`.
- **Mâu thuẫn:** 2 bảng payment có version; `tickets` không. Không rõ là cố ý (state machine đơn giản, KHÔNG cần optimistic lock) hay thiếu.
- **Ảnh hưởng đợt 4:** Schema giữ dictionary: `tickets` KHÔNG có `version`. Nếu sau này cần optimistic lock, cần ALTER TABLE.
- **Đề xuất xử lý:** Giữ dictionary — `tickets` KHÔNG có `version`. State machine `issued → checked_in` đơn giản, check-in có FK `checked_in_by` + `checked_in_at` đủ truy vết.
- **Trạng thái:** ✅ **ĐÃ GIẢI QUYẾT** (không cần chốt thêm, giữ dictionary).

### M4: `refunds.execution_mode VARCHAR(20)` allowlist `manual` — mở rộng `auto` ở giai đoạn sau?

- **Nguồn:** `docs/database-design.md` dòng 91 (refunds): `execution_mode VARCHAR(20)` (allowlist `manual`). Dictionary không ghi rõ "chỉ manual ở MVP".
- **Mâu thuẫn:** `database-design.md` mục H dòng 180 ghi: "API refund tự động ở giai đoạn sau; MVP tạo/duyệt/ghi nhận việc hoàn qua cổng merchant bằng admin có permission". Nghĩa là MVP `manual`; sau này có thể thêm `auto` (qua API provider).
- **Ảnh hưởng đợt 4:** Schema đợt 4 dùng `VARCHAR(20)` + CHECK `execution_mode = 'manual'`. Nếu sau này cần `auto`, phải ALTER CHECK constraint.
- **Đề xuất xử lý:** Giữ `VARCHAR(20)` + CHECK allowlist `manual` ở MVP. Khi cần `auto`, ALTER CHECK thêm giá trị.
- **Trạng thái:** ✅ **ĐÃ GIẢI QUYẾT** (giữ dictionary, không cần chốt thêm).

### M5: `amount_vnd` cap — có nên có CHECK cứng không?

- **Nguồn:** `docs/database-design.md` dòng 9: "Mức tiền tối đa và giới hạn số lượng phải kiểm trước nhân/cộng; PHP 64-bit và giới hạn nhỏ hơn tràn số".
- **Mâu thuẫn:** Dictionary nói "phải kiểm trước nhân/cộng" — kiểm ở đâu? Service? Hay CHECK? Không có cap số cụ thể.
- **Ảnh hưởng đợt 4:** Schema giữ `BIGINT UNSIGNED` (dictionary); KHÔNG thêm CHECK cap cứng. Service kiểm (giống 8 ghế/hold, 5/10/15 phút — `database-design.md` dòng 9).
- **Đề xuất xử lý:** Ponytail — không thêm ràng buộc tùy ý. Service kiểm cap ở bước 8+.
- **Trạng thái:** ✅ **ĐÃ GIẢI QUYẾT** (giữ dictionary, không cần chốt thêm).

### M6: Refund admin workflow thủ công — schema đủ cột?

- **Nguồn 1:** `docs/database-design.md` dòng 91 (refunds): có `requested_by`, `approved_by`, `executed_by` (3 FK `users`).
- **Nguồn 2:** `docs/database-design.md` mục H dòng 180: "API refund tự động ở giai đoạn sau; MVP tạo/duyệt/ghi nhận việc hoàn qua cổng merchant bằng admin có permission".
- **Mâu thuẫn:** 3 cột actor khác nhau (requested/approved/executed) — workflow admin có 3 bước rõ ràng. Dictionary không nói rõ permission nào map sang action nào (admin? staff?).
- **Ảnh hưởng đợt 4:** Schema đầy đủ theo dictionary. Workflow admin là việc của service (bước 8+ `integration-plan.md`).
- **Đề xuất xử lý:** Giữ schema đầy đủ. Ở giai đoạn service, quy định rõ permission `refunds.approve` (admin) vs `refunds.execute` (admin có execute mode manual) vs `refunds.request` (staff hoặc system). KHÔNG cần chốt ở đợt 4.
- **Trạng thái:** ✅ **ĐÃ GIẢI QUYẾT** (giữ dictionary, không cần chốt thêm ở đợt 4).

### M7: Tổng refund ≤ captured_amount_vnd — ràng buộc nhiều hàng

- **Nguồn 1:** `docs/database-design.md` dòng 91 (refunds): "Số tiền đang cam kết/đã hoàn bị chặn ở tổng cấp transaction, không chỉ CHECK mỗi dòng".
- **Nguồn 2:** `docs/integration-plan.md` mục 4 ca R01–R08 (dòng 122–132) yêu cầu test "Tổng approved/processing/unknown/succeeded không vượt captured_amount_vnd".
- **Mâu thuẫn:** Dictionary nói "không chỉ CHECK mỗi dòng" → KHÔNG thể hiện bằng CHECK (phụ thuộc nhiều hàng cùng transaction). Test case R02 ở integration-plan yêu cầu test tổng.
- **Ảnh hưởng đợt 4:** Schema KHÔNG có CHECK tổng. Test ở service layer (bước 8+). Đợt 4 schema chỉ enforce `amount_vnd > 0` (đúng dictionary).
- **Đề xuất xử lý:** Giữ schema theo dictionary. Ca test R01–R08 ở đợt 4 KHÔNG nằm trong phạm vi (thuộc service).
- **Trạng thái:** ✅ **ĐÃ GIẢI QUYẾT** (giữ dictionary, test ở service sau).

### Tóm tắt trạng thái 7 mâu thuẫn

| Mâu thuẫn | Trạng thái |
|---|---|
| M1 (encryption_key_id vs qr_key_id) | ✅ Đã giải quyết (quyết định #4) |
| M2 (audit_logs append-only) | ⚠️ Còn cần duyệt (giai đoạn service) |
| M3 (tickets version) | ✅ Đã giải quyết (giữ dictionary) |
| M4 (refunds execution_mode) | ✅ Đã giải quyết (giữ dictionary) |
| M5 (amount_vnd cap) | ✅ Đã giải quyết (giữ dictionary) |
| M6 (refund admin workflow) | ✅ Đã giải quyết (giữ dictionary) |
| M7 (tổng refund) | ✅ Đã giải quyết (giữ dictionary, test ở service) |

**Tổng: 6/7 mâu thuẫn đã giải quyết. 1/7 (M2) cần duyệt ở giai đoạn service, KHÔNG cản đợt 4.**

---

## Tiêu chí kiểm thử đã chỉnh (điểm E + số liệu thật)

Sau khi đợt 4 apply, các tiêu chí kiểm thử thay đổi tối thiểu:

| File test | Method | Thay đổi |
|---|---|---|
| `tests/Integration/Database/Wave1Test.php` | `testWave1TablesAreSubsetOfCurrentSchema` | KHÔNG đổi (đã `>= 12` subset). |
| `tests/Integration/Database/Wave2Test.php` | `testWave2TablesAreSubsetOfCurrentSchema` | KHÔNG đổi (đã `>= 3` subset). |
| `tests/Integration/Database/Wave3Test.php` | `testWave3TablesAreSubsetAndTotalIs20` → `testWave3TablesAreSubsetAndTotalIsAtLeast20` | Đổi `assertCount(20)` → `assertGreaterThanOrEqual(20)`. Comment cập nhật. |
| `tests/Integration/Database/Wave3Test.php` | `private const EXPECTED_TOTAL_TABLES = 20;` | Xóa const (không còn dùng) HOẶC đổi tên thành `MIN_EXPECTED_TOTAL_TABLES = 20;` + dùng ở method trên. |
| `tests/Integration/Database/Wave4Test.php` (mới) | `testWave4TablesAreSubsetAndTotalIsAtLeast29` | Mới — assert `>= 29` + `assertContains` 9 bảng đợt 4. |

**Số liệu test thật cuối đợt 4 (dự kiến):**
- Tổng: 145 (cuối đợt 3) + ca test mới (≈ 25–35 ca đề xuất cho `Wave4Test`).
- `Wave4Test` ca test (đề xuất, KHÔNG cố định):
  - 1 `SHOW TABLES >= 29`.
  - 1 `assertContains` 9 bảng đợt 4.
  - 1 `schema_migrations` ghi version + checksum.
  - 1 idempotent re-run.
  - 8–12 FK violation (mỗi FK 1 ca, trong đó có 1 ca FK ngược + 1 ca composite FK `tickets`).
  - 15 UQ violation (1 ca mỗi UQ).
  - 15 CHECK violation (1 ca mỗi CHECK).
  - 1 positive insert cho mỗi bảng (9 ca) + 1 positive FK ngược.
  - 1 down/up cycle (nếu dùng Phương án D đề xuất ở điểm D).
  - Tổng: ≈ 53–60 ca.
- Số liệu chính xác sẽ ghi trong `HANDOFF.md` khi commit.

---

## Quyết định thực sự còn thiếu (sau 8 quyết định chốt)

Sau 8 quyết định chốt từ phản hồi, **KHÔNG còn quyết định nào cần duyệt trước khi triển khai đợt 4.** Các điểm sau đã được ghi nhận nhưng KHÔNG chặn đợt 4:

1. **M2 (audit_logs append-only policy)** — chốt ở giai đoạn service. Đợt 4 KHÔNG cần.
2. **Phương án D cho down/up cycle test** — đề xuất đã có ở điểm D. Nếu người dùng muốn Phương án A (DB mới) thì cần duyệt trước khi tạo `cinema_booking_w4test`. Mặc định: Phương án D (không cần DB mới).
3. **Đặt tên FK constraint** (`fk_bookings_confirmed_payment`) — đề xuất ở mục "FK ngược". Có thể đổi nếu người dùng muốn.

Nếu người dùng duyệt plan này, đợt 4 có thể bắt đầu triển khai. Nếu KHÔNG duyệt, cần nêu rõ điểm cần chỉnh.

---

## Đề xuất ngoài phạm vi (ghi nhận, CHƯA được duyệt)

Các việc thuộc `integration-plan.md` bước 6+ — KHÔNG triển khai ở đợt 4:

- **Bước 6:** `HoldService` — **còn chờ `active_session_id`** (quyết định #1, migration bổ sung riêng trước khi `HoldService` dùng).
- **Bước 7:** `BookingService`, snapshots, booking access policy.
- **Bước 8:** `PaymentService`, IPN handler, query worker, review/refund ledger, transaction ngắn, fake gateway test (CHỈ test/dev). Tại đây test ca R01–R08 (tổng refund) + P01–P21 (payment) + E01–E04 (email).
- **Bước 9:** VNPay adapter.
- **Bước 10:** MoMo adapter.
- **Bước 11:** ticket QR, staff check-in, outbox worker, Mailpit/SMTP. Tại đây test E01–E04.
- **Bước 12:** TMDB importer.
- **Bước 13:** admin hoàn chỉnh, refund UI, audit dashboard, backup/restore.
- **Bước 14+:** Model PHP tương ứng 9 bảng đợt 4 (quyết định #3); `runWave4()` + seed (quyết định #2); active_session_id migration (quyết định #1).

Mỗi đề xuất trên sẽ có plan riêng (r2+) khi người dùng chốt.

---

## Lịch sử plan

- **r1 (bản cũ, 13:45, 19/10/2026):** 283 dòng, 8 điểm cần chốt, 7 mâu thuẫn M1–M7 (mô tả sơ lược). Chờ duyệt.
- **r2 (file này, 13:55, 19/10/2026):** áp dụng 8 quyết định chốt từ phản hồi người dùng. Điểm chính:
  - 6 quyết định chốt cũ bị bỏ (#1, #4, #5, #6, #7, #8); 2 quyết định mới (#2, #3) thay thế.
  - Làm rõ M1–M7 (điểm A): trình bày đầy đủ 2 nguồn + ảnh hưởng + đề xuất + trạng thái.
  - Làm rõ seed (điểm B): KHÔNG `runWave4` + KHÔNG `Wave4SeedTest`; phân biệt idempotent runner vs `idempotency_keys`.
  - Làm rõ FK ngược (điểm C): composite FK `(confirmed_payment_id, id) → payment_transactions(id, booking_id)` (cột nguồn thứ 2 là `id`, đúng theo dictionary dòng 66; bản r2 trước viết sai thành `showtime_id`, đã sửa) + test ngăn booking tham chiếu payment của booking khác.
  - Làm rõ tiêu chí migration (điểm D): idempotent ở level metadata; DDL lỗi giữa chừng theo cơ chế hiện có; môi trường cô lập đề xuất Phương án D.
  - Làm rõ tương thích test đợt trước (điểm E): chỉ chỉnh `Wave3Test::EXPECTED_TOTAL_TABLES = 20` thành `>= 20` (1 file, 1 method, 1 const).
  - Bỏ `outbox_messages.attempts` cap (quyết định #6, không có nguồn yêu cầu).
  - Bỏ `audit_logs.created_at` clock skew CHECK (quyết định #7, không có nguồn yêu cầu).
  - **Chưa commit**, chờ người dùng duyệt.
