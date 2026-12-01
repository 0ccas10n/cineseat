# Bố cục mới: trang chủ, chi tiết phim, chọn ghế — Implementation Plan

> **For agentic workers:** Claude Code là writer duy nhất, làm native, không sub-agent ghi code. TDD theo skill `tdd`. Codex CLI review chỉ đọc một lần cuối phase, tắt fast (account một hết quota thì dùng account hai). Bước dùng checkbox.
>
> **Trạng thái:** 01/12/2026 — người dùng duyệt plan gồm D1–D9 và quyền P1–P5 ("Duyệt plan"), rồi xác nhận lại P1–P5 trong phiên thực hiện. Task 0–4 xong trên `feature/ui-layout-v2`; người dùng duyệt merge, `main` trên máy đã fast-forward, chưa push; xem "Kết quả thực thi".

**Goal:** Trang chủ có banner phim nổi bật và lưới poster đều, trang chi tiết đặt lịch chiếu cạnh poster, trang chọn ghế hai cột trên màn rộng.

**Architecture:** Chỉ đổi Blade, CSS và thêm dữ liệu hiển thị trong `MoviePresenter`. Không đổi route, API, truy vấn, schema, JS. `seat-map.js` tìm phần tử theo id nên chuyển vị trí `#seat-selection` và `#hold-panel` không cần sửa JS.

**Tech Stack:** Laravel Blade, Bootstrap 5.3.3, CSS token `--cb-*`, PHPUnit trên stack verify, jsdom. Không dependency, không migration.

**Spec:** `docs/requirements.md` mục 7.3 (màu, font, trợ năng đã duyệt ở phase 7.7); yêu cầu ngày 01/12/2026 "lập plan theo bố cục Vicinema". Ảnh tham khảo: `repo_clone/vicinema-dev/vicinema-dev/assets/frontend/{home-page,seat-selection,showtimes}.png`.

## Hiện trạng (đọc trên nhánh M6, 01/12/2026; kiểm lại ở Task 0)

- Trang chủ (`resources/views/home/index.blade.php`): phim đầu được thẻ `cb-movie-card-featured` rộng hai cột, hai hàng. `PublicCatalogService` đã trả `overview`, `backdrop_path`; `MoviePresenter::card()` bỏ cả hai.
- Chi tiết phim: lịch chiếu nằm dưới hàng poster và thông tin.
- Chọn ghế: danh sách ghế đã chọn (đã có đơn giá và tổng tiền, `renderSelection()`) và `#hold-panel` nằm dưới sơ đồ; ghế trống tô đặc `--cb-velvet`.
- M6 lưu `backdrop_path` là URL `https` đầy đủ.

## Quyết định cần duyệt

| # | Vấn đề | Đề xuất | Thay thế |
|---|---|---|---|
| D1 | Phim lên banner | Một phim tĩnh: phim đầu tiên trong danh sách đang chiếu có backdrop an toàn và slug hợp lệ. Không phim nào đạt thì không có banner | Băng chuyền nhiều phim: thêm JS, nút dừng, xử lý trợ năng |
| D2 | Chữ trên banner | Màn từ 768 px: chữ ở cột trái nền đặc, ảnh ở cột phải; hẹp hơn: ảnh trên, chữ dưới. Không đặt chữ đè lên ảnh nên tương phản không phụ thuộc ảnh | Chữ đè ảnh có lớp phủ như Vicinema |
| D3 | Lưới phim | Mọi thẻ cùng cỡ, bỏ thẻ lớn; tên phim vẫn dưới poster. Phim trên banner vẫn có trong lưới | Tên đè lên poster |
| D4 | Chọn ngày chiếu | Hàng nút là liên kết neo tới nhóm ngày, chỉ hiện khi có từ hai ngày; vẫn hiện đủ mọi ngày. Không JS | Chỉ hiện ngày đang chọn: thêm JS |
| D5 | Trang ghế hai cột | Từ 1200 px: sơ đồ trái, cột 18rem dính bên phải (ghế đã chọn, tổng tiền, giữ ghế). Trang này dùng `container-xxl` cho cả menu, nội dung, chân trang. Dưới 1200 px giữ bố cục hiện tại | Hai cột từ 992 px: phòng rộng phải cuộn ngang nhiều |
| D6 | Cỡ ghế | Từ 1200 px: 34 px (trên mức 24 px của WCAG 2.5.8) để phòng 22 cột vừa khung ở 1366 px. Dưới đó giữ 40 và 44 px | Giữ 40 px, chấp nhận cuộn ngang ở 1366 px |
| D7 | Màu ghế | Ghế trống: nền `--cb-surface`, giữ viền `--cb-velvet-edge`. Đang chọn, đang giữ, đã bán giữ nguyên | Giữ nền đặc |
| D8 | Không làm | Mục rạp, sự kiện, hội viên; nút trailer (giữ M6 D11); màu theo loại ghế; ảnh nền trang chi tiết; checkout, vé, đăng nhập, quản trị | — |
| D9 | Test cuối phase | Full unit, full feature, `tests/Integration/Showtime`, mọi file jsdom. Không chạy full integration (khoảng 44 phút) vì không đổi service ghi hay schema | Chạy full integration |

