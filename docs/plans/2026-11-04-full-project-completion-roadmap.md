# Hoàn thành TOÀN BỘ dự án cinema_booking — Roadmap Implementation Plan

> **Cho agent thực thi:** đây là plan cấp dự án, **không** phải plan code. Trước khi code một batch, viết plan chi tiết riêng bằng skill `writing-plans` (khuôn `docs/plans/2026-11-04-room-seat-map.md`) cho đúng batch đó, dựa trên milestone tương ứng ở đây. **Phương thức thực thi đã chốt: Native** — Claude Code viết toàn bộ batch trong phiên, Codex review read-only từng batch, người dùng commit, rồi mới sang batch sau (`AGENTS.md` 6.2). Không dùng subagent mới cho từng task. Docker/DB/PHPUnit/Git cần người dùng duyệt **trong lượt hiện tại**; quy ước manifest ở mục 5.
>
> **Trạng thái tài liệu:** r2 sau Codex review CHANGES_REQUIRED (04/11/2026). Q1–Q6, Q8–Q13, Q16 đã duyệt; Q7, Q14, Q15 duyệt có điều kiện — điều kiện đã ghi vào nội dung các dòng tương ứng. Chưa bắt đầu M0; chờ Codex review delta.

**Goal:** Đưa `cinema_booking` từ trạng thái hiện tại (catalog + admin phim/phòng/suất + giữ ghế) tới sản phẩm hoàn chỉnh theo `docs/integration-plan.md` r2 bước 0–13: đặt vé, thanh toán VNPay + MoMo sandbox + payOS (`requirements.md` Q17, Q18), vé/QR/check-in, email qua outbox, TMDB importer, hoàn tiền bù trừ/đối soát/audit, UI khách/admin/staff đầy đủ, hardening, test, README và demo đồ án.

**Architecture:** Giữ modular monolith PHP MVC thuần hiện có (`app/Controllers` → `app/Services` sở hữu transaction → `app/Models` PDO), MySQL 8.4 là nguồn sự thật duy nhất; thứ tự khóa `showtimes → seat_holds → bookings → payment_transactions → showtime_seats (seat_id ASC)`; mọi tích hợp ngoài (payment, mail, TMDB) đi qua interface trong `app/Contracts/` với adapter riêng và fake chỉ cho test/dev; tác vụ nền là PHP CLI dùng chung image `app`.

**Tech Stack:** PHP 8.4.13 + Apache 2.4 mod_php, MySQL 8.4.11 InnoDB, Composer 2.8.12, PHPUnit 10.5 (verify stack `compose.verify.yaml`, DB `cinema_booking_test`), Bootstrap 5.3.3 CDN + vanilla JS/jQuery, jsdom harness trên host, Docker Compose.

**Spec:** `docs/integration-plan.md` r2 (nguồn chính: mục 2 bước 0–13, mục 4 ca test); `docs/architecture.md` (mục 3–5, 7, 9 D1–D4); `docs/database-design.md` r2 (dictionary + mục 6 A–I); `docs/feature-mapping.md` (nguồn tham khảo/license); `docs/requirements.md` (quyết định đã duyệt mục 4.2–4.4). Hai plan `2026-11-04-mvp-completion-roadmap.md` và `2026-11-04-m1-booking-pending-payment.md` chỉ là tham khảo — roadmap này **thay thế** phạm vi "MVP nhỏ" của chúng.

**Mốc kiểm kê:** `main` = `feature/admin-rooms` = `d7f689fd7b0a3cd2ed23d170292ca1869a967676` (đã kiểm `git rev-parse` trong lượt này). Lượt này chỉ đọc source/tài liệu; **không chạy test** — mọi trạng thái "verified" dưới đây dựa trên bằng chứng đã ghi trong `TASKS.md`/`HANDOFF.md` cộng sự tồn tại của file test, không phải kết quả chạy mới.

## Global Constraints

- PHP 8.4, MySQL 8.4 InnoDB `utf8mb4_unicode_ci`, không framework PHP, không Redis/Node runtime/Java/.NET trong sản phẩm (`architecture.md` mục 3).
- `docs/database-design.md` là nguồn sự thật schema: sửa tài liệu **trước**, rồi mới viết migration `{up,down}.sql` có version; down viết tay, kiểm trên `cinema_booking_test`; không seed trong migration.
- Tiền là số nguyên VND; VNPay nhân 100 **chỉ trong adapter**. Không nhận giá/tổng/số vé/owner/provider từ request (B02, P09).
- D2 (đã chốt 03/11/2026): hold 5 phút, thanh toán tối đa 10 phút, trần 15 phút, tối đa 8 ghế, đổi tập không gia hạn, còn ≥ 120 giây mới mở cổng.
- `bookings.expires_at = min(DB now + 600 s, hold.hard_expires_at, showtimes.sales_close_at)`; thời điểm quyết định = `UTC_TIMESTAMP(6)` đọc **sau** khi khóa; bằng hạn = hết hạn.
- Không gọi HTTP provider/mail/TMDB trong transaction đang giữ khóa ghế; ghi attempt/outbox trước, gọi ngoài sau (invariant 7).
- Booking chỉ `pending_payment/confirmed/expired/cancelled`; `confirmed` ⇔ `confirmed_payment_id` khác NULL; ghế `sold`, vé, outbox cùng commit với `confirmed`.
- Sai chữ ký không làm đổi trạng thái attempt (P04). Return URL của browser không bao giờ xác nhận thanh toán (P08).
- Khi `CINEMA_APP_ENV=production`, `FakeGateway`, route fake và provider `fake` **không được đăng ký, chọn hoặc gọi** — chặn ở ba lớp: factory/registry adapter, đăng ký route, allowlist provider của `PaymentService` (V-S1, P09).
- Token/chữ ký không bao giờ nằm trong URL query mà server log: access log Apache không ghi query string/Referer; link guest dùng fragment `#token=`; `Referrer-Policy: no-referrer`.
- Idempotency completion commit **cùng** business transaction của resource; không có hai commit tách rời.
- Đơn/hold/vé của người khác ⇒ 404 như không tồn tại (A04). Commit không xác nhận ⇒ 503 `commit_outcome_unknown`, không retry (pattern hiện có).
- Không DELETE booking/ghế/payment/refund/ticket; chuyển trạng thái bằng UPDATE có điều kiện trạng thái cũ.
- Token (QR, view link, outbox payload) ≥ 128 bit entropy (đề xuất 256), chỉ lưu hash + ciphertext có `key_id`; không log token/chữ ký/payment URL/PII nguyên vẹn.
- Comment tiếng Việt, tên tiếng Anh, PSR-12; dependency mới chỉ theo quyết định Q8.
- Lệnh PHP/Composer/test chạy trong Docker verify stack; không `docker compose down -v`; không chạm DB dev khi test.

---

## 0. Quyết định cần người dùng duyệt MỘT LẦN (trước milestone M0)

Kết quả duyệt (04/11/2026): **đã duyệt** Q1–Q6, Q8–Q13, Q16; **duyệt có điều kiện** Q7, Q14, Q15 (cột "Đề xuất" của ba dòng này đã được sửa theo điều kiện). Batch M0 ghi bảng này vào `docs/requirements.md` mục mới "7. Phạm vi hoàn thành toàn dự án".

| # | Quyết định | Đề xuất (đã duyệt) | Nếu đổi |
|---|---|---|---|
| Q1 | Định nghĩa "hoàn thành toàn bộ" | = `integration-plan.md` r2 bước 0–13 + mục 4 (ca A/D/U/H/B/P/R/E/T/O) + milestone nghiệm thu M9. Bước 14 (coupon, SSE, OAuth, sweet box, auto scheduling, refund API tự động, hủy vé paid) **ngoài phạm vi**. Danh sách "ngoài MVP" của `requirements.md` mục 1 (thanh toán thật, VIP giá, combo, email) bị **thay thế**. | Giữ MVP nhỏ ⇒ dùng lại roadmap cũ, bỏ M3–M7 |
| Q2 | D1 — mục tiêu nghiệm thu | Chỉ sandbox VNPay/MoMo; không nhận tiền thật; production chỉ là hướng dẫn tài liệu | Tiền thật cần merchant contract, quy trình đối soát có người phụ trách |
| Q3 | D3 — tiền muộn/hoàn tiền/hủy vé | Strict deadline; tiền sau hạn ⇒ `late_capture` review + refund bù trừ thủ công có admin duyệt; không hủy vé paid, không hủy suất có vé paid | Grace period/refund API tự động = thiết kế + test mới |
| Q4 | D4 — guest checkout | **Cho guest đặt vé** bằng session + họ tên/email/điện thoại; sau thanh toán gửi link xem đơn có hạn (`booking_access_tokens`, purpose `view_booking`). User đăng nhập thấy đơn trong "Vé của tôi". (Khác plan M1 nháp: bắt buộc login.) | Bắt buộc login ⇒ bỏ token view, M1/M5 nhỏ hơn |
| Q5 | Giao diện | Giữ Bootstrap 5 + CSS riêng hiện có, **không** sao chép Lumière (không phát sinh notice). Lumière chỉ để học bố cục | Thích nghi Lumière ⇒ thêm notice MIT vào `THIRD-PARTY-NOTICES.md` từng file |
| Q6 | Voucher/khuyến mãi | **Ngoài phạm vi** (r2 bước 14; `discount_vnd = 0` theo `database-design.md` mục 4). Có M10 tùy chọn nếu đề cương đồ án bắt buộc | Bắt buộc ⇒ duyệt M10 (schema mới `vouchers`, phân bổ discount) trước M9 |
| Q7 | Fake gateway cho dev/test/demo (**có điều kiện**) | Migration `2026_11_xx_009_payment_provider_fake` (008 dành cho idempotency lease ở F1a): (1) DROP + ADD `ck_payment_transactions_provider` thành `provider IN ('momo','vnpay','fake')`; (2) **thêm mới** `ck_refunds_provider CHECK (provider IN ('momo','vnpay','fake'))` — hiện `refunds.provider` chưa có CHECK — để late-capture/refund của fake nhất quán. Down: từ chối (SIGNAL) nếu `payment_transactions` **hoặc** `refunds` còn `provider='fake'`, rồi khôi phục CHECK cũ `('momo','vnpay')` và DROP `ck_refunds_provider`. Production: không đăng ký/chọn/gọi fake ở registry, route và allowlist `PaymentService` | Không có fake ⇒ demo phụ thuộc sandbox ngoài; test P-series chỉ chạy bằng golden vector |
| Q8 | Dependency Composer mới | `symfony/mailer` (SMTP, MIT) và `chillerlan/php-qrcode` (MIT) — kiểm license/version tại batch dùng, ghi `THIRD-PARTY-NOTICES.md`. HTTP ra ngoài dùng `ext-curl` (không Guzzle). Mã hóa token dùng `ext-sodium` sẵn trong PHP 8.4 | Tự viết SMTP/QR bị `architecture.md` cấm ("không tự viết mật mã/mailer") |
| Q9 | Nhận IPN sandbox | Dev dùng tunnel HTTPS do người dùng tự dựng (cloudflared/ngrok) trỏ `127.0.0.1:8080`; credential sandbox qua `.env`, không gửi qua chat. Thiếu tunnel ⇒ nghiệm thu bằng query reconciliation + IPN fixture có chữ ký | Không có credential sandbox ⇒ M3/M4 dừng ở golden vector, ghi rõ "chưa RUN sandbox" |
| Q10 | Tiến trình nền | Cùng image `app`, chạy `bin/*.php`. **F1d** chỉ thêm `scheduler` (vòng 30 s; job đầu tiên `expire-holds`; M1/M2d đăng ký thêm `expire-bookings`, `reconcile-payments`). **M5a** mới thêm `worker` (outbox) và `mailpit` (profile `dev`) khi có consumer thật — không tạo service rỗng trước | Cron thủ công ⇒ demo phải chạy tay `bin/*` |
| Q11 | Thứ tự milestone | Làm Fulfillment (vé/QR/email/check-in, M5) **ngay sau** payment core với fake (M2), **trước** VNPay/MoMo — demo end-to-end không chờ credential. Lệch nhẹ khỏi integration-plan (11 sau 9–10) nhưng đúng phụ thuộc "11 ← 8" | Theo đúng 9 → 10 → 11 |
| Q12 | Check-in staff | Ô nhập/dán mã QR (máy quét USB đóng vai bàn phím); **không** thêm thư viện camera | Camera ⇒ thêm JS lib, cần HTTPS + quyền camera |
| Q13 | Quản trị giá & đồ ăn | Admin tối thiểu: price rules (list/tạo/ngừng) và concessions (list/tạo/sửa giá/ngừng bán). Không quản lý kho | Chỉ seed ⇒ demo VIP/combo cố định |
| Q14 | Dọn task tồn đọng (**có điều kiện**) | 2.2 ❌ (không cần base Controller); **3.4.4 và 3.4.5 ❌ "bị thay thế"** — giữ nguyên nội dung cũ, không đổi chữ rồi đánh ✅; thay bằng task Model + integration test theo consumer trong từng milestone (mapping ở mục 6, dòng "Models/test theo consumer" của M1, M2, M5, M7); 3.4.2 ❌ "bị thay thế" bởi M9a seed + `bin/demo-scenarios.php`; 3.1.5 → quyết định ở M8 (đề xuất: chấp nhận giới hạn + runbook, không code); Giai đoạn 6 "payments (mock)" ❌ thay bằng giai đoạn mới 8–13 | — |
| Q15 | TMDB (**có điều kiện**) | Phi thương mại. API read token từ env `CINEMA_TMDB_READ_TOKEN`, không ghi secret. URL ảnh dựng từ `GET /configuration` (`images.secure_base_url` + size có trong `poster_sizes`/`backdrop_sizes`), cache cấu hình 24 h — **không hardcode** host/size; hotlink, không tải ảnh về. Attribution đúng nguyên văn: **"This product uses the TMDB API but is not endorsed or certified by TMDB."** kèm **logo TMDB đã được phê duyệt** (lấy từ trang logo/attribution chính thức của TMDB, ghi nguồn trong `THIRD-PARTY-NOTICES.md`) trên trang `/about` (Credits), có link từ footer và từ màn import admin; không chỉ ghi chữ "TMDB" chung chung | Tải ảnh về ⇒ cần upload policy + storage |
| Q16 | "Deployment" trong đồ án | Bản demo chạy local Docker (+ tunnel cho IPN). README có mục "Triển khai production (chưa kiểm)" chỉ là checklist | Triển khai VPS ⇒ milestone riêng (TLS, backup off-site) |

