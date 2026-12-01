# M6 — TMDB importer và trang Credits (TASKS 11.1, 11.2) Implementation Plan

> **For agentic workers:** Claude Code là writer duy nhất, làm native, không sub-agent ghi code. TDD theo skill `tdd`. Codex CLI review chỉ đọc một lần cuối phase, tắt fast (account một hết quota thì dùng account hai). Bước dùng checkbox.
>
> **Trạng thái:** 01/12/2026 — người dùng duyệt D1–D12 và quyền P1–P5 ("Duyệt, làm ngay"). Làm xong và đã fast-forward vào `main` theo duyệt cùng ngày ("Merge vào main"); xem "Kết quả thực thi".

**Goal:** Admin tìm phim trên TMDB, xem trước, xác nhận nhập hoặc đồng bộ lại; trang `/about` ghi công TMDB.

**Architecture:** `TmdbClient` (HTTP) → `TmdbImageConfig` và `TmdbMovieReader` (chuẩn hóa dữ liệu, cache) → `CatalogImportService` (preview, import trong một transaction). Trang admin theo mẫu M7: Blade dựng khung, `admin-tmdb-import.js` đọc ghi JSON qua `AdminGate`. Gọi TMDB luôn ngoài transaction. Trang công khai chỉ đọc DB, không gọi TMDB.

**Tech Stack:** Laravel (HTTP client, cache `database`), MySQL 8.4, Blade, Bootstrap 5.3.3, JS thuần, PHPUnit trên stack verify, jsdom. Không migration, không dependency mới.

**Spec:** `docs/requirements.md` Q15, Q19 (E8), mục 4.2; `docs/integration-plan.md` bước 12, A05, D04, T01, T02; `docs/database-design.md` bảng `movies`, `genres`.

## Hiện trạng (đọc 01/12/2026)

- Bảng `movies` đã có `tmdb_id` (UNIQUE), `poster_path`, `backdrop_path`, `trailer_key`, `metadata_locale`, `metadata_synced_at`; `genres.tmdb_id` UNIQUE; `movie_genres`. Chưa code nào ghi các cột TMDB.
- `MoviePresenter::safePosterUrl()` và form admin nhận URL `https`; chuỗi bắt đầu `/` bị hiểu là file của site.
- `AdminMovieService::update()` không ghi cột TMDB. Sửa phim không đổi snapshot của suất và đơn.
- `bootstrap/app.php` tắt nạp `.env`: container chỉ thấy biến do compose khai.
- Chưa ai kiểm token TMDB người dùng đã ghi vào `.env`.

## Tài liệu TMDB (đọc 01/12/2026 qua agent đọc web; chưa gọi API thật)

- `Authorization: Bearer <API Read Access Token>`, gốc `https://api.themoviedb.org/3`. Ảnh = `images.secure_base_url` + size trong `poster_sizes`/`backdrop_sizes` + `file_path`.
- Endpoint: `/configuration`, `/search/movie` (`query`, `page` ≤ 500, `include_adult`, `language`), `/movie/{id}` (`append_to_response=release_dates,videos`). Chứng nhận tuổi theo `iso_3166_1`, `type` 1–6.
- Hạn mức khoảng 40 request/giây, yêu cầu tôn trọng `429`. Tài liệu **không** nói về `Retry-After`, hành vi khi thiếu bản dịch `vi-VN`, hay `runtime` khi chưa biết (mặc định schema là 0) ⇒ code không dựa vào các giả định đó.
- Điều khoản API (bản 20/10/2023): **không cache quá 6 tháng** dữ liệu lấy từ TMDB; chỉ dùng phi thương mại (thu phí người dùng được liệt kê là thương mại); bắt buộc logo TMDB, kém nổi bật hơn nhãn của ứng dụng.
- Hai câu ghi công khác nhau: FAQ trùng câu Q15; Điều khoản mục 3 yêu cầu "This [… application] uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB."

## Quyết định cần duyệt

