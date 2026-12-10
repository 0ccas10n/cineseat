# Requirements — cinema_booking

Tài liệu ghi lại các quyết định phạm vi dự án. Mọi thay đổi phải được cập nhật tại đây và thông báo cho người dùng.

> **Cập nhật 04/11/2026 (M0):** đích hoàn thành của dự án **không còn là "MVP nhỏ" ở mục 1**. Phạm vi hiện hành = `docs/integration-plan.md` r2 bước 0–13 + mục 4 ca test, theo các quyết định Q1–Q16 đã duyệt ở **mục 7**. Roadmap triển khai: `docs/plans/2026-11-04-full-project-completion-roadmap.md` (commit `b1ba07d`). Mục 1 giữ làm lịch sử; khi mục 1–5 mâu thuẫn với mục 7, **mục 7 thắng**.

---

## 1. Mục tiêu MVP (lịch sử — Phiên 1, đã bị thay thế bởi mục 7)

*Mục này là phạm vi chốt ở Phiên 1. Từ 04/11/2026, Q1 thay thế danh sách "ngoài phạm vi" bên dưới: thanh toán VNPay/MoMo sandbox, giá theo loại ghế (VIP), combo bắp nước và email xác nhận đã nằm **trong** phạm vi (xem mục 7). Đánh giá/bình luận phim, SMS, đa ngôn ngữ và realtime push vẫn ngoài phạm vi.*

Xây dựng web app đặt vé xem phim với đầy đủ luồng cơ bản:

1. Khách (chưa đăng nhập) xem được danh sách phim và lịch chiếu.
2. Khách đăng ký, đăng nhập.
3. Người dùng chọn suất chiếu, chọn ghế, đặt vé.
4. Thanh toán (mock).
5. Người dùng xem lại vé đã đặt.
6. Admin quản lý phim, phòng, suất chiếu, xem đặt vé.

**Ngoài phạm vi MVP (sẽ làm ở giai đoạn sau, hoặc không làm):**
- Thanh toán thật (VNPay, Momo, ngân hàng…).
- Ghế VIP / giá khác nhau theo loại ghế.
- Combo bắp nước.
- Đánh giá phim, bình luận.
- Email xác nhận, SMS.
- Đa ngôn ngữ (chỉ tiếng Việt).
- Realtime cập nhật sơ đồ ghế (polling đơn giản đủ dùng).

---

## 2. Công nghệ chốt

| Hạng mục | Lựa chọn | Lý do |
|---|---|---|
| Backend | **Laravel** (Q19, mục 7.1; plan `docs/plans/2026-11-23-laravel-full-migration-roadmap.md`). Đang chuyển: tới khi P1 bắt đầu, code vẫn là MVC tự viết | Lý do ban đầu chọn PHP thuần: đồ án, cần hiểu rõ MVC. Người dùng đổi sang Laravel đầy đủ ngày 23/11/2026. |
| Database | MySQL | Phổ biến, dễ chạy trong Docker. |
| Web server | Apache + mod_php | Đơn giản, dễ rewrite URL bằng .htaccess. |
| CSS | Bootstrap 5 | Tốc độ làm UI nhanh, nhiều component sẵn. |
| JS | jQuery + AJAX | Yêu cầu của người dùng; AJAX cho các thao tác không cần reload. |
| Môi trường | Docker Compose | Toàn bộ PHP + Apache + MySQL chạy trong container, không cài trên Windows. |
| Thanh toán | VNPay **sandbox** (cổng chính) + **payOS** (VietQR, tiền thật số nhỏ chỉ để demo — Q17) + **MoMo sandbox** (mở lại — Q18; **hoãn — Q20**); `fake` gateway chỉ cho dev/test/demo (bị chặn ở production) | Q2/D1, Q7, Q17, Q18 (mục 7). Ngoài ngoại lệ payOS của Q17, không nhận tiền thật. *(Phiên 1 chốt "mock" — bị thay thế 04/11/2026.)* |
| Phân quyền | RBAC qua bảng `roles` + `user_roles`: `customer`, `staff`, `admin`; khách vãng lai (guest) đặt vé bằng session | Q4/D4 (mục 7); schema thật ở `docs/database-design.md`. *(Phiên 1 chốt "User + Admin" — bị thay thế 04/11/2026.)* |
| Dependency PHP mới | `symfony/mailer`, `chillerlan/php-qrcode` (MIT); HTTP ra ngoài bằng `ext-curl`; mã hóa token bằng `ext-sodium` | Q8 (mục 7). Kiểm license/version tại batch dùng. |

---

## 3. Vai trò và quyền

Vai trò lưu ở bảng `roles` (mã `customer`, `staff`, `admin` — seed wave 1) và gán qua bảng nối `user_roles`; **bảng `users` không có cột `role`**. Route admin được `RoleMiddleware` bảo vệ (session → user active → role `admin` → CSRF cho mutation). Permission chi tiết theo role (`config/permissions.php`) và guard `/staff/*`, `/api/staff/*` sẽ thêm ở F1b (TASKS 13.2). *(Phiên 1 ghi "phân biệt bằng cột `role` trong `users`" — không khớp schema thật, đã sửa 04/11/2026.)*

### Khách vãng lai (guest, chưa đăng nhập)
- Xem danh sách phim, chi tiết phim, lịch chiếu; giữ ghế bằng session.
- Đặt vé bằng session + họ tên/email/điện thoại; thanh toán sandbox; sau khi đơn `confirmed` nhận email có link xem đơn có hạn (`booking_access_tokens`, purpose `view_booking`, token trong fragment `#token=`). (Q4/D4)

