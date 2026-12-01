# UI — làm đẹp web khách và web quản trị Implementation Plan

> **For agentic workers:** Claude Code là writer duy nhất, làm native trong một phiên, không sub-agent ghi code. Codex review chỉ đọc, review cuối phase (việc giao diện, rủi ro thấp; riêng Task 3 sơ đồ ghế review ngay vì chạm luồng giữ ghế). Bước dùng checkbox.
>
> **Trạng thái:** 29/11/2026 — D1–D3 viết lại theo skill `frontend-design` (mục "Hướng thiết kế"); **người dùng đã duyệt brief, hướng "Rạp nhung lúc đèn tắt" và toàn bộ D1–D8, quyền P1–P5 ngày 29/11/2026**. Bắt đầu Task 0 khi M3b đã vào `main`. **01/12/2026: đã thực hiện trên `feature/ui-refresh`; xem "Kết quả thực thi" cuối file.** Chỉ bắt đầu sau khi M3b (`feature/m3b-vnpay-querydr`) đã vào `main`; không làm chung nhánh với thanh toán.

**Goal:** Web khách trông như một trang đặt vé rạp phim hoàn chỉnh (giao diện tối, poster nổi bật, sơ đồ ghế rõ ràng, có các bước đặt vé), web quản trị có layout riêng với sidebar, bảng và trạng thái dễ đọc. Không đổi nghiệp vụ, API hay route.

**Architecture:** Bootstrap 5.3.3 giữ nguyên. Lớp giao diện mới nằm trong CSS của dự án: biến CSS (`--cb-*`) map lên biến Bootstrap (`--bs-*`), áp qua `data-bs-theme`. Hai layout Blade: `layouts/main` (khách) và `layouts/admin` (admin và staff). Markup trang chỉ đổi class/khung bọc; **giữ nguyên mọi `id`, `data-*`, `aria-*`, `role` mà JS và test đang dùng**.

**Tech Stack:** Blade, Bootstrap 5.3.3 (CSS + JS bundle, CDN có SRI), CSS thuần, jsdom test, PHPUnit feature, browser pane để kiểm bằng mắt.

**Spec:** `docs/requirements.md` mục 7.3 (Q5) và Q15; TASKS 7.1/7.3/7.4 (validate, flash, phân trang) và 13.8 (checklist trình duyệt, a11y).

## Hiện trạng (đọc 29/11/2026)

- Một layout `resources/views/layouts/main.blade.php`: navbar tối, menu theo vai trò (`$admin_nav`, `$staff_nav`, `$nav_guest`), footer xám. Admin dùng chung layout khách.
- **Chưa nạp Bootstrap JS** ⇒ navbar không có nút thu gọn; trên mobile menu xổ thẳng ra.
- `public/assets/css/app.css` chỉ có `body { color: #0d6efd; }` (sót từ commit khung `b764420`) ⇒ toàn bộ chữ thường màu xanh.
- `seat-map.css` (92 dòng) là CSS riêng duy nhất. Trang chọn ghế còn câu cũ "Chưa có bước đặt vé/thanh toán".
- Bảng, badge, thông báo của admin do `admin-*.js` dựng bằng `createElement` + `className` (ví dụ `admin-movies.js:210`, `:253`).
- **Ràng buộc test:** 9 file `tests/JavaScript/*.mjs` đọc thẳng file Blade, cắt khối `@section('content')`, thay một số biến cố định rồi **ném lỗi nếu còn bất kỳ `@directive`, `{{ }}` lạ hay `<?`**. `tests/Feature/Laravel/FrontControllerTest.php` khớp nguyên chuỗi `<h1 class="display-1 text-danger">404</h1>` và bản 405.

## Quyết định cần duyệt