| # | Vấn đề | Đề xuất | Thay thế |
|---|---|---|---|
| D1 | Chia phase | Một phase, nhánh `feature/m6-tmdb-importer` từ `main` | Hai phase 11.1 và 11.2: thêm một full suite |
| D2 | Lưu ảnh | `poster_path`/`backdrop_path` lưu **URL đầy đủ** dựng lúc nhập. Size lấy từ danh sách: `w<n>` nhỏ nhất có n ≥ 500 (poster), ≥ 1280 (backdrop); không có thì `w` lớn nhất, rồi `original`. Không tải ảnh | Lưu `file_path`, dựng URL lúc hiển thị: trang khách phụ thuộc cấu hình TMDB, phải phân biệt với đường dẫn nội bộ |
| D3 | Trạng thái và thời lượng | Phim mới luôn `draft`. Nhập lại không đổi `status`, `slug`; không đụng suất, giá, đơn. TMDB không có runtime ⇒ admin phải nhập số phút mới xác nhận được. Phim lưu trữ và phim người lớn ⇒ từ chối | Cho chọn `published` lúc nhập |
| D4 | Nhập lại phim đã có | Giá trị TMDB **có nội dung** ghi đè, kể cả chỗ admin đã sửa tay; preview hiện cũ và mới trước khi xác nhận. Giá trị trống không xóa dữ liệu đang có. Thể loại có `tmdb_id` thay theo TMDB, thể loại tạo tay giữ nguyên | Chỉ điền ô trống: an toàn hơn nhưng không làm mới được dữ liệu cũ |
| D5 | Phim đã nhập tay | Không tự ghép, không có nút ghép; preview cảnh báo khi trùng tên | Cho gắn `tmdb_id` vào phim có sẵn |
| D6 | Giới hạn cache 6 tháng | Trang import liệt kê phim TMDB, cũ nhất trước, đánh dấu quá 150 ngày; admin đồng bộ lại bằng tay. `shortcut:` không tự làm mới hay xóa; chạy lâu dài thì thêm job scheduler | Scheduler tự đồng bộ: cần token ở `scheduler`, tự ghi đè chỗ sửa tay |
| D7 | Câu ghi công | `/about` in **cả hai** câu nguyên văn: câu Q15 (FAQ) và câu của Điều khoản mục 3 (điền "application") | Chỉ câu Q15: đúng quyết định cũ nhưng thiếu câu Điều khoản yêu cầu |
| D8 | Logo | "Primary short (blue)", SVG, giữ nguyên màu và tỉ lệ, cao 16 px, chỉ ở `/about` | Biến thể dài "Primary long (blue)" |
| D9 | Dữ liệu lấy | Tên, tên gốc, mô tả, thời lượng, ngày phát hành, phân loại tuổi `VN` (không có thì để trống), poster, backdrop, khóa trailer YouTube, thể loại. Ngôn ngữ `vi-VN`, ô trống lấy `en-US`. Không lấy diễn viên (không có cột) | Thêm cột diễn viên: cần migration |
| D10 | Cache, timeout, retry | Cấu hình ảnh cache 24 giờ; chi tiết phim 10 phút để xác nhận đúng bản đã xem; tìm kiếm không cache. Timeout 5 s, kết nối 3 s, tối đa 2 lần gọi khi lỗi kết nối, 5xx hoặc 429 (429 báo `Retry-After` > 2 s thì không chờ). Không tự giới hạn tần suất: chỉ admin gọi được | Thêm `RateLimiter` cho API import |
| D11 | Không làm | Audit cho thao tác catalog (giữ F1b D5); migration; hiện thể loại hay trailer ở trang khách; nhập hàng loạt; nhập phim bộ | — |
| D12 | Phi thương mại | Coi đồ án demo là phi thương mại (payOS chỉ chuyển tiền vào tài khoản của chính người làm, Q17); ghi cảnh báo vào README: bán vé thật thì phải xin phép TMDB hoặc bỏ dữ liệu TMDB | Không đồng ý ⇒ dừng M6 |

## Quyền cần cấp (duyệt một lần cho phase này)

| # | Quyền |
|---|---|
| P1 | Tạo nhánh `feature/m6-tmdb-importer` từ `main`, commit từng path trên nhánh |
| P2 | `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec` để chạy PHPUnit (gồm full suite cuối phase), `start` stack verify nếu đang tắt; chạy test jsdom trên host. Test ghi DB `cinema_booking_test` rồi tự dọn |
| P3 | Gọi Codex CLI review chỉ đọc cuối phase (gửi mã của nhánh cho dịch vụ Codex) |
| P4 | Tải **một** file `https://www.themoviedb.org/assets/v4/logos/v2/blue_square_1-5bdc75aaebeb75dc7ae79426ddd9be3b2be1e342510f8202baf6bffa71d7f5c4.svg` (nguồn: trang logos-attribution của TMDB; trang không ghi dung lượng) vào `public/assets/img/tmdb/` |
| P5 | Smoke dev: `docker compose up -d --no-deps app` (tạo lại riêng container `app` để nhận biến mới); kiểm token chỉ bằng "có/không"; sao lưu DB dev; tạo tài khoản admin thử; gọi TMDB thật (tìm, xem trước, nhập một phim, đồng bộ lại); xóa đúng dữ liệu thử đã tạo |

Vẫn hỏi riêng: merge `main`, push, `down -v`, mọi thao tác với `.env`.

## Global Constraints