---

## 1. Định nghĩa "hoàn thành toàn bộ project"

Project hoàn thành khi **tất cả** điều sau đúng, có bằng chứng chạy thật ghi trong `HANDOFF.md`:

1. **Khách (guest hoặc user):** xem phim/suất → chọn ghế (keyboard + mobile) → giữ ghế → nhập thông tin + chọn combo bắp nước → đơn chờ thanh toán có đếm ngược → thanh toán VNPay sandbox, MoMo sandbox (và fake ở dev) → trang kết quả đọc từ DB → nhận email (Mailpit) có link/QR → xem vé trong "Vé của tôi" hoặc link guest.
2. **Staff:** đăng nhập, nhập mã QR, check-in đúng một lần (E03), không có quyền admin/refund (R06).
3. **Admin:** phim (tay + import TMDB preview), phòng/sơ đồ ghế, suất, giá theo loại ghế (VIP), combo, danh sách/chi tiết đơn, payment reviews, refund bù trừ (request → approve → processing → succeeded/unknown/failed có chứng từ), dashboard doanh thu trừ refund đã hoàn, audit log, hàng đợi mail chết + resend.
4. **Đúng đắn:** mọi ca bắt buộc `integration-plan.md` mục 4 có test tự động (hoặc checklist thủ công có ghi kết quả với ca thuần UI/vận hành), chạy trên MySQL thật; full suite PHPUnit + jsdom pass.
5. **Vận hành:** worker/scheduler chạy trong compose, restart không mất việc (H07, E01, E02), backup → restore chạy được (O01), O02/O03 đạt, O04 có số đo.
6. **Tài liệu & demo:** README setup từ máy trắng, tài khoản demo đọc từ env, seed demo, kịch bản demo E2E, `THIRD-PARTY-NOTICES.md` đủ, `TASKS.md` không còn ⬜/🟡 không lý do.

Ngoài phạm vi (Q1/Q6): bước 14 r2, voucher (trừ khi duyệt M10), tiền thật.

---

## 2. Kiểm kê trạng thái thật (đọc source/test tại `d7f689f`)

Ký hiệu: **V** = đã hoàn thành và verified (có test chạy ghi trong HANDOFF + người dùng nghiệm thu); **C** = có code, thiếu verification (browser/full suite/race); **S** = mới có schema/foundation; **N** = chưa triển khai; **D** = tài liệu mâu thuẫn/cần quyết định.

### 2.1. Đã có trong source

- **Hạ tầng:** `compose.yaml` (chỉ `app` + `db`; **không** worker/scheduler/mailpit), `compose.verify.yaml`, `docker/php/Dockerfile` (PHP 8.4.13, Composer 2.8.12 pin sha), Apache DocumentRoot `public/`.
- **Core:** `app/Core/{Router,Request,Response,View,Database,Model,SessionManager,AppContext}.php`; Router exact-match (không path param, không `patch()`).
- **Migrations:** 001–007 (28 bảng nghiệp vụ + `schema_migrations` + `auth_rate_limits` + `row_index_snapshot` + `active_session_id` cho hold). `ck_payment_transactions_provider` chỉ cho `('momo','vnpay')`.
- **Seed:** `database/seeds/dev/seed_runner.php` wave 1–3 (roles admin/staff/customer, 1 rạp, 2 phòng có VIP + blocked, 3 phim, price rules standard/vip = 120000, suất fixture, 2 concessions, hold/booking mẫu). Không có wave 4.
- **Models (13):** `AuthRateLimit, HealthModel, Movie, PriceRule, Role, Room, Seat, SeatHold, Showtime, ShowtimeSeat, User, UserSession`. **Không có** Booking, BookingItem, Concession, Payment*, Refund, Ticket, Outbox, Idempotency, AuditLog.
- **Services:** Auth/Csrf/RateLimit, AdminMovie/AdminRoom, ShowtimeCreator/Updater/Publisher/Canceller, PriceRuleService (`resolveForSeatTypes`), HoldService + HoldExpiry.
- **Routes:** public `/`, `/movies?slug=`, `/showtimes/seats`, `/api/showtime-seats`, `/api/holds{,/current,/replace,/release}`; auth `/login`, `/register`, `/logout`; admin `/admin/{movies,rooms,showtimes}` + `/api/admin/{movies,rooms,showtimes}/*`. **Không có** route booking/payment/ticket/staff/account.
- **CLI:** `bin/migrate.php`, `bin/seed.php`, `bin/expire-holds.php` (chưa gắn lịch).
- **Tests:** 68 class `*Test.php` PHPUnit (Unit 19; Integration 49: Admin 21, Auth 6, Database 5, Hold 4, Showtime 6, Seed 4, Home/Models/Pricing 3) + fixture trait/worker hỗ trợ + 3 jsdom. Lần full suite có kết quả cuối được ghi: Phiên 34 `836 tests, 4296 assertions, 2 skipped`; sau đó HANDOFF ghi full suite `BLOCKED — SUITE SAFETY` và assertion count không tất định (`Wave1Test::testDownAndUpCycleRequiresEmptyDatabase`, `SeedCliGuardTest::testRefusesWhenSchemaNotMigratedYet` cần DB rỗng).

### 2.2. Phân loại

| Nhóm | Hạng mục |
|---|---|
| **V — hoàn thành, verified** | Docker dev stack; MVC core; migrator + guard + 7 migration; seed wave 1–3; identity (register/login/logout, session rotate A01, CSRF A03, rate limit); guard admin (A02 phần admin); trang chủ/chi tiết phim (4.1/4.2, integration); giữ ghế 4.3 (H01/H02/H08/H10, browser do người dùng kiểm Phiên 46) |
| **C — có code, thiếu verification** | Admin phim 5.2 (chưa browser thật); admin phòng + sơ đồ ghế 5.3 (chưa browser, chưa full suite, thiếu test `seat_type_unavailable`); admin suất 5.4 (6 giới hạn, chưa race Update–Publish/Cancel); giá VIP lúc publish (engine + seed, chưa có admin); hold H04 (idempotency header chưa có), H05/H06/H07 (inline expiry có, cron chưa gắn, chưa test restart); full suite toàn repo |
| **S — chỉ schema/foundation** | bookings, booking_items, concessions, booking_concessions, payment_transactions/notifications/reviews, refunds, tickets, booking_access_tokens, outbox_messages, idempotency_keys, audit_logs; role `staff` (seed, chưa có route/guard) |
| **N — chưa triển khai** | booking 4.4, thanh toán (fake/VNPay/MoMo), reconcile, vé/QR, email/outbox worker, "Vé của tôi" 4.5, guest view link, staff check-in, TMDB importer, admin bookings 5.5, dashboard 5.1, payment reviews/refund UI, audit viewer, price rule/concession admin, worker/scheduler compose, backup/restore, scan O03, load O04, README đầy đủ, seed/kịch bản demo |
| **D — mâu thuẫn/cần quyết định** | Xem 2.3 |

### 2.3. Mâu thuẫn tài liệu