## Quyền cần cấp (duyệt một lần cho phase này)

| # | Quyền |
|---|---|
| P1 | Tạo nhánh `feature/ui-layout-v2` từ `main`, chuyển thư mục chính sang nhánh, commit từng path |
| P2 | Chạy jsdom và `graphify update .` trên host; `ps`/`start`/`exec` stack verify để chạy PHPUnit theo D9, xóa đúng dòng test còn sót |
| P3 | Dev: sao lưu bằng `mysqldump` vào `../cinema_booking_backups/`; tạo tài khoản, phim, phòng 22 cột, suất, ảnh tạm trong `public/assets/uitest/`; cuối phase xóa đúng dòng theo id và ảnh tạm |
| P4 | Kiểm giao diện `localhost:8080` bằng **Edge headless điều khiển qua script** trong scratchpad và bằng browser pane; đăng nhập bằng tài khoản thử |
| P5 | Codex CLI review chỉ đọc cuối phase (gửi mã của nhánh cho dịch vụ Codex) |

Vẫn hỏi riêng: merge `main`, push, `up`/`down`, đọc `.env`, tải file, đụng file untracked.

## Global Constraints

- Chỉ học bố cục từ Vicinema, không chép code, ảnh hay logo (`AGENTS.md` mục 4).
- In dữ liệu bằng `{{ }}`; URL ảnh qua `MoviePresenter::safePosterUrl()`.
- Test đang ghim: chữ "Phim đang chiếu" và "Chào mừng đến Cinema Booking"; không có chuỗi `badge` khi phim không có phân loại; không có `<img` khi phim không có poster và backdrop; HTML menu mặc định và trang lỗi không đổi; các id, `data-*`, `class="seat-row"` mà `seat-map.js` đọc.
- Tương phản chữ ≥ 4,5:1, viền điều khiển ≥ 3:1; không tràn ngang ở 375 px; giữ focus nhìn thấy, forced colors và reduced motion hiện có.
- File ngoài danh sách phải sửa, hoặc test cũ đỏ ngoài dự kiến ⇒ ghi mục "Lệch"; cần đổi D1–D9, JS, truy vấn hay schema ⇒ dừng, hỏi.

## Review Focus

1. Phim trên banner có tên và mô tả rất dài ⇒ cắt gọn, không tràn ở 375 và 1366 px (Task 4).
2. `backdrop_path` là `javascript:` hoặc `//host` ⇒ không banner, không `<img>` (Task 1).
3. Phòng từ 22 cột ở 1200 px ⇒ sơ đồ cuộn trong cột của nó, cột phải không bị đè, trang không tràn ngang (Task 4).
4. Giữ đủ 8 ghế ở 1366×768 ⇒ cột phải cuộn bên trong, bấm được "Tiếp tục thanh toán" bằng chuột và bàn phím (Task 4).
5. Dưới 1200 px ⇒ thanh giữ ghế trên điện thoại vẫn dính đáy, không che hàng ghế cuối (Task 4).

