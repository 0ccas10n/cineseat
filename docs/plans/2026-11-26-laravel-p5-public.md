# P5 — Public trên Laravel (home, phim, suất chiếu, sơ đồ ghế, concession): Implementation Plan

> **Cho agent thực thi:** làm theo AGENTS.md mục 6.2 và mục "Cách làm từ P5" trong HANDOFF. Claude Code là **writer duy nhất** (viết code, chạy test, commit trên nhánh phase **trước** review, sửa bằng commit sau). Codex **chỉ đọc**, review gối đầu theo mã commit. Nhánh `feature/laravel-p5-public` (điểm tách: Q-P5-10). Steps dùng checkbox (`- [ ]`).
> **Trạng thái: r3 (26/11/2026).** r3 bổ sung kết quả Codex đầu phase (mục "r3" ngay trước "Ca test bắt buộc"; mục đó **đè** lên Task tương ứng nếu lệch), không đổi quyết định đã duyệt. **r2, ĐÃ DUYỆT:** Người dùng duyệt Q-P5-1…Q-P5-16 theo đề xuất (Q-P5-2: API ra ngoài `web`; Q-P5-10: tách từ `main`; Q-P5-15: cho gọi Codex) và mục "Quyền xin duyệt một lần", trong phiên lập plan ngày 26/11. Chưa bắt đầu Task 0. Gọi thử Codex: `codex exec -s read-only --ephemeral` thoát 0 sau 21 giây, model `gpt-6.2-sol`, trả đúng `27f7928 feature/laravel-p4-identity`, `git status` không đổi. Thay thế nháp `2026-11-27-draft-laravel-p5-public.md` (giữ lại, không dùng). r1 đối chiếu nháp với source tại `27f7928` (chỉ đọc, chưa chạy test).

**Goal:** Chuyển 5 route công khai từ Router cũ sang controller Laravel, FormRequest và Blade, đọc dữ liệu qua Eloquent: `GET /`, `GET /movies`, `GET /showtimes/seats`, `GET /api/showtime-seats`, `GET /api/concessions`. Hợp đồng HTTP giữ nguyên: mã trạng thái, body (HTML và JSON), header, 404/405/503. Markup giữ nguyên để `seat-map.js` chạy không phải sửa. Trang công khai không tạo visitor. API công khai và `/health` không ghi phiên. Ngoại lệ có chủ ý, chờ duyệt: Q-P5-2 (API ra ngoài `web`) và Q-P5-14 (`HEAD`, `/movies/`, cookie `XSRF-TOKEN`).

**Architecture:**
- **Đọc dữ liệu:** `App\Services\Catalog\PublicCatalogService` dựng truy vấn bằng Eloquent builder. Điều kiện, cột và thứ tự giữ đúng như SQL của model PDO cũ. Kết quả trả về là giá trị thô, không qua cast enum (Q-P5-4).
- **Chuẩn hoá cho view:** logic thuần (sắp và gom ghế, trạng thái hiệu lực, poster/slug an toàn, gom suất theo ngày) được chép nguyên văn từ controller cũ sang `MoviePresenter` và `SeatMapPresenter`. Hai class này không chạm DB nên test unit được.
- **HTTP:** controller Laravel trong `app/Http/Controllers/Public/`, FormRequest trong `app/Http/Requests/Public/`. Trang HTML nằm trong nhóm `web` (layout cần trạng thái đăng nhập để vẽ nav). Hai API JSON nằm ngoài `web`, giống `/health` (Q-P5-2).
- **Phần còn lại vẫn chạy Router cũ qua `LegacyBridge`.** Router cũ vẫn giữ danh sách method của các path đã chuyển, để 405 và `Allow` không đổi (Q-P5-3).
- **Code cũ bị xóa trong P5:** `HomeController`, `ShowtimeController`, `ConcessionController`, 3 view trang và các method đọc công khai của model PDO không còn caller. Giữ lại `Showtime::findBookableById` (`/checkout` thuộc P7 còn dùng), `errors/*` và `health/*` (route cũ còn dùng).

**Tech Stack:** Laravel 13.43.0, Eloquent, Blade, MySQL 8.4.11, PHPUnit 10.5, PHP 8.4.13, jQuery/Bootstrap 5.3.3 (giữ nguyên), jsdom cho test JS.

**Spec:**
- Roadmap `docs/plans/2026-11-23-laravel-full-migration-roadmap.md`: mục P5–P9 (mẫu 6 bước, hàng P5) và Global Constraints.
- Plan P4: Q-P4-3, Q-P4-5, Global Constraints, Rủi ro.
- Plan P3: mục "Rủi ro đã ghi nhận".
- HANDOFF: "Cách làm từ P5".
- Hành vi hiện có của `app/Controllers/{HomeController,ShowtimeController,ConcessionController}.php`, `app/Legacy/Models/{Movie,Showtime,ShowtimeSeat,Concession}.php`, `app/Views/{home/index,movies/detail,showtimes/seats}.php`, hook trong `routes/legacy.php`, và bộ test hiện có.

---

## Đã xác minh trong source và giả định

Đối chiếu bằng đọc source tại HEAD `27f7928` (`main` và `feature/laravel-p4-identity` cùng commit này). **Chưa chạy test nào**; mục "đã xác minh" nghĩa là `SOURCE_INSPECTION`.