1. **Phạm vi:** `requirements.md` mục 1 (mock payment; VIP giá, combo, email, thanh toán thật "ngoài MVP"; vai trò chỉ User+Admin) ↔ `integration-plan.md` r2 + `architecture.md` mục 8 (VNPay+MoMo sandbox, email, staff check-in, refund, concessions) ↔ `HANDOFF.md` Phiên 52 ("đích cuối là project đầy đủ theo r2"). `TASKS.md` 0.2 và Giai đoạn 6 vẫn ghi "mock payment". → Q1.
2. **Mô hình dữ liệu trong requirements:** mục 3 "phân biệt bằng cột `role` trong `users`" và mục 5 (`booking_seats`, `payments`) ↔ schema thật `roles`/`user_roles`, `booking_items`, `payment_transactions`. → sửa ở M0.
3. **VIP:** `requirements.md` 4.4 batch 2 "giá/bán vé VIP ngoài MVP" ↔ code: `ShowtimePublisher` đã chốt giá VIP qua `price_rules` (seed vip 120000) nên ghế VIP đã có giá riêng khi publish. → chỉ thiếu admin quản lý giá (Q13).
4. **Mock payment ↔ schema:** TASKS 6.1 "tạo bảng `payments` (mock)" ↔ `ck_payment_transactions_provider IN ('momo','vnpay')`; booking `confirmed` bắt buộc `confirmed_payment_id`. → Q7.
5. **Trạng thái Git trong tài liệu cũ:** `HANDOFF.md`/`TASKS.md` 5.3 + ghi chú Phiên 52 nói "`main` vẫn ở `db01b10`, chưa merge"; thực tế `main` = `d7f689f` (đã fast-forward). → sửa ở M0.
6. **Đánh số bước trong `integration-plan.md`:** đoạn sau bảng mục 2 ghi "Refund ledger … phải có ở bước 7", "UI admin hoàn tiền ở bước 12", "TMDB chỉ phụ thuộc bước 3", "provider mail thật chỉ nối bước 10" — lệch với bảng (refund UI = 13, TMDB = 12 phụ thuộc 4, email = 11). Roadmap theo **bảng**.
7. **D1, D3, D4** trong `architecture.md` mục 9 vẫn là "đề xuất", chỉ D2 đã chốt; plan M1 nháp chọn "bắt buộc login" trái D4. → Q2–Q4.
8. **Hợp đồng API:** `architecture.md` mục 4 dùng REST có path param (`PUT /api/holds/{code}`, `POST /api/bookings/{code}/payments`); code dùng exact-match + query/body (`POST /api/holds/replace`). Roadmap giữ quy ước **code hiện có** (exact-match, mã trong body/query); không đổi Router.
9. **Hạ tầng nền:** integration-plan bước 1 và `architecture.md` mục 3 có worker/scheduler/Mailpit; `compose.yaml` chưa có; `bin/expire-holds.php` "chưa gắn cron". → Q10.
10. **UI Lumière:** integration-plan bước 5 "ADAPT có chọn lọc L"; thực tế UI tự viết Bootstrap, không có notice Lumière. → Q5.
11. **`AGENTS.md`:** mục 2 ghi `docker-compose.yml`, mục 8 dẫn "mục 6.7/6.3/6.8/6.6" không tồn tại (chỉ có 6.1, 6.2). Không chặn; ghi nhận để người dùng tự sửa (AGENTS.md đang dirty, không thuộc phạm vi roadmap).
12. **Full suite:** `requirements.md` 4.3 "chưa chạy lại từ Phiên 39"; HANDOFF ghi lần đạt cuối Phiên 34 và sau đó BLOCKED. → F1d làm full suite chạy được lặp lại.

---

## 3. Ma trận requirement → trạng thái → bằng chứng → phần thiếu → milestone

| # | Requirement (nguồn) | TT | Bằng chứng | Phần thiếu | MS |
|---|---|---|---|---|---|
| R1 | Docker app+db, chỉ `public/` lộ ra (bước 1, O02) | V | `compose.yaml`, `docker/apache/000-default.conf`; TASKS 1.6–1.9, smoke Phiên 5 | scheduler; worker/mailpit | F1d, M5a |
| R2 | Migrator + test DB guard (bước 2) | V | `bin/migrate.php`, `tests/Unit/Bin/MigrateGuardTest.php`, `tests/Integration/Database/Wave{1..4}Test.php` | 3.1.5 partial DDL | M8 (Q14) |
| R3 | 28 bảng + FK/UQ/CHECK (bước 2) | V | migrations 001–007, Wave4Test | 008 idempotency lease token; 009 provider fake + `ck_refunds_provider` | F1a, M2a |
| R4 | Identity, CSRF, rate limit, session rotate (bước 3, A01, A03) | V | `AuthService`, `SessionManager`, `tests/Integration/Auth/*` | — | — |
| R5 | RBAC admin/staff (A02) | C | `RoleMiddleware`, `AdminRouteGuardTest` (admin) | guard + permission `staff`, `refunds.*` | F1b |
| R6 | Catalog public (bước 4–5) | V/C | `HomeController`, `HomeControllerIntegrationTest` | browser responsive toàn trang | M9 |
| R7 | Admin phim CRUD (bước 4) | C | `AdminMovieService`, 7 test Admin/Movie*, jsdom 160/160 | browser thật | M9 |
| R8 | Phòng/sơ đồ ghế (bước 4, D03) | C | `AdminRoomService`, 6 test AdminRoom* (310 tests, Phiên 52) | browser; test `seat_type_unavailable` | M9 |
| R9 | Lịch chiếu, overlap, publish inventory (bước 4, D01–D04) | C | Showtime{Creator,Publisher,Updater,Canceller}Test, AdminShowtime*Test | race Update–Publish/Cancel; D04 với TMDB | M6, M8 |
| R10 | Giá theo loại ghế, VIP (bước 4, P-giá) | C | `PriceRuleService`, `tests/{Unit,Integration}/…PriceRuleServiceTest.php`, seed vip | admin price rules | M7 |
| R11 | Sơ đồ ghế keyboard/mobile, lỗi AJAX (bước 5, U01, U02) | C | `seat-map.js`, người dùng kiểm Phiên 46 | test U02 tự động; browser checklist cuối | M9 |
| R12 | Hold atomic + expiry (bước 6, H01–H10) | C | `HoldService`, `HoldServiceRaceTest`, `HoldApiTest`, `ExpireHoldsCliTest` | H04 idempotency key; H05/H06 với booking; H07 restart; scheduler | F1a, F1d, M1, M8 |
| R13 | Booking từ hold, snapshot, cancel pending (bước 7, B01–B04, A04) | S | schema `bookings`, `booking_items` | toàn bộ service/API/UI | M1 |
| R14 | Combo bắp nước trong booking (bước 7) | S | schema `concessions`, `booking_concessions`, seed 2 item | chọn combo, định giá, snapshot | M1 |
| R15 | Guest checkout + link xem đơn (D4, E04, A04) | S | `bookings.session_id`, `booking_access_tokens` | owner policy (M1); phát token trong confirm tx (M2b); trang fragment + POST đọc (M5b) | M1, M2b, M5b |
| R16 | PaymentService + attempt + dedupe + review (bước 8, P01–P21) | S | migration 004 | toàn bộ | M2 |
| R17 | Fake gateway chỉ dev/test (bước 8, P09) | N/D | `ck_payment_transactions_provider IN ('momo','vnpay')`; `refunds.provider` không CHECK | migration 009 + adapter + guard 3 lớp | M2a (Q7) |
| R18 | VNPay sandbox (bước 9, P06) | N | — | adapter create/IPN/return/querydr | M3 |
| R19 | MoMo sandbox (bước 10, P06) | N | — | adapter create/IPN/query | M4c–M4d (Q18) |
| R20 | Reconciliation query worker (P02, P03, P15, P20) | S | cột `next_reconcile_at`, `reconcile_locked_*` | worker + lease | M2, M3, M4 |
| R21 | Vé + QR nội bộ (bước 11, E03) | S | schema `tickets` | issue trong confirm tx; render QR | M2, M5 |
| R22 | Email qua outbox + Mailpit (bước 11, E01, E02) | S | schema `outbox_messages` | enqueue, worker lease/fencing, mailer | M2, M5 |
| R23 | "Vé của tôi" / lịch sử (4.5, bước 11) | N | — | trang list/detail | M5 |
| R24 | Staff check-in (bước 11, E03, E04) | N | role `staff` seed | API + UI | M5 |
| R25 | TMDB importer preview (bước 12, T01, T02, A05, D04) | N | `movies.tmdb_id` UQ | client, preview, import | M6 |
| R26 | Admin đơn đặt vé (5.5, bước 13) | N | — | list/detail | M7 |
| R27 | Dashboard admin (5.1) | C | chỉ guard (Phiên 34) | doanh thu trừ refund, số vé | M7 |
| R28 | Payment review + refund bù trừ (bước 13, R01–R08) | S | schema `payment_reviews`, `refunds` | service + UI + quyền | M2, M7 |
| R29 | Audit append-only (bước 13) | S | schema `audit_logs` | AuditLogger + viewer | F1b, M7d |
| R30 | Idempotency HTTP nguyên tử (H04, booking/payment create) | S | schema `idempotency_keys` (có `lease_until`, **không** có cột fencing token) | migration 008 + claim/complete trong business tx | F1a |
| R31 | Mail dead queue + resend | N | — | admin view/resend | M7 |
| R32 | Quản trị concessions | N | — | admin CRUD tối thiểu | M7 (Q13) |
| R33 | Security headers, log redaction, rate limit IPN/booking | C | rate limit login/hold có | CSP/headers, IPN limit | M8 |
| R34 | Backup/restore (O01) | N | — | script + kiểm restore | M8 |
| R35 | Secret/dependency/image scan (O03) | N | — | `composer audit` + scan | M8 |
| R36 | Load đo p95 (O04) | N | — | script đo | M8 |
| R37 | Full suite tất định | C/D | Phiên 34 836 tests; sau đó BLOCKED | suite safety | F1d, M9 |
| R38 | README/setup/deploy | C | README mục giai đoạn 1–2 | toàn bộ hướng dẫn | M9 |
| R39 | Seed + kịch bản demo E2E | N | — | seed catalog/tài khoản + `bin/demo-scenarios.php` qua domain services | M9a |
| R40 | License/attribution (TMDB, deps) | C | `THIRD-PARTY-NOTICES.md` chỉ có skills | deps Q8, TMDB | M5, M6, M9 |
| R41 | Voucher/khuyến mãi | D | r2 bước 14 defer | chỉ khi Q6 đổi | M10 |
| R42 | Không lộ token/chữ ký trong log (`architecture.md` mục 7 baseline, E02) | N | `docker/apache/000-default.conf:26` `CustomLog … combined` ghi cả query string + Referer | LogFormat không query/Referer; test sentinel trên access/app log; mở rộng mỗi batch có token/chữ ký mới | F1c, M2b, M3a, M4a, M5b |

---

## 4. Critical path

```
M0 Quyết định + đồng bộ docs
 └─> F1 Nền tảng dùng chung: F1a idempotency → F1b RBAC staff + audit → F1c TokenVault + log hygiene → F1d scheduler + suite safety
      └─> M1 Booking + combo + guest owner ─> M2 Payment core + fake + vé/outbox trong tx
                                                └─> M5 Fulfillment (email worker, QR, Vé của tôi, check-in)   ← Mốc demo 2
                                                     └─> M3 VNPay sandbox ─> M4 payOS (M4a–b) + MoMo sandbox (M4c–d)
                                                                              └─> M7 Admin vận hành + refund UI
                                                                                   └─> M8 Hardening ─> M9 Nghiệm thu
      └─> M6 TMDB importer (ngoài critical path; chèn vào khoảng trống chờ review/credential, sau F1)
M10 Voucher (chỉ khi Q6 đổi; sau M7, trước M8)
```

Critical path: **M0 → F1 → M1 → M2 → M5 → M3 → M4 → M7 → M8 → M9**. Một writer tại một thời điểm (`AGENTS.md` 6.2.5) nên "song song" chỉ có nghĩa thứ tự linh hoạt: M6 có thể làm khi M3/M4 chờ credential/tunnel.

Mốc demo: sau M1 (đặt đơn pending), **sau M5 (luồng đầy đủ với fake: đặt → trả → email → vé → check-in)**, sau M4 (sandbox thật), sau M9 (nghiệm thu).

---

## 5. Quy ước batch và approval