- Token: env `CINEMA_TMDB_READ_TOKEN`; không đọc `.env`, không in, log, trả về trình duyệt hay commit token; không để token trong URL. Thông điệp exception của HTTP client không được nối vào exception hay log.
- Không viết literal host ảnh hay size ảnh trong `app/`, `config/`, `public/`, `resources/`. Host API là hằng của `TmdbClient`.
- Câu Q15 nguyên văn: `This product uses the TMDB API but is not endorsed or certified by TMDB.`
- Route mới: `routes/admin.php`, `AllowedMethods`, `config/cinema/permissions.php` (`catalog.manage`); `AdminGate::STRICT_API` thêm `tmdb`; POST có CSRF; API trả `{ok:false,error}` mã cố định, `no-store`.
- Dữ liệu động trên trang: `textContent`; khóa nút khi đang gửi; kết quả `aria-live`; không `window.confirm`.
- Không gọi TMDB trong transaction. Test không gọi mạng thật (`preventStrayRequests`). Test race chạy process thật, không `RefreshDatabase`; số dòng DB test sau phase bằng trước phase.
- FormRequest không đặt tên hàm trùng `Illuminate\Http\Request` (`query()`, `date()`, `uuid()`).
- Chỉ stage từng path; không đụng file untracked trong `docs/plans/`, `scripts/`. Trước khi tạo nhánh kiểm không phiên khác đang ghi thư mục. Cần migration hoặc đổi D1–D12 ⇒ dừng, hỏi; file ngoài danh sách hoặc test cũ đỏ ngoài dự kiến ⇒ ghi mục "Lệch".

## Review Focus

1. Admin sửa phim sau khi xem trước rồi bấm xác nhận ⇒ 409 `stale`, không ghi đè (T3).
2. Nhập lại khi TMDB thiếu mô tả, poster, runtime ⇒ giữ giá trị đang có (T3).
3. Token sai loại (API Key v3) hoặc dính khoảng trắng, xuống dòng ⇒ lỗi rõ, token không xuất hiện ở response và log (T1).
4. Tên, mô tả từ TMDB chứa HTML ⇒ hiện nguyên chữ; đường dẫn ảnh lạ (`//host/x`, `javascript:`) ⇒ bỏ ảnh (T2, T5).
5. Phim trùng tên đã nhập tay ⇒ preview cảnh báo, không âm thầm tạo bản đôi (T3, T5).

Lệnh test (skill `run-tests`): `docker compose -f compose.verify.yaml -p cbcancelapiverify20261030a exec -T -e CINEMA_VERIFY_SERVER_UUID=ac980b57-d44b-11f1-bed6-eea7761b6d84 app vendor/bin/phpunit <path>`; jsdom: `NODE_PATH=storage/logs/jsdom/node_modules node tests/JavaScript/<file>.mjs`. "Đỏ" = fail đúng vì thiếu hành vi; "xanh" = dán dòng tổng kết thật.

---

### Task 1: Cấu hình và `TmdbClient`

**Files:** Create `config/cinema/tmdb.php`, `app/Services/Tmdb/TmdbClient.php`, `app/Services/Tmdb/TmdbException.php`, `tests/Unit/Tmdb/TmdbClientTest.php`. Modify `compose.yaml` (chỉ service `app`: `CINEMA_TMDB_READ_TOKEN: ${CINEMA_TMDB_READ_TOKEN:-}`), `.env.example` (dòng trống kèm chú thích), `app/Providers/AppServiceProvider.php` (bind `TmdbClient` với `HttpFactory` của container), `tests/Unit/Config/ConfigPathTest.php` (thêm `tmdb`).

**Produces:**
- `config('cinema.tmdb')` = `read_token` (env, mặc định `''`), `language` `vi-VN`, `fallback_language` `en-US`, `poster_min_width` 500, `backdrop_min_width` 1280.
- `TmdbClient::__construct(string $token, Illuminate\Http\Client\Factory $http)`; `configuration(): array`; `search(string $text, int $page, string $language): array`; `movie(int $tmdbId, string $language, array $append): array`. `API_URL = 'https://api.themoviedb.org/3'`.
- `TmdbException::reason(): string`, `status(): int`: `tmdb_not_configured` 503, `tmdb_unauthorized` 502, `tmdb_not_found` 404, `tmdb_rate_limited` 429, `tmdb_unavailable` 502.