## Lệnh test (skill `run-tests`)

- PHPUnit: `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit <path>`
- jsdom: `NODE_PATH=storage/logs/jsdom/node_modules node tests/JavaScript/<file>.mjs`
- "Đỏ" = fail đúng vì thiếu hành vi; "xanh" = dán dòng tổng kết thật.

---

### Task 0: Mốc gốc

- [x] Xác nhận M6 đã vào `main`, đọc lại các file ở "Hiện trạng", tạo nhánh theo P1.
- [x] Chạy mọi file jsdom và `tests/Feature/Public`, `tests/Unit/Services/Catalog`; ghi dòng tổng kết.
- [x] Sao lưu DB dev, tạo dữ liệu thử theo P3 (một phim có backdrop và tên dài, một phim không ảnh, suất ở hai ngày, phòng 22 cột), chụp "trước" ba trang ở 1366 và 375 px.

### Task 1: Banner và lưới trang chủ

**Files:** Modify `app/Services/Catalog/MoviePresenter.php`, `app/Http/Controllers/Public/HomeController.php`, `resources/views/home/index.blade.php`, `public/assets/css/app.css`; Test `tests/Unit/Services/Catalog/MoviePresenterTest.php`, `tests/Feature/Public/HomePageTest.php`.

**Produces:** `MoviePresenter::hero(array $rows): ?array` trả đúng các key `title, slug, overview, duration_minutes, age_rating, backdrop_url`; `overview` trống thành `null`, dài thì `mb_strimwidth(..., 0, 220, '…')`. View nhận biến `hero`.

- [x] Viết test đỏ:

```php
public function testHeroPicksFirstRowWithSafeBackdropAndSlug(): void
{
    $hero = $this->presenter->hero([
        ['title' => 'Không ảnh', 'slug' => 'khong-anh', 'backdrop_path' => null],
        ['title' => 'Ảnh xấu', 'slug' => 'anh-xau', 'backdrop_path' => '//evil.test/a.jpg'],
        ['title' => 'Slug xấu', 'slug' => 'Sai Slug', 'backdrop_path' => '/b.jpg'],
        ['title' => 'Phim B', 'slug' => 'phim-b', 'backdrop_path' => 'https://cdn.example.com/b.jpg',
            'overview' => ' ', 'duration_minutes' => '100', 'age_rating' => null],
    ]);

    $this->assertSame([
        'title' => 'Phim B', 'slug' => 'phim-b', 'overview' => null, 'duration_minutes' => 100,
        'age_rating' => null, 'backdrop_url' => 'https://cdn.example.com/b.jpg',
    ], $hero);
    $this->assertNull($this->presenter->hero([]));
}
```

`HomePageTest`: `testIndexShowsHeroWithBackdrop` (cập nhật `backdrop_path = 'https://cdn.example.com/b.jpg'` cho phim đang chiếu ⇒ body có `class="cb-hero"`, `src="https://cdn.example.com/b.jpg"`, `Đặt vé`); `testIndexHasNoHeroWithUnsafeBackdrop` (`'javascript:alert(1)'`, không poster ⇒ không có `cb-hero`, `<img`, `javascript:`).

- [x] Chạy hai file test, xác nhận đỏ.
- [x] Viết `hero()`; controller truyền `'hero' => $presenter->hero($rows)`.
- [x] View: sau `cb-page-header`, khi `$hero !== null`, in `<section class="cb-hero" aria-labelledby="hero-title">` gồm `h2#hero-title`, thời lượng, `badge cb-age` chỉ khi có phân loại, mô tả, liên kết `btn btn-primary` chữ "Đặt vé" tới `/movies?slug=…` (`aria-label="Đặt vé phim {tên}"`), ảnh `alt=""` không `loading="lazy"`. Bỏ class `cb-movie-card-featured` và chú thích của nó.
- [x] CSS theo D2: từ 768 px lưới `5fr 7fr`, ảnh `object-fit: cover` cao 22rem; dưới đó ảnh 16:9 ở trên. Tên cắt ở 3 dòng, mô tả 4 dòng. Xóa rule `.cb-movie-card-featured`.
- [x] Chạy lại, xanh; commit `feat(ui): add featured movie banner and even poster grid`.

