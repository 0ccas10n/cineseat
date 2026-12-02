# Hướng dẫn demo và nghiệm thu

Dành cho người chạy demo trên máy dev. Giả định đã làm xong phần "Cài lần đầu" và database ở [README](../../README.md).

## 1. Chuẩn bị mật khẩu demo

Thêm vào `.env` (không commit, không gửi cho ai) một mật khẩu **từ 12 ký tự**, khó đoán (admin và staff dùng chung, email cố định):

```
CINEMA_DEMO_PASSWORD=<mật khẩu demo>
```

Nạp vào container `app` (chỉ `app` nhận biến này):

```powershell
docker compose up -d --no-deps app
```

Thiếu hoặc ngắn hơn 12 ký tự thì `cinema:demo-seed` từ chối chạy, không ghi gì. Nếu một email demo đã được ai đó đăng ký với mật khẩu khác (hoặc bạn đổi mật khẩu demo sau lần seed đầu), lệnh dừng và báo lỗi thay vì cấp quyền cho tài khoản đó.

## 2. Nạp dữ liệu

Cả hai lệnh chỉ chạy khi `CINEMA_APP_ENV` đặt rõ là dev/development/test, và **phải truyền đúng tên database đang kết nối**
(mặc định `cinema_booking`). Chỉ thêm, chạy lại không nhân đôi, một database chỉ chạy một lượt cùng lúc. Lần seed bị ngắt
giữa chừng thì chạy lại để hoàn tất.

```powershell
docker compose exec app php artisan cinema:demo-seed --database=cinema_booking
```

```powershell
docker compose exec app php artisan cinema:demo-scenarios --database=cinema_booking
```

Sao lưu database dev trước khi nạp lần đầu (xem [runbook sao lưu](../runbooks/backup-restore.md)).

`demo-seed` tạo: 4 phim đã công bố, 2 rạp (`DEMO-Q1`, `DEMO-Q7`) mỗi rạp 2 phòng (hàng cuối là ghế VIP, mỗi phòng 1 ghế
bị khóa), suất 7 ngày kế tiếp (3 suất mỗi phòng mỗi ngày, đã mở bán), giá ghế thường/VIP theo rạp, 4 combo và 4 tài khoản.
Suất chỉ tính cho 7 ngày kể từ lần chạy; chạy lại để thêm các ngày sau.

## 3. Tài khoản demo

Mọi tài khoản dùng chung `CINEMA_DEMO_PASSWORD`.

| Email | Vai trò | Dùng để |
|---|---|---|
| `admin@demo.test` | admin | trang quản trị `/admin` |
| `staff@demo.test` | staff | soát vé `/staff/checkin` |
| `khach.a@demo.test` | khách | đặt vé, xem "Đơn của tôi" |
| `khach.b@demo.test` | khách | kiểm khách A không thấy đơn của B |

## 4. Kịch bản có sẵn (`demo-scenarios`)

Chạy qua service thật và cổng thanh toán giả; không ghi thẳng vào bảng đơn, thanh toán hay vé.

| Kịch bản | Kết quả | Xem ở đâu |
|---|---|---|
| `paid` | Khách A có đơn đã thanh toán: 2 ghế, 1 combo, mỗi ghế một vé có QR; thư xác nhận gửi tới Mailpit | `/account/bookings` (khách A); <http://localhost:8025> |
| `failed_mail` | Khách B có đơn đã thanh toán, thư xác nhận nằm ở `failed_jobs` | `/admin/failed-mails` (thử gửi lại) |
| `late_capture` | Khách A hủy đơn đang chờ thanh toán, cổng báo thu tiền muộn: đơn vẫn `cancelled`, có review mở và yêu cầu hoàn tiền | `/admin/payments` (review và hoàn tiền) |

Nếu worker lấy job thư trước khi lệnh kịp chuyển sang `failed_jobs`, dòng `failed_mail` báo `incomplete` và lệnh trả mã
lỗi; dừng `worker` (`docker compose stop worker`) rồi chạy lại lệnh, sau đó bật lại `worker`. Kịch bản chỉ được bỏ qua
(`skipped`) khi kết quả cuối của nó đã có. `demo-scenarios` cũng cần `CINEMA_DEMO_PASSWORD` như `demo-seed`.

Seed chỉ xếp lịch cho phòng `P1`, `P2` của hai rạp demo. Nếu một lần seed bị ngắt giữa lúc tạo và công bố suất, lần sau công
bố tiếp draft của phim demo ở đúng khung giờ seed; draft quản trị viên tự tạo cho phim demo ở đúng khung giờ đó cũng sẽ bị
công bố. Tương tự, seed nhận phòng theo mã `P1`/`P2` trong rạp demo, nên phòng quản trị viên tự tạo với đúng mã đó sẽ bị
cấu hình lại ghế và xếp lịch (giới hạn đã biết).

## 5. Thanh toán

- **Cổng giả (`fake`)**: bật mặc định ở dev, dùng để chạy toàn luồng không cần tài khoản ngoài.
- **VNPay sandbox** và **payOS (tiền thật số nhỏ)**: cấu hình và đăng ký IPN/webhook theo mục tương ứng ở README. Cả hai cần
  tunnel HTTPS để cổng gọi ngược về; payOS còn có đối soát chủ động mỗi 30 giây nên chạy được không cần tunnel.
  **Mở tunnel thì tắt cổng `fake`** (secret mặc định nằm trong repo) và đóng tunnel ngay sau khi thử.
- Kịch bản kiểm từng cổng: `docs/acceptance/e2e-demo.md`.

## 6. Sao lưu và khôi phục

Thủ công, theo [docs/runbooks/backup-restore.md](../runbooks/backup-restore.md). Phải giữ riêng `CINEMA_APP_KEYS` và
`APP_KEY` cùng file dump.

## 7. Giới hạn đã biết

- MoMo hoãn (Q20), chưa có adapter. Voucher/khuyến mãi, hủy vé đã thanh toán, đẩy realtime và đăng nhập OAuth ngoài phạm vi.
- Hoàn tiền chỉ ghi nhận `requested` và xử lý thủ công ngoài hệ thống; ứng dụng không gọi API hoàn tiền của cổng.
- payOS là tiền thật; mặc định chặn đơn trên `CINEMA_PAYOS_MAX_AMOUNT_VND` (10000 VND).
- Sao lưu chưa có lịch tự động, chưa đẩy ra ngoài máy, không khôi phục theo thời điểm.
- Production cần HTTPS ở reverse proxy; dự án chưa có hướng dẫn triển khai VPS.
- Dữ liệu demo nằm chung database dev với dữ liệu cũ; không có lệnh xóa dữ liệu demo.