- **Kích thước batch:** một batch = một đơn vị review có test cycle riêng, thường 8–20 path, ≤ 1 migration. Tổng 30 batch bắt buộc (bảng mục 7); không chia theo từng test.
- **Manifest batch** (đầu plan chi tiết của batch): (a) danh sách path được tạo/sửa; (b) migration áp lên `cinema_booking_test` (nếu có); (c) script preflight chỉ đọc (`docker compose ls`, IDENT DB, hash host = container); (d) danh sách test class/jsdom file của batch + regression gần; (e) `php -l` các file đổi; (f) postflight (HEAD/index/status).
- **Phạm vi approval:** người dùng duyệt manifest **trong một lượt**; approval đó cho phép chạy (c)–(f) lặp lại (kể cả test đỏ của TDD) **chỉ trong chính lượt đó**. Sang lượt mới — kể cả cùng batch, cùng manifest — phải xin duyệt lại theo `AGENTS.md` 6.2.1. Approval không có hiệu lực xuyên nhiều lượt. Để giảm số lần xin, plan batch nên sắp sao cho một lượt làm trọn một vòng red→green có ý nghĩa.
- **Ngoài manifest ⇒ xin riêng (cũng chỉ trong lượt đó):** full suite, `migrate`/`seed` trên DB dev, dựng container browser tạm, `docker compose up --build`, cài Composer package, Git stage/commit/merge, gọi sandbox/TMDB thật.
- **Một script verify cho mỗi batch** đặt trong scratchpad (pattern `task53-verify-*.sh` Phiên 52): in `VERIFY PASS/FAIL`, ghi SHA-256 script vào HANDOFF.
- **Kết thúc milestone:** chạy full suite một lần (approval riêng) + cập nhật TASKS/HANDOFF. Browser checklist gom ở M9 trừ khi milestone là UI chính (M1c, M5b, M5c, M7) — khi đó kiểm browser cuối milestone.
- Test đỏ sai lý do (SETUP_FAILURE) ⇒ dừng, phân loại, không tính là red (pattern Phiên 52).

---

## 6. Milestones

Mỗi milestone liệt kê: mục tiêu · TASKS mapping · API/schema/UI · migration · test bắt buộc · acceptance · rủi ro · điều kiện bắt đầu/hoàn tất · batch. Interface ở đây là hợp đồng giữa milestone; chi tiết method nội bộ để plan batch quyết định.

### M0 — Chốt quyết định và đồng bộ tài liệu (1 batch, chỉ docs)

- **Mục tiêu:** tài liệu không còn mâu thuẫn mục 2.3 trước khi code.
- **TASKS:** thêm giai đoạn mới — 8 Booking & combo, 9 Thanh toán (fake/VNPay/MoMo/đối soát), 10 Vé/email/check-in, 11 TMDB, 12 Vận hành admin & refund, 13 Nền tảng/hardening & nghiệm thu; đánh ❌ Giai đoạn 6 mock (Q7/Q1); Q14: 2.2 ❌, 3.4.2/3.4.4/3.4.5 ❌ "bị thay thế" (giữ nguyên nội dung cũ, ghi task thay thế), thêm task Model + integration test theo consumer vào từng giai đoạn mới; sửa ghi chú stale `main` ở 5.3.
- **Sửa:** `docs/requirements.md` (mục 1 tham chiếu mục 7 mới; mục 3 roles/user_roles + staff; mục 5 tên bảng thật; mục 7 = bảng Q1–Q16 đã duyệt); `docs/architecture.md` mục 9 (D1, D3, D4 → "đã chốt <ngày>"); `HANDOFF.md` snapshot. Không sửa code.
- **Test:** không có. **Acceptance:** người dùng duyệt diff docs; grep `mock` trong requirements/TASKS chỉ còn ở mục lịch sử/❌.
- **Bắt đầu:** người dùng duyệt mục 0. **Hoàn tất:** commit docs.

### F1 — Nền tảng dùng chung (4 batch)

- **Mục tiêu:** các thành phần mà M1–M7 đều cần, làm một lần, mỗi thành phần một batch review riêng.
- **TASKS:** 7.2 (CSRF — đánh ✅ sau khi rà bằng chứng); mới 13.1 idempotency, 13.2 RBAC staff + audit, 13.3 TokenVault + log hygiene, 13.4 scheduler + full suite tất định. (3.4.4/3.4.5 ❌ "bị thay thế" theo Q14 — không diễn giải lại.)
- **Thứ tự:** F1a → F1b → F1c → F1d. F1a, F1b, F1c độc lập về code nhưng làm tuần tự (một writer); F1d cuối cùng vì full suite tất định là baseline cho M1.

#### F1a — Idempotency nguyên tử (1 batch)

- **Migration:** `2026_11_xx_008_idempotency_lease_token.{up,down}.sql` — thêm `idempotency_keys.lease_token BINARY(16) NULL` (fencing token; schema 004 chỉ có `lease_until`). Cập nhật `database-design.md` dòng `idempotency_keys` trước. Down: DROP cột (bảng chưa có dữ liệu production).
- **Interfaces (Produces):**
  - `IdempotencyService::claim(string $actorScope, string $route, string $key, string $requestHash): IdempotencyClaim` — chạy trong **transaction ngắn riêng**, commit trước business tx. Kết quả: `claimed{id:int, leaseToken:string}` (hàng mới `processing`, `lease_token` = 16 byte random, `lease_until` = DB now + 30 s); `replay{resourceType, resourceId, httpStatus}` (hàng `completed`, cùng `request_hash`); `conflict` (cùng key khác `request_hash` ⇒ 409 `idempotency_key_reused`); `in_progress` (hàng `processing`, `lease_until > DB now` ⇒ 409 `request_in_progress`); takeover khi `processing` và `lease_until <= DB now`: `UPDATE … SET lease_token = :new, lease_until = :t WHERE id = :id AND status = 'processing' AND lease_token = :old AND lease_until <= UTC_TIMESTAMP(6)`, affected = 1 mới trả `claimed`.
  - `IdempotencyService::complete(PDO $tx, int $id, string $leaseToken, string $resourceType, int $resourceId, int $httpStatus): void` — chạy **bên trong business transaction** tạo hold/booking/payment, là câu ghi **cuối** của tx (khóa hàng idempotency sau mọi khóa nghiệp vụ, tránh đảo thứ tự khóa): `UPDATE … SET status='completed', resource_*, http_status, lease_token=NULL WHERE id=:id AND status='processing' AND lease_token=:lease`. Affected ≠ 1 ⇒ ném `StaleIdempotencyLease` ⇒ caller rollback toàn bộ business tx (resource không commit). Resource và completion luôn cùng một commit.
  - `IdempotencyService::fail(int $id, string $leaseToken, int $httpStatus): void` — tx ngắn riêng, chỉ dùng **sau khi business tx đã rollback** với lỗi xác định (4xx), cùng điều kiện fencing; lỗi không xác định (503/`commit_outcome_unknown`) **không** gọi `fail`, để lease tự hết hạn.
  - Header `Idempotency-Key` (8–128 ký tự `[A-Za-z0-9_-]`); actor scope = `sha256('session:'.user_sessions.id)` (ổn định qua login, `database-design.md` mục 5); `expires_at` = 24 h; replay không kéo dài TTL hold/booking (H04).
  - Áp dụng đầu tiên cho `POST /api/holds`; M1 (`POST /api/bookings`) và M2a (`POST /api/bookings/pay`) dùng lại.
- **Test bắt buộc:** H04 (`testSameKeyReplaysSameHold`, `testSameKeyDifferentPayloadIs409`, `testReplayDoesNotExtendTtl`); `testInProgressBeforeLeaseExpiryIs409`; `testCrashBeforeBusinessCommitAllowsTakeoverOnlyAfterLease` (claim → business tx rollback giả lập crash → claim lại trước hạn ⇒ `in_progress`, sau hạn ⇒ `claimed` với `leaseToken` mới, không có hold nào được tạo); `testStaleLeaseOwnerCannotComplete` (2 connection: A claim, lease hết, B takeover; A gọi `complete` ⇒ `StaleIdempotencyLease`, business tx của A rollback, chỉ resource của B tồn tại); `testCompletionRollsBackWithBusinessTx` (lỗi sau `complete` trong cùng tx ⇒ key vẫn `processing`, không resource); `testTwoConcurrentClaimsSameKeyOneWins` (2 connection, barrier); migration 008 up/down.
- **Rủi ro:** lease 30 s phải dài hơn business tx dài nhất (ghi chú trong plan batch; đo ở M8 O04); takeover chỉ an toàn nhờ fencing ở `complete`.

#### F1b — RBAC staff + audit (1 batch)

- **Interfaces:** `App\Core\Permissions` (config `config/permissions.php`): `admin` ⊇ {`catalog.manage`, `bookings.view`, `payments.review`, `refunds.request`, `refunds.approve`, `refunds.record`, `audit.view`, `outbox.resend`}; `staff` = {`checkin.perform`, `bookings.view_basic`}. `RoleMiddleware` mở rộng guard `/api/staff/*`, `/staff/*` và kiểm permission theo route. `AuditLogger::record(PDO $tx, ?int $actorUserId, string $actorKind, string $action, string $entityType, string $entityId, ?array $beforeSafe, ?array $afterSafe): void` — ghi trong transaction của caller, redaction theo allowlist field.
- **Test:** A02 staff (`testCustomerCannotCallStaffApi`, `testStaffCannotCallAdminApi`, `testAdminRouteWithoutPermissionIs403`); `AuditLoggerTest` (redact `password`, `token`, chữ ký, email một phần; rollback tx của caller ⇒ không có dòng audit).

#### F1c — TokenVault + log hygiene (1 batch)

- **Interfaces:** `App\Services\Crypto\TokenVault` (libsodium `crypto_secretbox`, key từ env `CINEMA_APP_KEYS` dạng `kid:base64` nhiều khóa, khóa đầu active): `newToken(): array{raw:string, hash:string}` (32 byte = 256 bit random → base64url; hash = `sha256` 32 byte), `encrypt(string): array{ciphertext:string, keyId:string}`, `decrypt(string $ciphertext, string $keyId): string`. Thiếu key ⇒ fail-closed khi boot ở production, cảnh báo ở dev.
- **Log hygiene:** `docker/apache/000-default.conf` thay `CustomLog … combined` bằng `LogFormat "%h %l %u %t \"%m %U %H\" %>s %b \"%{User-Agent}i\"" cinema_noquery` (`%U` = path không query; bỏ `%r` và `%{Referer}i`); rà mọi `error_log(...)` trong `app/` không in `Request` query/body/header thô. (Đổi file Apache cần reload container verify — approval riêng trong lượt.)
- **Test harness log leak:** `tests/Integration/Security/LogLeakTest.php` — gửi request HTTP qua Apache của verify stack với giá trị sentinel ngẫu nhiên trong query (`?token=`, `?vnp_SecureHash=`, `?signature=`), header `Referer`, body JSON; sau đó đọc `access.log`/`error.log` trong container và log ứng dụng, assert **không** chứa sentinel. Harness có hàm `assertSentinelAbsentFromLogs(string ...$sentinels)` để các batch sau thêm ca thật: M2b (chữ ký fake IPN, raw ticket/guest token trong outbox), M3a (`vnp_SecureHash` IPN/return), M4a (chữ ký MoMo), M5b (guest token khi đọc đơn, ticket token khi render QR).
- **Test:** `TokenVaultTest` (round-trip, rotation đọc khóa cũ, ciphertext khác nhau mỗi lần, hash không chứa raw, raw đủ 256 bit); `LogLeakTest` (access log không chứa query/Referer sentinel; error log không chứa sentinel khi request lỗi 4xx/5xx).