### Task 2: Chi tiết phim và chọn ngày

**Files:** Modify `MoviePresenter.php`, `resources/views/movies/detail.blade.php`, `app.css`; Test hai file như Task 1.

**Produces:** mỗi phần tử của `showtimeDays()` thêm `key` (`Y-m-d`) và `weekday` (`Chủ nhật`, `Thứ Hai` … `Thứ Bảy`), cùng múi giờ hiển thị với `date`.

- [x] Test đỏ: trong `testShowtimeDaysUseDisplayTimezoneForBothDateAndTime` thêm

```php
$this->assertSame(['2026-06-01', '2026-06-02'], array_column($days, 'key'));
$this->assertSame(['Thứ Hai', 'Thứ Ba'], array_column($days, 'weekday'));
```

`HomePageTest::testDetailShowsDayNavOnlyForSeveralDays`: một suất ⇒ không có `cb-day-nav`; thêm suất bắt đầu sau 172800 giây ⇒ có `cb-day-nav` và `href="#ngay-`.

- [x] Chạy, xác nhận đỏ; viết `key`, `weekday`.
- [x] View: cột trái poster (`col-lg-3`), cột phải (`col-lg-9`) gồm thông tin rồi `h2` "Lịch chiếu"; khi có từ hai ngày thêm `<nav class="cb-day-nav" aria-label="Chọn ngày chiếu">` mỗi liên kết hiện `weekday` và `dd/mm`, trỏ `#ngay-{key}`; mỗi `section.cb-day-group` có id tương ứng. Thứ tự trên điện thoại: poster, thông tin, lịch.
- [x] CSS nút ngày cao tối thiểu 44 px, xuống dòng khi hẹp.
- [x] Chạy lại, xanh; commit `feat(ui): put showtimes beside the poster with day shortcuts`.

### Task 3: Chọn ghế hai cột

**Files:** Modify `resources/views/layouts/main.blade.php`, `resources/views/showtimes/seats.blade.php`, `public/assets/css/seat-map.css`; Test `tests/Feature/Public/SeatMapTest.php`.

**Produces:** `@yield('container_class', 'container')` ở ba khung (menu, `main`, chân trang) của `layouts/main`.

- [x] Test đỏ:

```php
public function test_summary_sits_in_the_side_column_after_the_map(): void
{
    $id = $this->insertBookableShowtime();
    $this->insertSeat($id, 11, 'A1', 'A', 1, 'Standard', 75000, 'available');

    $body = $this->page(['showtime_id' => (string) $id])->getBody();

    $last = -1;
    foreach (['class="seat-layout"', 'class="seat-map"', 'class="seat-aside"', 'id="seat-selection"', 'id="hold-panel"'] as $needle) {
        $position = strpos($body, $needle);
        $this->assertNotFalse($position, $needle);
        $this->assertGreaterThan($last, $position, $needle);
        $last = $position;
    }
    $this->assertStringContainsString('container-xxl', $body);
}
```

- [x] Chạy, xác nhận đỏ.
- [x] View: `@section('container_class', 'container-xxl')`; bọc `div.seat-layout` gồm `div.seat-layout-map` (màn hình, sơ đồ, chú thích, hướng dẫn phím) và `div.seat-aside` (`#seat-selection`, `#hold-panel`). Giữ liên kết bỏ qua sơ đồ. Đổi khung `alert-info` hướng dẫn thành đoạn `text-muted`, giữ nguyên câu chữ.
- [x] CSS: dưới 1200 px `.seat-aside { display: contents; }` để thanh dính đáy vẫn tính theo `.seat-layout`; từ 1200 px `.seat-layout` là lưới `minmax(0, 1fr) 18rem`, `.seat-aside` `position: sticky; top: 1rem; align-self: start; max-height: calc(100vh - 2rem); overflow-y: auto`, mỗi dòng `#seat-selection li` căn hai đầu và xuống dòng được. Cỡ ghế và nhãn hàng theo D6; nền ghế theo D7.
- [x] Chạy `SeatMapTest`, `tests/Integration/Showtime`, `SeatMapCheckoutLinkTest.mjs`, xanh; commit `feat(ui): move the seat summary into a side column`.