| # | Vấn đề | Đề xuất | Thay thế |
|---|---|---|---|
| D1 | Tông màu web khách | **"Rạp nhung lúc đèn tắt"** (xem mục "Hướng thiết kế"): nền tím than `#17122B`, ghế màu nhung `#8E2C55`, một nguồn sáng hổ phách `#F4B740` chỉ dùng cho nút chính, ghế đang chọn và ánh màn hình. `data-bs-theme="dark"` trên layout khách | Bản cũ (nền `#0f1115` + đỏ `#e50914`): rơi đúng kiểu mặc định "nền gần đen + một màu nhấn đỏ" mà `frontend-design` cảnh báo, giống mọi trang xem phim khác; hoặc giao diện sáng "vé giấy" |
| D2 | Tông màu admin/staff | **Sáng**, sidebar dùng chính nền `#17122B` của web khách để hai khu vực cùng một nhận diện; nút chính admin là `primary` xanh Bootstrap, không dùng hổ phách (ánh sáng chỉ thuộc về khách) | Cũng tối như khách |
| D3 | Font | Tiêu đề: **Big Shoulders Display** 700/800 (chữ hẹp, cao, gợi bảng chữ rạp chiếu cổ), chỉ cho tên phim, h1, giờ chiếu. Chữ thường: **Be Vietnam Pro** 400/500/600. Cả hai qua Google Fonts, `display=swap`, fallback system stack. Task 1 kiểm dấu tiếng Việt của Big Shoulders trên tên phim thật ("Lật Mặt", "Đất Rừng Phương Nam"); thiếu glyph hoặc dấu lệch ⇒ đổi sang **Barlow Condensed** 700 | Chỉ Be Vietnam Pro: an toàn, nhưng mất điểm nhận diện; hoặc system font |
| D4 | Bootstrap JS | Nạp `bootstrap.bundle.min.js` 5.3.3 qua jsDelivr với SRI (cuối `<body>`, `defer`). Cần cho navbar thu gọn, offcanvas sidebar admin, dropdown tài khoản | Tự viết toggle bằng JS: thêm code tự bảo trì |
| D5 | Icon | **Bootstrap Icons 1.11.3** qua jsDelivr (font CSS, MIT, không chép vào repo nên không cần notice). Chỉ dùng trong layout, nút chính và trạng thái rỗng; icon trang trí có `aria-hidden="true"` | Không dùng icon; hoặc SVG inline tự vẽ |
| D6 | Phạm vi | Chỉ giao diện: không thêm tính năng (dashboard số liệu là M7a, trang `/about` là M6b), không đổi route, API, JSON, text nghiệp vụ trừ câu đã cũ. JS chỉ sửa chuỗi `className` | Gộp luôn dashboard admin: đụng query và quyền, để M7a |
| D7 | Bố cục admin | Layout `layouts/admin`: sidebar cố định ≥ 992 px, offcanvas dưới 992 px; topbar có tên trang và người đang đăng nhập; trang staff dùng cùng layout, sidebar chỉ hiện mục được phép | Giữ navbar ngang như hiện tại, chỉ trau chuốt |
| D8 | Poster | Khung tỉ lệ 2:3 (`aspect-ratio: 2 / 3; object-fit: cover`), `loading="lazy"`, ô thay thế có tên phim khi không có poster | Giữ kích thước ảnh gốc: lưới lệch hàng |

## Hướng thiết kế (D1–D3, xem lại theo skill `frontend-design` ngày 29/11/2026)

**Brief:** rạp phim ở Việt Nam; khán giả là người đặt vé, phần lớn trên điện thoại, thường ngay trước giờ chiếu; việc chính là chọn phim, suất, ghế và trả tiền thật nhanh, không nhầm. Trang khách phần lớn là chế độ "làm việc" (chọn suất, chọn ghế, thanh toán), chỉ trang chủ và chi tiết phim được phép phô diễn.

**Ý tưởng:** khoảnh khắc đèn phòng chiếu vừa tắt. Nền là bóng tối có màu (tím than, không phải đen pha xám); ghế là nhung đỏ rượu; thứ duy nhất phát sáng là ánh máy chiếu màu hổ phách. Điểm nhớ duy nhất của cả web: **màn hình trên sơ đồ ghế hắt ánh sáng hổ phách xuống các hàng ghế, ghế bạn chọn sáng lên cùng màu đó**. Mọi chỗ khác giữ yên và gọn.

| Token | Hex | Vai trò |
|---|---|---|
| `--cb-bg` | `#17122B` | Nền trang (bóng tối phòng chiếu) |
| `--cb-surface` / `--cb-surface-2` | `#221A3D` / `#2E2550` | Thẻ, panel / ô nhập, hàng bảng |
| `--cb-text` / `--cb-text-muted` | `#F4EFFA` / `#B8ADCF` | Chữ chính / chữ phụ |
| `--cb-light` | `#F4B740` | Ánh máy chiếu: nút chính (chữ `#17122B` trên nền này), ghế đang chọn, viền focus, ánh màn hình. Không dùng làm chữ trang trí |
| `--cb-velvet` / `--cb-velvet-edge` | `#8E2C55` / `#C65F8C` | Ghế trống (nền / viền), badge phân loại tuổi |
| `--cb-seat-sold` / `-edge` / `-text` | `#3B3456` / `#7D7399` / `#B6ADCB` | Ghế đã bán: nhạt, gạch chéo, vẫn đọc được mã ghế |
| `--cb-mine` | `#4FD1A5` | Ghế bạn đang giữ (chữ `#17122B`) |
| `--cb-danger` | `#FF7A8A` | Lỗi trên nền tối |

**Tương phản đã đo (công thức WCAG, 29/11/2026):** chữ chính/nền 16,04; chữ phụ trên nền, thẻ và ô nhập 8,56 / 7,73 / 6,63; chữ nền tối trên nút hổ phách 10,10; chữ trên ghế nhung 7,03; viền ghế trống/nền 4,68; viền ghế đã bán/nền 4,13; mã ghế đã bán 5,43; chữ trên ghế của mình 9,50; lỗi trên nền/thẻ 7,26 / 6,55. Nền ghế nhung so với nền trang chỉ 2,28 nên **viền ghế là bắt buộc**, không bỏ.

**Bố cục:** căn trái cho nội dung đọc (thông tin phim, đơn hàng); chỉ sơ đồ ghế và màn hình căn giữa. Bo góc theo cấp: ghế 6 px, nút và ô nhập 8 px, thẻ 12 px (không một bán kính cho mọi thứ). Bóng đổ gần như không dùng trên nền tối; phân lớp bằng màu `surface`.