| # | Nội dung | Loại |
|---|---|---|
| V1 | Route công khai trong `routes/legacy.php`: `/`, `/movies`, `/showtimes/seats`, `/api/showtime-seats`, `/api/concessions`, `/checkout`, `/health`. Handler 404/405 cũ gọi `HomeController::notFound()`/`methodNotAllowed()`. Hook cũ không đọc visitor cho 2 API công khai, **nhưng** từ P4 cả hai chạy trong nhóm `web`: có `StartSession` (ghi `sessions`, `Set-Cookie`) và `ValidateVisitorSession` (1 SELECT khi phiên có visitor; `AuthNavigationTest::testApiRoutesUnchanged`) | đã xác minh (sửa nháp) |
| V2 | `routes/bridge.php`: `/health` và fake IPN nằm ngoài `web`; fallback `any('/')` và `any('{any}')` đi vào `LegacyBridge` trong `web` bỏ `PreventRequestForgery` | đã xác minh |
| V3 | `Showtime::findBookableById` có 2 caller (`ShowtimeController`, `CheckoutController`) và còn được `ShowtimeCreatorTest` dùng. `Movie::findNowShowing/findPublishedBySlug/findBookableShowtimes` chỉ có `HomeController` và `MovieModelTest`. `ShowtimeSeat::findByShowtime` chỉ có `ShowtimeController`. `Concession::findActiveOrdered` chỉ có `ConcessionController` và `ConcessionModelTest` | đã xác minh (grep) |
| V4 | `app/Models/Showtime` cast `status` sang `ShowtimeStatus`, `app/Models/ShowtimeSeat` cast `status` sang `ShowtimeSeatStatus`. `Movie` không cast `status` và `release_date`. Cột `status` có collation `utf8mb4_0900_ai_ci`, nên CHECK so sánh không phân biệt hoa thường | đã xác minh (schema dump, model) |
| V5 | `View::escape()` = `htmlspecialchars($v, ENT_QUOTES, 'UTF-8')`, không có `ENT_SUBSTITUTE`. Blade `e()` có `ENT_SUBSTITUTE` | đã xác minh `View.php`; phần Blade theo hiểu biết framework, chưa đọc vendor |
| V6 | `errors/404.php` là fragment `<div>` không có `<html>`. `/movies` và `/showtimes/seats` trả 404 bằng fragment này **không layout**. Handler 404 chung của Router cũ thì dùng layout `main` | đã xác minh |
| V7 | `health/unavailable.php` là trang HTML đầy đủ. Mọi trang công khai trả nó khi lỗi DB, kèm log `[home]`, `[movies.detail]`, `[showtime.seats]` qua `ExceptionSummary::of()` | đã xác minh |
| V8 | JSON: seat API dùng `JSON_UNESCAPED_UNICODE \| JSON_UNESCAPED_SLASHES \| JSON_THROW_ON_ERROR`; concession dùng `JSON_THROW_ON_ERROR \| JSON_UNESCAPED_UNICODE`, tức **có** escape `/`. Content-Type là `application/json; charset=utf-8`. Concession trả khóa `priceVnd`/`imagePath` từ model rồi đổi thành `price_vnd`/`image_path` | đã xác minh |
| V9 | `bootstrap/app.php` render mọi `PDOException` (gồm `QueryException`) thành `LegacyBridge::UNAVAILABLE_HTML`, nên controller mới phải tự bắt lỗi để giữ body riêng của từng route | đã xác minh |
| V10 | Trait `LegacyHttpDispatch` gửi request qua kernel Laravel, nên route Laravel cũng đi qua được. `Set-Cookie` chỉ có trong response trả về khi tạo hoặc xoay visitor. `setPdo` dùng chung PDO fixture | đã xác minh |
| V11 | `ApiErrorResponseTest::testWrongMethodOnApiRouteIsJson405` và `testHtmlPathsKeepHtmlErrors` gọi thẳng `Router` cũ trên `/api/concessions` và `POST /` | đã xác minh |
| V12 | `SeatMapCheckoutLinkTest.mjs` (thư mục `tests/JavaScript/`) dùng khung HTML tĩnh tự viết, không render view. Vì vậy jsdom **không** bắt được lệch markup Blade | đã xác minh |
| V13 | `config/app.php` và `config/cinema/app.php` đều đặt timezone `Asia/Ho_Chi_Minh`; connection DB dùng `+00:00` | đã xác minh |
| V14 | Layout Blade P4 (`layouts/main.blade.php`) dùng `Auth::user()`, còn layout cũ dùng cờ `nav_authenticated` từ `currentSessionRow()` | đã xác minh |
| V15 | **Lỗi chặn trong thiết kế nháp:** `routes/bridge.php` khai báo `Route::any('/')`, nạp **sau** `routes/web.php` (`then:` của `withRouting`). `RouteCollection::addToCollections` khóa theo method + URI, nên bản `any` **ghi đè** `GET /` của Laravel: trang chủ vẫn vào bridge, Router cũ (đã mất handler `/`) trả lỗi. `{any}` không trùng URI nên các path khác không bị | đã xác minh vendor; ca RED ở Task 4 phải xác nhận |
| V16 | POST `/movies`, `/showtimes/seats`, API đã chuyển rơi vào `any('{any}')` → Router cũ; muốn giữ 405 thì Router cũ phải còn path (Q-P5-3) | đã xác minh source |
| A2 | CHECK `ai_ci` nhận `'Held'`/`'OPEN'`. Đọc giá trị đó qua cast enum ném `ValueError`, nên trang trả 500 | giả định; ca RED ở Task 1/5 xác nhận |
| A3 | `{{ }}` của Blade giữ newline ngay sau echo, còn `<?= ?>` nuốt newline đó, nên khoảng trắng khác nhau | giả định theo cách Blade biên dịch; parity test so sánh sau khi chuẩn hoá khoảng trắng |
| V17 | Tài khoản bị khóa giữa phiên: `ValidateVisitorSession` trong nhóm `web` đã đăng xuất, cả bridge lẫn route Laravel. Nav cũ và Blade cùng kết quả (nháp ghi A4) | đã xác minh; vẫn giữ ca test Task 3 |
| V18 | `HEAD`: Router cũ khớp đúng method nên `HEAD /` trả **405**; route GET của Laravel nhận HEAD → **200** (nháp ghi A5) | đã xác minh source |
| V19 | Laravel khớp URI sau khi `rtrim('/')` và `rawurldecode`: `/movies/` sẽ 200, Router cũ trả 404 | đã xác minh `UriValidator` |
| V20 | Route GET trong `web` có `PreventRequestForgery` sẽ gửi thêm cookie `XSRF-TOKEN`; bridge hiện bỏ middleware này nên trang công khai chưa có cookie đó | đã xác minh source |
| V21 | Trên route Laravel, lỗi storage ở session/visitor → handler chung trả `UNAVAILABLE_HTML` 503 (+ `no-store`, `no-referrer`); chỉ lỗi truy vấn dữ liệu mới tới controller (`health/unavailable`). Test 503 phải tiêm lỗi **đúng câu truy vấn dữ liệu** (`FaultInjectingPdo::failExecute`) | đã xác minh `bootstrap/app.php`, `ValidateVisitorSession` |
| V22 | Test hiện có sẽ đỏ vì P5: `BridgeHttpTest::test_home_via_laravel_equals_legacy_html` (gọi Router cũ `GET /`); nếu duyệt Q-P5-2 thêm `AuthNavigationTest::testApiRoutesUnchanged` (đếm 1 SELECT) và `LegacyAuthBridgeTest::test_deferred_visitor_storage_failure_is_logged` (dùng `/api/concessions`). `AuthNavigationTest::testPublicPagesOnlySelectSession` dự kiến vẫn xanh | đã xác minh source; kết quả đỏ/xanh chưa chạy |

---

## Quyết định cần duyệt