- [ ] Test đỏ: `test_sends_bearer_token_in_header_only` (header `Authorization: Bearer fixture-token`, URL không chứa token; search gửi `include_adult=false`); `test_blank_or_whitespace_token_is_not_configured_without_request` (`''`, `'a b'`, `"a\n"` ⇒ `tmdb_not_configured`, `assertNothingSent`); `test_maps_status_to_reason` (401 ⇒ `tmdb_unauthorized`, 404 ⇒ `tmdb_not_found`, 400/500/302/thân không phải JSON object ⇒ `tmdb_unavailable`); `test_retries_once_then_gives_up` (500 rồi 200 ⇒ thành công, 2 request; hai lần lỗi kết nối ⇒ `tmdb_unavailable`, đúng 2 request); `test_rate_limit` (429 không header rồi 200 ⇒ thành công; `Retry-After: 30` ⇒ `tmdb_rate_limited`, 1 request); `test_exception_never_carries_token` (message và `getPrevious()` không chứa token). Dùng `Sleep::fake()`.
- [ ] Chạy `tests/Unit/Tmdb/TmdbClientTest.php` ⇒ đỏ (chưa có class).
- [ ] Viết code theo mẫu `PayosGateway::ask()` (timeout 5/3, `withoutRedirecting`, UA `cinema-booking`); chờ bằng `Illuminate\Support\Sleep`.
- [ ] Chạy lại và `tests/Unit/Config` ⇒ xanh. Commit `feat(tmdb): add API client and configuration`.

### Task 2: `TmdbImageConfig` và `TmdbMovieReader`

**Files:** Create `app/Services/Tmdb/TmdbImageConfig.php`, `app/Services/Tmdb/TmdbMovieReader.php`, `tests/Unit/Tmdb/TmdbImageConfigTest.php`, `tests/Unit/Tmdb/TmdbMovieReaderTest.php`.

**Consumes:** `TmdbClient`, `TmdbException`.

**Produces:**
- `TmdbImageConfig::__construct(TmdbClient, Illuminate\Contracts\Cache\Repository, int $posterMinWidth, int $backdropMinWidth)`; `posterUrl(mixed $filePath): ?string`; `backdropUrl(mixed $filePath): ?string`. Khóa cache `tmdb.images`, 86400 s, chỉ cache khi hợp lệ: `secure_base_url` là URL `https` không userinfo, query, fragment; size khớp `/\A(w[0-9]+|h[0-9]+|original)\z/`. Sai ⇒ `tmdb_unavailable`. `filePath` phải khớp `#\A/[A-Za-z0-9_-]+\.(jpg|jpeg|png|svg)\z#`, không thì `null`. URL dài hơn 500 ⇒ `null`.
- `TmdbMovieReader::__construct(TmdbClient, TmdbImageConfig, Repository, string $language, string $fallbackLanguage)`; `read(int $tmdbId): array` với khóa cố định theo thứ tự: `tmdb_id, title, original_title, overview, duration_minutes, release_date, age_rating, poster_path, backdrop_path, trailer_key, metadata_locale, genres (list<{tmdb_id,name}>, xếp theo tmdb_id), adult, fingerprint`. `fingerprint` = sha256 hex của JSON các khóa còn lại. Cache `tmdb.movie.<id>` 600 s. `search(string $text, int $page): array{items,total_pages}` mỗi item `tmdb_id,title,original_title,release_date,overview,poster_url`, bỏ phim `adult`.

Luật chuẩn hóa: chuỗi một dòng bỏ ký tự điều khiển và trim, rỗng ⇒ `null`; `title` ≤ 200 ký tự (cắt), lấy `vi-VN` → `en-US` → `original_title`, vẫn rỗng ⇒ `tmdb_unavailable`; `original_title` ≤ 255; `overview` giữ xuống dòng, ≤ 65535 byte (`mb_strcut`); `duration_minutes` int 1–65535, không thì `null`; `release_date` ngày thật `Y-m-d`; `age_rating` = `certification` không rỗng ≤ 16 của `VN`, ưu tiên `type` 3,2,1,4,5,6; `trailer_key` = video `site=YouTube`, `type=Trailer`, `official` trước, khớp `/\A[A-Za-z0-9_-]{1,100}\z/`; genre cần id 1–2147483647 và tên ≤ 80. Chỉ gọi `en-US` khi tên, mô tả, poster, trailer hoặc thời lượng còn trống (thời lượng thêm sau review); đã gọi thì bù cả backdrop; `metadata_locale` là ngôn ngữ của `overview` (không có mô tả ⇒ `vi-VN`). Response `id` khác id yêu cầu ⇒ `tmdb_unavailable`.

