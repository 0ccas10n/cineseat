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