| # | Câu hỏi | Đề xuất | Hệ quả / phương án khác |
|---|---|---|---|
| Q-P5-1 | Phạm vi route | Chuyển 5 route ở Goal. **Không** chuyển `/checkout` (P7, cùng booking) và `/health` (giữ trên bridge ngoài `web` tới P10/P11; `AuthControllerIntegrationTest` còn dùng `HealthController`) | P5 nhỏ. `Showtime::findBookableById` cũ tồn tại song song với service mới tới P7 (rủi ro lệch điều kiện, xem Rủi ro). Phương án khác: chuyển luôn `/health` (thêm khoảng 4 file, phải sửa test Auth) |
| Q-P5-2 | Nhóm middleware (**đổi hành vi so với HEAD**, V1) | 3 trang HTML trong `web`. 2 API JSON ở file mới `routes/public.php`, nạp trong `then:` bằng `Route::middleware([])`, ngoài `web`: không cookie, không ghi `sessions` mỗi lần tải sơ đồ ghế, không tranh ghi phiên với `/api/holds/current`; lỗi bảng `sessions` không biến JSON 503 thành HTML 503 | Khôi phục hợp đồng trước P4. Hệ quả: sửa assertion 2 test (V22); gọi API không còn gia hạn phiên và không tự đăng xuất visitor bị thu hồi (request `web` kế tiếp vẫn làm). Phương án khác: giữ trong `web` (không đổi hành vi, bỏ `routes/public.php`, không sửa 2 test) |
| Q-P5-3 | Route `/` và 405 cho path đã chuyển (V15, V16) | (a) `routes/bridge.php`: thay `Route::any('/')` bằng `Route::match(['POST','PUT','PATCH','DELETE','OPTIONS'], '/')->fallback()`. (b) `routes/legacy.php` giữ bảng `$movedToLaravel = ['/' => ['GET'], …]`, đăng ký method đó với handler ném `LogicException('moved to Laravel')`, không bao giờ chạy qua HTTP; method khác vẫn ra 405 + `Allow` như cũ | `ApiErrorResponseTest` không đổi. Phương án khác cho (b): tự render 405 bên Laravel (nhân bản body, diff lớn). Bảng bị xóa ở P11 |
| Q-P5-4 | Cách đọc dữ liệu (A2) | Service dùng Eloquent builder (`Movie::query()`, `Showtime::query()->join(...)`, …) với `select` tường minh và **`toBase()->get()`**, trả mảng giá trị thô giống PDO cũ. Không đọc thuộc tính có cast enum | Presenter cũ dùng nguyên, trạng thái lạ vẫn hiện "Không rõ" như cũ, không `ValueError`. Phương án khác: dùng model có cast enum và chặn `ValueError` (đổi hành vi với dữ liệu lệch hoa thường) |
| Q-P5-5 | Nơi đặt logic chuẩn hoá | Chép **nguyên văn** sang `app/Services/Catalog/MoviePresenter.php` và `SeatMapPresenter.php` (class `final`, method thuần, comment tiếng Việt giữ nguyên ý) | Logic không phụ thuộc DB nên phần lớn ca unit SQLite cũ thành unit thuần. Controller chỉ còn điều phối (AGENTS 3.2) |
| Q-P5-6 | Validate input GET | FormRequest `MovieSlugRequest` (`slug` khớp `/^[a-z0-9][a-z0-9-]{0,199}$/`, chỉ nhận chuỗi) và `ShowtimeIdRequest` (`/^[1-9][0-9]{0,18}$/` cộng kiểm `≤ PHP_INT_MAX`, chỉ nhận chuỗi). `failedValidation()` ném `HttpResponseException` mang đúng body cũ: 404 fragment cho trang, JSON 400 `invalid_request` cho API. Không dùng rule `integer` của Laravel | Theo AGENTS 3.2 mà không đổi mã lỗi. Phương án khác: parse trong controller như cũ (ít file hơn, lệch quy ước) |
| Q-P5-7 | View và parity | Blade chép markup từ view cũ: `home/index`, `movies/detail`, `showtimes/seats`, cùng bản Blade của `errors/404` và `health/unavailable` cho route Laravel. Bản PHP cũ của `errors/*` và `health/*` giữ cho route cũ tới P11. Test `BladeParityTest` render cả hai engine với cùng dữ liệu, chuẩn hoá khoảng trắng giữa thẻ, rồi `assertSame`. Phần so 3 view trang bị xóa cùng view cũ ở Task 7; phần `errors`/`health` giữ tới P11 | Bắt lệch markup mà jsdom không thấy (V12). Phương án khác: golden file HTML commit vào `tests/Fixtures/` (giữ được sau khi xóa view cũ nhưng thêm file cần bảo trì) |
| Q-P5-8 | Port test | Unit SQLite (`HomeControllerTest` 28 method, `ShowtimeControllerTest` 32 method): ca logic thuần chuyển thành unit presenter; ca cần DB hoặc HTTP chuyển thành Feature trên MySQL (kế thừa `ModelTestCase`, rollback); ca lỗi DB dùng `FaultInjectingPdo` qua `setPdo`. **Giữ assertion.** `MovieModelTest` (30) và `ConcessionModelTest::testFindActiveOrderedExcludesInactiveAndSortsByName` chuyển sang `PublicCatalogServiceTest`. Integration qua HTTP (`HomeControllerIntegrationTest` 14, `ShowtimeSeatsIntegrationTest` 20, `ConcessionApiTest` 2, `ApiErrorResponseTest` 5) **giữ nguyên file và chỗ**, vì trait đã gửi qua kernel (V10) | Số method đếm theo `function test`, chưa tính data provider; writer lập bảng ánh xạ ca cũ sang ca mới có số lượt. Đưa integration sang `tests/Feature/` để P11 làm, tránh đổi namespace hàng loạt |
| Q-P5-9 | Header và JSON | Trả `response($body, $status, [...])` với Content-Type ghi tường minh (`text/html; charset=utf-8`, `application/json; charset=utf-8`) và **đúng cờ `json_encode` của từng route** (V8). Không dùng `response()->json()` mặc định | Tránh `charset=UTF-8` viết hoa, tránh `\u00ea` và `\/` lệch byte. Concession vẫn escape `/` như cũ |
| Q-P5-10 | Điểm tách nhánh | `main` đã fast-forward tới `27f7928` (reflog 26/11), trùng đỉnh `feature/laravel-p4-identity`. Đề xuất tách từ `main` | Hai điểm tách cho cùng cây mã; chỉ khác tên gốc để review `main..HEAD` |
| Q-P5-11 | Xóa code cũ trong P5 | Xóa `app/Controllers/{Home,Showtime,Concession}Controller.php`, `app/Views/{home/index,movies/detail,showtimes/seats}.php`, các method ở V3 không còn caller, `tests/Unit/Controllers/{Home,Showtime}ControllerTest.php` (đã port) và `tests/Integration/Models/MovieModelTest.php` (đã port). Handler 404/405 của Router cũ render inline bằng `View` cùng template, không qua `HomeController` | Đúng bước 6 của roadmap. Comment còn trỏ tới class đã xóa (ví dụ `ShowtimePublisher.php:665`) đổi sang presenter mới |
| Q-P5-12 | Đo tốc độ test (HANDOFF mục 6, nháp test-speedup) | Làm ở Task 0, **không sửa file repo**, xem mục "Đo tốc độ test". Chỉ báo số; đổi `Dockerfile`/compose/chỗ đặt mã là việc riêng, duyệt riêng | Bỏ cách 5 của nháp (dùng lại app giữa các request: dễ che lỗi session/CSRF, trái Q-P4-1). Cách 2, 4 chưa xét |
| Q-P5-13 | Review chặn task kế | HANDOFF chặn auth, khóa ghế, thanh toán. Đề xuất **chặn riêng Task 4** (seam routing, nhóm `web`, handler 404/405 chung) và Task 5 nếu duyệt Q-P5-2 (đổi nhóm session của API) | Task còn lại không chặn |
| Q-P5-14 | Khác biệt do Laravel: `HEAD` 200 (V18), `/movies/` 200 (V19), thêm cookie `XSRF-TOKEN` (V20) | **Chấp nhận** cả ba (giống `/login` từ P4); ghim `HEAD` bằng 1 ca test | Phương án khác: chặn để giống cũ (thêm middleware riêng) |
| Q-P5-15 | Gọi Codex CLI từ Claude | `codex exec -s read-only --ephemeral -C <repo> -o <file kết quả> "<prompt>" < /dev/null` (`codex-cli 0.169.0` có trên máy, mới chạy `--help`). Nội dung repo được gửi tới OpenAI. Sandbox chỉ đọc **vẫn đọc được mọi file**, kể cả `.env`: prompt cấm, không chặn kỹ thuật được | Không đồng ý: người dùng tự chạy Codex, Codex ghi finding vào file |
| Q-P5-16 | Luật "đụng session/config dùng chung thì chạy đầy đủ ngay" | Task 4, 6: T-chung. Sau Task 5 (đổi `bootstrap/app.php` và nhóm session): unit + feature + integration đầy đủ (~25 phút, không sửa file trong lúc chạy) | Phương án khác: chạy đầy đủ sau cả Task 4, 5, 6 (thêm ~50 phút) |

---

## Quyền xin duyệt một lần (cả phase P5)

Quyền chỉ có hiệu lực cho phiên P5 này. Phiên sau phải xin lại (AGENTS 6.2 mục 1).

| Nhóm | Được tự chạy, không hỏi lại | Vẫn phải hỏi riêng |
|---|---|---|
| Git | `git switch -c feature/laravel-p5-public main`; `git add <path>` theo path; commit plan ở Task 0; commit mỗi task **trước** review; commit sửa finding; commit docs cuối phase | push, merge/fast-forward `main`, reset/restore/stash/clean/rebase, xóa nhánh |
| Docker (verify `cbcancelapiverify20261030a`) | `exec -T app` cho PHPUnit, `php -l`, `php artisan route:list`, lệnh đo tốc độ (chỉ ghi `/tmp` trong container và `storage/` đã gitignore); `--profile mail start` nếu stack đang dừng; Cổng D8 `--profile scheduler ps -a scheduler` | `down`/`down -v`, `up`/recreate, đổi compose |
| Docker (disposable `cbp5disposable<ngày>`) | Tạo stack mới từ `compose.verify.yaml` (chỉ `db app`), chạy destructive, rồi `down -v` **chính project đó**; kiểm UUID khác `ac980b57-…` trước khi chạy | Dùng lại project hay volume khác |
| Docker (dev `cinema_booking`) | `exec app php artisan route:list`; smoke `curl` tới `localhost:8080` (GET trang và API; luồng giữ ghế qua `/api/holds` bằng cookie của curl, hold tự hết hạn sau 5 phút) | `down -v`, `migrate` có ghi, đọc hoặc ghi `.env` |
| DB | Query **chỉ đọc** trên verify và dev: precheck `BINARY` (Task 0), đếm 37 bảng trước và sau mỗi lượt test. Trên verify: `DELETE` theo id cho đúng các hàng thừa do test P5 sinh ra, ghi danh sách vào HANDOFF | Mọi ghi khác, mọi ghi trên dev ngoài phần smoke đã liệt kê |
| Codex (nếu duyệt Q-P5-15) | Gọi `codex exec -s read-only` để liệt kê bất biến, review theo mã commit và review toàn nhánh | Cho Codex quyền ghi; `--dangerously-*`; `--trust` |
| WSL2 (tùy chọn) | không nằm trong quyền này | Clone sang WSL2 và dựng stack đo: hỏi riêng khi tới bước đó |
| Khác | `graphify update .`; ghi `TASKS.md`, `HANDOFF.md`, plan, roadmap | Cài skill, hook, MCP hay dependency mới |

---

## Global Constraints

- Không đổi schema, migration hay `database/schema/mysql-schema.sql`.
- Mọi model hay lớp Eloquent mới đi qua `App\Models\Model`. P5 **không ghi** DB ở route công khai, không ghi pivot, không thêm cast (đặc biệt không thêm cast `date` cho `release_date`; rủi ro P3).
- Một mốc `asOf` UTC (`new DateTimeImmutable('now', UTC)`) cho mỗi request, dùng chung cho phim và suất như cũ. Bind qua `UtcMySqlConnection` (DATETIME(6), giữ micro giây). So `expires_at <= now` bằng chuỗi `Y-m-d H:i:s.u` như cũ.
- Giờ hiển thị dùng `date_default_timezone_get()` như code cũ. Dưới Laravel giá trị này là `config('app.timezone')` = `Asia/Ho_Chi_Minh` (V13). Không đổi sang nguồn khác.
- Blade chỉ in dữ liệu bằng `{{ }}`; không dùng `{!! !!}` cho dữ liệu. Giữ class, id, `data-*`, `aria-*`, thuộc tính `hidden`, vị trí thẻ `<link>`/`<script>` cuối nội dung, và chuỗi tiếng Việt từng ký tự.
- Không ghi payload ghế ra ngoài kèm `hold_id`/`booking_id`.
- Log lỗi giữ prefix cũ và qua `ExceptionSummary::of()`, không SQL, không giá trị bind (`LogLeakTest` phải xanh).
- `TrimStrings` và `ConvertEmptyStringsToNull` vẫn tắt toàn cục. FormRequest tự kiểm `is_string`, vì `?slug[]=` cho ra mảng.
- Comment trong file mới viết bằng tiếng Việt; tên class, hàm, biến bằng tiếng Anh. Shortcut ghi theo mẫu `shortcut: <giới hạn>, <khi nào nâng cấp>`.
- Cổng D8 trước mọi lượt PHPUnit trên verify dùng chung. Lệnh PHPUnit và UUID verify giống plan P4 (Global Constraints). Số dòng 37 bảng trước bằng sau; chỉ `sessions`/`cache` được lệch tạm và phải về 0 trước khi đóng task.