- [ ] Test đỏ ảnh: `test_builds_url_from_configuration` (host fixture `https://img.example.test/p/`, sizes `w92,w500,w780,original` ⇒ `…/p/w500/abc.jpg`); `test_picks_largest_width_when_none_reaches_minimum` (`w92,w342,original` ⇒ `w342`; chỉ `original` ⇒ `original`); `test_configuration_is_cached` (2 lần dựng, 1 request); `test_rejects_bad_base_url_and_does_not_cache` (`http://…`, thiếu `images`); `test_rejects_unsafe_file_path` (`//evil/x.jpg`, `javascript:1`, `/../a.jpg`, `null` ⇒ `null`).
- [ ] Test đỏ reader: `test_maps_full_vietnamese_movie` (đủ 14 khóa, 1 lần gọi phim); `test_fills_blank_fields_from_fallback_language` (`overview` rỗng ⇒ lấy en, `metadata_locale` `en-US`, 2 lần gọi phim); `test_missing_runtime_poster_video_are_null` (`runtime` 0); `test_age_rating_only_from_vietnam`; `test_normalizes_hostile_text` (ký tự điều khiển bị bỏ, `<script>` giữ nguyên chữ, tên 300 ký tự còn 200); `test_second_read_uses_cache_and_same_fingerprint`; `test_search_drops_adult_results`.
- [ ] Chạy `tests/Unit/Tmdb` ⇒ đỏ, viết code, chạy lại ⇒ xanh. Commit `feat(tmdb): map movie metadata and image URLs`.

### Task 3: `CatalogImportService`

**Files:** Create `app/Services/Catalog/CatalogImportService.php`, `tests/Integration/Catalog/CatalogImportServiceTest.php`, `tests/Support/tmdb_import_worker.php`. Modify `app/Services/Admin/AdminWriteException.php`, `app/Services/AdminMovieService.php` (`slugBase` thành `public static`).

**Consumes:** `TmdbMovieReader::read()`.

**Produces:**
- `__construct(Connection, TmdbMovieReader)`; dùng trait `OwnsAdminTransaction`.
- `preview(int $tmdbId): array{tmdb:array, existing:?array, same_title_movie_id:?int}`; `existing` = `movie_id,status,updated_at,metadata_synced_at` và các trường hiện tại cùng tên với `tmdb`. `same_title_movie_id` = phim `tmdb_id IS NULL` trùng `title` hoặc `original_title`.
- `import(int $tmdbId, string $fingerprint, ?int $movieId, ?string $expectedUpdatedAt, ?int $durationMinutes): array{outcome:'created'|'updated'|'unchanged', movie_id:int}`.
- `imported(int $page, int $perPage): array{items,has_more}`: `movie_id,tmdb_id,title,status,metadata_synced_at`, `metadata_synced_at` cũ nhất trước.
- `importedIds(array $tmdbIds): array<int,int>` (`tmdb_id => movie_id`) cho kết quả tìm kiếm.
- Mã mới của `AdminWriteException`: `already_imported`, `preview_changed`, `movie_archived`, `adult_movie` (409), `duration_required`, `invalid_duration` (400).

Thứ tự trong `import`: đọc `read()` ngoài transaction ⇒ `adult` ⇒ `adult_movie`; fingerprint lệch ⇒ `preview_changed`; trong transaction khóa dòng theo `tmdb_id` `FOR UPDATE`. `movieId` null: có dòng ⇒ `already_imported`; thời lượng = TMDB ?? admin ?? `duration_required`; insert `draft`, slug theo `slugBase` (trùng `uq_movies_slug` thử hậu tố ngẫu nhiên, tối đa 5), trùng `uq_movies_tmdb_id` ⇒ `already_imported`. `movieId` có: không khớp dòng hoặc token lệch ⇒ `stale`; `archived` ⇒ `movie_archived`; giá trị `null` giữ giá trị cũ; thời lượng = TMDB ?? admin ?? cũ. Luôn ghi `metadata_synced_at`, `metadata_locale`, token `updated_at` mới; `unchanged` = không trường nội dung hay thể loại nào khác. Thể loại: upsert theo `tmdb_id` tăng dần, rồi đồng bộ liên kết của thể loại có `tmdb_id`.

- [ ] Test đỏ (HTTP fake): `testCreatesDraftWithGenres` (mọi cột TMDB, `status` `draft`, `metadata_synced_at` khác null); `testMissingRuntimeNeedsAdminDuration` (không ghi gì; có 95 ⇒ ghi 95; 0 hoặc 70000 ⇒ `invalid_duration`); `testReimportKeepsStatusSlugAndShowtimeSnapshots` (phim `published` có suất mở và đơn: `status`, `slug`, `movie_title_snapshot`, `starts_at`, `ends_at`, `occupied_until`, giá, đơn không đổi — D04, T02); `testReimportDoesNotBlankExistingValues`; `testReimportKeepsManualGenreAndReplacesTmdbGenres`; `testStaleTokenWritesNothing`; `testChangedPreviewIsRejected`; `testArchivedAndAdultAreRejected`; `testSameTitleWarning`; `testNewImportOfExistingTmdbIdIsRejected`; `testConcurrentImportCreatesOneMovie` (process A giữ transaction đã insert `tmdb_id`, worker B nhập cùng id phải chờ; A commit ⇒ B trả `already_imported`, đúng một dòng — theo mẫu `movie_archive_worker.php`).
- [ ] Chạy class ⇒ đỏ, viết code, chạy lại cùng `tests/Integration/Admin/AdminMovie*Test.php` ⇒ xanh. Commit `feat(tmdb): import movies after preview`.