### Task 4: Kiểm tra, review, docs

**Files:** Modify `TASKS.md` (dòng mới 7.8), `HANDOFF.md`, plan này.

- [x] Kiểm trình duyệt ở 1366, 1200, 1199 và 375 px: không tràn ngang; Review Focus 1, 3, 4, 5; luồng giữ ghế tới checkout bằng bàn phím; ảnh bị chặn thì banner vẫn đọc được; đo tương phản ghế trống mới, nút ngày, chữ banner. Chụp "sau", gửi người dùng xem.
- [x] Chạy test theo D9, ghi số dòng DB verify trước và sau.
- [x] Codex review toàn nhánh; sửa finding đã kiểm chứng.
- [x] Xóa dữ liệu thử theo P3, `graphify update .`, ghi "Kết quả thực thi" (gồm phần chưa kiểm), commit docs, hỏi merge.

---

## Kết quả thực thi (01/12/2026)

Task 0–4 xong trên `feature/ui-layout-v2` (từ `main` = `4a31981`, mã đến `faf2929`). Sau khi người dùng duyệt, `main` trên máy fast-forward tới `ac2b609` + commit ghi merge; chưa push.

| Commit | Nội dung |
|---|---|
| `13b65ed` | File plan này |
| `71b99fe` | Task 1: banner phim nổi bật, lưới poster đều |
| `baac347` | Task 2: lịch chiếu cạnh poster, nút chọn ngày |
| `99ae7d1` | Task 3: trang ghế hai cột |
| `ca0bc47` | Sửa lỗi thấy khi kiểm trình duyệt |
| `faf2929` | Sửa finding review |

### Bằng chứng

- Mốc gốc tại `4a31981`: 17 file jsdom đạt; `tests/Unit/Services/Catalog` `OK (61 tests, 110 assertions)`; `tests/Feature/Public` `OK (149 tests, 596 assertions)`.
- Mỗi task chạy test mới và thấy đỏ đúng lý do trước khi sửa: thiếu `hero()`, thiếu `key`/`cb-day-nav`, thiếu `seat-layout`.
- Test D9 tại `faf2929`, stack verify (UUID `ac980b57-…`): unit `OK (738 tests, 2207 assertions)`, feature `OK (1010 tests, 16157 assertions)`, `tests/Integration/Showtime` `OK (172 tests, 1672 assertions)`, 17/17 file jsdom đạt. Số dòng 37 bảng DB test trước và sau không đổi.
- Trong lúc chạy D9, thư mục có sửa đổi chưa commit của phiên khác (xem "Việc ngoài phase").

### Kiểm trình duyệt (Edge headless, dữ liệu thử trên dev)

- 1366, 1200, 1199, 375 px: ba trang không tràn ngang. Banner thêm mốc 768 và 767 px.
- Review Focus 1: tên phim trên banner cắt 3 dòng, mô tả 4 dòng. Ảnh bị chặn: chữ và nút vẫn đọc được (Edge hiện biểu tượng ảnh hỏng).
- Review Focus 3: ở 1366 px phòng 22 cột vừa khung (875 px); ở 1200 px sơ đồ cuộn trong cột (875/793), cột phải không bị đè.
- Review Focus 4: giữ 8 ghế ở 1366×768, cột phải cao 587 px nên chưa cần cuộn; ở 1366×500 cột cuộn bên trong (587/468). "Tiếp tục thanh toán" bấm được bằng chuột (kiểm điểm trúng) và bàn phím, tới `/checkout`.
- Review Focus 5: ở 375 px thanh giữ ghế dính đáy ngay từ đầu trang, không che hàng ghế cuối.
- Chọn 8 ghế bằng phím, giữ, sang checkout, quay lại bỏ giữ: đạt ở 1366, 1200, 1199, 375 px, với phiên khách (không đăng nhập).
- Tương phản: chữ ghế trống 14,47, viền ghế trống 4,68, viền nút ngày 4,13, nút "Đặt vé" 10,1, chữ phụ thấp nhất 6,63.

