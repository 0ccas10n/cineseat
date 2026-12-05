# Thông tin phim song ngữ (vi/en) — Implementation Plan

> **Cho agent thực thi:** làm từng task theo thứ tự, mỗi task red → green. Bước dùng checkbox (`- [ ]`). Docker exec, migrate, PHPUnit và mọi Git mutation cần duyệt theo `AGENTS.md` mục 6.2.

**Goal:** Phim lưu cả tên/mô tả/poster/thể loại bản tiếng Việt (TMDB vi-VN) lẫn tiếng Anh (TMDB en-US); trang công khai hiện đúng bản theo ngôn ngữ người xem chọn (cookie `cb_locale`).

**Architecture:** Thêm cột `movies.title_en`, `movies.overview_en`, `movies.poster_path_en`, `genres.name_en` (nullable). `TmdbMovieReader` giữ `language = vi-VN` làm bản chính và luôn lấy bản `fallback_language` (en-US), nên vẫn 2 request/phim như trước. Trang công khai chọn bản en khi locale là `en` và bản en không trống, ngược lại dùng bản vi.

**Tech Stack:** Laravel, MySQL 8.4, Blade, jQuery, PHPUnit 10.5, jsdom.

**Spec:** trao đổi với người dùng ngày 05/12/2026. Bản đầu: "poster tiếng Anh, thông tin theo ngôn ngữ người xem chọn". **Đổi cùng ngày:** "khi dùng tiếng Anh thì TMDB lấy en-US, tiếng Việt lấy vi-VN; không cần poster tiếng Anh + thông tin tiếng Việt" ⇒ poster cũng theo ngôn ngữ (`poster_path_en`, migration 000007), bỏ cấu hình `poster_language`. Không có tài liệu spec riêng; plan này là nguồn quyết định.

## Global Constraints

- `config/cinema/tmdb.php`: `language => 'vi-VN'`, `fallback_language => 'en-US'`; không còn `poster_language`. Working tree trước đó đặt `language => 'en-US'` (chưa commit, không có trong HANDOFF); Task 2 trả về `vi-VN`.
- Guard của dự án cấm `migrate:rollback`, nên cột thêm sau khi 000006 đã chạy trên verify nằm ở migration riêng 000007.
- Locale hợp lệ: chỉ `SetLocale::SUPPORTED = ['vi', 'en']`; mặc định `vi`.
- Giới hạn cột mới: `title_en` ≤ 200 ký tự (bằng `MAX_NEW_TITLE_LENGTH`), `overview_en` TEXT ≤ 65535 byte, `genres.name_en` ≤ 80 ký tự.
- Không sửa file `.up.sql` và không sinh lại `database/schema/mysql-schema.sql`; thay đổi schema chỉ bằng migration Laravel mới.
- Ngoài phạm vi: `showtimes.movie_title_snapshot` và mọi trang/email dùng snapshot (đặt vé, vé, email) giữ tên tiếng Việt; trang tìm kiếm TMDB ở admin vẫn theo `vi-VN`.

## Review Focus

1. Phim nhập trước thay đổi (`title_en` NULL) ở chế độ EN → hiện bản tiếng Việt, không hiện chuỗi rỗng. Test: Task 4 `test_localize_en_falls_back_to_vietnamese_when_english_blank`.
2. Phim nhập trong lúc config đang là `en-US` có `title`/`overview` tiếng Anh → đồng bộ lại sẽ ghi bản vi vào `title` và bản en vào `title_en`. Test: Task 3 `test_refresh_moves_english_metadata_into_en_columns`.
3. Bản en-US trùng hệ với bản vi (TMDB chưa có bản dịch vi, trả tên gốc) → vẫn lưu cả hai, không lỗi. Test: Task 2 `test_english_fields_are_stored_even_when_same_as_vietnamese`.
4. Admin xóa trắng ô tiếng Anh → lưu NULL, trang EN quay về bản vi. Test: Task 5 `test_update_blank_english_fields_store_null`.
5. Cookie `cb_locale` lạ → coi như `vi` (đã có trong `SetLocale`, chỉ cần presenter nhận đúng locale từ `app()->getLocale()`). Test: Task 4 `HomePageTest::test_english_cookie_shows_english_title_and_unknown_cookie_shows_vietnamese`.

