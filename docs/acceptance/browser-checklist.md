# Checklist trình duyệt và accessibility (M9b, TASKS 13.8)

Chạy ngày 02/12/2026 trên stack diễn tập dùng một lần (`compose.drill.yaml`, cổng 127.0.0.1:8091, database riêng, dữ liệu từ
`cinema:demo-seed` và `cinema:demo-scenarios`), đã gỡ sau khi kiểm. Trình duyệt: Edge qua pane trình duyệt của ứng dụng và
Lighthouse 12.2.1 (Edge headless, tải vào `storage/logs/lh`, không commit).

## Kết quả

| Hạng mục | Cách kiểm | Kết quả |
|---|---|---|
| 1366 px | Mở sơ đồ ghế `/showtimes/seats`, 80 ghế | Không tràn ngang (`scrollWidth` 1351 ≤ 1366) |
| 375 px | `/`, `/movies`, `/showtimes/seats`, `/login`, `/bookings/view` | Không tràn ngang; ghế tối thiểu 44×44 px |
| Zoom 200% (viewport 683 px) | Sơ đồ ghế | Không tràn ngang; ghế 44 px; chỉ 13 điểm dừng Tab dù có 80 ghế |
| Bàn phím | Focus ghế rồi mũi tên phải, trên trình duyệt thật | Sang ghế kề (A2), đúng một điểm dừng Tab; `aria-label` đầy đủ hàng, ghế, loại, giá, trạng thái |
| Lighthouse accessibility | `/`, `/movies?slug=…`, `/showtimes/seats`, `/login`, `/register` | **100** cả năm trang |
| Lighthouse best-practices và SEO | Cùng các trang | Lần đầu 96 và 90; hai lỗi tìm thấy đã sửa (xem dưới); chạy lại `/` và `/login`: 100 và 100 |
| Lighthouse performance | Cùng các trang | 72 đến 78 ở trang chủ, phim, ghế; 96 đến 97 ở đăng nhập, đăng ký |
| Trình đọc màn hình thật | Chưa kiểm | **Chưa kiểm** (nếu muốn tính, người dùng tự thử NVDA hoặc Narrator với sơ đồ ghế) |
| Trang admin và staff | Chưa chạy Lighthouse (cần đăng nhập) | Đã kiểm Edge 1366/375/683 px ở TASKS 7.7; chưa kiểm lại sau M9 |

## Lỗi tìm thấy và đã sửa

- Trình duyệt gọi `/favicon.ico` và nhận 404 (Lighthouse `errors-in-console`): thêm icon nhúng (`data:`) ở
  `resources/views/layouts/partials/assets.blade.php`.
- `/login` và `/register` thiếu `meta description` (SEO 90): thêm mô tả ở hai view.

## Ghi chú về hiệu năng

Điểm performance 72 đến 78 chủ yếu do FCP và LCP 3,7 s: CSS Bootstrap, Bootstrap Icons và Google Fonts tải từ CDN (chặn
render) và máy chủ trả trang đầu sau 610 ms trong Docker trên Windows. Không đại diện cho production, nên không coi ngưỡng
90 áp dụng cho performance; ngưỡng 90 của kế hoạch áp dụng cho accessibility (đạt 100). TBT 0 ms, CLS 0.
