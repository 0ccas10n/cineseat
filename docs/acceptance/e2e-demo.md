# Kịch bản E2E nghiệm thu

Chạy trên stack dev (`http://localhost:8080`, thư dev `http://localhost:8025`) sau khi nạp dữ liệu theo
[demo-guide.md](demo-guide.md). Mỗi bước ghi kết quả mong đợi; đánh dấu đạt/không đạt vào cột cuối khi chạy.
Các bước **[Người dùng]** cần thao tác thanh toán thật hoặc sandbox ngoài, agent không làm thay.

## A. Khách vãng lai, cổng giả

| # | Bước | Mong đợi | Kết quả |
|---|---|---|---|
| A1 | Mở `/`, chọn một phim, vào trang suất | Có 4 phim demo; mỗi phim hiện suất 7 ngày kế tiếp | Đạt |
| A2 | Mở sơ đồ ghế của một suất, Tab vào lưới rồi dùng mũi tên | Một điểm dừng Tab cho cả lưới; mũi tên đổi ghế, ghế khóa bị bỏ qua | Đạt |
| A3 | Chọn 2 ghế kề nhau, bấm "Giữ ghế" | Báo đang giữ, có đếm ngược theo giờ máy chủ | Đạt |
| A4 | Bấm "Tiếp tục thanh toán", chọn một combo, nhập tên và email, đặt vé | Ra mã đơn và đếm ngược thanh toán | Đạt |
| A5 | Thanh toán bằng cổng giả (thành công) | Trang trạng thái báo "Đặt vé thành công"; khách vãng lai xem vé và QR qua link trong thư (A6, A7) | Đạt |
| A6 | Mở Mailpit | Có thư xác nhận kèm link xem đơn | Đạt |
| A7 | Mở link xem đơn trong thư (khác trình duyệt hoặc cửa sổ ẩn danh) | Thấy đơn và QR; đổi mã đơn trên URL không mở được đơn khác | Đạt |

## B. Khách có tài khoản

| # | Bước | Mong đợi | Kết quả |
|---|---|---|---|
| B1 | Đăng nhập `khach.a@demo.test` | Vào được; menu có "Đơn của tôi" | Đạt |
| B2 | Mở `/account/bookings` | Có đơn `paid` mẫu và đơn bị hủy; không có đơn của khách B | Đạt |
| B3 | Mở chi tiết đơn đã thanh toán | 2 vé, mỗi ghế một QR, combo đúng | Đạt |
| B4 | Đăng nhập `khach.b@demo.test` ở cửa sổ ẩn danh, dán URL chi tiết đơn của khách A | Báo không tìm thấy | Đạt |
| B5 | Giữ ghế khi chưa đăng nhập rồi đăng nhập | Lượt giữ vẫn thuộc về bạn | Đạt |

## C. Nhân viên soát vé

| # | Bước | Mong đợi | Kết quả |
|---|---|---|---|
| C1 | Đăng nhập `staff@demo.test`, mở `/staff/checkin` | Có trang soát vé; khách không vào được trang này | Đạt |
| C2a | Quét hoặc dán mã QR của vé demo (suất ngày mai trở đi) | Báo ngoài khung check-in (chỉ mở từ 60 phút trước giờ chiếu) và cho biết giờ mở | Đạt |
| C2b | Làm bước D2 trước: tạo và công bố một suất bắt đầu sau khoảng 30 đến 50 phút, mua vé suất đó, rồi quét mã QR | Check-in thành công | Đạt |
| C3 | Quét lại đúng mã ở C2b | Báo đã check-in | Đạt |
| C4 | Nhập mã QR sai | Báo mã không hợp lệ | Đạt |

## D. Quản trị

| # | Bước | Mong đợi | Kết quả |
|---|---|---|---|
| D1 | Đăng nhập `admin@demo.test`, mở `/admin` | Bảng điều khiển có số liệu và số thư lỗi | Đạt |
| D2 | `/admin/showtimes`: tạo suất mới rồi công bố | Suất xuất hiện ở trang khách; chồng giờ cùng phòng bị chặn | Đạt |
| D3 | `/admin/price-rules`, `/admin/concessions`: thêm một quy tắc giá và một combo | Giá mới áp dụng cho suất được công bố sau đó | Đạt |
| D4 | `/admin/failed-mails`: thử gửi lại thư lỗi của khách B | Thư tới Mailpit, dòng lỗi biến mất | Đạt |
| D5 | `/admin/payments`: mở review thu tiền muộn | Thấy đơn hủy, review `open` và yêu cầu hoàn `requested`; ghi nhận hoàn tiền theo chứng từ | Đạt |
| D6 | `/admin/audit-logs` | Có nhật ký của thao tác hoàn tiền ở D5 và check-in ở C2b (các thao tác tạo suất, giá, combo và gửi lại thư không ghi nhật ký); không lộ mật khẩu hay mã QR | Đạt |
| D7 | Đăng nhập bằng khách rồi mở `/admin` | Bị từ chối | Đạt |

## E. Cổng thật **[Người dùng]**

Cần `.env` đã cấu hình (xem README) và tunnel HTTPS đang mở. Mở tunnel thì tắt cổng `fake`, và đóng tunnel ngay sau khi thử.

| # | Bước | Mong đợi | Kết quả |
|---|---|---|---|
| E1 | VNPay sandbox: đặt vé, chọn VNPay, thanh toán bằng thẻ thử của VNPay | IPN về, đơn chuyển đã thanh toán, có vé và thư | Bỏ qua: VNPay sandbox lỗi phía cổng |
| E2 | VNPay sandbox: hủy ở trang cổng | Đơn vẫn chờ thanh toán rồi hết hạn; ghế được nhả | Bỏ qua: VNPay sandbox lỗi phía cổng |
| E3 | payOS **(tiền thật, tối đa `CINEMA_PAYOS_MAX_AMOUNT_VND`, mặc định 10.000 VND)**: giá ghế demo 80.000 VND trở lên vượt trần, nên trước đó tạo quy tắc giá thấp với **mức ưu tiên lớn hơn 10** (quy tắc demo dùng 10) rồi tạo suất mới theo mục payOS của README, và kiểm tổng đơn không vượt trần trước khi chọn payOS; đặt vé suất đó, quét VietQR, chuyển khoản | Đối soát hoặc webhook xác nhận; đơn đã thanh toán | Đạt: 5.000 VND, đơn đã phát vé (03/12/2026) |
| E4 | Đóng tunnel, bật lại `fake` nếu cần | Cổng thật không còn nhận IPN từ ngoài | Đạt |

Khoản đã dùng để phát vé không hoàn được qua `/admin/payments`; tiền thật ở E3 về tài khoản liên kết payOS, muốn lấy lại thì tự chuyển khoản ngoài hệ thống. Trần `CINEMA_PAYOS_MAX_AMOUNT_VND` có thể nâng (ví dụ `100000000`) để mua suất giá thường.

## F. Dọn sau demo

- Dữ liệu demo giữ nguyên trong database dev; không có lệnh xóa. Muốn bắt đầu lại từ đầu thì khôi phục bản sao lưu ở
  `../cinema_booking_backups`.
- Tắt tunnel, gỡ credential cổng thật khỏi `.env` nếu không dùng nữa.