## Vai và review (gối đầu)

| Giai đoạn | Claude Code (writer duy nhất, test, commit) | Codex (chỉ đọc), cùng lúc đó |
|---|---|---|
| Đầu phase | Chốt plan | Liệt kê bất biến phải giữ và ca test còn thiếu |
| Task N | Test RED rồi code, chạy nhóm liên quan | Review commit của task N−1 |
| Xong task N | Commit, sang task kế (trừ task chặn, Q-P5-13) | Review commit task N |
| Cuối phase, bước 1 | Sửa finding | Review toàn nhánh `main..HEAD` |
| Cuối phase, bước 2 | Full suite **một lần**, smoke, docs, commit | Soạn trước phần việc P6 |

- Codex review theo mã commit, không đọc file đang sửa dở; không bên nào khác được ghi.
- Review toàn nhánh xong **và sửa xong** rồi mới chạy full suite.
- Finding xử lý qua skill `receiving-code-review`: kiểm trong source trước khi sửa; sửa bằng commit sau.

## Test theo tầng

| Tầng | Khi nào | Phạm vi |
|---|---|---|
| T-nhóm | Mỗi Step RED/GREEN | File test mới của task, cộng file integration của đúng route (`Integration/Home/*`, `Integration/Showtime/ShowtimeSeatsIntegrationTest.php`, `Integration/Booking/ConcessionApiTest.php`, `Integration/Routing/ApiErrorResponseTest.php`), cộng jsdom `SeatMapCheckoutLinkTest.mjs` khi chạm seat map |
| T-chung | Task chạm `routes/legacy.php`, `routes/bridge.php`, `routes/public.php`, `bootstrap/app.php` (Task 4–7) | T-nhóm cộng unit đầy đủ, feature đầy đủ, `Integration/{Security,Routing,Auth}`, `Integration/Booking/CheckoutPageTest.php`, `Integration/Admin/AdminMovieArchiveTest.php`, `Integration/Hold/HoldApiTest.php` |
| T-đủ | Một lần sau Task 5 (Q-P5-16) | unit, feature, integration đầy đủ (kèm `--log-junit storage/junit-p5.xml`) |
| T-cuối | Một lần, sau khi review toàn nhánh đã xong và đã sửa (Task 8) | unit, feature, integration, destructive (disposable), jsdom 9/9; 37 bảng trước bằng sau |

Baseline P5 (tại `fd9a8d6`, HEAD chỉ thêm docs; không chạy lại ở Task 0): unit 534/1362, feature 250/4829, integration 1531/32076, destructive 17/2388, jsdom 9/9; 37 bảng DB test sạch.

## Đo tốc độ test (Task 0, Q-P5-12)

Chưa có số đo nào. Chạy trên verify dùng chung, không sửa file repo, giới hạn khoảng 30 phút. A = hiện trạng, B = opcache CLI bật tạm qua ini trong `/tmp` của container (`-e PHP_INI_SCAN_DIR=":/tmp/p5ini"` để tiến trình con được thừa hưởng env cũng nhận).

1. `php -m` có opcache không; `ini_get("opcache.enable_cli")`; nếu extension chưa nạp, ini B thêm `zend_extension=opcache`.
2. `php artisan --version` 3 lần mỗi A/B, lấy trung vị. Ini B: `opcache.enable_cli=1`, `opcache.file_cache=/tmp/opcache`, `opcache.validate_timestamps=1`, `opcache.revalidate_freq=0`.
3. `--testsuite feature` một lần mỗi A/B. Số tests/failures/errors/skipped phải **trùng nhau**.
4. (Tùy chọn, xin quyền riêng) WSL2 `Ubuntu`: clone repo vào ext4, stack mới `cbp5wsl20261126`, đo lại bước 2–3, `down -v` chính project đó. Chưa kiểm Docker Desktop đã bật tích hợp WSL cho distro này.
5. Integration: lấy junit từ lượt T-đủ (không tốn lượt chạy riêng), ghi 20 ca chậm nhất.

Báo bảng số A/B vào HANDOFF. Đề xuất ngưỡng đáng đổi: suite feature nhanh hơn từ 30%.

---

## Review Focus

1. **Trang công khai không ghi phiên.**
   - `/health` không ghi `sessions`, không `Set-Cookie`, không chạm `user_sessions`; 2 API công khai cũng vậy nếu duyệt Q-P5-2.
   - `/`, `/movies`, `/showtimes/seats` không tạo visitor và không có lệnh ghi nào lên `user_sessions`.
   - Test: `PublicPagesTest::test_public_pages_no_session_write` (Task 4, mở rộng ở Task 5/6).
2. **Hợp đồng lỗi giữ nguyên byte.**
   - 404 fragment không layout cho `/movies` và `/showtimes/seats`; JSON 400/404/503 của seat API; JSON 503 của concession; 503 HTML là `health/unavailable`.
   - 405 kèm `Allow` cho path đã chuyển.
   - Test: `PublicHttpContractTest::test_moved_routes_keep_405_with_allow`, `test_storage_failure_returns_route_specific_503`.
3. **Markup–JS.** Mọi id và `data-*` mà `seat-map.js` đọc vẫn có trong HTML Blade, cùng thứ tự hàng và cột. Test: `BladeParityTest`, `ShowtimeSeatsIntegrationTest`, jsdom.
4. **XSS và URL.** `safePosterUrl` loại `javascript:`, `data:`, `//`, `\`; `safeSlug` không dựng link rác; chuỗi DB có `<>"'&` được escape ở text và attribute. Test: các ca escape port từ `HomeControllerTest`, cộng `BladeParityTest` với dữ liệu XSS.
5. **Enum, BINARY và rò quyền sở hữu.**
   - Trạng thái ghế khác hoa thường không gây 500 và hiện "Không rõ", không chọn được.
   - Payload không có `hold_id`/`booking_id`.
   - Test: `SeatMapTest::test_status_with_other_case_renders_unknown_not_500`, `testSeatsApiKeepsStructureAndOwnershipHiddenForHeldSeat`.
6. **Thời gian.**
   - Suất lúc 17:00 UTC xếp đúng ngày giờ Việt Nam.
   - Ghế `held` đã quá `expires_at` hiện `available` mà không ghi DB.
   - Test: ca port `groupShowtimesByDay`, `testExpiredHeldSeatShowsAvailableWithoutMutation`.

---

## File Structure

| File | Trách nhiệm |
|---|---|
| `app/Services/Catalog/PublicCatalogService.php` (mới) | 6 truy vấn đọc công khai trên Eloquent builder, `toBase()`, giữ SQL cũ |
| `app/Services/Catalog/MoviePresenter.php` (mới) | Chuẩn hoá phim và suất cho view (chép từ `HomeController`) |
| `app/Services/Catalog/SeatMapPresenter.php` (mới) | Trạng thái hiệu lực, chọn chế độ sắp hàng, gom/sắp ghế, nhãn (chép từ `ShowtimeController`) |
| `app/Http/Controllers/Public/{HomeController,ShowtimeSeatController,ConcessionController}.php` (mới) | Điều phối; bắt `Throwable` để trả body 503 riêng của từng route |
| `app/Http/Requests/Public/{MovieSlugRequest,ShowtimeIdRequest}.php` (mới) | Validate GET, trả 404 hoặc 400 đúng body cũ (Q-P5-6) |
| `resources/views/{home/index,movies/detail,showtimes/seats,errors/404,health/unavailable}.blade.php` (mới) | Markup chép từ view cũ |
| `routes/web.php` | 3 route HTML trong `web` |
| `routes/bridge.php` | Sửa fallback `/` (Q-P5-3) |
| `routes/public.php` (mới), `bootstrap/app.php` | 2 API JSON ngoài `web` (Q-P5-2) |
| `routes/legacy.php` | Xóa route đã chuyển; bảng `$movedToLaravel` (Q-P5-3); handler 404/405 không qua `HomeController` |
| `tests/Feature/Catalog/PublicCatalogServiceTest.php`, `tests/Unit/Services/Catalog/{MoviePresenterTest,SeatMapPresenterTest}.php`, `tests/Feature/Public/{PublicPagesTest,PublicHttpContractTest,HomePageTest,SeatMapTest,BladeParityTest}.php` (mới) | Test mới và test port |
| Xóa | Theo Q-P5-11 |