#### F1d — Scheduler + suite safety (1 batch)

- **Compose:** chỉ thêm service `scheduler` (image `app`, `bin/scheduler.php`, vòng 30 s, job đầu tiên `expire-holds`; healthcheck heartbeat file). **Không** thêm `worker`/`mailpit` (M5a).
- **Suite safety:** tách `Wave1Test::testDownAndUpCycleRequiresEmptyDatabase` và `SeedCliGuardTest::testRefusesWhenSchemaNotMigratedYet` sang group `destructive` chạy trên DB riêng; full suite mặc định loại group đó.
- **Test:** `testSchedulerExpiresHoldWithoutRequest`; full suite 2 lần liên tiếp.
- **Acceptance:** full suite mặc định 2 lần cùng số test/assertion, exit 0; `docker compose ps` thấy `scheduler` healthy.

- **Bắt đầu F1:** M0 xong. **Hoàn tất F1:** 4 batch commit + full suite tất định có output trong HANDOFF.

### M1 — Booking, combo, guest owner (3 batch) — `integration-plan` bước 7

- **Mục tiêu:** từ hold tạo đơn `pending_payment` có snapshot ghế + combo, cho guest hoặc user; hủy pending; đơn quá hạn tự trả ghế.
- **TASKS:** 4.4; mới 8.1–8.3.
- **Interfaces (Produces):**
  - `BookingService::createFromHold(int $sessionId, ?int $userId, string $holdCode, array $contact, array $concessions, ?IdempotencyClaim $claim): array{outcome:'created'|'existing', bookingCode:string, expiresAt:string, totalVnd:int}` — controller gọi `IdempotencyService::claim()` trước (F1a); service gọi `complete($tx, …)` là câu ghi cuối trong cùng transaction tạo booking; `$contact = {name ≤150, email ≤254 hợp lệ, phone ≤20 nullable}` (user đã login: mặc định từ `users`, cho sửa); `$concessions = list<{concession_id:int, quantity:1..20}>`, tối đa 10 dòng, không trùng id, item `is_active`.
  - Owner policy `BookingAccessPolicy::canRead(Booking, ?int $userId, int $sessionId, ?string $viewTokenHash): bool` — user khớp `user_id`, **hoặc** cùng `session_id` khi `user_id` NULL, **hoặc** token view hợp lệ (token phát ở M2b, đọc ở M5b). `canMutate` loại token view (E04).
  - `BookingService::cancelPending(...)`: `cancelled` | `already_closed`; ghế `pending_payment` của đúng đơn → `available`.
  - `BookingExpiry::expireDue(PDO $tx, int $showtimeId): int` — gọi trong `HoldService` (trước khi kiểm ghế), `BookingService`, scheduler (`bin/expire-bookings.php`).
  - HTTP: `POST /api/bookings` (`hold_code`, `contact`, `concessions`, header `Idempotency-Key`) → 201/200; `GET /api/bookings/current?code=` → `{booking:{code,status,expires_at,items[],concessions[],subtotal_vnd,total_vnd}, server_now}`; `POST /api/bookings/cancel`; `GET /api/concessions` (public, active); trang `GET /checkout?code=`.
  - Lỗi: 404 `booking_not_found`/`hold_not_found`; 410 `hold_expired`/`booking_expired`; 409 `hold_not_active`; 422 `invalid_booking` (`field`); 400 nếu body có `price`/`total`/`quantity` vé (B02).
- **Schema:** dùng `bookings`, `booking_items`, `booking_concessions`, `concessions`. **Migration:** không.
- **Models/test theo consumer (thay 3.4.4/3.4.5):** `Booking`, `BookingItem` (M1a, consumer `BookingService`), `Concession`, `BookingConcession` (M1b); mỗi Model có integration test ghi/đọc + ràng buộc FK/UQ/CHECK liên quan (`uq_bookings_hold_id`, CHECK total, `quantity 1..20`, `line_total`) trong `tests/Integration/Booking/`.
- **UI:** nút "Tiếp tục" trên `/showtimes/seats` (chỉ khi có hold), trang `/checkout`: form liên hệ, chọn combo (+/−, có `aria-live` tổng tiền tính từ server response), đếm ngược theo `server_now`, nút hủy.
- **Test bắt buộc:** B01 (2 connection), B02, B03, B04 (cancel ↔ expire; cancel ↔ confirm hoàn tất ở M2), A04 (user khác, guest session khác), H05/H06 mở rộng (`testExpiredPendingBookingSeatsCanBeHeldAgain`, `testStaleExpiryDoesNotFreeNewOwnerSeats`), combo: `testConcessionTotalComputedServerSide`, `testInactiveConcessionRejected`, `testDuplicateConcessionIdRejected`, `testQuantity21Rejected`; expiry formula với `hard_expires_at` và `sales_close_at` nhỏ hơn; guest→login giữ đơn (`testGuestBookingVisibleAfterLoginSameSession`); jsdom checkout (đếm ngược, lỗi mạng U02 không coi là thành công).
- **Acceptance:** tổng = Σ `showtime_seats.price_vnd` + Σ qty × `concessions.price_vnd` (expected tính độc lập trong test); số `booking_items` = số ghế hold; hold `consumed`; ghế `pending_payment` có `expires_at` = hạn đơn.
- **Rủi ro:** thứ tự khóa showtime → hold → booking → seats; giá concession đọc `FOR SHARE` trong tx; guest session hết hạn khi đang checkout (đơn vẫn của `session_id`, user login sau trên cùng session vẫn thấy); không gắn đơn guest vào user chỉ vì trùng email.
- **Batch:** M1a service + API ghế (không combo) + đăng ký job `expire-bookings` vào scheduler; M1b combo + contact + idempotency (dùng F1a); M1c UI checkout + jsdom + browser.
- **Bắt đầu:** F1. **Hoàn tất:** 3 batch commit, browser checklist checkout đạt, full suite.

### M2 — Payment core + fake gateway + vé/outbox trong transaction (4 batch) — bước 8

- **Mục tiêu:** PaymentService đầy đủ invariant với adapter fake; confirm phát vé + outbox cùng commit; late/duplicate/mismatch → review + refund requested; expiry/recovery attempt.
- **TASKS:** 6.x ❌ thay bằng 9.1–9.4.
- **Interfaces (Produces):**
  - `App\Contracts\PaymentGateway`: `provider(): string`; `createPayment(PaymentRequest): CreateResult` (`redirect_url`, `gateway_transaction_id?`, `raw_safe`, `outcome: accepted|rejected|unknown`); `verifyNotification(array $query, array $body, string $rawBody): VerifiedNotification` (ném `InvalidSignature` **trước** mọi mutation); `query(PaymentTransaction): QueryResult` (`captured|pending|failed|not_found|unknown`, `captured_amount_vnd?`); `acknowledge(NotificationOutcome): Response` (theo contract provider).
  - `PaymentGatewayRegistry::forProvider(string $provider): PaymentGateway` — factory/DI duy nhất tạo adapter; danh sách provider dựng từ config `payment.enabled_providers` lọc theo env: khi `CINEMA_APP_ENV=production` registry **không biết** `fake` (ném `UnsupportedProvider`), và boot fail-closed nếu config production liệt kê `fake`.
  - `PaymentService::startAttempt(string $bookingCode, string $provider, actor, IdempotencyClaim $claim): array{outcome, paymentCode, redirectUrl?|status}` — kiểm `$provider` thuộc allowlist của env **trước** mọi ghi (lớp guard thứ ba); tx ngắn tạo `creating` (UQ `active_booking_id`) + `IdempotencyService::complete($tx, …)` cùng commit; gọi gateway ngoài tx; tx ngắn cập nhật `pending` nếu chưa bị callback vượt; timeout ⇒ `unknown` (P01, P02, P19). Từ chối nếu còn < 120 s (D2) hoặc có attempt `pending/unknown` khác provider (P16).
  - `PaymentService::applyVerified(VerifiedNotification|QueryResult, string $source): ApplyOutcome` — **một** hàm cho IPN và query: lock showtime → hold → booking → attempts → seats; đọc DB now; nhánh E4 confirm (attempt `succeeded` + `captured_amount_vnd`, booking `confirmed` + `confirmed_payment_id`, ghế `sold`, `TicketIssuer::issueForBooking`, `BookingAccessTokenIssuer::issueForConfirmedBooking` (**chỉ khi** `bookings.user_id IS NULL`), outbox `booking_confirmed` dedupe `booking-confirmed:<id>:v1` chứa raw ticket token + (với đơn guest) raw view token, đã mã hóa — **tất cả cùng một commit** với booking `confirmed`), E5 late (booking không còn `pending_payment` — đã `expired` hoặc `cancelled` — hoặc quá hạn dưới khóa ⇒ expire nếu cần + release ghế còn thuộc đơn + `late_capture` review + `refunds.requested`), E6 duplicate, E7 amount mismatch, E8 failure, P13 không hạ trạng thái; ghi `payment_notifications` dedupe `(provider,event_key)`.
  - `TicketIssuer::issueForBooking(PDO $tx, int $bookingId): list<array{ticketId:int, rawToken:string}>` — một ticket/booking_item; `TokenVault::newToken()` ⇒ lưu `qr_token_hash` + `qr_token_ciphertext`/`qr_key_id` (schema `tickets`); raw chỉ trả cho caller để đưa vào payload outbox.
  - `BookingAccessTokenIssuer::issueForConfirmedBooking(PDO $tx, int $bookingId, \DateTimeImmutable $expiresAt): ?string` — trong confirm tx, **chỉ khi `bookings.user_id IS NULL`** (đơn guest); đơn của user đã đăng nhập ⇒ trả `null`, **không** ghi `booking_access_tokens` (user xem qua `/account/bookings/show?code=<public_code>` sau khi đăng nhập). Với đơn guest: `TokenVault::newToken()` (256 bit), INSERT `booking_access_tokens` (`token_hash`, purpose `view_booking`, `expires_at` = `showtimes.ends_at` + 24 h); **không** lưu raw ở bảng này; trả raw cho caller để đưa vào payload outbox. M5 **không** phát token muộn.
  - `OutboxWriter::enqueue(PDO $tx, string $eventType, string $aggregateType, string $aggregateId, string $dedupeKey, array $payload): void` — payload mã hóa bằng `TokenVault::encrypt` (`payload_ciphertext`, `key_id`).
  - `RefundService::requestCompensation(PDO $tx, int $transactionId, int $reviewId, int $amountVnd, string $reason): void` (actor system, chỉ `requested`).
  - Jobs: `bin/expire-bookings.php` (có từ M1a; M2d mở rộng: attempts `creating/pending/unknown` của đơn hết hạn → `expired`, đưa vào reconcile), `bin/reconcile-payments.php` (lease `reconcile_locked_until/by`, chọn theo `reconciliation_state`/`next_reconcile_at`, recovery `creating` quá hạn P03). Đăng ký vào scheduler (F1d), không cần service `worker`.
  - Fake: `FakeGateway` (HMAC-SHA256 với key test), route `GET /payments/fake/pay?code=` (trang giả lập trả/không trả), `POST /api/payments/fake/ipn`. Khi `CINEMA_APP_ENV=production`, fake **không được đăng ký, chọn hoặc gọi**: (1) registry không tạo `FakeGateway`; (2) `routes/web.php` không đăng ký route fake; (3) `PaymentService` allowlist từ chối `provider=fake`.
  - Public: `POST /api/bookings/pay` (`booking_code`, `provider`), `GET /api/bookings/payment-status?code=` (no-store, không side effect), `GET /payments/return?provider=` (chỉ đọc).