### Task 4: API quản trị

**Files:** Create `app/Http/Controllers/Admin/TmdbController.php`, `app/Http/Requests/Admin/{TmdbSearchRequest,TmdbPreviewRequest,TmdbImportRequest}.php`, `tests/Integration/Admin/AdminTmdbApiTest.php`. Modify `routes/admin.php`, `app/Http/Routing/AllowedMethods.php`, `config/cinema/permissions.php`, `app/Http/Middleware/AdminGate.php`, `app/Http/Controllers/Admin/RespondsToAdminAction.php` (bắt `TmdbException`: status và `reason()`, log chỉ mã), `tests/Feature/Admin/AdminGateTest.php`.

**Produces:**

| Route | Input | Thành công |
|---|---|---|
| `GET /api/admin/tmdb/search` | `q` 1–100 ký tự in được; `page` 1–500 | `items` (kèm `movie_id` nếu đã nhập), `pagination{page,total_pages}` |
| `GET /api/admin/tmdb/preview` | `tmdb_id` 1–2147483647 | `tmdb`, `existing`, `same_title_movie_id` |
| `GET /api/admin/tmdb/imported` | `page`, `per_page` | `items` (thêm `stale`: quá 150 ngày hoặc null), `pagination` |
| `POST /api/admin/tmdb/import` | `tmdb_id`, `fingerprint` 64 hex, `movie_id`, `expected_updated_at`, `duration_minutes` (ba trường sau là chuỗi, rỗng = không có) | 201 `created`; 200 `updated`/`unchanged`; `movie_id` |

- [ ] Test đỏ: `testSearchPreviewImportFlow`; `testErrorsAreFixedCodesWithNoStore` (token trống ⇒ 503 `tmdb_not_configured`; TMDB 401/404/429 ⇒ 502/404/429; thân không chứa token); `testInvalidInputIsRejected` (q rỗng, 101 ký tự, page 501, fingerprint sai ⇒ 400 `invalid_request`, không request ra ngoài); `testImportNeedsCsrfAndCatalogPermission` (guest 401, staff 403, thiếu token 403, không ghi DB); `testImportedMarksStale`. Thêm 4 dòng `ADMIN_EMPTY_INPUT`. Fake gắn qua `$configure` của `dispatchLegacy`.
- [ ] Đỏ ⇒ code ⇒ chạy class mới, `tests/Feature/Admin`, `tests/Feature/Http`, `tests/Feature/Auth`, `AdminRouteGuardTest` ⇒ xanh. Commit `feat(tmdb): add admin import API`.

### Task 5: Trang import

**Files:** Create `resources/views/admin/movies/import.blade.php`, `public/assets/js/admin-tmdb-import.js`, `tests/JavaScript/AdminTmdbImportPageTest.mjs`. Modify `app/Http/Controllers/Admin/MoviePageController.php` (`import()`), `routes/admin.php`, `AllowedMethods.php`, `permissions.php` (`GET /admin/movies/import`), `resources/views/admin/movies/index.blade.php` (nút "Nhập từ TMDB"), `resources/views/layouts/admin.blade.php` (đánh dấu mục "Phim"), `AdminGateTest.php`.

Trang gồm: ô tìm và kết quả có phân trang; khung xem trước (cột "Hiện tại" và "TMDB" khi phim đã có, cảnh báo trùng tên, ô số phút chỉ hiện khi TMDB thiếu và phim chưa có); nút "Xác nhận nhập" hoặc "Đồng bộ lại" kèm "Hủy"; bảng phim đã nhập với nhãn "Cần đồng bộ" và nút đồng bộ; link "Ghi công TMDB" tới `/about`. Ảnh chỉ nhận `https`, `alt` là tên phim. `tmdb_not_configured`, `tmdb_unauthorized`, `tmdb_rate_limited`, `stale`, `preview_changed`, `commit_unknown` mỗi mã một câu tiếng Việt; `preview_changed`/`stale` tải lại bản xem trước, `commit_unknown` không tự gửi lại.

- [ ] Test jsdom đỏ: tên `<img onerror>` hiện nguyên chữ; bấm đúp chỉ một POST với đúng 5 trường và header CSRF; ô số phút bắt buộc khi thiếu runtime; poster `javascript:` không thành `img`; từng mã lỗi hiện đúng câu; kết quả tìm cũ về muộn không đè kết quả mới; không gọi `window.confirm`.
- [ ] Đỏ ⇒ code ⇒ jsdom (file mới và `AdminMoviesPageTest.mjs`) và `tests/Feature/Admin` ⇒ xanh. Commit `feat(tmdb): add admin import page`.