---

### Task 0: Precheck, nhánh, baseline

**Files:** không đổi file code. Ghi HANDOFF.

- [x] **Step 1:** `git status --short` chỉ còn file untracked đã biết; index rỗng; `main` = điểm tách.
- [x] **Step 2 (Git):** `git switch -c feature/laravel-p5-public main`; commit `docs: plan P5 public` (chỉ file plan này).
- [x] **Step 3 (Docker):** verify `cbcancelapiverify20261030a`.
  - `printenv` ra `1/test/cinema_booking_test`.
  - `@@server_uuid` = `ac980b57-…`.
  - Cổng D8 đạt.
  - Có đủ 37 bảng.
- [x] **Step 4 (DB chỉ đọc), precheck BINARY** trên verify và dev, mỗi cột cast enum mà P5 đọc hoặc lọc:
  - `SELECT COUNT(*) FROM showtimes WHERE BINARY status NOT IN (<giá trị của app/Enums/ShowtimeStatus>)`
  - `SELECT COUNT(*) FROM showtime_seats WHERE BINARY status NOT IN (<giá trị của ShowtimeSeatStatus>)`
  - `SELECT COUNT(*) FROM movies WHERE BINARY status NOT IN ('draft','published','archived')`
  - Ghi số vào HANDOFF. Khác 0 thì dừng và báo người dùng; không tự sửa dữ liệu.
- [x] **Step 5:** chạy mục "Đo tốc độ test", ghi bảng số vào HANDOFF.
- [x] **Step 6:** Codex (chỉ đọc) liệt kê bất biến và ca test còn thiếu; writer đối chiếu với source, cập nhật plan r2. Lệnh gọi theo Q-P5-15.

### Task 1: Service đọc catalog trên Eloquent (chưa đổi route)

**Files:**
- Create: `app/Services/Catalog/PublicCatalogService.php`, `tests/Feature/Catalog/PublicCatalogServiceTest.php`
- Modify: không

**Interfaces — Produces** (`final class PublicCatalogService`; mọi method trả mảng giá trị thô, đúng tên cột của SQL cũ; lỗi DB ném nguyên `QueryException`):
- `nowShowing(DateTimeImmutable $asOf): list<array<string,mixed>>`: điều kiện `EXISTS` và `ORDER BY release_date DESC, id ASC` như `Movie::findNowShowing`.
- `publishedMovieBySlug(string $slug): ?array<string,mixed>`
- `bookableShowtimesOfMovie(int $movieId, DateTimeImmutable $asOf): list<array<string,mixed>>`: JOIN `rooms`/`cinemas`, `ORDER BY s.starts_at, s.id`.
- `bookableShowtime(int $showtimeId, DateTimeImmutable $asOf): ?array<string,mixed>`: điều kiện giống hệt `Showtime::findBookableById`.
- `showtimeSeats(int $showtimeId): list<array<string,mixed>>`: cột và `ORDER BY row_label_snapshot, col_index_snapshot, seat_id` như `ShowtimeSeat::findByShowtime`.
- `activeConcessions(): list<array{id:int,sku:string,name:string,priceVnd:int,imagePath:?string}>`: giữ khóa camelCase của model cũ (V8).

- [x] **Step 1: Viết test fail.** Port 30 ca `MovieModelTest` và ca `findActiveOrdered` của `ConcessionModelTest` (cùng tên ca, cùng assertion, kế thừa `ModelTestCase`). Thêm:
  - `test_showtime_seats_order_and_columns` (giá trị kỳ vọng viết tay, không gọi `findByShowtime` cũ vì Task 7 xóa nó; r3 B2);
  - `test_bookable_showtime_matches_legacy_conditions` (bảng biên: chưa mở bán, đã đóng bán, đã bắt đầu, phim draft);
  - `test_status_other_case_returned_raw` (A2: fixture `'Held'` nếu CHECK nhận; nếu MySQL từ chối thì ghi lại và đổi ca thành kiểm CHECK từ chối).
- [x] **Step 2 (PHPUnit): RED.** Dán output.
- [x] **Step 3:** viết service. Comment tiếng Việt nêu lý do dùng `toBase()` (Q-P5-4).
- [x] **Step 4 (PHPUnit): GREEN** ở T-nhóm (`tests/Feature/Catalog`, `tests/Feature/Models`); unit và feature không đổi số so với baseline cộng ca mới; 37 bảng trước bằng sau.
- [x] **Step 5 (Git):** commit `feat(catalog): eloquent read service for public catalog`.

### Task 2: Presenter thuần

**Files:**
- Create: `app/Services/Catalog/MoviePresenter.php`, `app/Services/Catalog/SeatMapPresenter.php`, `tests/Unit/Services/Catalog/MoviePresenterTest.php`, `tests/Unit/Services/Catalog/SeatMapPresenterTest.php`

**Interfaces — Produces:**
- `MoviePresenter`: `card(array $row): array`, `detail(array $row): array`, `showtimeDays(list<array> $rows): list<array{date,showtimes}>`, `detailTitle(array): string`, `detailDescription(array): string`, `safeSlug(mixed): ?string`, `safePosterUrl(mixed): ?string`, hằng `SLUG_PATTERN`.
- `SeatMapPresenter`: `withEffectiveStatus(list<array>, DateTimeImmutable): list<array>`, `useSnapshotRowIndex(list<array>): bool`, `groups(list<array>, bool): list<array>`, `sorted(list<array>, bool): list<array>`, `showtime(array): array`, `pageTitle(array): string`, hằng `STATUS_LABELS`.

- [x] **Step 1: Viết test fail.** Chuyển các ca logic thuần của `HomeControllerTest` và `ShowtimeControllerTest` (sắp hàng tự nhiên, snapshot đầy đủ hoặc trộn NULL hoặc mâu thuẫn, tie-break, poster scheme, slug, gom ngày 17:00 UTC, `mb_strimwidth` 160) thành ca gọi presenter, **giữ assertion**. Lập bảng ánh xạ.
- [x] **Step 2 (PHPUnit): RED.**
- [x] **Step 3:** chép nguyên văn thân hàm từ controller cũ, chỉ đổi `private` thành `public` nơi cần. Không sửa thuật toán.
- [x] **Step 4 (PHPUnit): GREEN** (`tests/Unit/Services/Catalog`, unit đầy đủ).
- [x] **Step 5 (Git):** commit `refactor(catalog): extract public presenters from legacy controllers`.

### Task 3: Blade views và parity

**Files:**
- Create: `resources/views/home/index.blade.php`, `resources/views/movies/detail.blade.php`, `resources/views/showtimes/seats.blade.php`, `resources/views/errors/404.blade.php`, `resources/views/health/unavailable.blade.php`, `tests/Feature/Public/BladeParityTest.php`

**Interfaces:**
- View trang: `@extends('layouts.main')`, `@section('title', $page_title)`, biến `page_description` cho layout, cùng tên biến với view cũ (`movies`, `movie`, `showtime_days`, `showtime`, `seat_groups`).
- `errors/404` là fragment, `health/unavailable` là trang đầy đủ, cả hai không extend layout (V6, V7).

- [x] **Step 1: Viết test fail.** `BladeParityTest` render `App\Core\View` (layout `main` hoặc `''` như controller cũ) và `view(...)->render()` với cùng dữ liệu từ presenter. Chuẩn hoá: gộp chuỗi khoảng trắng thành một dấu cách và bỏ khoảng trắng giữa `>` và `<` (A3). Các ca:
  - `test_home_parity` (danh sách rỗng; có poster; không poster; tiêu đề chứa `<script>"'&`);
  - `test_movie_detail_parity` (có hoặc không lịch; `original_title`/`overview`/`age_rating` null);
  - `test_seat_map_parity` (không ghế; 5 trạng thái; ghế bị khóa có `disabled`; giá `75.000`);
  - `test_error_pages_parity`;
  - `test_nav_parity_guest_and_authenticated` (layout cũ `nav_authenticated` true/false so với Blade khi có và không có `Auth::login`);
  - `test_nav_locked_user_matches_legacy` (V17).