### Customer (người dùng đã đăng ký)
- Đăng ký, đăng nhập, đăng xuất.
- Mọi quyền của guest; đơn gắn `user_id` và xem trong "Vé của tôi" (`/account/bookings`). Đơn guest tạo trên cùng session trước khi đăng nhập vẫn thuộc khách đó (owner theo `session_id`, không theo email).

### Staff
- Đăng nhập; check-in vé bằng ô nhập/dán mã QR (máy quét USB đóng vai bàn phím), mỗi vé chỉ check-in một lần (Q12).
- Không có quyền admin, không có quyền refund (R06).

### Admin
- Quản lý phim (tay + import TMDB có preview), phòng và sơ đồ ghế, suất chiếu (phạm vi đã nghiệm thu ở mục 4.2–4.4).
- Quản lý quy tắc giá theo loại ghế và combo bắp nước ở mức tối thiểu (Q13).
- Xem danh sách/chi tiết đơn, payment review, sổ hoàn tiền bù trừ (request → approve → processing → succeeded/unknown/failed có chứng từ), dashboard doanh thu trừ refund đã hoàn, audit log, hàng đợi mail chết + gửi lại (Q3/D3).

---

## 4. Luồng nghiệp vụ chính

### 4.1. Đặt vé

Luồng hiện hành (04/11/2026, theo mục 7 và `integration-plan.md` r2):

```
Trang chủ
  → chọn phim
  → chọn suất chiếu
  → chọn ghế (sơ đồ, AJAX load trạng thái ghế; keyboard + mobile)
  → giữ ghế (hold 5 phút, tối đa 8 ghế — D2)
  → nhập thông tin liên hệ + chọn combo bắp nước
  → đơn pending_payment có đếm ngược (thanh toán tối đa 10 phút, trần 15 phút)
  → thanh toán VNPay sandbox / payOS VietQR / MoMo sandbox (fake chỉ ở dev/test — Q17, Q18)
  → trang kết quả đọc trạng thái từ DB (return URL không xác nhận thanh toán)
  → email (outbox) có link/QR
  → xem vé trong "Vé của tôi" (user) hoặc link guest
```

*Luồng Phiên 1 (xác nhận → thanh toán giả lập → "Đặt vé thành công") bị thay thế 04/11/2026 theo Q1/Q2/Q7.*

### 4.2. Quản lý phim (Admin)
```
Đăng nhập admin
  → dashboard
  → "Quản lý phim"
  → danh sách + nút Thêm/Sửa/Xoá
  → form thêm/sửa
  → lưu
```

Quyết định nghiệp vụ đã duyệt cho MVP (Task 5.2, 03/11/2026):

1. **"Xóa phim" = lưu trữ**: chuyển `status` sang `archived`, giữ bản ghi và mọi quan hệ (suất chiếu, vé). Không xóa cứng, không có luồng khôi phục trong MVP. `archived` chỉ được ghi qua luồng lưu trữ, không qua form sửa.
2. **Chặn lưu trữ khi phim còn bất kỳ suất `draft` hoặc `open`.** Suất `cancelled`/`closed`/`completed` không chặn.
3. **Title mới hoặc được sửa tối đa 200 ký tự** (bằng `showtimes.movie_title_snapshot`). Title cũ dài hơn 200 không bị tự cắt và vẫn giữ được khi sửa trường khác.
4. **Slug tự sinh khi tạo** từ title, duy nhất (dựa vào unique key của DB), **không đổi khi sửa tên**. Cho sửa title/duration của phim đã có suất; snapshot và tồn kho ghế của các suất đã tạo **không** được cập nhật theo.

Form MVP: title, original_title, overview, duration_minutes, release_date, age_rating, poster_path (đường dẫn `/…` hoặc URL http(s) có sẵn, không upload, không TMDB), status `draft`/`published`.

*Bổ sung 01/12/2026 (M6, plan `docs/plans/2026-12-01-m6-tmdb-importer.md`):* câu "không TMDB" chỉ là phạm vi của form MVP. Nhập từ TMDB là trang riêng `/admin/movies/import`: xem trước rồi xác nhận; phim mới luôn `draft`; TMDB thiếu thời lượng thì admin nhập; đồng bộ lại ghi đè trường TMDB có giá trị (kể cả chỗ sửa tay), không đổi `status`, `slug`, suất, giá, đơn; không tự ghép với phim nhập tay. Điều khoản TMDB cấm giữ dữ liệu quá 6 tháng: trang đánh dấu phim quá 150 ngày, đồng bộ lại bằng tay.

### 4.3. Quản lý suất chiếu (Admin) — phạm vi MVP đã duyệt (Task 5.4, 03/11/2026)

Người dùng duyệt nghiệm thu "CRUD suất chiếu" ở mức MVP như sau:

- Xem danh sách và chi tiết suất chiếu.
- Tạo suất ở trạng thái nháp (`draft`).
- Sửa suất nháp, có kiểm tra xung đột (`expected_updated_at`, sai thì 409 `stale_showtime`) và không ghi khi không có thay đổi (`unchanged`).
- Publish suất nháp (mở bán, tạo tồn kho ghế).
- Hủy suất nháp.
- **"Xóa" = hủy suất nháp**: chuyển sang `cancelled`, giữ bản ghi (xóa mềm). **Không** xóa cứng; **không** hủy hoặc gỡ suất đã mở bán (`open`) — nằm ngoài MVP.