**Tránh (theo danh sách "mặc định" của skill):**
- Chuỗi meta nối bằng " · " (hiện có ở 5 view: chọn ghế, trả về thanh toán, chi tiết vé, 2 trang admin suất chiếu) ⇒ đổi sang các mục tách rời (`dl` hoặc chip), trừ chỗ test đang khớp nguyên chuỗi.
- Nhãn viết hoa toàn bộ, nhãn nhỏ thừa phía trên tiêu đề, mũi tên "→" cuối nút, tô màu riêng một chữ trong tiêu đề.
- Hiệu ứng hover nâng mọi thẻ, fade-in từng khối. Chuyển động chỉ có hai: ghế sáng lên khi chọn, ánh màn hình hiện một lần khi tải sơ đồ (tắt khi reduced-motion).
- Stepper "Chọn ghế → Thanh toán → Nhận vé" được giữ vì đó là chuỗi thật; đánh số 1-2-3 là hợp lệ.

**Chữ trên giao diện:** nút nói đúng việc ("Giữ ghế", "Thanh toán 180.000 ₫", không "Xác nhận"); một hành động một tên suốt luồng; lỗi nói rõ chuyện gì và cách sửa, không xin lỗi.

Thêm D3/D4/D5 tức là mở rộng câu "không thêm framework CSS/JS khác" ở Q5 — nếu duyệt, Task 1 ghi bổ sung vào `docs/requirements.md` mục 7.3. Đổi domain CDN phải ghi nhớ cho CSP ở M8a (13.5): `cdn.jsdelivr.net`, `fonts.googleapis.com`, `fonts.gstatic.com`.

## Quyền xin duyệt một lần cho phase

- **P1** Tạo nhánh `feature/ui-refresh` từ `main` (sau khi M3b đã merge), commit từng task trên nhánh. Merge `main`, push: hỏi riêng.
- **P2** Chạy jsdom (`node --test tests/JavaScript`) trên host và PHPUnit nhóm feature liên quan view trên stack verify `cbcancelapiverify20261030a`.
- **P3** Mở dev `http://localhost:8080` trong browser pane, chụp ảnh trước/sau ở 1366 px và 375 px.
- **P4** Tạo dữ liệu thử trên dev qua UI admin (phim, phòng, suất) để có trang đầy đủ, xóa lại cuối phase và ghi số dòng trước/sau.
- **P5** Codex review chỉ đọc theo commit (tắt fast).

## Global Constraints

- Không đổi, không xóa `id`, `data-*`, `aria-*`, `role`, `name`, `hidden` đang có; JS và jsdom test dựa vào chúng.
- Trong khối `@section('content')` của 9 view có jsdom test: **không thêm** `@include`, `@if`, `<x-…>`, biến Blade mới hay `{{ }}` mới. Khung dùng chung đặt ở layout.
- Giữ `textContent`/`createElement` cho dữ liệu động; không dùng `{!! !!}`, không `innerHTML` với dữ liệu.
- Phần tử có thể `hidden` không mang utility `d-*` (Bootstrap `!important` đè `[hidden]`), như ghi chú đầu các view.
- Giữ nguyên `<h1 class="display-1 text-danger">404</h1>` và bản 405 trong trang lỗi.
- Không chép HTML/CSS/asset của Lumière hay repo/template nào (Q5). Ảnh nền, minh họa: không thêm; chỉ dùng gradient CSS và poster có sẵn.
- Vùng chạm ≥ 44 × 44 px trên mobile; focus luôn nhìn thấy; `prefers-reduced-motion` tắt hiệu ứng chuyển động.
- Không có cuộn ngang trang ở 375 px (trừ chính khung `.seat-map` đã có `overflow-x: auto`).
- Mỗi task ≤ 10 file. File ngoài danh sách hoặc test đỏ ngoài dự kiến ⇒ ghi mục "Lệch"; đổi D1–D8 ⇒ dừng, hỏi.

## Review Focus

1. Giao diện tối làm chữ xám (`text-muted`, `form-text`, placeholder, `breadcrumb`) và ghế "đã bán" chìm vào nền ⇒ đo tương phản từng loại ở Task 8, không chỉ nhìn bằng mắt.
2. Sidebar offcanvas trên mobile che nội dung hoặc giữ focus sau khi chọn mục ⇒ đóng khi chuyển trang, phím Esc đóng, focus quay về nút mở (Task 6).
3. Sơ đồ ghế phòng rộng (> 20 cột) trên 375 px ⇒ cuộn ngang trong khung, nhãn hàng vẫn thấy, thanh tóm tắt không che ghế hàng cuối (Task 3).
4. Tên phim rất dài hoặc không có poster ⇒ thẻ phim không vỡ lưới, tên cắt 2 dòng có `title` đầy đủ (Task 2).
5. Người dùng không tải được font/icon CDN (mạng chặn) ⇒ trang vẫn đọc được, nút có chữ, không có nút chỉ toàn icon (Task 1, Task 8 chặn request rồi xem).

## File chính

