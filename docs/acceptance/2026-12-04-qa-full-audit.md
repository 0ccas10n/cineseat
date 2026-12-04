# Kiểm thử QA toàn diện — 04/12/2026

Bổ sung cho `2026-12-03-web-audit.md` (ký hiệu `W#n`) và `2026-12-04-customer-audit.md` (ký hiệu `C#n`). Bản này tập trung vào **luồng đặt vé, thanh toán, bảo mật và kiểm tra dữ liệu phía server**. Hai bản trước đã ghi phần giao diện, nên ở đây chỉ nhắc lại những mục đã kiểm lại.

- Môi trường: stack dev `http://localhost:8080`, nhánh `feature/admin-redesign` (working tree chưa commit).
- Cách kiểm: gọi HTTP bằng `curl`, mỗi vai một cookie jar riêng (khách vãng lai, admin `admin@demo.test`, staff `staff@demo.test`). Đọc DB để đối chiếu, chỉ đọc. Dùng trình duyệt tích hợp ở khổ 360px.
- Cổng thanh toán: dev chỉ bật payOS, và payOS không có sandbox. Vì vậy **không trả tiền thật**: chỉ tạo một link thanh toán, sau đó hủy đơn.

## 1. Bảng lỗi

| ID | Khu vực | Chức năng | Mức độ | Mô tả ngắn | Các bước tái hiện | Kết quả mong đợi | Kết quả thực tế | Bằng chứng | Đề xuất sửa |
|---|---|---|---|---|---|---|---|---|---|
| QA-01 | Admin | Suất chiếu | Trung bình | Suất đã mở bán thì không hủy được | Đọc `ShowtimeCanceller` | Admin hủy được suất bị sự cố (ví dụ máy chiếu hỏng). Đơn đã trả tiền chuyển sang hoàn tiền | Chỉ hủy được suất `draft` (`ShowtimeCanceller.php:86`). Suất `open` hoặc đã bán vé thì không có cách nào hủy | Code. Chưa gọi API thật để tránh ghi DB | Thêm luồng "hủy suất đã bán": khóa bán, tạo yêu cầu hoàn tiền cho từng đơn đã xác nhận, gửi email báo khách |
| QA-02 | Khách | Đặt vé, đăng ký | Trung bình | Số điện thoại không được kiểm định dạng (kiểm lại W#3, C#3) | `POST /api/bookings` với `contact[phone]=abc` | Bị từ chối với lỗi 422 | `201 Created`, đơn lưu SĐT `abc` | Response `{"ok":true,"outcome":"created",…}` | Kiểm `^0\d{9,10}$` ở `BookingService.php:388` và `AuthService.php:156` |
| QA-03 | Khách | Đăng ký | Trung bình | Chính sách mật khẩu yếu, thông báo trộn tiếng Anh | Đăng ký với mật khẩu `12345678` | Từ chối mật khẩu quá phổ biến. Thông báo viết toàn tiếng Việt | Chỉ kiểm độ dài ≥ 8. Không có giới hạn trên (bcrypt chỉ dùng 72 byte đầu). Không có ô nhập lại mật khẩu. Thông báo ghi "Password tối thiểu 8 ký tự" | `AuthService.php:149-151`. **Xác nhận qua code**: lúc thử thật, form đã bị rate limit chặn | Chặn danh sách mật khẩu phổ biến, giới hạn tối đa 72 byte, thêm ô xác nhận, viết lại thông báo bằng tiếng Việt |
| QA-04 | Khách | Tài khoản | Trung bình | Chưa có quên mật khẩu, đổi mật khẩu, hồ sơ (kiểm lại C#4) | Xem `routes/*.php` | Có các route `/password/*` và `/account` | Không có route nào cho các chức năng này | Danh sách route | Làm luồng đặt lại mật khẩu qua email (Mailpit có sẵn) và trang hồ sơ |
| QA-05 | Khách | Tìm phim | Trung bình | Không tìm kiếm hay lọc được phim (kiểm lại W, mục 4) | Mở `/?q=conan` | Lọc được theo tên, thể loại, ngày | Tham số bị bỏ qua, trang không có ô tìm kiếm | `grep name="q"` trả 0 | Thêm ô tìm kiếm theo tên (có và không dấu) và bộ lọc theo ngày |
| QA-06 | Admin | Bắp nước | Thấp | Tạo được món giá 0 đ | `POST /api/admin/concessions` với `price_vnd=0` | Giá phải ≥ 1.000 đ, hoặc hỏi xác nhận trước khi tạo món miễn phí | `201`, tạo `concession_id=9`. Giá âm, chữ và số quá lớn thì bị chặn đúng | Response `{"ok":true,"outcome":"created","concession_id":9}` | Đặt giá tối thiểu > 0 trong `ConcessionCreateRequest`/`UpdateRequest` |
| QA-07 | Khách | Sơ đồ ghế, a11y | Thấp | Ghế bị chặn được đọc là "0 đồng" | Đọc cây accessibility ở `/showtimes/seats?showtime_id=37` | "Ghế A5, bị chặn, không thể chọn" | "Hàng A, ghế A5, Ghế thường, **0 đồng**, Bị chặn…" | `read_page` ref_1037 | Bỏ phần giá trong nhãn khi ghế ở trạng thái `blocked` |
| QA-08 | Khách | Trang chủ | Thấp | Thể loại trộn tiếng Anh | Mở trang chủ | Toàn bộ tiếng Việt | "Phim Bí Ẩn · Phim Hoạt Hình · **Science Fiction**" | Accessibility ref_17 | Map thể loại TMDB sang tiếng Việt, hoặc nhập TMDB với `language=vi-VN` |
| QA-09 | Hệ thống | Bảo mật | Thấp | Header lộ phiên bản phần mềm | `curl -D - /` | Không lộ phiên bản | `Server: Apache/2.4.71 (Debian)` và `X-Powered-By: PHP/8.4.28` | Response header | `ServerTokens Prod`, `ServerSignature Off`, `expose_php = Off` |
| QA-10 | Staff | Check-in | Thấp | Gửi mã rỗng nhận lỗi "không tìm thấy vé" | `POST /api/staff/checkins` với `token=` | 422 kèm báo "Chưa nhập mã" | `404 {"result":"ticket_not_found"}` | Response | Kiểm chuỗi rỗng trước khi tra vé |
| QA-11 | Khách | Header | Thấp | Header chỉ ghi "Đang đăng nhập", không có tên | Đăng nhập rồi mở trang chủ | Hiện tên hoặc email | Nhãn chung chung "Đang đăng nhập" | Accessibility ref_5 | Nghi ngờ do phiên trong pane là tài khoản chưa có tên. **Cần xác minh** với tài khoản có `full_name` |
| QA-12 | Khách | Thanh toán | Nghi ngờ, cần xác minh | Đơn lớn có thể bị payOS từ chối | `.env`: `CINEMA_PAYMENT_PROVIDERS=payos`, `CINEMA_PAYOS_MAX_AMOUNT_VND=500000` | Đơn nào cũng thanh toán được | Trần đã nâng từ 100.000 lên 500.000 (W#1). Đơn trên 500.000 đ (khoảng 5 ghế VIP) vẫn sẽ bị từ chối, và thông báo lỗi chung chung (W#2) | Cấu hình. Chưa thử đơn trên 500.000 đ | Bật VNPay sandbox làm cổng thứ hai, báo rõ lý do khi vượt trần |

> **Đã sửa 04/12 (chưa commit):**
> - **QA-02:** `App\Support\PhoneNumber` nhận `0`/`+84` kèm số di động (3/5/7/8/9 + 8 số) hoặc số cố định (2 + 9 số), cho phép dấu cách, chấm và gạch. Đăng ký và đặt vé dùng chung helper này. SĐT cũ trong hồ sơ không bị chặn khi đặt vé; chỉ kiểm số khách vừa nhập.
> - **QA-06:** giữ món 0 đ vì test `testFreeItemAllowed…` cố ý cho phép (ví dụ nước lọc miễn phí). Form admin bắt bấm lần hai để xác nhận giá 0 đ, không dùng `window.confirm` theo quy ước của trang.
> - Test: `tests/Unit/Support/PhoneNumberTest.php`, `AuthControllerIntegrationTest::testMalformedPhoneIsRejectedOnItsField`, `BookingApiTest::testGuestCreateWithMalformedPhoneIs422`, và 2 ca trong `AdminConcessionsPageTest.mjs`.

Các lỗi còn mở từ hai bản trước mà lượt này không kiểm lại: W#4–W#8, W#10–W#14, C#2, C#5–C#7.

## 2. Tóm tắt

| Mức độ | Số lỗi mới hoặc kiểm lại trong bản này |
|---|---|
| Nghiêm trọng | 0 |
| Cao | 0 |
| Trung bình | 5 (QA-01 đến QA-05) |
| Thấp | 6 (QA-06 đến QA-11) |
| Nghi ngờ | 1 (QA-12) |

**Đánh giá chung: 7,5/10.** Phần lõi nghiệp vụ (giữ ghế, chống bán trùng, tính tiền phía server, phân quyền, chống IDOR) chắc chắn, có thể demo. Điểm bị trừ chủ yếu do thiếu tính năng mà khách quen có ở rạp thật: tìm phim, quên mật khẩu, hồ sơ, hủy suất. Kiểm tra dữ liệu đầu vào còn vài chỗ lỏng (SĐT, mật khẩu).

## 3. Năm lỗi cần sửa gấp

1. **QA-12 / W#1–2 (cổng thanh toán):** nếu đơn bị từ chối giữa buổi demo thì luồng chính hỏng. Bật VNPay sandbox hoặc chỉ demo đơn nhỏ.
2. **QA-02 (SĐT):** sửa trong 5 phút, và người chấm rất hay thử nhập chữ vào ô số điện thoại.
3. **QA-03 (mật khẩu):** dễ bị hỏi trong phần bảo mật. Thông báo đang trộn tiếng Anh.
4. **QA-01 (hủy suất đã bán):** câu hỏi nghiệp vụ hay gặp: "rạp hỏng máy thì xử lý vé đã bán thế nào?".
5. **QA-04 (quên mật khẩu):** tính năng cơ bản mà khách nào cũng tìm.

## 4. Những điểm làm tốt (đã kiểm bằng request thật)

- **Không bán trùng ghế:** 10 phiên cùng lúc giữ ghế A7 và A8, chỉ 1 phiên nhận `201`, 9 phiên còn lại nhận `409 seats_unavailable`. Hai phiên tranh ghế A6 cũng chỉ một phiên thắng.
- **Giá tính ở server:** gửi thêm `price_vnd=1` thì nhận `400 forbidden_field`. Tổng tiền 2 ghế × 90.000 cộng 2 bắp × 45.000 ra 270.000 đ, đúng.
- **Kiểm tra dữ liệu giữ ghế và đặt vé:** chặn ghế của phòng khác, ID âm hoặc dạng chữ, ID trùng trong một request, 12 ghế một lần, suất đã bắt đầu (`409 showtime_not_on_sale`), số lượng bắp âm hoặc 99.999, món không tồn tại, email sai, tên chỉ có khoảng trắng.
- **Bấm "Thanh toán" liên tục:** 6 request song song, mỗi request một Idempotency-Key, chỉ tạo **1** lượt thanh toán. 5 request còn lại nhận `409 attempt_in_progress`.
- **Hủy đơn khi đang thanh toán:** đơn chuyển `cancelled`, lượt payOS chuyển `expired` (link bị hủy ở payOS), 2 ghế trở về `available`. Có xử lý `late_capture` cho trường hợp khách trả tiền sau khi đơn đã hủy.
- **Trang kết quả thanh toán không tin tham số URL:** thêm `status=PAID` vào URL không làm đơn thành "đã thanh toán". Trang lấy trạng thái từ API.
- **Chống IDOR:** phiên khác không xem hay hủy được đơn của người khác, kể cả khi biết mã đơn và email (đều nhận 404). `/account/bookings/show` chưa đăng nhập thì chuyển về `/login`.
- **Phân quyền:** khách và người chưa đăng nhập gọi `/api/admin/*` nhận 401. Staff nhận 403 ở trang và API admin nhưng vào được `/staff/checkin`. Khách gọi API check-in nhận 401.
- **CSRF:** thiếu token thì nhận `403 invalid_csrf`.
- **Đăng nhập:** thử SQL injection nhận 422. Sai 5 lần với cùng email thì bị khóa (`429`). Đăng ký cũng có rate limit. Không lộ email đã tồn tại khi đăng nhập.
- **Header bảo mật:** có CSP, `X-Frame-Options: DENY`, `nosniff` và `Referrer-Policy`. Cookie phiên có `HttpOnly` và `SameSite=Lax`. Trang có `Cache-Control: no-store`, nên đăng xuất rồi bấm Back không xem lại được dữ liệu từ cache. `GET /logout` chỉ hiện trang xác nhận, không đăng xuất qua link.
- **XSS:** tên `<script>alert(1)</script>` được lưu nguyên nhưng không chạy ở trang admin. Không có `innerHTML` nào nhận dữ liệu người dùng trong `public/assets/js`. localStorage và sessionStorage trống, không chứa token.
- **Không lộ file nhạy cảm:** `/.env` và `/.git/config` trả 403; `composer.json`, log và `vendor/` trả 404.
- **Admin chặn dữ liệu sai:** suất trùng giờ cùng phòng (`409 room_busy`), suất trong quá khứ, giờ đóng bán trước giờ mở hoặc sau giờ chiếu, thời gian dọn phòng âm, giá vé âm, quy tắc giá có ngày kết thúc trước ngày bắt đầu (`invalid_validity`), giá bắp âm hoặc quá lớn.
- **Hiệu năng (dev, bind mount):** trang chủ 0,55 s, chi tiết phim 0,40 s, sơ đồ ghế 0,65 s, API ghế 0,32 s, dashboard admin 0,47 s.
- **Mobile 360px:** không tràn ngang, không ảnh vỡ, ảnh nào cũng có `alt`, console không có lỗi.

## 5. Góp ý UX và tính năng

- Đặt mã đơn ngắn (ví dụ `CB-7K3Q9`) để khách đọc và nhân viên gõ ở quầy (W#7).
- Ở trang chọn ghế, khi bị `seats_unavailable` thì nêu rõ ghế nào vừa có người lấy. API đã trả `seat_ids`, chỉ cần hiện ra.
- Trang chủ nên có thanh chọn ngày và rạp, kiểu "Lịch chiếu hôm nay", để khách không phải mở từng phim.
- Trên mobile, sơ đồ mở ở mức 69% nên ghế rất nhỏ. Nên mặc định phóng to theo vùng giữa màn hình.
- Ghi rõ chính sách hủy và đổi vé ở bước thanh toán.

## 6. Chưa kiểm được và lý do

| Phần | Lý do |
|---|---|
| Thanh toán thành công, email xác nhận, vé QR, check-in vé thật | payOS không có sandbox nên cần chuyển tiền thật; dev chưa bật VNPay sandbox hay `fake`. Bản `e2e-demo.md` đã có kết quả demo trước đó |
| Thanh toán thất bại do cổng, đóng tab giữa chừng | Cần cổng test. Đã kiểm hủy đơn khi đang có link thanh toán |
| Đồng hồ đếm ngược trên giao diện, nút Back trong luồng đặt | Chỉ kiểm phía server: lượt giữ ghế hết hạn sau 5 phút, ghế được nhả đúng |
| Mã giảm giá | Ngoài phạm vi (Q6), chưa làm |
| Kiểm tra tuổi T16/T18 | Nhãn tuổi chỉ dùng để hiển thị (`MoviePresenter`, movie card). Luồng đặt vé (`BookingService`, `checkout`) không có bước xác nhận tuổi. **Nghi ngờ là thiếu**, cần xác minh trên giao diện |
| Submit form CRUD admin qua giao diện, upload ảnh | Chỉ thử qua API. Không có upload ảnh (poster lấy từ TMDB) |
| Báo cáo doanh thu có khớp đơn thật | Cần có đơn đã thanh toán trong khoảng thời gian kiểm |
| Khóa tài khoản người dùng | Không có trang quản lý người dùng (C, mục 1) |
| Firefox, Safari, Edge, mạng 3G, tablet 768px, màn 1920px | Môi trường chỉ có trình duyệt tích hợp (Chromium) |

## 7. Dữ liệu test để lại trên dev

- Đơn `5c94f889…` (suất 37, ghế E6 và E7, tên chứa `<script>`) đã hủy, ghế đã nhả. Lượt payOS #46 ở trạng thái `expired`.
- Món bắp nước `concession_id=9` (SKU `QA-NEG-12151`) được tạo ở ca QA-06, đã đổi tên thành "QA test (tắt)" và tắt (`is_active=0`). Không xóa vì dự án dùng xóa mềm.
- Một số lượt giữ ghế test trên suất 37 đã tự hết hạn.