### Lệch so với plan

1. Dưới 1200 px cả `.seat-layout` và `.seat-aside` đều `display: contents` (plan chỉ `.seat-aside`). Giữ khung bọc thì ở 375 px thanh giữ ghế bị đẩy một phần ra ngoài màn hình khi chưa cuộn tới sơ đồ.
2. Ảnh banner từ 768 px cao tối thiểu 22rem và giãn theo cột chữ (plan: cao 22rem); cao cố định để lại dải hở khi chữ cao hơn.
3. Tên phim trong lưới luôn chừa hai dòng để thẻ cao bằng nhau (finding review).
4. Tiêu đề nhóm ngày hiện thêm thứ ("Thứ Năm, 03/12/2026").
5. `container-xxl` làm trang ghế rộng hết màn hình từ 576 đến 1399 px, kể cả dưới 1200 px.
6. Review chạy trước test D9 (theo `HANDOFF.md`, mục "Cách làm từ P5"), plan ghi thứ tự ngược lại.

### Review (Codex, chỉ đọc, tắt fast, một lượt trên `4a31981..ca0bc47`)

`CHANGES REQUESTED`, 5 finding mức thấp. Bản sửa `faf2929` **chưa review lại** (plan chỉ một lượt).

| Finding | Xử lý |
|---|---|
| Thẻ phim lệch chiều cao | Sửa; đo 6 thẻ cùng cao ở 1366 và 375 px |
| Test nút ngày không bắt được hai nút trỏ cùng một ngày | Sửa: so danh sách đích với danh sách nhóm ngày |
| Test cột tóm tắt chỉ kiểm thứ tự chuỗi | Sửa: kiểm quan hệ cha–con bằng DOMXPath |
| `safePosterUrl()` nhận URL `https` không có host (`https://?image`) | Không sửa: hàm có từ trước, hậu quả là ảnh không tải |
| `SLUG_PATTERN` dùng `$` nên nhận slug có xuống dòng ở cuối | Không sửa: mẫu dùng chung có từ trước, ngoài phạm vi plan |

### Chưa kiểm

Full integration (D9), Lighthouse, thiết bị thật, trình đọc màn hình, forced colors, reduced motion, browser pane (chỉ dùng Edge headless), luồng khi đã đăng nhập, bấm thật nút chọn ngày trên trình duyệt.

### Dữ liệu dev

Sao lưu trước phase: `Downloads/cinema_booking_backups/dev-before-ui-layout-20261201.sql`. Đã xóa đúng dòng thử theo id (tài khoản, 6 phim, rạp, phòng, 220 ghế, 8 suất, 660 ghế suất, 6 lượt giữ, 6 phiên khách), 44 phiên web của lượt kiểm và ảnh trong `public/assets/uitest/`. Số dòng DB dev như trước, trừ `cache` 78 thành 90 và `cache_locks` 0 thành 1 (tự hết hạn).

### Việc ngoài phase thấy khi làm

Khoảng 12:52, phiên "Đẩy project lên GitHub" sửa `.gitignore`, `README.md`, `THIRD-PARTY-NOTICES.md`, `docker/php/Dockerfile`, `docs/architecture.md`, `docs/requirements.md` trong cùng thư mục (chưa commit; phiên này không đụng), tạo nhánh `github-main` (commit mồ côi `79cc91f`) và remote `origin`; người dùng đẩy lên GitHub. `79cc91f` chứa mã tương đương `99ae7d1`, **chưa có** `ca0bc47` và `faf2929`.