| File | Trách nhiệm |
|---|---|
| `public/assets/css/app.css` | Token màu, font, base, component dùng chung: thẻ phim, chip suất, stepper, ticket card, page header, empty state |
| `public/assets/css/admin.css` (mới) | Sidebar, topbar, bảng admin, badge trạng thái |
| `public/assets/css/seat-map.css` | Màn hình chiếu, chú thích, màu ghế theo theme, thanh tóm tắt |
| `resources/views/layouts/main.blade.php` | Layout khách: theme tối, navbar thu gọn, footer |
| `resources/views/layouts/admin.blade.php` (mới) | Layout admin/staff |
| `resources/views/**` | Đổi class, khung bọc; không đổi hook JS |
| `public/assets/js/admin-*.js`, `staff-checkin.js`, `booking-view.js`, `checkout.js`, `payment-status.js` | Chỉ chuỗi `className` (badge, alert, bảng) |

---

### Task 0: Nhánh, ảnh trước, dữ liệu thử

- [ ] Tạo `feature/ui-refresh` từ `main`; commit plan.
- [ ] Chạy `node --test tests/JavaScript` ⇒ ghi kết quả gốc (kỳ vọng 9/9 pass).
- [ ] Tạo dữ liệu thử trên dev (P4): 6 phim (1 không poster, 1 tên dài ≥ 80 ký tự), 1 phòng 12 × 22 có lối đi, 3 suất trên 2 ngày. Ghi id và số dòng.
- [ ] Chụp ảnh trước ở 1366 và 375 px cho: trang chủ, chi tiết phim, chọn ghế, checkout, vé của tôi, đăng nhập, admin phim, admin suất, check-in. Lưu ở scratchpad, không commit.

### Task 1: Nền giao diện và layout khách

**Files:**
- Modify: `public/assets/css/app.css`, `resources/views/layouts/main.blade.php`, `docs/requirements.md` (mục 7.3, nếu D3–D5 được duyệt)

**Interfaces:**
- Produces: token trong bảng mục "Hướng thiết kế" (`--cb-bg`, `--cb-surface`, `--cb-surface-2`, `--cb-text`, `--cb-text-muted`, `--cb-light`, `--cb-velvet`, `--cb-velvet-edge`, `--cb-seat-sold`, `--cb-seat-sold-edge`, `--cb-seat-sold-text`, `--cb-mine`, `--cb-danger`) cùng `--cb-radius-sm` (6px), `--cb-radius` (8px), `--cb-radius-lg` (12px), `--cb-font-display`, `--cb-font-body`; class `.cb-page-header`, `.cb-empty`, `.cb-display` (font tiêu đề). Các task sau chỉ dùng token này, không viết mã màu cứng.

- [ ] Xóa dòng `body { color: #0d6efd; }`; viết token cho `[data-bs-theme="dark"]` (D1) và mặc định sáng (D2), map lên `--bs-body-bg`, `--bs-body-color`, `--bs-primary`/`--bs-primary-rgb`, `--bs-secondary-color`, `--bs-border-color`, `--bs-link-color`.
- [ ] Layout: `<html lang="vi" data-bs-theme="dark">`; nạp font (D3), Bootstrap Icons (D5), `app.css`; Bootstrap bundle có SRI cuối body (D4). SRI lấy từ trang chính thức, kiểm lại bằng `curl … | openssl dgst -sha384 -binary | openssl base64 -A`.
- [ ] Navbar: logo chữ "Cinema Booking" có icon `bi-film`, `navbar-toggler` với `aria-controls`/`aria-expanded`, link trang hiện tại có `active` + `aria-current="page"` (so `request()->path()` trong layout, không thêm biến cho view). Menu tài khoản giữ đúng điều kiện `$admin_nav`/`$staff_nav`/`$nav_guest` hiện có.
- [ ] Footer tối, 2 cột (tên + năm; liên kết Trang chủ, Vé của tôi). Không thêm link `/about` (M6b).
- [ ] Kiểm: jsdom 9/9; feature `FrontControllerTest`; mở trang chủ ở 375 px ⇒ menu thu gọn, bấm mở/đóng được bằng bàn phím.
- [ ] Commit `feat(ui): add cinema theme tokens and responsive public layout`.

### Task 2: Trang chủ và chi tiết phim

**Files:**
- Modify: `resources/views/home/index.blade.php`, `resources/views/movies/detail.blade.php`, `public/assets/css/app.css`

- [ ] Trang chủ: mở đầu bằng chính danh sách phim, không hero chung chung. Tiêu đề "Phim đang chiếu" bằng font tiêu đề, kèm một dòng ngắn; phim đầu danh sách được thẻ lớn hơn (chiếm 2 cột từ `md`) khi có poster. Thẻ phim `.cb-movie-card`: poster 2:3 (D8), badge tuổi nền `--cb-velvet` góc trên, tên cắt 2 dòng (`-webkit-line-clamp: 2`) + `title`, thời lượng có icon `bi-clock`, cả thẻ là một link (`stretched-link`); hover chỉ đổi viền sang `--cb-light`, không nâng thẻ. Lưới `row-cols-2 row-cols-md-3 row-cols-lg-4 row-cols-xl-5`.
- [ ] Trạng thái rỗng dùng `.cb-empty` (icon + câu hiện có).
- [ ] Chi tiết phim: khối đầu 2 cột (poster | thông tin), thông tin dạng "chip" (thời lượng, ngày phát hành, tuổi); lịch chiếu theo ngày dạng `.cb-day-group`, mỗi suất là nút `.cb-showtime-chip` (giờ to, định dạng/ngôn ngữ nhỏ, phòng). Giữ nguyên href và dữ liệu đang in.
- [ ] Kiểm: feature test trang chủ và chi tiết phim (`tests/Feature/**/Home*`, `Movie*`); ảnh 1366/375 với phim tên dài và phim không poster.
- [ ] Commit `feat(ui): restyle home grid and movie detail`.