---

### Task 1: Migration thêm cột tiếng Anh

**Files:**
- Create: `database/migrations/2026_12_05_000006_add_english_movie_metadata.php`
- Test: `tests/Integration/Database/EnglishMetadataColumnsTest.php`

**Interfaces:**
- Produces: cột `movies.title_en VARCHAR(200) NULL` (sau `title`), `movies.overview_en TEXT NULL` (sau `overview`), `genres.name_en VARCHAR(80) NULL` (sau `name`). Có `down()` xóa đúng ba cột.

- [ ] **Step 1: Viết test fail** — `test_movies_and_genres_have_nullable_english_columns`: đọc `information_schema.COLUMNS`, assert ba cột tồn tại, `IS_NULLABLE = 'YES'`, `CHARACTER_MAXIMUM_LENGTH` lần lượt 200 / 65535 / 80.
- [ ] **Step 2: Chạy, thấy fail** (cột chưa có) bằng lệnh PHPUnit targeted trong `.agents/skills/run-tests/SKILL.md`.
- [ ] **Step 3: Viết migration** theo mẫu `2026_12_04_000005_drop_retired_tables.php` (comment tiếng Việt nói lý do).
- [ ] **Step 4: Migrate verify stack rồi chạy lại test → pass.** Dev stack chỉ migrate khi người dùng duyệt.
- [ ] **Step 5: Chờ duyệt commit** `feat(catalog): add english metadata columns for movies and genres`.

### Task 2: `TmdbMovieReader` trả thêm bản tiếng Anh

**Files:**
- Modify: `config/cinema/tmdb.php` (`language` về `vi-VN`, sửa comment)
- Modify: `app/Services/Tmdb/TmdbMovieReader.php:88-149`
- Test: `tests/Unit/Tmdb/TmdbMovieReaderTest.php`

**Interfaces:**
- Produces: `read()` trả thêm `title_en: ?string`, `overview_en: ?string`; mỗi phần tử `genres` thêm `name_en: ?string` (khớp theo `tmdb_id` trong bản en). Ba giá trị lấy từ tài liệu `fallbackLanguage`, chuẩn hóa bằng `line()`/`overview()` như bản vi. Khi `fallbackLanguage === language` thì bản en là chính tài liệu chính, không gọi thêm.

- [ ] **Step 1: Viết test fail**
  - `test_reads_english_title_overview_and_genre_names`: vi `Ma Trận`, en `The Matrix` / `English` / genre 28 `Action` → assert `title_en = 'The Matrix'`, `overview_en = 'English'`, `genres[0]['name_en'] = 'Action'`, và `movieLanguages() === ['vi-VN', 'en-US']` (vẫn 2 request).
  - `test_english_fields_are_stored_even_when_same_as_vietnamese`: bản vi và en cùng `title = 'The Matrix'` → `title_en = 'The Matrix'`.
  - `test_english_fields_null_when_english_document_blank`: en `title = ''`, `overview = ''` → hai trường null.
  - Test cũ giả định phim đủ dữ liệu vi chỉ gọi một request (ví dụ `test_maps_full_vietnamese_movie`, `test_missing_backdrop_alone_does_not_need_the_fallback`): đăng ký thêm bản en-US trong fake và đổi kỳ vọng thành hai request.