### Task 6: `/about` và ghi công

**Files:** Create `app/Http/Controllers/Public/AboutController.php`, `resources/views/about.blade.php`, `public/assets/img/tmdb/tmdb-primary-short-blue.svg` (P4), `tests/Feature/Public/AboutPageTest.php`. Modify `routes/web.php`, `AllowedMethods.php`, `resources/views/layouts/main.blade.php` (footer: link "Giới thiệu"), `public/assets/css/app.css`, `THIRD-PARTY-NOTICES.md`.

- [ ] Test đỏ: `GET /about` 200 cho khách, chứa nguyên văn câu Q15 và câu `This application uses TMDB and the TMDB APIs but is not endorsed, certified, or otherwise approved by TMDB.`, `img` logo `alt="The Movie Database (TMDB)"` trỏ file nội bộ và file tồn tại; trang chủ và trang giữ token có link `/about` ở footer; `POST /about` 405.
- [ ] Tải logo theo P4 vào thư mục tạm rỗng; kiểm là SVG, không `<script>`, không thuộc tính `on*`, không tham chiếu ngoài; chép nguyên byte; ghi URL, ngày tải, SHA-256, điều kiện dùng vào `THIRD-PARTY-NOTICES.md`. Không đạt ⇒ dừng, hỏi.
- [ ] Code ⇒ chạy class mới, `tests/Feature/Public`, `tests/Feature/Auth/AuthNavigationTest.php`, test trang giữ token ⇒ xanh. Commit `feat(tmdb): add credits page with TMDB attribution`.

### Task 7: Nghiệm thu và tài liệu

- [ ] Codex review toàn nhánh (P3), xử lý finding theo skill `receiving-code-review`, commit sửa.
- [ ] Full suite một lần (unit, feature, integration) và mọi test jsdom; đếm dòng bảng DB test trước và sau.
- [ ] `grep` mã mới không còn literal host ảnh hay size ngoài test.
- [ ] Smoke dev (P5): trang import với token thật, nhập một phim, đồng bộ lại, trang phim khách hiện poster, `/about`; log container không chứa token; xóa dữ liệu thử. Token sai ⇒ báo người dùng, không đọc `.env`.
- [ ] Cập nhật `README.md` (mục "Nhập phim từ TMDB": lấy token, `.env`, `up -d --no-deps app`, hạn 6 tháng, chỉ phi thương mại), `docs/requirements.md` (đính chính "không TMDB" ở 4.2, câu ghi công thứ hai), `TASKS.md` 11.1–11.2, `HANDOFF.md`, mục "Kết quả thực thi" của plan. Ghi cho M8 (13.5): CSP `img-src` phải cho phép host ảnh TMDB. `graphify update .`.
- [ ] Commit `docs: record M6 TMDB importer`. Hỏi duyệt merge `main`.

## Giới hạn dự kiến

- Dữ liệu quá 6 tháng và phim đã bị TMDB gỡ không tự xóa (D6).
- Phim TMDB đổi dữ liệu giữa xem trước và xác nhận sau hơn 10 phút ⇒ phải xem lại.
- Poster giữ URL lúc nhập; TMDB đổi host ảnh thì phải đồng bộ lại.
- Ảnh hotlink: trình duyệt khách gọi thẳng máy chủ ảnh của TMDB.

---

## Kết quả thực thi (01/12/2026)

Task 1–7 xong trên `feature/m6-tmdb-importer` (từ `main` = `fa8cf7e`). Smoke với TMDB thật đạt sau khi người dùng ghi lại token; xem "Smoke dev lần hai".

### Bằng chứng

- Full suite chạy 01/12 trên stack verify (UUID `ac980b57-…`): unit `OK (736 tests, 2201 assertions)`, feature `OK (1006 tests, 16129 assertions)`, integration `OK (1982 tests, 40944 assertions)`; 17 file test jsdom đạt. Commit `d07d56b` (chỉ view trang nhập) vào giữa lượt chạy, sau lúc nhóm unit bắt đầu; test trang trong nhóm integration và jsdom chạy sau commit đó.
- Số dòng 37 bảng DB test trước và sau phase không đổi.
- `grep` mã trong `app`, `config`, `public/assets`, `resources` không thấy host ảnh hay size viết sẵn.
- Logo trong commit đúng SHA-256 của file tải về.

### Smoke dev