### Task 3: Sơ đồ ghế

**Files:**
- Modify: `resources/views/showtimes/seats.blade.php`, `public/assets/css/seat-map.css`, `public/assets/js/seat-map.js` (chỉ nếu cần class), `tests/JavaScript/SeatMapCheckoutLinkTest.mjs` (chỉ nếu đổi chuỗi văn bản test đang khớp)

- [ ] Thêm thanh "Màn hình" cong bằng CSS phía trên `.seat-map`; căn giữa lưới ghế; nhãn hàng hai bên.
- [ ] Bảng chú thích (Trống, Đang chọn, Bạn đang giữ, Đã đặt/không bán) dạng ô mẫu + chữ, đặt ngay dưới sơ đồ; chữ là nguồn thông tin, màu chỉ bổ sung.
- [ ] Màu ghế theo token: trống nền `--cb-velvet` viền `--cb-velvet-edge`; đang chọn nền `--cb-light`, chữ `--cb-bg`; của mình `--cb-mine`; đã bán `--cb-seat-sold*` + gạch chéo. Màn hình là dải cong màu `--cb-light` với ánh tỏa xuống (gradient trong suốt dần) phủ vài hàng đầu; đây là điểm nhấn duy nhất của cả web, không lặp lại hiệu ứng này ở trang khác.
- [ ] `#hold-panel` thành thanh tóm tắt: dưới 768 px dính đáy (`position: sticky; bottom: 0`), có khoảng đệm dưới `.seat-map` bằng chiều cao thanh để không che hàng cuối. Đồng hồ `#hold-countdown` chữ lớn, `font-variant-numeric: tabular-nums`.
- [ ] Bỏ câu "Chưa có bước đặt vé/thanh toán." trong khung hướng dẫn.
- [ ] Kiểm: jsdom 9/9 (đặc biệt `SeatMapCheckoutLinkTest`); trên dev chọn 2 ghế, giữ, bỏ giữ bằng chuột và bằng bàn phím (Tab, Space); 375 px với phòng 22 cột.
- [ ] Commit `feat(ui): add screen, legend and sticky summary to seat map`. Codex review ngay (P5).

### Task 4: Luồng đặt vé, thanh toán, vé

**Files:**
- Modify: `resources/views/booking/checkout.blade.php`, `resources/views/payments/{fake,return}.blade.php`, `resources/views/booking/view.blade.php`, `resources/views/account/bookings/{index,show}.blade.php`, `public/assets/css/app.css`, `public/assets/js/{checkout,payment-status,booking-view}.js` (chỉ `className`)

- [ ] Stepper `.cb-steps` ba bước "Chọn ghế → Thanh toán → Nhận vé", HTML tĩnh trong từng view (`aria-current="step"` ở bước hiện tại), không dùng `@include`.
- [ ] Checkout: hai cột ≥ 992 px (thông tin + chọn cổng | tóm tắt đơn dính trên `position: sticky`), một cột trên mobile. Lựa chọn cổng thanh toán thành thẻ chọn lớn (radio thật bên trong, label bao cả thẻ).
- [ ] Vé (`booking/view`, `account/bookings/show`): `.cb-ticket` có đường răng cưa giữa phần thông tin và QR, QR trên nền trắng (để máy quét đọc được ở theme tối), mã đặt chỗ chữ đơn cách.
- [ ] Danh sách vé của tôi: thẻ theo đơn, badge trạng thái thống nhất (`confirmed` xanh lá, `pending_payment` vàng, `expired`/`cancelled` xám, `refunded` xanh dương). Bảng ánh xạ trạng thái → class đặt một chỗ trong mỗi JS đang dựng badge.
- [ ] Kiểm: jsdom 9/9; feature test account/booking/payment view; trên dev đặt một vé qua cổng `fake`, xem vé trên 375 px.
- [ ] Commit `feat(ui): restyle checkout, payment and ticket pages`.

### Task 5: Đăng nhập, đăng ký, trang lỗi

**Files:**
- Modify: `resources/views/auth/{login,register,logout}.blade.php`, `resources/views/errors/*.blade.php`, `resources/views/payments/not-found.blade.php`, `public/assets/css/app.css`

- [ ] Form auth là thẻ giữa trang (tối đa 420 px), nhãn luôn hiện (không chỉ placeholder), lỗi validate dùng `is-invalid` + `invalid-feedback` gắn `aria-describedby` vào ô (một phần TASKS 7.1).
- [ ] Trang lỗi: giữ nguyên chuỗi `<h1 class="display-1 …">` đang được test; thêm câu hướng dẫn và nút về trang chủ.
- [ ] Kiểm: feature test auth và `FrontControllerTest`; thử sai mật khẩu trên dev ⇒ lỗi đọc được bằng trình đọc màn hình (accessibility tree trong browser pane).
- [ ] Commit `feat(ui): restyle auth and error pages`.

### Task 6: Layout admin và staff

**Files:**
- Create: `resources/views/layouts/admin.blade.php`, `public/assets/css/admin.css`
- Modify: `resources/views/admin/**/*.blade.php` (5 view), `resources/views/staff/checkin.blade.php`