- **Migration (Q7):** `2026_11_xx_009_payment_provider_fake.{up,down}.sql`. Up — **preflight trước mọi ALTER:** nếu `refunds` có dòng `provider NOT IN ('momo','vnpay','fake')` (hoặc NULL) ⇒ dừng với lỗi rõ ràng (SIGNAL), **không** chạy ALTER nào (vì DDL MySQL commit ngầm từng câu, preflight là cách duy nhất tránh schema đổi một phần); sau đó: (1) `ALTER TABLE payment_transactions DROP CHECK ck_payment_transactions_provider, ADD CONSTRAINT ck_payment_transactions_provider CHECK (provider IN ('momo','vnpay','fake'))`; (2) `ALTER TABLE refunds ADD CONSTRAINT ck_refunds_provider CHECK (provider IN ('momo','vnpay','fake'))` (constraint mới — schema 004 chưa CHECK cột này). Down: kiểm trước, nếu `payment_transactions` **hoặc** `refunds` còn dòng `provider='fake'` ⇒ dừng với lỗi rõ ràng, không đổi gì; ngược lại khôi phục `ck_payment_transactions_provider` về `('momo','vnpay')` và DROP `ck_refunds_provider`. Cập nhật `database-design.md` (dòng `payment_transactions`, `refunds`) trước.
- **Models/test theo consumer (thay 3.4.4/3.4.5):** `PaymentTransaction`, `PaymentNotification` (M2a/M2b), `Ticket`, `BookingAccessToken`, `OutboxMessage` (M2b), `PaymentReview`, `Refund` (M2c); integration test ràng buộc tương ứng (UQ `active_booking_id`, UQ `(provider,event_key)`, UQ `(showtime_id,seat_id)` của tickets, UQ `token_hash`, UQ `dedupe_key`, UQ `(transaction_id,reason)`, CHECK provider mới) trong `tests/Integration/Payment/`.
- **Test bắt buộc:** P01, P02, P03, P04, P05, P07 (10 callback đồng thời, nhiều connection), P08, P09, P10, P11, P12, P13, P14 (commit lỗi ⇒ không ack), P16, P17, P18, P21; B04 cancel ↔ confirm; R01 (requested không giảm doanh thu); `testCaptureAfterCancelIsLateCapture` (dùng cho demo-scenarios M9a); `testTicketsCountEqualsSeats`, `testOneOutboxPerConfirmation`.
  - **Confirm cùng commit:** `testGuestConfirmCommitsTicketsTokenAndOutboxTogether` (đơn `user_id IS NULL`, một tx: booking `confirmed`, N tickets, **1** `booking_access_tokens`, 1 outbox có view token); `testAuthenticatedConfirmIssuesNoAccessToken` (đơn có `user_id`: N tickets, **0** `booking_access_tokens`, 1 outbox không có view token); `testFailureAfterTokenInsertRollsBackEverything` (lỗi giả lập sau insert token ⇒ không booking confirmed, không ticket, không token, không outbox); `testAccessTokenTableHasNoRawToken` (raw từ payload outbox giải mã ≠ mọi cột của `booking_access_tokens`; `sha256(raw)` = `token_hash`); `testRawTokensOnlyInsideEncryptedOutboxPayload` (raw không có trong `safe_payload`/`audit_logs`/log — dùng harness F1c).
  - **Migration 009:** `testUpAllowsFakeInPaymentsAndRefunds`, `testUpRejectsUnknownProviderInRefunds` (sau up, `provider='stripe'` ⇒ CHECK violation), `testUpPreflightStopsBeforeAnyAlter` (trước up chèn `refunds.provider='stripe'` ⇒ up thất bại; `ck_payment_transactions_provider` vẫn là `('momo','vnpay')`, `ck_refunds_provider` không tồn tại trong `information_schema.CHECK_CONSTRAINTS`, version 009 không có trong `schema_migrations`), `testDownRefusesWhenPaymentHasFake`, `testDownRefusesWhenRefundHasFake`, `testDownRestoresOriginalConstraints` (sau down: `fake` bị CHECK chặn ở payment, `ck_refunds_provider` không còn trong `information_schema.CHECK_CONSTRAINTS`).
  - **Production guard (P09):** `testRegistryRefusesFakeInProduction`, `testBootFailsWhenProductionConfigListsFake`, `testFakeRoutesNotRegisteredInProduction` (router dựng với env production ⇒ 404 cho `/payments/fake/pay`, `/api/payments/fake/ipn`), `testStartAttemptRejectsFakeProviderInProduction` (không ghi attempt), `testVnpayRefOnFakeEndpointRejected`.
- **Acceptance:** sau mọi ca: số `tickets` = số `booking_items` của đơn confirmed, 0 với đơn không confirmed; mỗi đơn confirmed có tickets + đúng 1 outbox `booking_confirmed`; đơn guest confirmed có đúng **1** `booking_access_tokens`, đơn của user đã đăng nhập có **0**; `Σ showtime_seats sold` khớp; mỗi booking ≤ 1 attempt active; không có `pending_payment` quá hạn sau một vòng scheduler.
- **Rủi ro:** deadlock giữa IPN và expiry (cùng thứ tự khóa, retry deadlock 1 lần ở tầng service rồi 503); lost ACK sau commit (IPN trả lỗi ⇒ provider retry ⇒ replay idempotent); không gọi gateway trong tx; payment URL lưu ciphertext.
- **Batch:** M2a contract + registry + fake + migration 009 + startAttempt + production guard tests; M2b applyVerified confirm + TicketIssuer + BookingAccessTokenIssuer + OutboxWriter + ca log leak; M2c late/duplicate/mismatch + reviews + refund requested; M2d expiry/reconcile jobs + checkout UI thanh toán (chọn provider, trang chờ đọc `payment-status` polling 3 s).
- **Bắt đầu:** M1. **Hoàn tất:** 4 batch commit; full suite; demo fake: đặt → trả → booking confirmed + tickets.

### M5 — Fulfillment: email worker, QR, Vé của tôi, guest link, check-in (3 batch) — bước 11

- **Mục tiêu:** từ outbox gửi email (Mailpit), khách xem vé/QR, staff check-in.
- **TASKS:** 4.5; mới 10.1–10.3.
- **Interfaces:**
  - `App\Contracts\Mailer::send(MailMessage): MailResult` (`SymfonyMailer` adapter, `FakeMailer` test). `bin/worker.php outbox` — claim `FOR UPDATE SKIP LOCKED` lease 120 s + heartbeat, fencing bằng `locked_by` + `attempts` khi mark sent; backoff 1, 5, 15, 60, 240 phút; sau 6 lần ⇒ `dead`.
  - Email `booking_confirmed` (tiếng Việt, HTML + text, escape): worker **chỉ giải mã** payload outbox do M2b tạo để lấy raw view token + raw ticket token; **không** phát token mới hay muộn. Nội dung: mã đơn, phim/suất/phòng/ghế/combo, tổng; **link chọn theo loại đơn:** guest (payload có view token) ⇒ `<app_url>/bookings/view#token=<raw>` (fragment — không bao giờ tới server/access log); user (`user_id` khác NULL, payload không có token) ⇒ `<app_url>/account/bookings/show?code=<public_code>` (yêu cầu đăng nhập, `public_code` không phải secret); QR mỗi vé (PNG inline, `chillerlan/php-qrcode`, nội dung = raw ticket token).
  - Trang guest: `GET /bookings/view` (HTML tĩnh + CSRF, không đọc token từ URL server-side; `Cache-Control: no-store`, `Referrer-Policy: no-referrer`). JS đọc `location.hash`, gọi ngay `history.replaceState(null, '', '/bookings/view')` để xóa fragment, rồi `POST /api/bookings/view` với `{token}` trong **body** (CSRF header) → chi tiết đơn + QR từng vé dạng `data:image/png;base64` trong response (không có URL ảnh chứa token). Token sai/hết hạn/revoked ⇒ 404 `booking_not_found`. **Không** có route `GET ?token=`.
  - Trang owner: `GET /account/bookings` (phân trang, mới nhất trước), `GET /account/bookings/show?code=` (code là `public_code`, không phải token; owner check), QR render `GET /tickets/qr?code=<ticket public_code>` (owner check; raw ticket token lấy bằng `TokenVault::decrypt` từ `qr_token_ciphertext`, không đặt token vào URL).
  - Staff: `POST /api/staff/checkins` (`token`) → `checked_in` | 409 `already_checked_in` | 404 `ticket_not_found` | 422 `not_in_window` (cửa sổ mặc định: từ `starts_at − 60 phút` tới `ends_at`); trang `/staff/checkin` (ô nhập, kết quả `aria-live`, lịch sử 10 lần quét gần nhất trong phiên). Audit mỗi check-in.
- **Migration:** không. Thêm deps Q8 (approval riêng `composer require`). **Compose (M5a, lần đầu xuất hiện):** service `worker` chạy `bin/worker.php outbox` và `mailpit` (profile `dev`) — có consumer thật ngay trong batch.
- **Models/test theo consumer:** `OutboxMessage` mở rộng claim/lease (M5a); `Ticket` check-in (M5c).
- **Test:** E01 (mailer 500/timeout ⇒ retry, booking không đổi), E02 (hai worker, lease hết hạn, worker cũ không ghi đè), E03 (2 connection), E04, A04 (QR người khác), token hết hạn; `testWorkerDoesNotIssueTokens` (số dòng `booking_access_tokens`/`tickets` không đổi sau khi worker gửi); `testGuestEmailLinkUsesFragmentNotQuery` (đơn guest: link dạng `/bookings/view#token=`, không có `?token=`); `testAuthenticatedEmailLinksToAccountBooking` (đơn user: link `/account/bookings/show?code=<public_code>`, không chứa token nào); `testGetBookingsViewWithQueryTokenDoesNotAuthorize` (`GET /bookings/view?token=<raw hợp lệ>` không trả dữ liệu đơn); `testPostViewRequiresCsrfAndBodyToken`; `testViewResponseHeadersNoStoreNoReferrer`; harness F1c: raw guest token + ticket token không có trong access/app log sau toàn bộ luồng đọc đơn + render QR; jsdom guest view (`history.replaceState` được gọi trước request, fragment rỗng sau khi tải, token đi trong body POST), jsdom check-in page.
- **Acceptance:** Mailpit nhận đúng 1 email/đơn trong luồng thường; link guest mở được đơn đúng quyền và URL trên thanh địa chỉ không còn token; quét 2 lần ⇒ 1 `checked_in`.
- **Rủi ro:** gửi lặp sau crash là chấp nhận được (at-least-once, ghi trong README); QR chứa token thô ⇒ chỉ hiển thị cho owner.
- **Batch:** M5a mailer + worker + Mailpit + email template; M5b Vé của tôi + guest link + QR; M5c staff check-in API + UI.
- **Bắt đầu:** M2. **Hoàn tất:** browser checklist M5b/M5c; full suite. **Mốc demo 2.**

