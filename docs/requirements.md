# Requirements — MVP cinema_booking

Tài liệu ghi lại các quyết định phạm vi dự án. Mọi thay đổi phải được cập nhật tại đây và thông báo cho người dùng.

---

## 1. Mục tiêu MVP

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
| Backend | PHP thuần, MVC tự viết | Đồ án, cần hiểu rõ MVC, không dùng framework ẩn logic. |
| Database | MySQL | Phổ biến, dễ chạy trong Docker. |
| Web server | Apache + mod_php | Đơn giản, dễ rewrite URL bằng .htaccess. |
| CSS | Bootstrap 5 | Tốc độ làm UI nhanh, nhiều component sẵn. |
| JS | jQuery + AJAX | Yêu cầu của người dùng; AJAX cho các thao tác không cần reload. |
| Môi trường | Docker Compose | Toàn bộ PHP + Apache + MySQL chạy trong container, không cài trên Windows. |
| Thanh toán | Mock | Tránh rủi ro tích hợp, tập trung vào luồng. |
| Phân quyền | User + Admin | Đủ cho đồ án. |

---

## 3. Vai trò và quyền

### User (người dùng thường)
- Đăng ký, đăng nhập, đăng xuất.
- Xem danh sách phim, chi tiết phim, lịch chiếu.
- Đặt vé (chọn suất, chọn ghế, xác nhận, thanh toán mock).
- Xem "Vé của tôi".

### Admin
- Tất cả quyền của User.
- Quản lý phim (CRUD).
- Quản lý phòng và sơ đồ ghế (CRUD).
- Quản lý suất chiếu (CRUD) — phạm vi MVP đã duyệt ở mục 4.3.
- Xem danh sách đặt vé (không cần sửa).

**Phân biệt User/Admin bằng cột `role` trong bảng `users`.** Route admin có middleware kiểm tra role.

---

## 4. Luồng nghiệp vụ chính

### 4.1. Đặt vé
```
Trang chủ
  → chọn phim
  → chọn suất chiếu
  → chọn ghế (sơ đồ, AJAX load trạng thái ghế)
  → xác nhận
  → thanh toán mock
  → trang "Đặt vé thành công"
  → có thể xem trong "Vé của tôi"
```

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

### 4.3. Quản lý suất chiếu (Admin) — phạm vi MVP đã duyệt (Task 5.4, 03/11/2026)

Người dùng duyệt nghiệm thu "CRUD suất chiếu" ở mức MVP như sau:

- Xem danh sách và chi tiết suất chiếu.
- Tạo suất ở trạng thái nháp (`draft`).
- Sửa suất nháp, có kiểm tra xung đột (`expected_updated_at`, sai thì 409 `stale_showtime`) và không ghi khi không có thay đổi (`unchanged`).
- Publish suất nháp (mở bán, tạo tồn kho ghế).
- Hủy suất nháp.
- **"Xóa" = hủy suất nháp**: chuyển sang `cancelled`, giữ bản ghi (xóa mềm). **Không** xóa cứng; **không** hủy hoặc gỡ suất đã mở bán (`open`) — nằm ngoài MVP.

Giới hạn được chấp nhận khi nghiệm thu (chấp nhận không có nghĩa đã kiểm chứng hay đã sửa; chi tiết và nguồn bằng chứng ở `HANDOFF.md`, mục "Hồ sơ nghiệm thu MVP Task 5.4"):

1. Chưa kiểm form sửa trên trình duyệt thật sau bản sửa DATETIME(6).
2. Chưa kiểm race Update–Publish, Update–Cancel, Update–Update; stale mới kiểm tuần tự; chưa làm cleanup fault injection.
3. Full suite chưa chạy lại từ Phiên 39; toàn bộ Admin integration chưa chạy lại sau bản sửa.
4. Giữ contract BIGINT cũ: giao diện từ chối ID vượt `Number.MAX_SAFE_INTEGER`.
5. Mốc giờ sửa chỉ chính xác tới giây; dropdown phim/phòng chưa phân trang; phân trang offset có thể trùng hoặc sót dòng khi dữ liệu thay đổi.
6. Test JS cần jsdom cài ngoài repo, chạy qua `NODE_PATH`.

### 4.4. Quản lý phòng (Admin) — Task 5.3 batch 1 (04/11/2026, đang thực hiện)

Phạm vi người dùng giao cho batch 1 (chưa nghiệm thu):