**Interfaces:**
- **Bổ sung 30/11 (M7 D2):** M7 đã thêm trang quản trị trên `layouts.main` với class Bootstrap thuần: dashboard `/admin` (mang menu `#admin-menu`), `bookings`, `payments`, `price-rules`, `concessions`, `audit-logs`, `failed-mails`. Task 6 chuyển cả các trang này sang `layouts.admin`, sidebar đủ mục; navbar hiện chỉ còn một link "Quản trị". Số view và số jsdom ghi bên dưới là số cũ (30/11: 16 file jsdom).
- Consumes: biến `$admin_nav`, `$staff_nav` mà controller đang truyền; token Task 1.
- Produces: layout `layouts.admin` với `@yield('title')`, `@yield('content')`; class `.cb-admin-header` (tiêu đề + nút hành động), `.cb-status-badge` + biến thể `-draft`, `-published`, `-archived`, `-active`, `-inactive`.

- [ ] Layout admin theme sáng (D2): sidebar tối với nhóm "Nội dung" (Phim, Phòng, Suất chiếu) và "Vận hành" (Check-in); mục hiện tại có `active` + `aria-current`; dưới 992 px là offcanvas Bootstrap mở bằng nút trong topbar. Topbar: tên trang, liên kết "Xem trang khách", đăng xuất.
- [ ] Giữ đúng điều kiện hiện mục như layout cũ: Phim/Phòng/Suất chỉ khi `$admin_nav`; Check-in khi `$admin_nav` hoặc `$staff_nav`.
- [ ] Đổi `@extends('layouts.main')` thành `@extends('layouts.admin')` ở 6 view. Breadcrumb giữ nguyên trong content.
- [ ] Staff check-in: ô nhập mã lớn (`form-control-lg`), tự focus khi vào trang, khối kết quả to rõ (màu + icon + chữ) để nhân viên đọc từ xa.
- [ ] Kiểm: jsdom 9/9 (các view admin có test đọc `@section('content')`, layout không ảnh hưởng); feature test admin/staff guard; trên dev đăng nhập admin, mở sidebar ở 375 px, đóng bằng Esc, focus quay về nút.
- [ ] Commit `feat(ui): add admin layout with sidebar`.

### Task 7: Bảng, form và thông báo trong admin

**Files:**
- Modify: `public/assets/js/{admin-movies,admin-rooms,admin-showtimes,staff-checkin}.js` (chỉ `className`), `public/assets/css/admin.css`, view admin nếu cần khung bọc

- [ ] **Bổ sung 30/11 (M7 D2):** gồm cả `admin-{dashboard,bookings,payments,price-rules,concessions,audit-logs,failed-mails}.js` và view tương ứng. Giữ `position-relative` trên `table-responsive` (thiếu thì trang tràn ngang ở 375 px).
- [ ] Bảng: bọc `table-responsive`, `table table-hover align-middle`, header dính khi cuộn, cột hành động căn phải với nút `btn-sm` có chữ.
- [ ] Badge trạng thái dùng `.cb-status-badge-*` thay `text-bg-light border` (ví dụ `admin-movies.js:210`); ánh xạ trạng thái giữ trong hằng của từng file.
- [ ] Form thêm/sửa trong thẻ có tiêu đề, nhóm trường hai cột ≥ 768 px; nút Lưu chính, Đóng phụ; thông báo lỗi/thành công là alert có icon (TASKS 7.3 phần giao diện).
- [ ] Phân trang thành `pagination` Bootstrap căn giữa nếu JS đang dựng nút rời (TASKS 7.4 phần giao diện; không đổi logic trang).
- [ ] Trình chỉnh sơ đồ phòng (`admin-rooms.js`): dùng cùng màu ghế với `seat-map.css` để khớp trang khách.
- [ ] Kiểm: jsdom `AdminMoviesPageTest`, `AdminRoomsPageTest`, `AdminShowtimeDatetimeRoundTripTest` và toàn bộ 9/9; trên dev thêm, sửa, lưu trữ một phim; tạo suất.
- [ ] Commit `feat(ui): restyle admin tables, forms and status badges`.

### Task 8: Kiểm tổng, a11y, tài liệu

- [ ] jsdom 9/9; PHPUnit nhóm feature có render view (chạy thư mục `tests/Feature`) — ghi số test/assertion thật.
- [ ] Browser pane, 1366 và 375 px, mọi trang của Task 0: không cuộn ngang, chụp ảnh sau để so với ảnh trước.
- [ ] Bàn phím: đi hết luồng đặt vé fake chỉ bằng Tab/Space/Enter; zoom 200% không mất chức năng.
- [ ] Tương phản: đo bằng script trong trang (`getComputedStyle` + công thức WCAG) cho chữ thường, `text-muted`, link, nút chính, badge, ô ghế ở cả hai theme; ghi bảng kết quả vào plan.
- [ ] Chặn `fonts.googleapis.com` và `cdn.jsdelivr.net/npm/bootstrap-icons` ⇒ trang vẫn dùng được (Review Focus 5).
- [ ] Lighthouse nếu chạy được trong môi trường; không chạy được thì ghi "chưa RUN", không ước lượng.
- [ ] Xóa dữ liệu thử P4, ghi số dòng trước/sau.
- [ ] Cập nhật `TASKS.md` (dòng mới cho phase UI; ghi phần đã đóng của 7.1/7.3/7.4/13.8 nếu có), `HANDOFF.md`, mục "Kết quả thực thi" của plan này; `graphify update .`.
- [ ] Codex review toàn nhánh, sửa finding, commit docs. Merge `main`: hỏi người dùng.