- [ ] **Step 2: Chạy `TmdbMovieReaderTest`, thấy fail.**
- [ ] **Step 3: Sửa `fetch()`**: luôn lấy `$fallback = $this->document($tmdbId, $this->fallbackLanguage, ['videos'])` khi khác `language`; nhánh poster và nhánh bù dùng lại `$fallback`. Đổi `genres(mixed $value, mixed $englishValue)` để gắn `name_en`. Fingerprint tự bao gồm khóa mới.
- [ ] **Step 4: Chạy `TmdbMovieReaderTest` → pass; chạy thêm `AdminTmdbApiTest` (đăng ký bản en-US trong fake) → pass.**
- [ ] **Step 5: Chờ duyệt commit** `feat(tmdb): read english title, overview and genre names alongside vietnamese`.

### Task 3: Lưu bản tiếng Anh khi nhập và đồng bộ lại

**Files:**
- Modify: `app/Services/Catalog/CatalogImportService.php` (`CONTENT_COLUMNS`, `syncGenres`)
- Modify: `public/assets/js/admin-tmdb-import.js:64` (thêm dòng xem trước `title_en` "Tên tiếng Anh", `overview_en` "Mô tả tiếng Anh")
- Test: `tests/Integration/Catalog/CatalogImportServiceTest.php`, `tests/JavaScript/AdminTmdbImportPageTest.mjs`

**Interfaces:**
- Consumes: khóa `title_en`, `overview_en`, `genres[].name_en` của Task 2.
- Produces: `movies.title_en/overview_en`, `genres.name_en` được ghi. Quy tắc cũ giữ nguyên: giá trị TMDB null không xóa dữ liệu đang có.

- [ ] **Step 1: Viết test fail**
  - `test_import_stores_english_columns`: nhập phim → DB có `title_en`, `overview_en`, `genres.name_en`.
  - `test_refresh_moves_english_metadata_into_en_columns`: phim có sẵn `title = 'The Matrix'`, `title_en = NULL`; đồng bộ lại với vi `Ma Trận` / en `The Matrix` → `title = 'Ma Trận'`, `title_en = 'The Matrix'`, hàm trả `true`.
  - `test_refresh_keeps_english_columns_when_tmdb_english_blank`.
  - jsdom: bảng xem trước có hai dòng mới, giá trị được escape.
- [ ] **Step 2: Chạy, thấy fail.**
- [ ] **Step 3: Thêm `title_en`, `overview_en` vào `CONTENT_COLUMNS`**; `syncGenres` ghi/cập nhật `name_en` khi khác null và coi đổi `name_en` là "có đổi". Sửa preview JS.
- [ ] **Step 4: Chạy `CatalogImportServiceTest`, `AdminTmdbApiTest`, `AdminTmdbImportPageTest.mjs` → pass.**
- [ ] **Step 5: Chờ duyệt commit** `feat(catalog): store english metadata on tmdb import and resync`.

### Task 4: Trang công khai hiện theo ngôn ngữ

**Files:**
- Modify: `app/Services/Catalog/PublicCatalogService.php` (`MOVIE_COLUMNS` thêm `movies.title_en`, `movies.overview_en`; `genreNamesByMovie(array $movieIds, string $locale = 'vi')`)
- Modify: `app/Services/Catalog/MoviePresenter.php` (thêm `localize`)
- Modify: `app/Http/Controllers/Public/HomeController.php` (map dòng qua `localize` trước `card/heroes/upcomingCard/detail`, truyền `app()->getLocale()` cho `genreNamesByMovie`)
- Test: `tests/Unit/Services/Catalog/MoviePresenterTest.php`, `tests/Feature/Catalog/PublicCatalogServiceTest.php`, `tests/Feature/Public/HomePageTest.php`

**Interfaces:**
- Produces: `MoviePresenter::localize(array $row, string $locale): array`. Với `en`: thay `title` bằng `title_en`, `overview` bằng `overview_en` khi bản en không rỗng sau `trim`; locale khác thì trả nguyên `$row`. `genreNamesByMovie` với `en` trả `COALESCE(NULLIF(TRIM(genres.name_en), ''), genres.name)`.