### M3 — VNPay sandbox (2 batch) — bước 9

- **Mục tiêu:** adapter VNPay 2.1.0 theo tài liệu merchant chính thức: create URL, IPN (`GET /api/payments/vnpay/ipn`), return, QueryDR.
- **Interfaces:** `VnpayGateway implements PaymentGateway`; config `payment.vnpay.{tmn_code, hash_secret, pay_url, api_url, return_url, ipn_url}` từ env; `vnp_Amount = amount_vnd × 100`; sort key + `urlencode` theo spec; `hash_equals` HMAC-SHA512; lưu `provider_created_at_raw` (`vnp_CreateDate` giờ GMT+7) cho QueryDR; ack JSON `{RspCode, Message}` đúng bảng mã.
- **Test:** P06 golden vectors (chuỗi ký + hash từ tài liệu/sandbox thật, không tự sinh rồi tự kiểm), P05 sai amount/tmn/ref, P20 QueryDR metadata, P09 ref VNPay vào endpoint MoMo; contract test RspCode cho mỗi nhánh; harness F1c: `vnp_SecureHash` của IPN (GET) và return URL không có trong access/app log; smoke sandbox thủ công (Q9) ghi kết quả.
- **Acceptance:** giao dịch sandbox thật: IPN tới qua tunnel ⇒ confirmed + email; QueryDR phục hồi khi chặn IPN.
- **Rủi ro:** encoding space `+` vs `%20`; timezone CreateDate; IPN tới trước response create (P01).
- **Batch:** M3a create + IPN + return + golden vectors; M3b QueryDR + reconcile + smoke sandbox.
- **Bắt đầu:** M2 (+ M5 theo Q11); credential sandbox trong `.env`. **Hoàn tất:** smoke sandbox có ghi chép hoặc ghi rõ "chưa RUN sandbox" nếu thiếu Q9.

### M4 — payOS + MoMo sandbox (4 batch) — bước 10 (Q17, Q18)

> **29/11/2026 (Q20):** MoMo hoãn. M4 chỉ còn M4a–M4b (payOS); các dòng MoMo, M4c–M4d và ca test riêng của MoMo giữ lại để mở sau.

- **payOS (M4a–M4b, Q17):** chi tiết ở `TASKS.md` 9.10–9.11 và `requirements.md` Q17 — migration thêm `'payos'`, link VietQR, webhook HMAC-SHA256, ánh xạ `orderCode` ↔ `merchant_ref`, query/reconcile, UI chọn cổng VNPay/payOS, smoke tiền thật số nhỏ; test P05, P06, P09, P22, P23. Plan batch viết riêng (skill `writing-plans`).
- **MoMo (M4c–M4d, Q18 — mở lại 23/11/2026):** các dòng dưới đây; không cần migration (`'momo'` đã có trong cả hai CHECK).
- **Interfaces:** `MomoGateway` — MoMo One-Time/captureWallet theo docs portal v3, endpoint `/v2/gateway/api/create`: create (`requestType`, HMAC-SHA256 theo thứ tự field contract, timeout ≥ 30 s ⇒ `startAttempt` trả 202 `processing` nếu vượt ngưỡng web), IPN `POST /api/payments/momo/ipn` (ack HTTP 204), query `/v2/gateway/api/query`. Verify `partnerCode`, `orderId`, `amount`, chữ ký response create.
- **Test:** P06 field order golden vectors, P19 (response sai chữ ký/host URL không trong allowlist), P05, P09, P16 (không đổi cổng khi VNPay attempt còn unknown); harness F1c: chữ ký MoMo (IPN body, create response, return query) không có trong access/app log; smoke sandbox.
- **Rủi ro:** create 30 s giữ worker Apache ⇒ dùng 202 + polling; expiry phía MoMo không cam kết theo hạn local (đọc doc, ghi kết luận).
- **Batch:** M4a payOS create + webhook + golden; M4b payOS query/reconcile + UI chọn cổng + smoke; M4c MoMo create + IPN + golden; M4d MoMo query/reconcile + thêm MoMo vào UI chọn cổng + smoke.
- **Bắt đầu:** M3. M4c–M4d được làm trước M4a–M4b nếu payOS chờ tài khoản (vẫn một writer). **Hoàn tất:** như M3 — mỗi cổng có smoke ghi chép hoặc ghi rõ "chưa RUN".

### M6 — TMDB importer (2 batch, ngoài critical path) — bước 12

- **Interfaces:** `App\Contracts\MovieMetadataProvider::search(string $q, int $page): list<…>`, `::details(int $tmdbId): MovieMetadata` (`vi-VN`, fallback `en-US` cho overview/title rỗng); `TmdbClient` (curl, Bearer token từ env `CINEMA_TMDB_READ_TOKEN` — không ghi secret vào repo/log, timeout 5 s, retry 1 lần với 5xx/timeout, tôn trọng `Retry-After` 429, cache file 24 h ngoài `public/`). `TmdbImageConfig::fromConfiguration()` — gọi `GET /configuration`, cache 24 h; `imageUrl(string $filePath, string $kind, string $preferredSize): ?string` dựng từ `images.secure_base_url` + size **có trong** `poster_sizes`/`backdrop_sizes` (size không có ⇒ chọn size gần nhất có trong danh sách, không tự bịa); không hardcode host/size. `movies.poster_path`/`backdrop_path` lưu **file path** TMDB; view dựng URL qua `TmdbImageConfig`. `CatalogImportService::preview(int $tmdbId): array` (không ghi DB), `::import(int $tmdbId, array $confirmedFields, adminId): array{outcome:'created'|'updated_metadata'|'exists'}` — tạo `draft`, upsert genres theo `tmdb_id`; import lại chỉ cập nhật metadata, **không** đổi snapshot/giá/lịch (D04, T02); runtime thiếu ⇒ không cho publish.
- **UI:** `/admin/movies` thêm "Import từ TMDB": tìm → preview (escape, A05) → xác nhận. **Attribution (Q15):** trang `/about` (Credits) hiển thị **logo TMDB đã phê duyệt** (file lấy từ trang logo/attribution chính thức của TMDB, lưu `public/assets/img/tmdb/`, ghi nguồn + điều khoản trong `THIRD-PARTY-NOTICES.md`) kèm câu nguyên văn **"This product uses the TMDB API but is not endorsed or certified by TMDB."**; footer có link "Credits" tới `/about`; màn import admin và trang chi tiết phim có metadata TMDB hiển thị cùng câu notice. Không chỉ ghi chữ "TMDB" chung chung. Tải file logo là thao tác cần người dùng duyệt (nguồn ngoài).
- **Test:** T01 (404/429/timeout/thiếu runtime/poster — fake provider), T02 (2 connection cùng `tmdb_id` ⇒ 1 dòng, UQ), A05 (overview chứa `<script>`/`javascript:` URL), D04; `testImageUrlBuiltFromConfiguration` (base URL/size lấy từ fixture `/configuration`, đổi fixture ⇒ URL đổi theo); `testUnknownSizeFallsBackToListedSize`; `testConfigurationFailureDoesNotBreakCatalog` (fallback ảnh trống, trang vẫn render); `testAboutPageHasExactTmdbNoticeAndLogo`; `testTmdbTokenNeverLogged` (harness F1c).
- **Batch:** M6a client + `/configuration` + service + test; M6b admin UI + `/about` attribution + logo.
- **Bắt đầu:** F1 + API key (Q15). **Hoàn tất:** import thật một phim có ghi kết quả.

### M7 — Admin vận hành, refund, dashboard, quản trị giá/combo (4 batch) — bước 13

- **TASKS:** 5.1, 5.5; mới 12.1–12.4.
- **Interfaces:**
  - `GET /api/admin/bookings?page&per_page&status&showtime_id&q` (q = mã đơn/email, chính xác), `GET /api/admin/bookings/detail?code=` (attempts, tickets, reviews, refunds, audit). Trang `/admin/bookings`.
  - `GET /api/admin/dashboard?date=` → `{bookings_confirmed, tickets_sold, gross_captured_vnd, refunded_vnd, net_vnd, open_reviews, dead_outbox}`; ngày theo `cinemas.timezone`; net = Σ captured của payment thắng + capture bù trừ − Σ `refunds.succeeded` (R01: `requested/approved` không trừ).
  - Reviews/refunds: `GET /api/admin/payment-reviews`, `POST /api/admin/payment-reviews/update` (investigating/resolved + `resolution_code` bắt buộc khi resolved), `POST /api/admin/refunds/request`, `/approve` (khóa payment gốc, kiểm Σ approved+processing+unknown+succeeded + mới ≤ captured, R02), `/mark-processing`, `/record-result` (`succeeded` cần `provider_refund_id` + `evidence_reference` + `provider_refunded_at`; `unknown`; `failed`), `/cancel` (chỉ requested/approved). UQ `provider_refund_id` (R05). Permission `refunds.approve`/`refunds.record` (R06). Audit mọi thao tác.
  - `GET /api/admin/audit-logs?entity_type&entity_id&page`; `GET /api/admin/outbox?status=dead`, `POST /api/admin/outbox/resend` (tạo message mới, dedupe `resend:<id>:<n>`, payload = bản giải mã rồi mã hóa lại của message gốc — **không** phát token mới).
  - Price rules: `GET/POST /api/admin/price-rules`, `POST /api/admin/price-rules/deactivate` (service từ chối trùng ưu tiên chồng khoảng — tái dùng validation của `PriceRuleService`); chỉ ảnh hưởng suất publish sau. Concessions: `GET/POST /api/admin/concessions`, `/update` (tên, giá, `is_active`; SKU bất biến), stale `updated_at`.
- **Migration:** không (dự kiến). Nếu cần index lọc admin ⇒ migration 010 kèm EXPLAIN.
- **Models/test theo consumer:** `AuditLog` đọc (M7d); `PriceRule` ghi (M7c, Model đã có); `Concession` ghi (M7c); `Refund`/`PaymentReview` chuyển trạng thái (M7b).
- **Test:** R01–R08 đủ (R02 hai admin đồng thời, R03 unknown giữ reserve, R07 tính tiền còn giữ, R08 nhập refund ngoài app); dashboard ranh nửa đêm VN; A02 cho mọi route mới; stale concessions/price rules; jsdom từng trang.
- **Rủi ro:** tổng ràng buộc nhiều hàng chỉ bảo vệ dưới khóa payment (không CHECK); không cho sửa amount sau approve.
- **Batch:** M7a bookings list/detail + dashboard; M7b reviews + refund ledger UI; M7c price rules + concessions admin; M7d audit viewer + outbox dead/resend.
- **Bắt đầu:** M7b sau M4b (refund cần provider thật để ghi `provider`; không phải chờ M4c–M4d vì `'momo'` đã có trong CHECK), có thể bắt đầu M7a/M7c sau M2. **Hoàn tất:** browser checklist admin; full suite.

### M8 — Hardening và vận hành (2 batch)