Giới hạn được chấp nhận khi nghiệm thu (chấp nhận không có nghĩa đã kiểm chứng hay đã sửa):

1. Chưa kiểm form sửa trên trình duyệt thật sau bản sửa DATETIME(6).
2. Chưa kiểm race Update–Publish, Update–Cancel, Update–Update; stale mới kiểm tuần tự; chưa làm cleanup fault injection.
3. Full suite chưa chạy lại từ Phiên 39; toàn bộ Admin integration chưa chạy lại sau bản sửa.
4. Giữ contract BIGINT cũ: giao diện từ chối ID vượt `Number.MAX_SAFE_INTEGER`.
5. Mốc giờ sửa chỉ chính xác tới giây; dropdown phim/phòng chưa phân trang; phân trang offset có thể trùng hoặc sót dòng khi dữ liệu thay đổi.
6. Test JS cần jsdom cài ngoài repo, chạy qua `NODE_PATH`.

### 4.4. Quản lý phòng (Admin) — Task 5.3 batch 1 (04/11/2026, đang thực hiện)

> **Đính chính trạng thái (M0, 04/11/2026):** các cụm "đang thực hiện" và "chưa nghiệm thu" trong mục 4.4 là trạng thái **lúc viết**, nay đã lỗi thời. Task 5.3 **đã hoàn tất** (0 finding mở): batch 1 `807f02f`, batch 2 `84b3e4c`, fix `1a0bc51`; commit docs đóng task `d7f689f` đã vào `main`. Còn nợ kiểm trình duyệt thật và full suite (TASKS 13.8/13.9). Phạm vi và quyết định nghiệp vụ dưới đây giữ nguyên.

Phạm vi người dùng giao cho batch 1 (chưa nghiệm thu):

- Trang `/admin/rooms`: danh sách phân trang (mọi phòng, kể cả ngừng hoạt động), chi tiết (rạp, kích thước, số ghế, `layout_version`), tạo phòng, sửa mã/tên.
- Tạo phòng: chọn rạp đang hoạt động trong dropdown; nhập mã, tên, số hàng 1–26, số cột 1–30. Hệ thống tạo phòng (active, `layout_version` 1) và **đúng hàng × cột ghế loại `standard`** trong **một transaction**: hàng A–Z, mã ghế `<hàng><cột>` (A1 … Z30). Lỗi giữa chừng ⇒ rollback, không còn phòng hay ghế nào.
- Mã phòng duy nhất theo rạp (unique key `uq_rooms_cinema_code`, collation không phân biệt hoa thường); trùng ⇒ 409 `room_code_conflict`. Mã mới/được sửa: 1–32 ký tự chữ/số ASCII, `-`, `_`, bắt đầu bằng chữ/số; mã cũ khác dạng vẫn giữ được khi chỉ sửa tên. Tên 1–100 ký tự, không ký tự điều khiển.
- Sửa: chỉ `code`, `name`, có kiểm xung đột (`expected_updated_at`, sai ⇒ 409 `stale_room`) và `unchanged` khi không đổi gì. Không đổi rạp, kích thước, `layout_version`, `is_active`, ghế hay suất chiếu. Suất chiếu không chụp mã/tên phòng nên tên mới hiển thị ngay ở mọi suất của phòng.
- **Ngoài batch 1:** sửa kích thước/sơ đồ ghế, đổi loại ghế (VIP), khóa ghế, ngừng hoạt động/xóa phòng.

#### Task 5.3 batch 2 — sơ đồ ghế (người dùng duyệt 04/11/2026, chưa nghiệm thu)

*Đính chính M0: "chưa nghiệm thu" đã lỗi thời — batch 2 `84b3e4c` + fix `1a0bc51` thuộc Task 5.3 đã hoàn tất, đã vào `main` qua `d7f689f`.*

- Trong chi tiết phòng, nút "Xem sơ đồ ghế" mới tải lưới ghế (`GET /api/admin/rooms/seats?room_id=N`); mở chi tiết không tự tải.
- Admin chọn một lô ghế (tối đa 780 = 26 × 30) và làm **đúng một action** mỗi lần lưu (`POST /api/admin/rooms/seats/update`): đổi loại `standard` ↔ `vip`, khóa ghế (`seats.is_active = 0`) hoặc mở ghế.
- **VIP chỉ là metadata của ghế.** Đổi sang `vip` không yêu cầu quy tắc giá; giá VIP và bán vé VIP vẫn **ngoài MVP** (mục 1).
  - *Đính chính phạm vi 04/11/2026 (M0):* câu trên chỉ là phạm vi của Task 5.3 batch 2. Ở phạm vi toàn dự án (mục 7, Q1/Q13), giá VIP **nằm trong** phạm vi: `ShowtimePublisher` đã chốt giá theo `price_rules` (seed `vip`) khi publish; phần còn thiếu là admin quản lý quy tắc giá (TASKS 12.3).