## Ngoài phạm vi (ghi một dòng mỗi mục)

- Dashboard số liệu admin, trang đơn/refund/review: đã làm ở M7 (30/11); chỉ đổi giao diện theo Task 6–7.
- Trang `/about` + logo TMDB: M6b.
- Email xác nhận: giữ nguyên HTML email (client mail không đọc CSS ngoài), làm riêng nếu cần.
- Chế độ chuyển sáng/tối cho khách: không làm.
- Follow-up đã biết "checkout chỉ phục hồi đơn chờ trong đúng tab": là lỗi luồng, không phải giao diện, để task riêng.

## Kết quả thực thi (01/12/2026)

Nhánh `feature/ui-refresh` từ `main` = `c301e6c`, mã đến `592f423` + docs. Người dùng duyệt merge: `main` fast-forward `c301e6c` → `3da7856` + commit docs ghi nhận. Chưa push. Người dùng duyệt quyền P1–P7 (đã đối chiếu với hiện trạng) trong phiên làm: P1 git trên nhánh; P2 sửa file theo task và docs; P3 test jsdom, stack verify, full suite; P4 dữ liệu thử trên dev rồi xóa; P5 kiểm trình duyệt `localhost:8080`; P6 tải hai file Bootstrap để tính SRI; P7 Codex chỉ đọc.

| Task | Commit |
|---|---|
| 1 nền giao diện, layout khách | `d7b3069` |
| 2 trang chủ, chi tiết phim | `ba42cf7` |
| 3 sơ đồ ghế | `50921c1`, sửa review `73ffc21`, `ad8df37`, `f0203ec` |
| 4 checkout, thanh toán, vé | `77dc2b7` |
| 5 đăng nhập, đăng ký, lỗi | `0254798` |
| 6 layout admin/staff (13 view) | `22e29f8`, `d95a0b9` |
| 7 bảng, form, badge | `36e0dd7`, `2d8f20e` |
| Sửa review toàn nhánh | `be06c8e`, `592f423` |

**Codex (chỉ đọc, `service_tier` default).** Sơ đồ ghế: `APPROVED` lượt 4 tại `f0203ec`. Toàn nhánh: `APPROVED` lượt 3 tại `592f423`. Bản tóm tắt ở `storage/logs/codex-ui-*.md` (không commit).

**Test.** Trên stack verify tại `592f423`: jsdom 16/16 (mốc gốc 16/16); unit `OK (677 tests, 2066 assertions)`; feature `OK (1002 tests, 15987 assertions)`; integration `OK (1935 tests, 39881 assertions)`. Số dòng 37 bảng DB test không đổi so với trước phase. Destructive không chạy (không đổi `database/`). Test mới `testFieldErrorIsBoundToItsInput` không chạy lượt đỏ.

**Kiểm trình duyệt** (dev; Edge headless điều khiển bằng script trong scratchpad, không phải browser pane): 22 trang ở 1366 và 375 px không tràn ngang (trước đó `/admin/showtimes` rộng 496–540 px ở 375); giữ ghế, đặt vé, thanh toán `fake`, xem vé đi hết bằng bàn phím ở 375 px; offcanvas quản trị mở bằng bàn phím, Esc đóng, focus quay về nút; lỗi form đăng ký đọc được trong cây trợ năng; chặn Google Fonts và Bootstrap Icons thì nút vẫn có chữ hoặc `aria-label`; bề rộng 683 px (tương đương zoom 200% của 1366) không tràn ngang; thêm, sửa, lưu trữ phim và tạo suất nháp qua UI; trang xem đơn của khách mở từ link trong Mailpit. **Chưa RUN:** Lighthouse; zoom 200% bằng trình duyệt thật; thiết bị thật; trình đọc màn hình; chế độ forced colors.

### Tương phản đã đo (script trong trang, công thức WCAG, tại `592f423`)