- Sao lưu trước smoke: `Downloads/cinema_booking_backups/dev-before-m6-smoke-20261201.sql`. Chỉ tạo lại container `app`; biến môi trường khác không đổi, `db` không khởi động lại.
- Container `app` đã nhận token (kiểm "có/không"). **TMDB trả 401 khi tìm phim**: trang hiện đúng thông báo `tmdb_unauthorized`. Chưa tìm, xem trước, nhập hay đồng bộ được phim thật nào, chưa thấy poster thật ở trang khách.
- `/about` hiển thị đúng ở desktop và 375 px, không tràn ngang. Log container `app` không chứa token (0 dòng).
- Đã xóa tài khoản admin thử, phiên và key cache do smoke tạo; số dòng mọi bảng DB dev trở về như trước smoke.

### Smoke dev lần hai (token mới, đạt)

- Sao lưu trước smoke: `Downloads/cinema_booking_backups/dev-before-m6-smoke3-20261201.sql` (`…smoke2…` là bản chụp ở lần thử token chưa được lưu, chưa ghi gì).
- Tìm "Inception" ra 12 kết quả, tên và mô tả tiếng Việt, poster tải được. Xem trước đủ trường; nhập thành phim `draft`, 3 thể loại; đồng bộ lại báo không đổi và cập nhật `metadata_synced_at`.
- Sửa phim ở trang Phim giữ nguyên URL poster TMDB, công bố được; trang phim khách hiện poster (rộng 500 px).
- Phim "Mai" (2024) xem trước đúng tiếng Việt. Phân loại độ tuổi trống ở cả hai phim: đối chiếu dữ liệu thô, `certification` mục `VN` của TMDB để trống.
- Log container `app` không chứa token (0 dòng). Đã xóa phim, thể loại, tài khoản thử, phiên và key cache của smoke; số dòng mọi bảng DB dev như trước smoke.
- Lỗi giao diện thấy khi smoke: khung xem trước bị cuộn lồng cuộn do kiểu `table-responsive` của quản trị; đã đổi sang `overflow-x-auto`, kiểm lại trên trình duyệt (desktop không cuộn trong khung; 375 px cuộn ngang trong khung, trang không tràn).

### Review (Codex, chỉ đọc, tắt fast)

| Lượt | Phạm vi | Kết quả |
|---|---|---|
| 1 | cả nhánh đến `afdcb0a` | `CHANGES REQUESTED`; sửa 6 ở `e45df70`, không sửa 2 |
| 2 | `e45df70` | `CHANGES REQUESTED`; sửa 2 ở `d4409e8`, không sửa 1 |
| 3 | `d4409e8` | `CHANGES REQUESTED`; sửa ở `7b5730a` |
| 4 | `7b5730a` | `APPROVED` |

`d07d56b` (bỏ caption ẩn gây thanh cuộn 1 px) và commit sửa khung cuộn xem trước chưa review; cả hai chỉ đổi view trang nhập.

Không sửa: (a) token nằm trong config Laravel — cùng cách với mọi secret khác của dự án, đổi riêng TMDB không đóng rủi ro chung; (b) chấp nhận mọi host ảnh `https` — Q15 cấm viết sẵn host, server không tải ảnh; (c) cache của bản chưa sửa thiếu cờ `adult` — khóa sống 10 phút, mã đó chưa từng chạy với TMDB thật. Lượt 2–4 không nêu lại (a), (b).

### Lệch so với plan

- Thời lượng trống cũng kích hoạt lần đọc `en-US`; đã đọc thì bù cả backdrop (sau review).
- Phim thiếu cờ `adult` kiểu boolean bị coi là dữ liệu hỏng (`tmdb_unavailable`); kết quả tìm thiếu cờ bị bỏ.
- Thể loại chỉ đổi tên cũng tính là `updated`.
- Trang nhập có vùng thông báo riêng cho tìm kiếm.
- File ngoài danh sách: `tests/Support/TmdbFake.php`, `tests/Unit/Services/Auth/PermissionsTest.php`, `tests/Feature/Auth/PermissionMatrixTest.php` (hai test liệt kê cứng route).
- Quyền P2 và P5 dùng thêm `docker compose exec` chỉ đọc để đếm dòng DB và đọc log.
- P5 ghi kiểm token "có/không"; khi token bị từ chối đã đo thêm độ dài chuỗi trong container (không in giá trị) và gọi thử `/configuration`, đọc thêm `release_dates` thô của hai phim.
- Sau commit sửa khung cuộn chỉ chạy lại test trang (jsdom và ca trang trong `AdminTmdbApiTest`), không chạy lại full suite.

### Việc còn lại

- Không còn việc của M6. Đã vào `main` ngày 01/12; chưa push (không có remote).
- M8 (13.5): CSP `img-src` phải cho phép host ảnh TMDB.
