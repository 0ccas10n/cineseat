# Kiểm web dưới góc nhìn khách hàng — 04/12/2026

Bổ sung cho `2026-12-03-web-audit.md`: chỉ ghi điểm **mới** hoặc **làm rõ nguyên nhân**; điểm đã có ở bản 03/12 thì dẫn số mục (`#n`).

Kiểm trên stack dev `http://localhost:8080`, nhánh `feature/admin-redesign`, trình duyệt tích hợp. Vai đã đi thật: khách vãng lai, khách đã đăng ký (tài khoản test `audit1204@demo.test`, tạo trong lúc kiểm). Vai admin: **chưa đăng nhập thật được** (không đọc được mật khẩu demo trong `.env` ở lượt này) nên kết luận dựa vào code và dữ liệu DB.

## 1. Phân quyền: DB đã có, cái thiếu là trải nghiệm

### Hiện trạng

- DB **đã có** RBAC: bảng `roles` (`admin`, `staff`, `customer`) và `user_roles`; quyền chi tiết ở `config/cinema/permissions.php` (10 permission). Dev hiện có 2 admin, 2 staff, 7 khách.
- Chặn quyền **đúng**: khách gõ `/admin` nhận 403 "Không có quyền truy cập".
- **Không cần dựng lại database.** Vấn đề nằm ở giao diện và luồng đăng nhập.

### Vì sao admin đăng nhập xong "không thấy tính năng"

1. `LoginController::store` luôn `redirect('/')` (`app/Http/Controllers/Auth/LoginController.php:30`), không xét vai trò. Admin và staff bị đưa về trang chủ khách.
2. Header trang khách chỉ hiện link "Quản trị"/"Check-in" khi controller đặt cờ `admin_nav`/`staff_nav` (`resources/views/layouts/main.blade.php:33-38`). Cờ này **chỉ** được đặt ở các trang `/admin/*`, nên ở trang chủ admin chỉ thấy "Vé của tôi" và "Đăng xuất". Muốn vào quản trị phải tự gõ `/admin` (đã ghi sơ ở #9, đây là nguyên nhân gốc).
3. Header không hiện tên người dùng hay vai trò, nên không biết mình đang đăng nhập bằng tài khoản nào.
4. Không có cách cấp quyền staff/admin trên giao diện hay bằng lệnh: chỉ `cinema:demo-seed` (email cố định) hoặc sửa SQL tay. Không có trang quản lý người dùng.

> **Đã sửa 04/12 (chưa commit):** đề xuất 1–3 dưới đây và mục 2.1 — `LoginController` chuyển hướng theo vai trò hoặc về trang trước (`return_to` lấy từ Referer cùng origin), header `layouts/main` tính link theo Gate và hiện tên. Test: `tests/Feature/Auth/LoginRedirectTest.php`. Đề xuất 4 (`/admin/users`) chưa làm.

### Đề xuất sửa (nhỏ, không đụng schema)

1. Sau đăng nhập: admin → `/admin`, staff → `/staff/checkin`, khách → trang trước đó (xem mục 2.1) hoặc `/`.
2. Header trang khách tính link "Quản trị"/"Check-in" từ quyền của người dùng hiện tại (ví dụ view composer dùng `Permissions`), không dựa vào cờ của từng controller.
3. Hiện tên (và nhãn vai trò cho admin/staff) ở header, gom "Vé của tôi", "Quản trị", "Đăng xuất" vào menu tài khoản.
4. Thêm trang `/admin/users`: danh sách, tìm, gán/bỏ vai trò staff (admin không tự bỏ quyền của chính mình; ghi `audit_logs`). Nếu chưa kịp, ít nhất có lệnh `cinema:grant-role {email} {role}`.

## 2. Vấn đề mới khi đi như khách

### Mức cao

1. **Đăng nhập giữa chừng làm mất chỗ đang chọn.** Login luôn về `/`, không có "quay lại trang trước" (không dùng `redirect()->intended()`). Khách đang ở trang chọn ghế bấm Đăng nhập sẽ bị đưa về trang chủ và phải tìm lại phim, suất.
2. **Đăng ký xong không được đăng nhập luôn và không có thông báo thành công.** Form chuyển thẳng sang trang Đăng nhập trống, khách phải gõ lại email và mật khẩu, và không biết đăng ký đã thành công hay chưa.
3. **Đăng ký nhận số điện thoại `xyz`.** Cùng nguyên nhân #3 (chỉ kiểm độ dài), giờ đã xác nhận ở form đăng ký.

### Mức trung bình

4. **Không có trang tài khoản.** `/account` trả 404; chỉ có `/account/bookings`. Không đổi được tên, số điện thoại, mật khẩu (đã nêu ở mục 4 bản 03/12, nhắc lại vì khách thấy ngay khi đăng nhập).
5. **Phim "Đang chiếu" ghi ngày phát hành 11/12/2026 (tương lai) nhưng đã có suất hôm nay**, còn tab "Sắp chiếu" ghi 0. Khách sẽ thấy mâu thuẫn (#13 cùng nguồn dữ liệu demo).
6. **Trang chi tiết phim: ô suất chiếu hiện "2D vi"** — mã ngôn ngữ thô, nên đổi thành "Phụ đề Việt"/"Lồng tiếng".
7. **Trang "Giới thiệu" lặp hai câu ghi công TMDB gần như giống nhau** bằng tiếng Anh; không có thông tin liên hệ, địa chỉ rạp, chính sách hoàn/đổi vé.

### Mức thấp

8. Không có trang "Rạp" hay "Lịch chiếu" chung; muốn biết hôm nay chiếu gì phải mở từng phim.
9. Khách đăng nhập không thấy lời chào hay tên mình ở bất kỳ đâu.

## 3. Thứ tự đề xuất

1. Sửa luồng đăng nhập theo vai trò + header theo quyền + menu tài khoản (mục 1, 2.1, 2.2, 2.9). Nhỏ, ảnh hưởng demo nhiều nhất.
2. Kiểm định dạng số điện thoại ở cả đặt vé và đăng ký (#3).
3. Trang `/admin/users` gán vai trò staff.
4. Trang hồ sơ tài khoản (đổi tên, SĐT, mật khẩu).
5. Dọn dữ liệu demo (ngày phát hành, nhãn ngôn ngữ, trang Giới thiệu).

## 4. Chưa kiểm

- Đăng nhập thật bằng `admin@demo.test`/`staff@demo.test` (chỉ kiểm qua code và DB).
- Thanh toán, vé QR, check-in (đã có trong `e2e-demo.md` và bản 03/12).

Tài khoản test tạo trong lúc kiểm: `audit1204@demo.test` (vai khách, chưa có đơn).