- **Chỉ ảnh hưởng các lần publish sau.** `showtime_seats` của suất đã publish (kể cả đang mở bán) là snapshot, không bị sửa; khóa ghế khi phòng có suất `open` vẫn được phép.
- Stale token là `rooms.updated_at` (sai ⇒ 409 `stale_room`, không ghế nào đổi). Chỉ ghế khác trạng thái đích mới được ghi; có thay đổi ⇒ `rooms.updated_at` tăng một lần; không ghế nào đổi ⇒ `unchanged`, token giữ nguyên. `rooms.layout_version`, kích thước, mã/tên, `rooms.is_active` không đổi.
- Ghế không thuộc phòng, trùng id hoặc loại ghế ngoài allowlist ⇒ 422, từ chối cả lô. Mọi thay đổi trong một transaction.
- **Ngoài batch 2:** đổi kích thước/tọa độ ghế, thêm/xoá ghế, ngừng hoạt động/xóa phòng.

Giới hạn MVP được người dùng chấp nhận ngày 04/11/2026: API JSON trả ID dạng số và giao diện từ chối ID vượt `Number.MAX_SAFE_INTEGER`; backend PHP chỉ hỗ trợ ID trong miền `int`. Hỗ trợ toàn bộ `BIGINT UNSIGNED` cần đổi contract ID sang chuỗi ở một batch riêng.

---

## 5. Thực thể (schema thật, migration 001–007)

Nguồn sự thật: `docs/database-design.md` r2 (dictionary). 27 bảng nghiệp vụ, tên **số nhiều** đúng như migration đã áp:

| Nhóm | Bảng |
|---|---|
| Identity | `roles`, `users`, `user_roles`, `user_sessions` |
| Catalog | `movies`, `genres`, `movie_genres` |
| Rạp & lịch | `cinemas`, `rooms`, `seat_types`, `seats`, `showtimes`, `price_rules`, `showtime_seats` |
| Giữ ghế & đặt vé | `seat_holds`, `bookings`, `booking_items` (1 hàng = 1 ghế), `concessions`, `booking_concessions` |
| Thanh toán & hoàn tiền | `payment_transactions`, `payment_notifications`, `payment_reviews`, `refunds` |
| Vé & truy cập | `tickets`, `booking_access_tokens` |
| Vận hành | `idempotency_keys`, `audit_logs` |

Bảng kỹ thuật ngoài 27 bảng nghiệp vụ: `schema_migrations` (lịch sử migrator cũ, `cinema:baseline-mark` còn dùng) và bảng nền Laravel (`migrations`, `sessions`, `cache`, `cache_locks`, `jobs`, `failed_jobs`). Migration `2026_12_04_000005` đã xóa `outbox_messages` (thay bằng hàng đợi `jobs`), `auth_rate_limits` (thay bằng `RateLimiter` trên `cache`) và `job_batches` (không dùng).

*Danh sách dự kiến Phiên 1 dùng tên `booking_seats` và `payments`; tên thật là `booking_items` và `payment_transactions` (ánh xạ chi tiết ở `TASKS.md` Giai đoạn 3). Sửa 04/11/2026.* Mọi thay đổi schema tiếp theo: sửa `database-design.md` trước, rồi migration `{up,down}.sql` có version (dự kiến 008 `idempotency_keys.lease_token`, 009 provider `fake` + `ck_refunds_provider` — mục 7 Q7).

---

## 6. Ràng buộc kỹ thuật

- **Không cài PHP, Composer, XAMPP, Laragon trên Windows host.** Mọi thứ chạy trong container.
- ~~**Không dùng framework PHP** (Laravel, Symfony, CodeIgniter…). MVC tự viết.~~ *(Bị thay bởi Q19 ngày 23/11/2026.)* Framework là **Laravel**, dùng tính năng chuẩn (Eloquent, Blade, Auth, queue, scheduler) theo P1–P11 của plan Laravel. Không thêm framework PHP nào khác.
- **Bootstrap 5 qua CDN** trước; nếu cần custom nhiều, tạo file CSS riêng.
- **Git bắt buộc.** Mỗi task xong phải commit rõ ràng.

---

## 7. Phạm vi hoàn thành toàn dự án (duyệt 04/11/2026)

Nguồn: `docs/plans/2026-11-04-full-project-completion-roadmap.md` mục 0 (commit `b1ba07d`). Người dùng **đã duyệt** Q1–Q6, Q8–Q13, Q16; **duyệt có điều kiện** Q7, Q14, Q15 — điều kiện đã nằm trong nội dung các dòng tương ứng dưới đây. Mục này thay thế phạm vi "MVP nhỏ" ở mục 1 và hai plan nháp `docs/plans/2026-11-04-mvp-completion-roadmap.md`, `docs/plans/2026-11-04-m1-booking-pending-payment.md` (chỉ còn giá trị tham khảo).

### 7.1. Quyết định Q1–Q20