- [x] **Step 2 (PHPUnit): RED.**
- [x] **Step 3:** chép markup. Dùng `{{ }}` cho mọi giá trị. `number_format` và `str_replace` giá tiền giữ trong view như cũ.
- [x] **Step 4 (PHPUnit): GREEN** (`tests/Feature/Public/BladeParityTest.php`, feature đầy đủ).
- [x] **Step 5 (Git):** commit `feat(public): blade views mirroring legacy markup`.

### Task 4: Trang chủ và chi tiết phim trên Laravel (seam routing, review chặn)

**Files:**
- Create: `app/Http/Controllers/Public/HomeController.php`, `app/Http/Requests/Public/MovieSlugRequest.php`, `tests/Feature/Public/PublicPagesTest.php`, `tests/Feature/Public/PublicHttpContractTest.php`, `tests/Feature/Public/HomePageTest.php`
- Modify: `routes/web.php` (`GET /`, `GET /movies`), `routes/bridge.php` (fallback `/` theo Q-P5-3a), `routes/legacy.php` (xóa 2 route; thêm `$movedToLaravel`; handler 404/405 render inline), `tests/Feature/Laravel/BridgeHttpTest.php` (xóa `test_home_via_laravel_equals_legacy_html`, thay bằng `BladeParityTest::test_home_parity`)
- Delete: `app/Controllers/HomeController.php`, `tests/Unit/Controllers/HomeControllerTest.php` (ca DB và HTTP đã port sang `HomePageTest`, ca thuần đã port ở Task 2)

**Interfaces:**
- `Public\HomeController::index(PublicCatalogService, MoviePresenter): Response`.
- `Public\HomeController::movie(MovieSlugRequest, PublicCatalogService, MoviePresenter): Response`.
- Thứ tự giữ nguyên: validate, rồi tra phim, rồi tra suất. Lỗi bất kỳ ⇒ log `[home]`/`[movies.detail] DB failure|unexpected failure: ` + `ExceptionSummary::of()`, trả 503 `health.unavailable`.
- `MovieSlugRequest::failedValidation()` ⇒ 404 với `errors.404` fragment.

- [x] **Step 1: Viết test fail.**
  - `PublicHttpContractTest::test_get_root_is_served_by_laravel_not_bridge` (route khớp `GET /` có controller `Public\HomeController`; phải đỏ khi còn `any('/')`, V15) và `test_head_root_returns_200` (Q-P5-14);
  - Ca roadmap `PublicPagesTest::test_public_pages_no_session_write`:
    - phần A: `GET /health` không cookie ⇒ `sessions` không đổi số hàng, không `Set-Cookie`;
    - phần B: `GET /` và `GET /movies?slug=…` không cookie ⇒ `user_sessions` không đổi, 0 lệnh ghi lên `user_sessions` (đếm qua listener `DB::listen`), không có `visitor_id` trong session.
  - `PublicHttpContractTest`:
    - `test_moved_routes_keep_405_with_allow`: `POST /` ⇒ 405 HTML `<h2>Phương thức không được phép</h2>` kèm `Allow: GET`; `POST /movies` tương tự (V16, phải đỏ trước khi có `$movedToLaravel`);
    - `test_storage_failure_returns_route_specific_503`: `FaultInjectingPdo::failExecute` chỉ trên câu đọc `movies` ⇒ body `health/unavailable`, log có prefix, không SQL (V21);
    - `test_html_content_type_header` (`text/html; charset=utf-8`);
    - `test_unknown_html_path_still_legacy_404_with_layout`.
  - `HomePageTest`: port ca DB và HTTP của `HomeControllerTest`, giữ assertion.
- [x] **Step 2 (PHPUnit): RED.** Xác nhận V15 và 405 bằng output thật.
- [x] **Step 3:** làm theo Interfaces, Q-P5-3, Q-P5-6, Q-P5-9.
- [x] **Step 4 (PHPUnit): GREEN** ở T-chung; `HomeControllerIntegrationTest` (14) và `ApiErrorResponseTest` (5) xanh **không sửa**.
- [x] **Step 5:** `php artisan route:list` trên verify: `/` và `/movies` là route Laravel, còn bridge fallback.
- [x] **Step 6 (Git):** commit `feat(public): home and movie detail on laravel`. Codex review **chặn** trước Task 5.

### Task 5: Sơ đồ ghế, trang và API

**Files:**
- Create: `app/Http/Controllers/Public/ShowtimeSeatController.php`, `app/Http/Requests/Public/ShowtimeIdRequest.php`, `routes/public.php`, `tests/Feature/Public/SeatMapTest.php`
- Modify: `routes/web.php` (`GET /showtimes/seats`), `bootstrap/app.php` (nạp `routes/public.php` ngoài `web`), `routes/legacy.php`, `tests/Feature/Public/PublicPagesTest.php` (thêm `/showtimes/seats` vào phần B, `/api/showtime-seats` vào phần A)
- Delete: `app/Controllers/ShowtimeController.php`, `tests/Unit/Controllers/ShowtimeControllerTest.php`

**Interfaces:**
- `page(ShowtimeIdRequest, PublicCatalogService, SeatMapPresenter): Response`.
- `api(ShowtimeIdRequest, …): Response`.
- `ShowtimeIdRequest` biết route đang là trang hay API để trả 404 fragment hoặc JSON 400 `{"ok":false,"error":"invalid_request"}`.
- API: 404 `showtime_unavailable`; 503 `service_unavailable`, log `[showtime.seats.api]`. Trang: log `[showtime.seats]`.
- JSON payload `{ok, showtime_id, seats[]}`, cờ encode như V8.

- [x] **Step 1: Viết test fail.**
  - `SeatMapTest`: port ca DB và HTTP của `ShowtimeControllerTest`;
  - `test_status_with_other_case_renders_unknown_not_500` (A2);
  - `test_api_json_bytes_unescaped_unicode_and_slashes`;
  - `test_api_outside_web_sets_no_cookie_and_no_sessions_row`;
  - `test_api_stays_200_when_sessions_table_unavailable` (API ngoài `web` nên không chạm `sessions`; r3);
  - `test_moved_routes_keep_405_with_allow` mở rộng: `POST /api/showtime-seats` ⇒ JSON 405 `method_not_allowed` kèm `Allow: GET`.
- [x] **Step 2 (PHPUnit): RED.**
- [x] **Step 3:** làm theo Interfaces.
- [x] **Step 4 (PHPUnit): GREEN** ở T-chung, cộng jsdom `SeatMapCheckoutLinkTest.mjs`; `ShowtimeSeatsIntegrationTest` (20) và `HoldApiTest` xanh không sửa.
- [x] **Step 4b (PHPUnit):** T-đủ (Q-P5-16).
- [x] **Step 5 (Git):** commit `feat(public): seat map page and api on laravel`.

### Task 6: API concession

**Files:**
- Create: `app/Http/Controllers/Public/ConcessionController.php`
- Modify: `routes/public.php`, `routes/legacy.php`, `tests/Feature/Public/PublicPagesTest.php` (thêm `/api/concessions` vào phần A), `tests/Feature/Public/PublicHttpContractTest.php`; nếu duyệt Q-P5-2: `tests/Feature/Auth/AuthNavigationTest.php` (`testApiRoutesUnchanged`: 0 câu `user_sessions`), `tests/Feature/Identity/LegacyAuthBridgeTest.php` (ca log lỗi visitor chuyển sang `/api/khong-ton-tai`, kỳ vọng 404, giữ assertion log)
- Delete: `app/Controllers/ConcessionController.php`

**Interfaces:**
- `list(PublicCatalogService): Response` ⇒ `{"ok":true,"concessions":[{id,sku,name,price_vnd,image_path}]}` với `JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE`.
- Lỗi ⇒ 503 `{"ok":false,"error":"service_unavailable"}`, log `[concessions.list] unavailable: `.

- [x] **Step 1: Viết test fail:**
  - `test_concession_json_bytes_match_legacy` (có `\/` trong `image_path`);
  - `test_concession_503_body_and_log`;
  - `DELETE /api/concessions` ⇒ 405 JSON kèm `Allow: GET`.
- [x] **Step 2 (PHPUnit): RED.**
- [x] **Step 3:** làm.
- [x] **Step 4 (PHPUnit): GREEN** ở T-chung; `ConcessionApiTest` (2) và `ApiErrorResponseTest` xanh không sửa; 2 test ở V22 xanh sau khi sửa như trên.
- [x] **Step 5 (Git):** commit `feat(public): concessions api on laravel`.

### Task 7: Gỡ code đọc công khai cũ