- Trang `/admin/rooms`: danh sách phân trang (mọi phòng, kể cả ngừng hoạt động), chi tiết (rạp, kích thước, số ghế, `layout_version`), tạo phòng, sửa mã/tên.
- Tạo phòng: chọn rạp đang hoạt động trong dropdown; nhập mã, tên, số hàng 1–26, số cột 1–30. Hệ thống tạo phòng (active, `layout_version` 1) và **đúng hàng × cột ghế loại `standard`** trong **một transaction**: hàng A–Z, mã ghế `<hàng><cột>` (A1 … Z30). Lỗi giữa chừng ⇒ rollback, không còn phòng hay ghế nào.
- Mã phòng duy nhất theo rạp (unique key `uq_rooms_cinema_code`, collation không phân biệt hoa thường); trùng ⇒ 409 `room_code_conflict`. Mã mới/được sửa: 1–32 ký tự chữ/số ASCII, `-`, `_`, bắt đầu bằng chữ/số; mã cũ khác dạng vẫn giữ được khi chỉ sửa tên. Tên 1–100 ký tự, không ký tự điều khiển.
- Sửa: chỉ `code`, `name`, có kiểm xung đột (`expected_updated_at`, sai ⇒ 409 `stale_room`) và `unchanged` khi không đổi gì. Không đổi rạp, kích thước, `layout_version`, `is_active`, ghế hay suất chiếu. Suất chiếu không chụp mã/tên phòng nên tên mới hiển thị ngay ở mọi suất của phòng.
- **Ngoài batch 1:** sửa kích thước/sơ đồ ghế, đổi loại ghế (VIP), khóa ghế, ngừng hoạt động/xóa phòng.

#### Task 5.3 batch 2 — sơ đồ ghế (người dùng duyệt 04/11/2026, chưa nghiệm thu)

- Trong chi tiết phòng, nút "Xem sơ đồ ghế" mới tải lưới ghế (`GET /api/admin/rooms/seats?room_id=N`); mở chi tiết không tự tải.
- Admin chọn một lô ghế (tối đa 780 = 26 × 30) và làm **đúng một action** mỗi lần lưu (`POST /api/admin/rooms/seats/update`): đổi loại `standard` ↔ `vip`, khóa ghế (`seats.is_active = 0`) hoặc mở ghế.
- **VIP chỉ là metadata của ghế.** Đổi sang `vip` không yêu cầu quy tắc giá; giá VIP và bán vé VIP vẫn **ngoài MVP** (mục 1).
- **Chỉ ảnh hưởng các lần publish sau.** `showtime_seats` của suất đã publish (kể cả đang mở bán) là snapshot, không bị sửa; khóa ghế khi phòng có suất `open` vẫn được phép.
- Stale token là `rooms.updated_at` (sai ⇒ 409 `stale_room`, không ghế nào đổi). Chỉ ghế khác trạng thái đích mới được ghi; có thay đổi ⇒ `rooms.updated_at` tăng một lần; không ghế nào đổi ⇒ `unchanged`, token giữ nguyên. `rooms.layout_version`, kích thước, mã/tên, `rooms.is_active` không đổi.
- Ghế không thuộc phòng, trùng id hoặc loại ghế ngoài allowlist ⇒ 422, từ chối cả lô. Mọi thay đổi trong một transaction.
- **Ngoài batch 2:** đổi kích thước/tọa độ ghế, thêm/xoá ghế, ngừng hoạt động/xóa phòng.

Giới hạn MVP được người dùng chấp nhận ngày 04/11/2026: API JSON trả ID dạng số và giao diện từ chối ID vượt `Number.MAX_SAFE_INTEGER`; backend PHP chỉ hỗ trợ ID trong miền `int`. Hỗ trợ toàn bộ `BIGINT UNSIGNED` cần đổi contract ID sang chuỗi ở một batch riêng.

---

## 5. Thực thể dự kiến (chỉ tên, schema chi tiết sẽ làm ở giai đoạn 3)

- `users` — tài khoản (User, Admin)
- `movies` — phim
- `rooms` — phòng chiếu
- `seats` — ghế trong phòng
- `showtimes` — suất chiếu (phim + phòng + giờ)
- `bookings` — đơn đặt vé
- `booking_seats` — ghế trong từng đơn
- `payments` — thanh toán (mock)

**Lưu ý:** Danh sách trên là dự kiến ban đầu. Khi thiết kế schema chi tiết ở giai đoạn 3, có thể bổ sung hoặc điều chỉnh, và phải thông báo người dùng.

---

## 6. Ràng buộc kỹ thuật

- **Không cài PHP, Composer, XAMPP, Laragon trên Windows host.** Mọi thứ chạy trong container.
- **Không dùng framework PHP** (Laravel, Symfony, CodeIgniter…). MVC tự viết.
- **Bootstrap 5 qua CDN** trước; nếu cần custom nhiều, tạo file CSS riêng.
- **Git bắt buộc.** Mỗi task xong phải commit rõ ràng.
- **Tài liệu AGENTS.md, TASKS.md, HANDOFF.md phải được cập nhật** mỗi phiên.