- **Phạm vi:** security headers (`Content-Security-Policy` cho phép cdn.jsdelivr + self, `X-Content-Type-Options`, `Referrer-Policy`, `frame-ancestors 'none'`, cookie `Secure` khi HTTPS); rate limit `booking_create`, `payment_start`, IPN theo IP; chạy lại `LogLeakTest` (F1c) với sentinel cho mọi route có token/chữ ký đã thêm ở M2–M6; race còn thiếu của 5.4 (Update–Publish, Update–Cancel); H07 (kill scheduler/worker giữa chừng, restart ⇒ đúng); `bin/backup.sh` + `bin/restore.sh` (mysqldump `--single-transaction`, kiểm restore vào DB tạm + chạy smoke) — O01; O02 lặp lại với route mới; O03 `composer audit` + secret scan (gitleaks qua Docker image, approval riêng) + image scan; O04 script đo p95 hold/booking/IPN 50 client song song một suất, ghi số liệu; quyết định 3.1.5 (Q14).
- **Test:** O01–O04 (O03/O04 là báo cáo, không assertion cố định), header test HTTP, rate limit test.
- **Batch:** M8a security + rate limit + race 5.4 + H07; M8b backup/restore + scan + load.
- **Bắt đầu:** M7. **Hoàn tất:** báo cáo O01–O04 trong HANDOFF.

### M9 — Nghiệm thu cuối (3 batch)

- **M9a Dữ liệu demo + README:**
  - **Seed demo** (`bin/seed.php --profile=demo`, chỉ `CINEMA_APP_ENV ∈ {development, test}`): **chỉ** catalog (4 phim, có 1 import TMDB nếu Q15), 2 rạp × 2 phòng, ghế (VIP + blocked), suất 7 ngày tới (publish qua `ShowtimePublisher` để có inventory đúng hợp đồng), price rules, combo, tài khoản admin/staff/customer A/B (mật khẩu từ env, không ghi repo). **Không** INSERT trực tiếp booking confirmed/payment/ticket/refund/outbox.
  - **`bin/demo-scenarios.php`** (mới): từ chối khi `CINEMA_APP_ENV=production` hoặc DB nằm trong danh sách cấm của migrator (tái dùng `bin/lib/migrate_safety.php`); tạo kịch bản **qua domain services + FakeGateway** (đúng các hàm M1–M5, cùng transaction/invariant như request thật): (1) `confirmed_booking` — `HoldService::create` → `BookingService::createFromHold` → `PaymentService::startAttempt('fake')` → IPN fake có chữ ký → `applyVerified` ⇒ booking confirmed + tickets + outbox (+ access token vì đơn demo này là guest); (2) `late_capture` — đơn pending bị `BookingService::cancelPending` rồi IPN fake success ⇒ `late_capture` review + `refunds.requested` (nhánh E5, test `testCaptureAfterCancelIsLateCapture` ở M2c); (3) `dead_outbox` — chạy outbox worker in-process với `FailingMailer` và chính sách backoff `[0]` chỉ cho phép trong dev/test cho tới khi message `dead`. **Idempotent:** mỗi kịch bản có marker cố định (email customer demo + mã suất demo + loại kịch bản); chạy lại ⇒ phát hiện đã có và in `exists`, không tạo thêm. Test: `testDemoScenariosRefuseProduction`, `testDemoScenariosIdempotentOnRerun` (2 lần ⇒ cùng số booking/payment/ticket/refund/outbox), `testDemoScenarioInvariantsHold` (tickets = items, review/refund đúng trạng thái).
  - README: yêu cầu, `.env` keys (không giá trị thật), `docker compose up -d --build`, migrate/seed, tài khoản demo, Mailpit URL, tunnel + cấu hình sandbox, chạy test (trỏ skill `run-tests`), worker/scheduler, backup/restore, giới hạn đã biết, mục "Triển khai production (chưa kiểm)". `THIRD-PARTY-NOTICES.md` đủ deps + TMDB.
- **M9b Browser + accessibility:** checklist `docs/acceptance/browser-checklist.md` chạy thật trên 1366px và 375px, bàn phím only, zoom 200%, screen reader label (NVDA hoặc kiểm accessibility tree DevTools): trang chủ, chi tiết, sơ đồ ghế (U01/U02), checkout, chờ thanh toán, Vé của tôi, guest view, check-in, mọi trang admin. Lighthouse accessibility ≥ 90 mỗi trang khách (ghi số). Sửa lỗi tìm thấy trong batch này.
- **M9c E2E + security checklist + cleanup:** kịch bản `docs/acceptance/e2e-demo.md` (khách guest → fake/VNPay/payOS/MoMo → email → QR → staff check-in → admin xem đơn/dashboard; nhánh late capture → refund có chứng từ); checklist bảo mật từ `architecture.md` mục 7 baseline + V-S1…P-S4 (mỗi dòng: biện pháp + test chứng minh); full suite 2 lần tất định; jsdom toàn bộ; dọn `TASKS.md` (không ⬜/🟡 không lý do), test residue DB (12 dòng id 3981–3992 nêu ở 5.2), untracked legacy scripts (hỏi người dùng giữ/xóa từng file); `HANDOFF.md` bản cuối.
- **Hoàn tất:** người dùng nghiệm thu E2E trực tiếp.

### M10 — Voucher/khuyến mãi (tùy chọn, chỉ khi Q6 đổi)

- Sửa `database-design.md` trước: `vouchers(id, code UQ, kind percent|fixed, value, max_discount_vnd, min_subtotal_vnd, valid_from/until, usage_limit, used_count, is_active)`, `booking_vouchers(booking_id UQ, voucher_id, discount_vnd)`; quy tắc phân bổ discount xuống `booking_items.discount_vnd` (dư làm tròn vào item cuối) để `final_price` không âm; `used_count` tăng dưới khóa voucher trong tx tạo booking, hoàn lại khi đơn expired/cancelled. Migration 011/012 (hoặc số kế tiếp chưa dùng). Test: hai đơn tranh lượt cuối, discount > subtotal, voucher hết hạn ở ranh, replay idempotent. 2 batch, chèn sau M7.

---

## 7. Bảng batch (tổng hợp)

| MS | Batch | Migration | Test chính |
|---|---|---|---|
| M0 | M0 | — | — |
| F1 | F1a, F1b, F1c, F1d | 008 (F1a) | F1a: H04, claim/complete/takeover/stale lease; F1b: A02 staff, audit; F1c: TokenVault, LogLeakTest; F1d: scheduler, suite tất định |
| M1 | M1a, M1b, M1c | — | B01–B04, A04, H05/H06, combo, jsdom checkout |
| M2 | M2a, M2b, M2c, M2d | 009 (M2a) | P01–P05, P07–P14, P16–P18, P21, R01; confirm cùng commit (ticket + access token + outbox); migration 009 up/down; production guard |
| M5 | M5a, M5b, M5c | — | E01–E04, A04 vé, guest link fragment + POST, log leak |
| M3 | M3a, M3b | — | P06, P05, P20 VNPay |
| M4 | M4a, M4b (payOS), M4c, M4d (MoMo) | thêm `'payos'` (M4a, số kế tiếp) | P06, P22, P23 payOS; P06, P19, P16 MoMo |
| M6 | M6a, M6b | — | T01, T02, A05, D04, `/configuration`, attribution |
| M7 | M7a, M7b, M7c, M7d | (010 nếu cần index) | R01–R08, dashboard, A02 |
| M8 | M8a, M8b | — | O01–O04, H07, race 5.4 |
| M9 | M9a, M9b, M9c | — | demo-scenarios idempotent/production guard, U01, U02, E2E, full suite |
| M10 | (tùy chọn) 2 batch | 011/012 (hoặc số kế tiếp) | voucher race |

**Tổng: 11 milestone bắt buộc (M0, F1, M1–M9), 32 batch** (F1 tách 2 → 4 batch; Q18: M4 thêm 2 batch MoMo); M10 tùy chọn +2. Migration dự kiến: 008 idempotency lease token (F1a), 009 provider fake + `ck_refunds_provider` (M2a), 010 index admin nếu cần (M7), provider `'payos'` (M4a, Q17 — số kế tiếp).

---

## Review Focus

Năm tình huống người dùng thật dễ gặp mà spec chỉ ngụ ý; mỗi dòng gắn test vào batch sở hữu:

1. **Khách đóng tab sau khi trả tiền trên cổng** — vé vẫn phát qua IPN/query, email vẫn tới, không phụ thuộc trang return. Test: `testConfirmWithoutReturnVisit` (M2b, fake), `testQueryRecoversWhenIpnBlocked` (M3b).
2. **Guest đặt vé rồi đăng nhập/đăng ký giữa chừng** — đơn và hold vẫn thuộc khách, không mất, không lộ cho session khác. Test: `testGuestBookingVisibleAfterLoginSameSession`, `testOtherGuestSessionCannotReadBooking` (M1b).
3. **Combo bị admin ngừng bán khi khách đang ở checkout** — tạo đơn 422 rõ ràng, không tạo đơn thiếu combo âm thầm; đơn đã tạo giữ snapshot giá cũ. Test: `testConcessionDeactivatedDuringCheckoutRejected`, `testConcessionPriceChangeKeepsSnapshot` (M1b, M7c).
4. **Đổi cổng thanh toán (vd VNPay → payOS/MoMo) sau khi cổng đầu treo** — bị chặn khi attempt cũ `pending/unknown`, cho phép sau khi provider xác nhận failed; không thu hai lần. Test: `testCannotSwitchProviderWhileUnknown` (M4b, mở rộng cho MoMo ở M4d), `testSwitchAllowedAfterVerifiedFailure` (M4b, M4d).
5. **Email tới trễ/không tới (Mailpit/SMTP lỗi)** — khách vẫn xem vé trong "Vé của tôi"/trang kết quả; admin thấy dead queue và gửi lại. Test: `testTicketsVisibleWhileOutboxDead` (M5b), `testResendCreatesNewMessage` (M7d).

---

## Self-review (đã chạy khi viết)

- **Spec coverage:** mỗi bước 0–13 r2 và mọi ID ca test mục 4 (A01–A05, D01–D04, U01–U02, H01–H10, B01–B04, P01–P21, R01–R08, E01–E04, T01–T02, O01–O04) đều có milestone sở hữu (bảng mục 3 + mục 7). P15 thuộc M2d/M3b (query cùng invariant IPN). D01–D03 đã có test hiện tại; D04 hoàn tất ở M6.
- **Tên thống nhất:** `BookingService`, `BookingExpiry`, `PaymentService::applyVerified`, `TicketIssuer`, `OutboxWriter`, `TokenVault`, `IdempotencyService`, `AuditLogger`, `RefundService` dùng nhất quán giữa các milestone.
- **Tỷ lệ:** roadmap không chứa code; chi tiết method/test name cụ thể để plan từng batch quyết định.
- **Delta r2 (sau Codex CHANGES_REQUIRED):** dependency đã rà lại — F1a (idempotency, migration 008) trước M1b/M2a; F1c (TokenVault, log hygiene) trước M2b/M3a/M4a/M5b/M6; F1d (scheduler) trước M1a đăng ký `expire-bookings`; M2b phát ticket + access token + outbox cùng commit, M5 chỉ giải mã; M5a là batch đầu tiên thêm `worker`/`mailpit`; M9a demo-scenarios dùng FakeGateway (M2) + FailingMailer (M5a). Migration đánh số lại: fake provider từ 008 → **009** vì 008 dành cho `idempotency_keys.lease_token`.
- **Chưa kiểm trong lượt này:** không chạy test/Docker/DB; trạng thái V/C dựa trên HANDOFF/TASKS + đọc source. Cần một full suite ở F1d để xác nhận lại baseline.