**Files:**
- Modify:
  - `app/Legacy/Models/Movie.php` (xóa `findNowShowing`, `findPublishedBySlug`, `findBookableShowtimes`);
  - `app/Legacy/Models/ShowtimeSeat.php` (xóa `findByShowtime`);
  - `app/Legacy/Models/Concession.php` (xóa `findActiveOrdered`);
  - `tests/Integration/Booking/ConcessionModelTest.php` (xóa ca đã port, giữ 2 ca `lockByIds`);
  - `tests/Feature/Public/BladeParityTest.php` (xóa phần 3 view trang, giữ phần `errors`/`health`);
  - comment trỏ tới class đã xóa (`app/Services/ShowtimePublisher.php`, `app/Legacy/Models/{Showtime,Seat}.php`, `app/Controllers/CheckoutController.php`)
- Delete: `app/Views/home/index.php`, `app/Views/movies/detail.php`, `app/Views/showtimes/seats.php`, `tests/Integration/Models/MovieModelTest.php`

Danh sách trên khoảng 11 file. Nếu vượt ngưỡng, tách phần sửa comment thành commit riêng trong cùng task.

- [x] **Step 1:** `grep -rn "findNowShowing\|findPublishedBySlug\|findBookableShowtimes\|findByShowtime(\|findActiveOrdered\|App\\\\Controllers\\\\\(Home\|Showtime\|Concession\)Controller\|home/index\|movies/detail\|showtimes/seats'" app routes tests` chỉ còn trong code mới hoặc comment đã đổi.
- [x] **Step 2 (PHPUnit):** T-chung xanh; `CheckoutPageTest` (7) và `ShowtimeCreatorTest` xanh (`findBookableById` cũ vẫn còn).
- [x] **Step 3 (Git):** commit `refactor(public): remove legacy public read path`.

### Task 8: Review toàn nhánh, regression, smoke, docs

- [x] **Step 1:** Codex review toàn nhánh `main..HEAD` (chỉ đọc). Writer kiểm từng finding (`receiving-code-review`), sửa bằng commit sau, chạy T-nhóm cho phần sửa.
- [x] **Step 2 (PHPUnit): T-cuối** trên verify sau Cổng D8: unit, feature, integration, jsdom. Ghi số: baseline trừ ca đã xóa, cộng ca mới, kèm bảng ánh xạ. 37 bảng trước bằng sau.
- [x] **Step 3 (Docker + PHPUnit):** destructive trên disposable mới `cbp5disposable<ngày>`. Kỳ vọng `OK (17 tests, 2388 assertions)`. Gỡ bằng `down -v` chính project đó.
- [x] **Step 4 (Docker), smoke dev `localhost:8080`:**
  - `GET /` 200 có danh sách phim;
  - `GET /movies?slug=<slug thật>` 200; slug sai ⇒ 404 fragment;
  - `GET /showtimes/seats?showtime_id=<id>` 200;
  - `GET /api/showtime-seats?showtime_id=<id>` JSON và không có `Set-Cookie`;
  - `GET /api/concessions` JSON và không có `Set-Cookie` (hai dòng `Set-Cookie` chỉ áp dụng nếu duyệt Q-P5-2);
  - `POST /` ⇒ 405;
  - `GET /api/holds/current?showtime_id=<id>&start=1` lấy token, rồi `POST /api/holds` ⇒ giữ được ghế; `GET /api/showtime-seats` thấy ghế `held`.
  - Ghi kết quả từng bước. Kiểm bằng trình duyệt (DevTools) là phần người dùng tự làm; ghi rõ là chưa kiểm nếu không làm.
- [x] **Step 5:** `graphify update .`; tick plan; cập nhật roadmap hàng P5, `TASKS.md` 14.5, `HANDOFF.md` (baseline cho P6, quyền đã dùng, stack).
- [x] **Step 6 (Git):** commit `docs: record P5 public`. Không push, không merge `main`.

---

## r3 — Bổ sung sau Codex đầu phase

Nguồn: `storage/logs/codex-p5-invariants.md` (gitignore; `gpt-6.2-sol`, effort medium, `service_tier` default, chỉ đọc, tại `24f8333`). Writer đã kiểm B1, B2, `Allow`, ID tràn và cách bắt lỗi trong source: đúng.

| # | Finding | Task | Xử lý |
|---|---|---|---|
| B1 | Ca unit `testSeatsPageDoesNotEnableSelectionForNonAvailableStatus` ghi "held hết hạn vẫn khóa", nhưng helper SQLite không lưu `expires_at` | 5 | Port với `expires_at` tương lai, giữ 2 assertion (disabled, không lộ `hold_id`). Ca hết hạn → `available` đã có ở integration. Đây là thay đổi fixture duy nhất được phép |
| B2 | Task 7 xóa method mà test đối chiếu gọi | 1, 6, 7 | Ghế và byte JSON concession dùng kỳ vọng viết tay. Chỉ so với `findBookableById` cũ (còn tới P7) |
| C1 | `Allow` của 405 HTML đi qua `header()` của SAPI, không nằm trong response Symfony | 4–6, 8 | Hành vi qua Apache giữ nguyên. Test kernel: HTML kiểm status, body, và bảng method của Router cũ; API kiểm thêm `Allow`, `no-store`. Smoke `curl -i -X POST /` kiểm `Allow` thật. `ApiErrorResponseTest` không đổi |
| C2 | Sai method phải phủ đủ 5 path; handler 404/405 có hai nhánh (đọc HTML: layout `main`; còn lại: fragment) | 4–6 | Ma trận 5 path (thêm `POST /showtimes/seats`); render inline giữ cả hai nhánh |
| C3 | Cookie và truy vấn phải đo trên response gốc | 4–6 | 2 API: 0 truy vấn `sessions`/`user_sessions`, không cookie, kể cả khi gửi cookie đăng nhập. HTML: khách mới không có visitor, có `XSRF-TOKEN` |
| C4 | Trang `web` vẫn gia hạn visitor hiện hữu quá 60 giây (`touch`) | 4 | "Không ghi `user_sessions`" chỉ áp cho khách chưa có visitor; ghim ca visitor cũ vẫn được gia hạn |
| C5 | Tách lỗi phiên khỏi lỗi catalog; ghim riêng lỗi câu đọc lịch chiếu | 4–6 | Thêm ca lỗi `showtimes` sau khi tìm thấy phim; lỗi phiên trên trang ⇒ 503 chung có `no-store`, `no-referrer` |
| C6 | `try` chỉ bọc truy vấn như code cũ | 4–6 | Chuẩn hoá và render nằm ngoài `try` |
| C7 | Biên micro giây | 1, 2 | Presenter: `expires_at == asOf` và `asOf + 1µs` cho `held`, `pending_payment` |
| C8 | ID 19 chữ số vượt `PHP_INT_MAX`: code cũ bão hòa rồi tra (404 `showtime_unavailable`); Q-P5-6 trả 400 / 404 fragment, không truy vấn | 5 | **Đổi hành vi có chủ ý theo Q-P5-6** (đã duyệt). Ghim `9223372036854775808` (400) và `9223372036854775807` (404) |
| C9 | Sau khi bỏ parity view ở Task 7 vẫn phải ghim selector JS dùng; ca user bị khóa phải đi qua `web` với phiên thật | 3, 5 | `SeatMapTest` assert các id/`data-*` trong mục Rủi ro; ca locked gửi request thật |
| m1 | `HEAD` từng route, `/movies/?slug=` | 4–6 | Thêm ca |
| m2 | V10, Q-P5-9, ghi chú "JS dựng lại lưới" diễn đạt chưa chính xác | — | Ghi nhận; JS chỉ cập nhật nút theo `seat_id`, thứ tự JSON vẫn là hợp đồng |

## r4 — Lệch plan khi thực thi

| Việc | Lý do |
|---|---|
| `public/index.php` thêm guard `PaymentGatewayRegistry::fromConfig` | `FrontControllerBootTest::testBootFailsWhenProductionConfigListsFake` đỏ sau Task 4: `/` rời bridge nên không còn 503 khi production liệt kê cổng giả. Guard ở front controller giữ hành vi fail-closed cho mọi route |
| View 404 đặt tên `errors/not-found.blade.php` | Tên `errors/404` bị Laravel dùng làm trang lỗi cho mọi `HttpException` 404 |
| Response dùng chung ở `app/Http/Responses/PublicResponses.php` | Controller và FormRequest cùng dùng |
| `test_storage_failure_returns_route_specific_503` và ca lỗi phiên nằm ở `PublicStorageFaultTest` | `FaultInjectingPdo` cần PDO riêng, `ModelTestCase` cấm đổi PDO |
| Ca nav bị khóa nằm ở `PublicPagesTest::test_nav_follows_account_status_and_matches_legacy` | Cần phiên lưu thật và so với layout cũ (C9) |
| Fixture `Held` ở Task 1 giữ `Blocked` | Cùng chứng minh giá trị thô; `Held` quá hạn đã có ở `SeatMapPresenterTest` |
| Task 3 và Task 4 chưa chạy lại feature đầy đủ ngay sau task 3 | Chạy gộp ở T-chung của Task 4 |