- [ ] **Step 1: Viết test fail**
  - `test_localize_en_uses_english_title_and_overview`
  - `test_localize_en_falls_back_to_vietnamese_when_english_blank` (NULL và `'  '`)
  - `test_localize_vi_returns_row_unchanged`
  - `PublicCatalogServiceTest::test_genre_names_in_english_fall_back_to_vietnamese`
  - `HomePageTest::test_english_cookie_shows_english_title_and_unknown_cookie_shows_vietnamese`: cookie `cb_locale=en` → thấy `The Matrix` trên trang chủ và trang chi tiết (kể cả `<title>`); cookie `xx` → thấy `Ma Trận`.
- [ ] **Step 2: Chạy, thấy fail.**
- [ ] **Step 3: Implement như Interfaces.**
- [ ] **Step 4: Chạy ba file test trên → pass.**
- [ ] **Step 5: Chờ duyệt commit** `feat(home): show movie title, overview and genres in the selected language`.

### Task 5: Admin sửa được bản tiếng Anh

**Files:**
- Modify: `app/Services/AdminMovieService.php` (`FORM_FIELDS`, `ADMIN_DETAIL_COLUMNS`, validation)
- Modify: `app/Http/Controllers/Admin/MovieController.php:236-250` (`detailItem` thêm hai trường)
- Modify: `resources/views/admin/movies/index.blade.php` (ô `mv-title-en` sau Tên phim, `mv-overview-en` sau Tóm tắt)
- Modify: `public/assets/js/admin-movies.js:30` (`FORM_FIELDS`, `FIELD_LABELS`: "Tên tiếng Anh", "Tóm tắt tiếng Anh")
- Test: `tests/Integration/Admin/AdminMovieCreateTest.php`, `AdminMovieUpdateTest.php`, `tests/JavaScript/AdminMoviesPageTest.mjs`

**Interfaces:**
- Produces: `FORM_FIELDS` = `['title', 'title_en', 'original_title', 'overview', 'overview_en', 'duration_minutes', 'release_date', 'age_rating', 'poster_path', 'status']`. `title_en` qua `optionalLine('title_en', …, 200)`, `overview_en` qua `optionalOverview` (đổi tham số tên trường để thông báo lỗi đúng tên). Form request tự nhận do đọc `FORM_FIELDS`.

- [ ] **Step 1: Viết test fail**
  - `test_create_stores_english_fields`
  - `test_update_blank_english_fields_store_null`
  - `test_title_en_over_200_chars_is_rejected` (201 ký tự → 422, lỗi ở `title_en`)
  - jsdom: mở form sửa thì điền hai ô mới, submit gửi đủ 10 trường.
- [ ] **Step 2: Chạy, thấy fail.**
- [ ] **Step 3: Implement như Interfaces.** Các test cũ gửi 8 trường phải cập nhật để gửi đủ 10 trường (request bắt buộc đủ field).
- [ ] **Step 4: Chạy `AdminMovieCreateTest`, `AdminMovieUpdateTest`, `AdminMoviesPageTest.mjs` → pass.**
- [ ] **Step 5: Chờ duyệt commit** `feat(admin): edit english movie title and overview`.

### Task 6: Kiểm cuối và bàn giao

- [ ] Chạy `--testsuite unit`, rồi các class Integration/Feature đã chạm ở Task 1–5, cùng ba test jsdom liên quan; dán output thật.
- [ ] Smoke dev (khi người dùng cho migrate dev): đồng bộ lại 1 phim → bấm EN/VI trên trang chủ và trang chi tiết.
- [ ] Cập nhật `TASKS.md` (task mới), `HANDOFF.md` (snapshot, ghi chú: phim cũ cần đồng bộ lại để có bản tiếng Anh), `docs/database-design.md` (ba cột mới).
- [ ] `graphify update .`