| # | Quyết định | Nội dung đã duyệt | Nếu đổi |
|---|---|---|---|
| Q1 | Định nghĩa "hoàn thành toàn bộ" | = `integration-plan.md` r2 bước 0–13 + mục 4 (ca A/D/U/H/B/P/R/E/T/O) + milestone nghiệm thu M9. Bước 14 (coupon, SSE, OAuth *(Q21: đăng nhập Google vào phạm vi)*, sweet box, auto scheduling, refund API tự động, hủy vé paid) **ngoài phạm vi**. Danh sách "ngoài MVP" của mục 1 (thanh toán thật, VIP giá, combo, email) bị **thay thế**. | Giữ MVP nhỏ ⇒ dùng lại roadmap cũ, bỏ M3–M7 |
| Q2 | D1 — mục tiêu nghiệm thu | Chỉ sandbox VNPay/MoMo; không nhận tiền thật; production chỉ là hướng dẫn tài liệu. *(Sửa bởi Q17 ngày 17/11/2026: MoMo hoãn; thêm payOS với ngoại lệ tiền thật số nhỏ. Q18 ngày 23/11/2026: mở lại MoMo sandbox.)* | Tiền thật cần merchant contract, quy trình đối soát có người phụ trách |
| Q3 | D3 — tiền muộn/hoàn tiền/hủy vé | Strict deadline; tiền sau hạn ⇒ `late_capture` review + refund bù trừ thủ công có admin duyệt; không hủy vé paid, không hủy suất có vé paid | Grace period/refund API tự động = thiết kế + test mới |
| Q4 | D4 — guest checkout | **Cho guest đặt vé** bằng session + họ tên/email/điện thoại; sau thanh toán gửi link xem đơn có hạn (`booking_access_tokens`, purpose `view_booking`). User đăng nhập thấy đơn trong "Vé của tôi". (Khác plan M1 nháp: bắt buộc login.) | Bắt buộc login ⇒ bỏ token view, M1/M5 nhỏ hơn |
| Q5 | Giao diện | Giữ Bootstrap 5 + CSS riêng hiện có, **không** sao chép Lumière (không phát sinh notice). Lumière chỉ để học bố cục | Thích nghi Lumière ⇒ thêm notice MIT vào `THIRD-PARTY-NOTICES.md` từng file |
| Q6 | Voucher/khuyến mãi | **Ngoài phạm vi** (r2 bước 14; `discount_vnd = 0` theo `database-design.md` mục 4). Có M10 tùy chọn nếu đề cương đồ án bắt buộc | Bắt buộc ⇒ duyệt M10 (schema mới `vouchers`, phân bổ discount) trước M9 |
| Q7 | Fake gateway cho dev/test/demo (**có điều kiện**) | Migration `2026_11_xx_009_payment_provider_fake` (008 dành cho idempotency lease ở F1a): (1) DROP + ADD `ck_payment_transactions_provider` thành `provider IN ('momo','vnpay','fake')`; (2) **thêm mới** `ck_refunds_provider CHECK (provider IN ('momo','vnpay','fake'))` — hiện `refunds.provider` chưa có CHECK — để late-capture/refund của fake nhất quán. Down: từ chối (SIGNAL) nếu `payment_transactions` **hoặc** `refunds` còn `provider='fake'`, rồi khôi phục CHECK cũ `('momo','vnpay')` và DROP `ck_refunds_provider`. Production: không đăng ký/chọn/gọi fake ở registry, route và allowlist `PaymentService` | Không có fake ⇒ demo phụ thuộc sandbox ngoài; test P-series chỉ chạy bằng golden vector |
| Q8 | Dependency Composer mới | `symfony/mailer` (SMTP, MIT) và `chillerlan/php-qrcode` (MIT) — kiểm license/version tại batch dùng, ghi `THIRD-PARTY-NOTICES.md`. HTTP ra ngoài dùng `ext-curl` (không Guzzle). Mã hóa token dùng `ext-sodium` sẵn trong PHP 8.4 | Tự viết SMTP/QR bị `architecture.md` cấm ("không tự viết mật mã/mailer") | *(Sửa bởi Q19/E8 ngày 23/11/2026: thêm `laravel/framework`; HTTP ra ngoài dùng Laravel HTTP client (Guzzle) thay `ext-curl` trực tiếp; mail qua Laravel Mail (bên dưới vẫn là Symfony Mailer); ghi notice ở P11.)*
| Q9 | Nhận IPN sandbox | Dev dùng tunnel HTTPS do người dùng tự dựng (cloudflared/ngrok) trỏ `127.0.0.1:8080`; credential sandbox qua `.env`, không gửi qua chat. Thiếu tunnel ⇒ nghiệm thu bằng query reconciliation + IPN fixture có chữ ký | Không có credential sandbox ⇒ M3/M4 dừng ở golden vector, ghi rõ "chưa RUN sandbox" |
| Q10 | Tiến trình nền | Cùng image `app`, chạy `bin/*.php`. **F1d** chỉ thêm `scheduler` (vòng 30 s; job đầu tiên `expire-holds`; M1/M2d đăng ký thêm `expire-bookings`, `reconcile-payments`). **M5a** mới thêm `worker` (outbox) và `mailpit` (profile `dev`) khi có consumer thật — không tạo service rỗng trước | Cron thủ công ⇒ demo phải chạy tay `bin/*` | *(Sửa bởi Q19/E7 ngày 23/11/2026, áp dụng từ P10: `scheduler` chạy `php artisan schedule:work`, `worker` chạy `php artisan queue:work` với queue `database` thay outbox.)* *(P8, 28/11/2026: phần `worker` và queue làm sớm ở P8 theo Q-P8-9; phần `scheduler` giữ mốc P10.)*
| Q11 | Thứ tự milestone | Làm Fulfillment (vé/QR/email/check-in, M5) **ngay sau** payment core với fake (M2), **trước** VNPay/MoMo — demo end-to-end không chờ credential. Lệch nhẹ khỏi integration-plan (11 sau 9–10) nhưng đúng phụ thuộc "11 ← 8" | Theo đúng 9 → 10 → 11 |
| Q12 | Check-in staff | Ô nhập/dán mã QR (máy quét USB đóng vai bàn phím); **không** thêm thư viện camera | Camera ⇒ thêm JS lib, cần HTTPS + quyền camera |
| Q13 | Quản trị giá & đồ ăn | Admin tối thiểu: price rules (list/tạo/ngừng) và concessions (list/tạo/sửa giá/ngừng bán). Không quản lý kho | Chỉ seed ⇒ demo VIP/combo cố định |
| Q14 | Dọn task tồn đọng (**có điều kiện**) | 2.2 ❌ (không cần base Controller); **3.4.4 và 3.4.5 ❌ "bị thay thế"** — giữ nguyên nội dung cũ, không đổi chữ rồi đánh ✅; thay bằng task Model + integration test theo consumer trong từng milestone (mapping ở roadmap mục 6, dòng "Models/test theo consumer" của M1, M2, M5, M7); 3.4.2 ❌ "bị thay thế" bởi M9a seed + `bin/demo-scenarios.php`; 3.1.5 → quyết định ở M8 (đề xuất: chấp nhận giới hạn + runbook, không code); Giai đoạn 6 "payments (mock)" ❌ thay bằng giai đoạn mới 8–13 | — |
| Q15 | TMDB (**có điều kiện**) | Phi thương mại. API read token từ env `CINEMA_TMDB_READ_TOKEN`, không ghi secret. URL ảnh dựng từ `GET /configuration` (`images.secure_base_url` + size có trong `poster_sizes`/`backdrop_sizes`), cache cấu hình 24 h — **không hardcode** host/size; hotlink, không tải ảnh về. Attribution đúng nguyên văn: **"This product uses the TMDB API but is not endorsed or certified by TMDB."** kèm **logo TMDB đã được phê duyệt** (lấy từ trang logo/attribution chính thức của TMDB, ghi nguồn trong `THIRD-PARTY-NOTICES.md`) trên trang `/about` (Credits), có link từ footer và từ màn import admin; không chỉ ghi chữ "TMDB" chung chung *(Bổ sung M6, 01/12/2026: `/about` in thêm câu của mục 3 Điều khoản API — "This application uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB." Đồ án demo được coi là phi thương mại; bán vé thật phải xin phép TMDB hoặc bỏ dữ liệu TMDB.)* | Tải ảnh về ⇒ cần upload policy + storage |
| Q16 | "Deployment" trong đồ án | Bản demo chạy local Docker (+ tunnel cho IPN). README có mục "Triển khai production (chưa kiểm)" chỉ là checklist | Triển khai VPS ⇒ milestone riêng (TLS, backup off-site) |
| Q17 | Cổng thanh toán (17/11/2026, sửa Q2) | **VNPay sandbox** là cổng chính (giữ Q2/Q9). Thêm **payOS** (khách quét VietQR, chuyển khoản ngân hàng) làm cổng thứ hai để demo quét QR. **MoMo hoãn** *(bị thay bởi Q18 ngày 23/11/2026 — MoMo mở lại)*: Task 9.7–9.8 không tính vào nghiệm thu cho tới khi người dùng mở lại. payOS dùng **tiền thật số nhỏ** chuyển vào tài khoản của chính người làm đồ án — ngoại lệ có chủ đích với Q2; không nhận tiền của khách thật, không bật cho người ngoài. **Chưa xác minh, phải kiểm trên tài liệu payOS trước M4a:** có môi trường test riêng không, có API refund không, điều kiện đăng ký tài khoản cá nhân. Cần migration thêm `'payos'` vào `ck_payment_transactions_provider` và `ck_refunds_provider`; `orderCode` của payOS là số ⇒ phải thiết kế ánh xạ với `merchant_ref`. Refund vẫn chỉ `requested` + xử lý thủ công (Q3). HTTP qua `ext-curl` (Q8), không thêm SDK khi chưa duyệt. Thứ tự: sau VNPay (M3). | Giữ MoMo ⇒ mở lại 9.7–9.8; bỏ payOS ⇒ bỏ 9.10–9.11 và quay về Q2 nguyên bản |
| Q18 | Đủ ba cổng thật (23/11/2026, sửa Q17; **bị Q20 sửa: MoMo hoãn**) | Nghiệm thu gồm **VNPay sandbox + payOS + MoMo sandbox**. Mở lại Task 9.7–9.8 thành **M4c–M4d** (MoMo One-Time/captureWallet sandbox, nội dung MoMo ở roadmap mục 6 M4). Thứ tự: M3 VNPay → M4a–M4b payOS → M4c–M4d MoMo; được đổi chỗ payOS ↔ MoMo khi một bên chờ credential/tài khoản (vẫn một writer). MoMo **chỉ sandbox**, không tiền thật (giữ Q2). Không cần migration provider: `'momo'` đã có trong `ck_payment_transactions_provider` và `ck_refunds_provider` (004/009). UI chọn cổng: M4b có VNPay/payOS, M4d thêm MoMo. Thiếu credential/tunnel ⇒ dừng ở golden vector, ghi rõ "chưa RUN MoMo sandbox" (Q9). | Hoãn lại MoMo ⇒ quay về Q17 |
| Q19 | Chuyển sang Laravel đầy đủ (23/11/2026, thay mục 2 "Backend", mục 6 "Không dùng framework"; sửa Q8, Q10) | Plan `docs/plans/2026-11-23-laravel-full-migration-roadmap.md` (thay plan strangler "chỉ vỏ HTTP"). Người dùng chọn **Laravel thật** (Eloquent, Blade, Auth, CSRF, validation, queue, scheduler) và **chuyển ngay**: đóng băng M3–M9, chuyển P1–P11, rồi làm tiếp M3–M9 trên Laravel. Duyệt **E1–E10**: **E1** session `database` driver của Laravel, giữ `user_sessions` làm bảng visitor (Laravel session lưu `visitor_id`, FK `seat_holds`/`bookings` không đổi); **E2** CSRF của Laravel (`_token`, `X-CSRF-TOKEN`), IPN/webhook ngoài CSRF; **E3** Laravel Auth session guard, cột mật khẩu `password_hash` (bcrypt hiện có dùng được), giữ khóa tài khoản `users.status`; **E4** Gate/Policy + `can:` đọc `config/cinema/permissions.php`; **E5** `RateLimiter` + cache `database`, `auth_rate_limits` để nguyên, ngừng dùng; **E6** baseline `schema:dump` từ 001–009, thay đổi mới là migration Laravel; **E7** queue `database` thay `outbox_messages`, dispatch trong `DB::transaction` cùng connection, M7d dùng `failed_jobs` + `queue:retry`; **E8** Laravel HTTP client (Guzzle) cho VNPay/payOS/MoMo/TMDB; **E9** giữ `TokenVault`, `PaymentGateway` contract, `chillerlan/php-qrcode`, quy tắc pricing; **E10** port test theo module, giữ assertion, test race chạy process thật, không `RefreshDatabase`. Chỉ thêm bảng framework (`sessions`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs`, `migrations`), không đổi bảng hiện có | Quay về PHP thuần ⇒ revert docs nếu chưa làm P1; sau P4 thì quay lại rất tốn kém |
| Q20 | Hoãn MoMo (29/11/2026, sửa Q18) | Nghiệm thu gồm **VNPay sandbox + payOS**. Task 9.7–9.8 (M4c–M4d) **hoãn**, không tính vào nghiệm thu cho tới khi người dùng mở lại; M4 còn M4a–M4b (payOS). Không đổi code hay migration: `'momo'` vẫn nằm trong hai CHECK provider và chưa có adapter. Các chỗ ghi "ba cổng" hoặc MoMo của Q18 hiểu theo Q20. | Mở lại MoMo ⇒ quay về Q18 |
| Q21 | Đăng nhập bằng Google (07/12/2026, sửa Q1 phần OAuth) | Plan `docs/plans/2026-12-07-google-sign-in.md`, người dùng duyệt D1–D7. **D1** không thêm dependency: OAuth 2.0 authorization code + PKCE qua Laravel HTTP client, danh tính lấy từ endpoint `userinfo` của Google. **D2** email đã có tài khoản mật khẩu ⇒ không tự liên kết, báo đăng nhập bằng mật khẩu (đăng ký hiện không xác minh email, tự liên kết mở đường chiếm tài khoản trước). **D3** chỉ nhận `email_verified === true`; tài khoản mới có `email_verified_at`, `password_hash = NULL`, vai trò `customer`. **D4** admin/staff không đăng nhập bằng Google. **D5** đăng nhập mật khẩu vào tài khoản chỉ có Google ⇒ "Email hoặc mật khẩu không đúng." **D6** env `CINEMA_GOOGLE_CLIENT_ID`, `CINEMA_GOOGLE_CLIENT_SECRET`, redirect `CINEMA_APP_URL` + `/auth/google/callback`; chưa cấu hình ⇒ nút ẩn, route 404. **D7** callback dùng bucket giới hạn `login`. Thêm cột `users.google_sub` (unique) bằng migration Laravel. Ngoài phạm vi: liên kết/hủy liên kết trong trang tài khoản, đặt mật khẩu cho tài khoản Google, One Tap, provider khác. | `laravel/socialite` thay D1; tự liên kết khi email Google đã xác minh (kèm vô hiệu mật khẩu cũ) thay D2 |
| Q22 | payOS ở production (11/12/2026, sửa Q17) | Người dùng chọn bật **payOS** trên web công khai cine-verse.app, thay cho đề xuất mở VNPay sandbox. Phải bật tay bằng `CINEMA_PAYOS_ALLOW_PRODUCTION=1`; vẫn giữ trần mỗi lượt; trang thanh toán báo rõ tiền thật và không có rạp thật. `fake` và `vnpay` vẫn bị chặn ở production. Hoàn tiền làm tay. | VNPay sandbox có công tắc demo (không mất tiền thật) |

D2 (hold 5 phút, thanh toán tối đa 10 phút, trần 15 phút, tối đa 8 ghế, đổi tập không gia hạn, còn ≥ 120 giây mới mở cổng) đã chốt từ 03/11/2026; Q2/Q3/Q4 chốt D1/D3/D4 — ghi tương ứng ở `docs/architecture.md` mục 9.

### 7.2. Định nghĩa "hoàn thành toàn bộ project"

Theo roadmap mục 1, dự án hoàn thành khi **tất cả** điều sau đúng và có bằng chứng chạy thật:

1. **Khách (guest hoặc user):** xem phim/suất → chọn ghế (keyboard + mobile) → giữ ghế → thông tin + combo → đơn chờ thanh toán có đếm ngược → VNPay sandbox, payOS VietQR hoặc MoMo sandbox (fake ở dev — Q17, Q18) → trang kết quả đọc từ DB → email (Mailpit) có link/QR → xem vé trong "Vé của tôi" hoặc link guest.
2. **Staff:** đăng nhập, nhập mã QR, check-in đúng một lần (E03), không có quyền admin/refund (R06).
3. **Admin:** phim (tay + import TMDB preview), phòng/sơ đồ ghế, suất, giá theo loại ghế (VIP), combo, đơn, payment reviews, refund bù trừ có chứng từ, dashboard doanh thu trừ refund đã hoàn, audit log, hàng đợi mail chết + resend.
4. **Đúng đắn:** mọi ca bắt buộc `integration-plan.md` mục 4 có test tự động (hoặc checklist thủ công có ghi kết quả với ca thuần UI/vận hành), chạy trên MySQL thật; full suite PHPUnit + jsdom pass.
5. **Vận hành:** worker/scheduler chạy trong compose, restart không mất việc (H07, E01, E02), backup → restore chạy được (O01), O02/O03 đạt, O04 có số đo.
6. **Tài liệu & demo:** README setup từ máy trắng, tài khoản demo đọc từ env, seed demo, kịch bản demo E2E, `THIRD-PARTY-NOTICES.md` đủ, không còn task dở dang mà không có lý do.

Ngoài phạm vi: bước 14 r2, voucher (trừ khi Q6 đổi và duyệt M10), tiền thật, triển khai VPS.

### 7.3. Hướng giao diện (Q5)

- **Bootstrap 5.3.3 qua CDN + CSS/JS riêng của dự án** (`public/assets/css/app.css`, `seat-map.css`; `public/assets/js/*.js`), layout chung `app/Views/layouts/main.php`. Mọi trang mới (checkout, chờ thanh toán, Vé của tôi, guest view, check-in staff, admin vận hành) dùng lại layout, lớp Bootstrap và component đang có (bảng/phân trang/form/thông báo lỗi kiểu `admin-*.js`, `textContent` thay vì `innerHTML` cho dữ liệu động, khóa nút khi đang gửi, `aria-live` cho kết quả) để **thống nhất với UI hiện tại**.
- Khi cần style riêng, thêm vào file CSS của dự án trong `public/assets/css/` (component tự viết), không thêm framework CSS/JS khác.
- **Không sao chép** HTML/CSS/JS hay asset của Lumière Cinema hoặc bất kỳ template/repo ngoài nào (vicinema, popcorn-palace, theme mua/tải). Lumière chỉ được xem để học bố cục; vì không sao chép nên không phát sinh notice MIT. Nếu sau này muốn thích nghi file cụ thể ⇒ phải kiểm tra license trước và thêm notice vào `THIRD-PARTY-NOTICES.md`.
- **Bổ sung 29/11/2026 (plan `docs/plans/2026-11-29-ui-refresh-web-admin.md`, người dùng duyệt D1–D8):** trang khách theme tối, quản trị/staff theme sáng với layout riêng `layouts/admin`; nạp thêm **Bootstrap JS** 5.3.3 và **Bootstrap Icons** 1.11.3 qua jsDelivr có SRI, font **Be Vietnam Pro** và **Barlow Condensed** qua Google Fonts (đổi từ Big Shoulders Display theo phương án dự phòng D3: dấu hỏi trông như dấu huyền ở cỡ 20–28 px). Đây là ngoại lệ duy nhất của câu "không thêm framework CSS/JS khác"; CSP ở TASKS 13.5 phải cho phép `cdn.jsdelivr.net`, `fonts.googleapis.com`, `fonts.gstatic.com`.
- Asset bên thứ ba duy nhất đã dự kiến là logo TMDB đã phê duyệt cho trang `/about` (Q15), ghi nguồn trong `THIRD-PARTY-NOTICES.md`.

### 7.4. Ánh xạ milestone → giai đoạn TASKS

*Số giai đoạn/task ở đây và các chỗ ghi "TASKS" trong tài liệu là của danh sách công việc nội bộ (`TASKS.md`), không nằm trong repo.*

| Milestone roadmap | Giai đoạn/Task trong `TASKS.md` |
|---|---|
| M0 (đồng bộ tài liệu) | 13.0 |
| F1a–F1d (idempotency, RBAC staff + audit, TokenVault + log hygiene, scheduler + suite safety) | 13.1–13.4 |
| M1a–M1c (booking, combo, guest owner) | 8.1–8.3 (+ 8.4 Models theo consumer) |
| M2a–M2d (payment core + fake + vé/outbox) | 9.1–9.4 (+ 9.9 Models theo consumer) |
| M5a–M5c (email worker, Vé của tôi/guest link/QR, check-in) | 10.1–10.3 (+ 10.4) |
| M3a–M3b (VNPay), M4a–M4b (payOS — Q17), M4c–M4d (MoMo — Q18) | 9.5–9.6, 9.10–9.11, 9.7–9.8 |
| M6a–M6b (TMDB) | 11.1–11.2 |
| M7a–M7d (admin vận hành, refund, giá/combo, audit/outbox) | 12.1–12.4 (+ 12.5) |
| M8a–M8b (hardening, vận hành) | 13.5–13.6 |
| M9a–M9c (nghiệm thu) | 13.7–13.9 |
| P0–P11 (chuyển sang Laravel đầy đủ — Q19) | 14.0–14.11 |

Thứ tự thực thi (critical path, không theo số giai đoạn): **M0 → F1 → M1 → M2 → M5 → P0–P11 (Laravel, Q19) → M3 → M4 → M7 → M8 → M9**; M6 chèn linh hoạt sau P11. P0 (chỉ docs) xong 23/11/2026; M3–M9 đóng băng tới khi P11 xong.