## Kết quả thực thi (27/11/2026)

| Việc | Kết quả |
|---|---|
| Commit | `24f8333`, `4abaac2`, `b74aa9e`, `74999bf`, `4ad9328`, `6f2b36c`, `d0977f2`, `fefb821`, `da03af4`, `9cb164e`, `5652724`, `0a34e22`, `1d7e57a`, `55fe2ff`, rồi commit docs |
| Review Codex | T1 sửa 2/3 góp ý; T2 APPROVED; T3, T4 APPROVED sau `fefb821`; T5 APPROVED sau `5652724`; toàn nhánh (gồm T6, T7) APPROVED sau `55fe2ff` |
| unit | `OK (495, 1204)` |
| feature | `OK (432, 5515)` |
| integration | 1500 ca, 31944 assertion, **2 ca đỏ do `runner timeout 15s`** (`FrontControllerBootTest::testFrontControllerEnablesIgnoreArgs`, `…testProductionValidKeyContinuesToRouter`); chạy riêng class ngay sau đó `OK (10, 83)`, ca chậm nhất 8,2s. Không chạy lại cả suite |
| destructive | `OK (17, 2388)` trên `cbp5disposable20261127` (UUID `814409e7-…`), đã `down -v` |
| jsdom | 9/9 |
| Dữ liệu DB test | Số dòng 37 bảng trước bằng sau |
| Smoke dev | Đạt: `/` 200, `/movies` 200 và 404, 404 trang ghế, API ghế 404/400, concessions 200, `/` cuối (404 và `/movies/` 200), 405 kèm `Allow: GET` cho 5 path, `HEAD /` 200, `/health`, `/login`, API GET không cookie. Bổ sung cùng ngày (người dùng duyệt tạo suất thử): trang ghế và giữ ghế 11/11 bước đạt trên suất 5; trong trình duyệt của app, trang ghế tải trạng thái, giữ 1 ghế, đếm ngược, bỏ giữ, không có lỗi console. Dữ liệu thử còn lại trên dev: suất 5 (80 ghế, tự hết hạn bán 27/11 12:00 UTC; app chỉ cho hủy suất nháp nên không hủy được), 2 hold đã `released`, 2 hàng `user_sessions`, phiên `sessions` |

Bổ sung r4 sau review toàn nhánh: middleware `LegacyTrailingSlash` giữ 404 cho `/showtimes/seats/`, `/api/showtime-seats/`, `/api/concessions/` (chỉ `/movies/` đổi theo Q-P5-14); fragment 404 so từng byte. Task 7 gộp sửa comment vào một commit 18 file (lệch giới hạn 10 file, không viết lại lịch sử).

Ánh xạ test cũ → mới:

| Cũ (đã xóa) | Mới |
|---|---|
| `HomeControllerTest` (28 method, 35 ca) | `HomePageTest` (HTTP trên MySQL), `MoviePresenterTest` |
| `ShowtimeControllerTest` (32 method, 65 ca) | `SeatMapTest`, `SeatMapPresenterTest`. Đổi fixture: ca `held` dùng hạn tương lai (B1); chuỗi HTML ngắn lại cho cột `varchar(16)`; chống lộ ownership so từng byte |
| `MovieModelTest` (30) | `PublicCatalogServiceTest` (cùng tên ca) |
| `ConcessionModelTest::testFindActiveOrderedExcludesInactiveAndSortsByName` | cùng tên trong `PublicCatalogServiceTest` |
| `BridgeHttpTest::test_home_via_laravel_equals_legacy_html`, parity 3 view trang | `HomePageTest`, `PublicHttpContractTest`, `SeatMapTest::test_page_keeps_selectors_used_by_seat_map_js` |

## Ca test bắt buộc (tổng hợp)

| Ca | Task | Bảo vệ |
|---|---|---|
| `PublicPagesTest::test_public_pages_no_session_write` (roadmap) | 4, mở rộng ở 5 và 6 | Review Focus 1 |
| `PublicHttpContractTest::test_moved_routes_keep_405_with_allow` | 4, 5, 6 | Q-P5-3b, V16 |
| `PublicHttpContractTest::test_get_root_is_served_by_laravel_not_bridge` | 4 | V15 |
| `PublicHttpContractTest::test_storage_failure_returns_route_specific_503` | 4 (và ca tương ứng ở 5, 6) | V9, V21 |
| `SeatMapTest::test_status_with_other_case_renders_unknown_not_500` | 5 | A2, BINARY |
| `SeatMapTest::test_api_outside_web_sets_no_cookie_and_no_sessions_row` | 5 | Q-P5-2 |
| `…_json_bytes_…` (seat API, concession) | 5, 6 | Q-P5-9 |
| `BladeParityTest::*` (gồm nav guest, auth, locked) | 3 | Q-P5-7, A3, V17 |
| `PublicCatalogServiceTest::test_bookable_showtime_matches_legacy_conditions` | 1 | Lệch điều kiện với `findBookableById` cũ |
| Toàn bộ ca integration HTTP hiện có, giữ nguyên file | 4–7 | Hợp đồng cũ |

## Rủi ro đã ghi nhận

- **Cast enum và BINARY (rủi ro P3).** Cột `status` là `ai_ci`, nên giá trị khác hoa thường qua được CHECK. Q-P5-4 tránh cast ở đường đọc công khai. Task 0 đo dữ liệu thật. P6/P7 vẫn phải tự xử lý khi dùng model có cast.
- **Pivot.** P5 không đọc hay ghi pivot (`movie_genres` không hiển thị ở trang nào: đã xác minh controller cũ không đọc genre). Nếu ai thêm thể loại vào trang phim thì phải theo quy tắc `UtcPivot`/`attachOrFail()`. Không thuộc P5.
- **Markup Blade giống view cũ.**
  - Khác khoảng trắng do cách Blade xử lý newline sau echo (A3).
  - `ENT_SUBSTITUTE` khác với chuỗi UTF-8 hỏng (V5). DB `utf8mb4` không chứa chuỗi hỏng, nên chấp nhận được, nhưng ghi lại.
  - `@yield('title')` thay biến `$page_title`.
  - Ký tự `@` hoặc `{{` trong text tĩnh sẽ bị Blade hiểu là directive. Writer phải rà khi chép.
- **JS gắn với markup.** `seat-map.js` đọc `#seat-reload`, `#seat-status`, `#seat-message`, `#seat-selection`, `#hold-panel[data-showtime-id][data-hold-api]`, `#hold-state`, `#hold-countdown`, `#hold-submit`, `#hold-release`, `button[data-seat-id][data-status][data-price]`, `.seat-row`, `[hidden]`, cùng cấu trúc JSON của `/api/showtime-seats`. jsdom dùng HTML tĩnh tự viết (V12) nên không bắt được lệch; chỉ parity test và integration HTML bắt được.
- **Hai bản điều kiện "suất đang bán"** (`PublicCatalogService::bookableShowtime` và `Showtime::findBookableById` cũ của `/checkout`) tồn tại song song tới P7. Có ca so sánh ở Task 1. P7 phải cho checkout dùng service mới rồi xóa bản cũ.
- **Bảng `$movedToLaravel`** là shortcut tới P11. Nếu thiếu một path, 405 biến thành 404 mà không ai thấy. Ca 405 phải phủ mọi route đã chuyển.
- **Header.** Symfony tự thêm `Cache-Control: no-cache, private` và chuẩn hoá charset. Content-Type đã ghi tường minh (Q-P5-9). `Cache-Control` qua Apache giống route bridge hiện tại; không kiểm byte qua Apache ngoài smoke.
- **Tốc độ test.** Mỗi request test dựng app Laravel mới; integration khoảng 25 phút. Ca `runFront` dễ chập chờn trên bind mount Windows (HANDOFF P4). Không chạy hai suite đè nhau (HANDOFF P4: `ShowtimeUpdaterTest` đỏ giả).
- **Cookie phiên.** Smoke và test phải coi `XSRF-TOKEN` là cookie mới ở trang HTML công khai (Q-P5-14).
- **Bảng `sessions`** có thêm một hàng cho mỗi trình duyệt mới vào trang HTML công khai (đã chấp nhận ở Q-P4-5). Smoke trên dev để lại vài hàng; Laravel tự dọn bằng lottery.