| Theme và thành phần | Tỷ lệ | Cần | Trang | Kết quả |
|---|---|---|---|---|
| sáng | breadcrumb-item | 6.59 | 4.5 | a-movies | đạt |
| sáng | btn-outline-danger | 4.53 | 4.5 | a-price | đạt |
| sáng | btn-outline-primary | 4.5 | 4.5 | a-payments | đạt |
| sáng | btn-outline-secondary (disabled) | 2.41 | 4.5 | a-payments | miễn trừ (vô hiệu hóa) |
| sáng | btn-outline-secondary | 4.69 | 4.5 | a-movies | đạt |
| sáng | btn-primary | 4.5 | 4.5 | a-movies | đạt |
| sáng | cb-sidebar-group | 8.56 | 4.5 | a-movies | đạt |
| sáng | cb-status-badge | 10.35 | 4.5 | a-movies | đạt |
| sáng | chữ thường | 4.5 | 4.5 | a-movies | đạt |
| sáng | link | 6.11 | 4.5 | a-dashboard | đạt |
| sáng | text-muted | 6.59 | 4.5 | a-movies | đạt |
| sáng | viền form-control | 1.95 | 3 | a-checkin | THẤP |
| sáng | viền form-select | 4.45 | 3 | a-dashboard | đạt |
| tối | alert | 10.04 | 4.5 | seats | đạt |
| tối | badge | 7.03 | 4.5 | home | đạt |
| tối | breadcrumb-item | 8.56 | 4.5 | detail | đạt |
| tối | btn-outline-primary | 16.04 | 4.5 | seats | đạt |
| tối | btn-primary | 10.1 | 4.5 | login | đạt |
| tối | cb-status | 8.57 | 4.5 | mybookings | đạt |
| tối | chữ thường | 6.63 | 4.5 | home | đạt |
| tối | form-text | 7.73 | 4.5 | register | đạt |
| tối | ghế seat-status-available | 7.03 | 4.5 | seats | đạt |
| tối | ghế seat-status-blocked | 5.43 | 4.5 | seats | đạt |
| tối | ghế seat-status-sold | 5.43 | 4.5 | seats | đạt |
| tối | link | 6.82 | 4.5 | home | đạt |
| tối | text-danger | 7.26 | 3 | notfound | đạt |
| tối | text-muted | 7.73 | 4.5 | mybookings | đạt |
| tối | viền cb-showtime-chip | 4.13 | 3 | detail | đạt |
| tối | viền form-control | 3.73 | 3 | login | đạt |
| tối | viền ghế seat | 4.68 | 3 | seats | đạt |
| tối | viền ghế seat-mine | 9.5 | 3 | seats | đạt |
| tối | viền ghế seat-status-available | 4.68 | 3 | seats | đạt |
| tối | viền ghế seat-status-blocked | 4.13 | 3 | seats | đạt |
| tối | viền ghế seat-status-sold | 4.13 | 3 | seats | đạt |
| tối | viền ghế | 10.1 | 3 | seats | đạt |

Dòng `viền form-control` 1,95 ở `a-checkin` đo khi ô đang được focus: dấu focus là outline 3 px `#0a58ca` quanh ô.

### Lệch so với plan

- Quyết định D3: Big Shoulders Display hiện dấu hỏi giống dấu huyền ở 20–28 px ("Của" đọc thành "Cùa") ⇒ đổi sang Barlow Condensed 700 theo phương án dự phòng.
- Hash SRI của bundle khớp `hugo.yml` của Bootstrap v5.3.3; hash của Bootstrap Icons chỉ tính từ file tải về, chưa đối chiếu nguồn chính thức.
- Trang chủ giữ câu "Chào mừng đến Cinema Booking" làm dòng phụ (`FrontControllerTest` ghim). Lưới phim dùng CSS grid thay `row-cols-*`.
- Sơ đồ ghế: sơ đồ đứng trước, thanh giữ ghế đứng sau; nhãn hàng thành hai cột ngoài khung cuộn; thêm liên kết bỏ qua sơ đồ; ghế 40 px từ 992 px, 44 px dưới mức đó.
- Trang xem đơn của khách và chi tiết vé **không nạp Bootstrap JS** (`GuestBookingViewRoutesTest` cấm script từ xa): view khai báo `local_scripts_only`, menu luôn mở. Hai trang này vẫn nạp CSS và font từ CDN; ghi nhớ cho CSP ở 13.5.
- Ngoài danh sách file: `BookingController` (tài khoản) truyền thêm `status`; `bootstrap/app.php` truyền `error_field` cho form đăng ký (lỗi đăng nhập là lỗi chung của form); thêm partial `layouts/partials/{assets,scripts}`.
- Trang lỗi chỉ đổi bằng CSS (`UnmatchedRequestContractTest` ghim nguyên đoạn HTML).
- Task 6–7 gồm 13 view quản trị và staff, chia hai commit mỗi task. Trạng thái dạng chữ của các trang M7 giữ là chữ (chỉ phim, phòng, suất có badge). Phân trang chỉ căn giữa, không đổi JS.
- Dữ liệu thử thêm so với Task 0: poster SVG tạm trong `public/assets/uitest/`, một đơn khách, một phim thao tác UI, một suất nháp. Số dòng DB dev trở về như trước phase, trừ `cache` 20 thành 66 (bộ đếm giới hạn tần suất, tự hết hạn) và `sessions` 3 thành 0 (3 phiên cũ hết hạn đã được Laravel tự dọn trong phase; phiên sinh khi thử đã xóa); thư thử còn trong Mailpit. Bản sao lưu ngay trước khi dọn: `dev-before-ui-refresh-cleanup-20261201.sql`.

### Giới hạn và việc sau

- shortcut: phím Tab đi qua từng ghế; cần roving tabindex (logic JS mới, ngoài D6) khi làm a11y ở 13.8.
- shortcut: mũi tên gặp ghế bị khóa thì focus đứng yên và khung cuộn trôi theo phím (hành vi có từ trước); ghế nhận focus ở mép khung có thể chỉ hiện một phần.
- shortcut: topbar quản trị ở 375 px xuống ba dòng khi tên người dùng dài.
- Checkout vẫn hiện thông tin suất nối bằng "·" (controller dựng, test jsdom khớp).
