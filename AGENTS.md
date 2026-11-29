# AGENTS.md

Tài liệu hướng dẫn chung cho AI agent (Cursor, Codex, Claude Code, Antigravity và các agent tương đương) khi làm việc với dự án `cinema_booking`. Đây là **nguồn quy tắc chung duy nhất**; file cấu hình riêng của từng công cụ chỉ được trỏ về đây hoặc bổ sung phần thật sự đặc thù cho công cụ đó.

---

## 1. Công nghệ và môi trường

| Hạng mục | Công nghệ |
|---|---|
| Ngôn ngữ backend | PHP (chạy trong container) |
| Kiến trúc | **Laravel** (Eloquent, Blade, Auth, queue, scheduler). Chuyển xong ở P11 theo Q19 (`docs/requirements.md` mục 7.1, plan `docs/plans/2026-11-23-laravel-full-migration-roadmap.md`); cây thư mục ở mục 2 |
| Database | MySQL (chạy trong container) |
| Web server | Apache (chạy trong container, PHP như module Apache) |
| Frontend | HTML, CSS, JavaScript, jQuery, AJAX |
| CSS framework | Bootstrap 5 |
| Công cụ phụ | Composer (chạy trong container PHP), Node.js trên host (chỉ khi cần build asset) |
| Môi trường phát triển | Docker Compose |
| Git | Bắt buộc — chỉ commit khi được người dùng phê duyệt; mỗi commit rõ ràng |

**Không cài PHP, Composer, XAMPP, Laragon trên Windows host.** Toàn bộ chạy trong container.

---

## 2. Cấu trúc thư mục (Laravel)

```
cinema_booking/
├── public/                  # DocumentRoot của Apache; index.php kiểm khóa và cấu hình rồi boot Laravel
│   └── assets/              # CSS, JS tĩnh
├── artisan
├── bootstrap/
│   ├── app.php              # Nạp route, middleware, xử lý lỗi
│   └── providers.php
├── routes/                  # web, public, admin, staff, account, booking, payment, payment-ipn, fallback, console
├── app/
│   ├── Http/                # Controllers, Middleware, Requests, Responses, Routing
│   ├── Services/            # Nghiệp vụ và exception của service
│   ├── Models/              # Eloquent
│   ├── Enums/  Contracts/  Exceptions/  Support/
│   ├── Jobs/  Mail/  Queue/  Console/
│   ├── Database/            # Guard migrate, baseline, kết nối UTC
│   └── Providers/
├── config/                  # Cấu hình Laravel
│   └── cinema/              # Cấu hình nghiệp vụ (app, database, mail, payment, permissions, scheduler)
├── database/
│   ├── schema/mysql-schema.sql  # Baseline nạp vào database rỗng
│   ├── migrations/          # Migration Laravel và file .sql 001–009 (giữ để đối chiếu checksum)
│   └── seeders/
├── resources/views/         # Blade
├── tests/                   # Unit, Feature, Integration, JavaScript, Support
├── scripts/                 # verify_run.sh và script phụ
├── docker/                  # Apache, PHP, MySQL
├── storage/                 # Cache, log (không commit)
├── docs/
├── compose.yaml             # Stack dev
├── compose.verify.yaml      # Stack verify cô lập để chạy test
├── AGENTS.md  TASKS.md  HANDOFF.md  README.md
```

**Nguyên tắc:**

- `public/` là điểm vào duy nhất của web. Toàn bộ code PHP nằm ngoài `public/` (trừ `index.php`).
- Request không khớp route do `App\Http\Controllers\UnmatchedController` trả lời. Route mới phải khai báo thêm trong `App\Http\Routing\AllowedMethods`; route quản trị và staff cần quyền trong `config/cinema/permissions.php`.
- File `.up.sql` trong `database/migrations/` không được sửa: `cinema:baseline-mark` đối chiếu checksum của chúng.

---

## 3. Nguyên tắc code

### 3.1. PHP
- Viết theo chuẩn PSR-12 về định dạng.
- Dùng PHP 8.2+.
- Mọi file PHP mở đầu bằng `<?php`, không đóng `?>` ở file chỉ có PHP.
- Không dùng global state, không dùng `$_GET`/`$_POST` trực tiếp trong Controller — đi qua request abstraction nếu cần.
- Tên class: `PascalCase`. Tên hàm và biến: `camelCase`. Hằng: `UPPER_SNAKE_CASE`.
- Bảo mật cơ bản: chống SQL Injection (dùng PDO prepared statement), chống XSS (`htmlspecialchars`), chống CSRF (token trong form + session).

### 3.2. MVC
- **Model:** chỉ truy cập dữ liệu. Không chứa HTML, không in echo.
- **View:** chỉ hiển thị. Không truy cập DB trực tiếp.
- **Controller:** điều phối. Không in HTML.
- Router dùng closure hoặc map tới `[Controller::class, 'method']`.
- **Theo Laravel (từ P1):** Model là Eloquent; validation nằm ở FormRequest; Controller gọi Service, không viết query phức tạp; View là Blade, in dữ liệu bằng `{{ }}` (không dùng `{!! !!}` cho dữ liệu người dùng); ghi nhiều bảng hoặc khóa ghế phải nằm trong `DB::transaction` với `lockForUpdate()`/`sharedLock()`; không dùng `RefreshDatabase` cho test race.

### 3.3. Frontend
- Tận dụng CDN Bootstrap 5 trước. Nếu cần custom nhiều, tạo file CSS riêng trong `public/assets/css/`.
- jQuery chỉ dùng khi cần (AJAX, DOM thao tác đơn giản). Hạn chế dùng cho thứ Bootstrap đã có.
- AJAX gọi endpoint `app/Controllers/...` qua front controller, trả về JSON. Không gọi thẳng file PHP.

### 3.4. Database
- Mọi bảng đều có `id` (PK, AUTO_INCREMENT) và `created_at`, `updated_at`.
- Tên bảng: số ít, snake_case. Ví dụ: `user`, `movie`, `showtime`, `booking`, `seat`.
- Dùng InnoDB, charset `utf8mb4`, collation `utf8mb4_unicode_ci`.
- Không xóa dữ liệu thật — dùng cột `is_deleted` (soft delete) hoặc tạo seed riêng.

### 3.5. Git
- Commit nhỏ, có ý nghĩa. Mỗi commit là một đơn vị logic (thêm model, thêm view, sửa bug, viết tài liệu…).
- Nhánh chính: `main`. Tính năng mới: `feature/<ten-tinh-nang>`. Sửa lỗi: `fix/<mo-ta>`.
- Không commit: file build, `vendor/`, `node_modules/`, `.env`, `storage/logs/`, dữ liệu mẫu cá nhân.

---

## 4. Quy tắc dùng repo tham khảo

Chỉ dùng repo tham khảo (`vicinema`, `Nurek54/Cinema_Booking_System`, `louis-va/popcorn-palace`) theo các nguyên tắc:

1. **Học giao diện và luồng nghiệp vụ, không lấy code.** Đọc để hiểu, viết lại bằng PHP thuần MVC.
2. **Tái sử dụng file cụ thể chỉ khi đã kiểm tra license.** Ghi rõ nguồn trong comment đầu file.
3. **Không ghép trực tiếp mã nguồn công nghệ khác** (ví dụ code React, Spring, .NET) vào dự án PHP.
4. Mỗi lần muốn mượn file từ repo tham khảo, phải hỏi ý kiến người dùng trước.

---

## 5. Lệnh kiểm tra tiêu chuẩn

Các lệnh sau được dùng để xác minh dự án vẫn chạy đúng. Agent phải chạy (hoặc hướng dẫn chạy) trước khi báo cáo "xong".

### 5.1. Docker

```bash
# Kiểm tra Engine
docker info

# Dựng và chạy
docker compose up -d --build

# Xem log
docker compose logs -f

# Trạng thái
docker compose ps

# Tắt (giữ dữ liệu)
docker compose stop

# Tắt và xóa container (giữ volume)
docker compose down

# Reset hoàn toàn (mất dữ liệu)
docker compose down -v
```

### 5.2. Truy cập container

```bash
# Vào container PHP
docker compose exec php bash

# Chạy Composer trong container
docker compose exec php composer --version
docker compose exec php composer install

# Chạy PHP CLI trong container
docker compose exec php php -v

# Truy cập MySQL
docker compose exec mysql mysql -uroot -p
```

### 5.2a. Laravel

Service PHP trong compose tên là `app` (không phải `php` như ví dụ 5.2).

```bash
docker compose exec app php artisan --version
docker compose exec app php artisan route:list
docker compose exec app php artisan migrate:status      # chỉ đọc; chạy migrate (ghi DB) cần duyệt
docker compose -f compose.verify.yaml -p <project> exec -T -e CINEMA_VERIFY_SERVER_UUID=<uuid> app vendor/bin/phpunit
```

### 5.3. Kiểm tra chức năng

- Mở `http://localhost:8080` (port có thể thay đổi) trên trình duyệt → phải thấy trang chủ.
- Mở `http://localhost:8080/<route-mới>` sau khi thêm route → phải truy cập được.
- Test AJAX: mở DevTools → Network, kiểm tra request trả về 200 và JSON đúng cấu trúc.

---

## 6. Quy tắc cho AI agent khi làm việc

1. **Trước khi sửa code, đọc** file liên quan để hiểu ngữ cảnh. Không sửa mù.
2. **Trước khi thêm file mới, kiểm tra** xem đã có file cùng chức năng chưa.
3. **Mỗi thay đổi lớn, cập nhật** `HANDOFF.md` (mục "Công việc hiện tại") và `TASKS.md` (đổi trạng thái) nếu lượt làm việc có quyền ghi các file này.
4. **Khi tạo file mới, dùng tiếng Việt trong comment** giải thích mục đích. Tên biến/hàm bằng tiếng Anh.
5. **Không tự ý chạy** `docker compose down -v` (mất dữ liệu) — phải hỏi người dùng.
6. **Không tự ý cài** skill, hook, MCP mới — phải hỏi.
7. **Khi không chắc, hỏi người dùng** trước khi đoán. Tuyệt đối không bịa kết quả kiểm tra.
8. **Mỗi phiên kết thúc, cập nhật `HANDOFF.md`** để phiên sau (agent khác) tiếp tục được, nếu lượt làm việc có quyền ghi file này.

### 6.1. Phạm vi và thay đổi tối thiểu nhưng đầy đủ

1. Trước khi sửa, đọc yêu cầu và code liên quan; tìm các caller, test, fixture, config và export mà thay đổi có thể chạm tới. Kiểm tra nguy cơ làm mất/lộ dữ liệu hoặc phá caller hiện có.
2. Chọn giải pháp nhỏ nhất giải quyết **đầy đủ** yêu cầu: ưu tiên pattern/helper sẵn có, sau đó tới standard library hoặc tính năng nền tảng, rồi mới tới dependency đã cài. Không thêm dependency cho vài dòng code. Component/helper của dự án được ưu tiên hơn widget native. Giữa hai phương án cùng cỡ, chọn phương án đúng ở edge case.
3. Không thêm abstraction, wrapper, chuyển đổi kiểu, option, config, boilerplate hoặc khả năng “để sau” khi chưa có yêu cầu; tính năng đã bỏ qua thì nêu tên trong một dòng. Yêu cầu mơ hồ thì làm bản nhỏ nhất đáp ứng phần cốt lõi. Giữ giá trị ở dạng nền tảng đã cung cấp; xóa tốt hơn thêm. Giữ nguyên layer, interface và convention của codebase; diff ngắn nhưng khó đọc không được coi là tối giản.
4. Bug fix phải tìm các caller trước, dựng bằng chứng tái hiện và sửa root cause một lần ở code dùng chung. Không che triệu chứng bằng fallback ở caller nếu root cause đã xác định.
5. Không cắt validation tại trust boundary, xử lý lỗi chống mất dữ liệu, bảo mật, accessibility hoặc bất kỳ phần nào người dùng đã yêu cầu. Code được di chuyển/hợp nhất phải giữ validation và error handling hiện có.
6. Comment chỉ giải thích lý do mà code không tự thể hiện. Shortcut có giới hạn đã biết phải ghi một dòng theo mẫu `shortcut: <giới hạn>, <khi nào cần nâng cấp>`.
7. Logic mới không tầm thường (branch, loop, parser, tiền, bảo mật hoặc script/app mới) cần test nhỏ hoặc self-check phù hợp. Chỉ chạy lệnh nằm trong phạm vi người dùng cho phép và không được dùng kết quả cũ như bằng chứng mới.
8. Khi báo cáo, nêu ngắn phần đã bỏ qua/chưa kiểm tra và rủi ro còn lại. Không tuyên bố đã dùng skill, hook, harness hoặc sub-agent nếu runtime không thực sự chạy cơ chế đó.

### 6.2. Phối hợp Claude Code và Codex

1. **Quyền thực thi chỉ có hiệu lực trong lượt được duyệt.** Quyền đã cấp ở lượt trước không tự kế thừa sang lượt sau.
2. Đọc source/tài liệu, ghi file và chạy lệnh phải đúng phạm vi được cấp trong lượt hiện tại.
3. **Cần phê duyệt riêng** cho: Docker lifecycle/exec, DB query/migration/seed, PHPUnit và mọi Git mutation (stage, commit, push, reset, restore, clean, checkout, merge, rebase…).
4. **Vai trò mặc định:** Claude Code là writer; Codex là reviewer read-only, chỉ báo finding và không tự sửa.
5. **Chỉ một agent được ghi working tree tại một thời điểm.** Bảo toàn file untracked legacy và mọi thay đổi ngoài phạm vi task; không xóa, ghi đè hoặc dọn dẹp chúng.
6. Đọc `HANDOFF.md`/`TASKS.md` khi được phép và khi cần cho task hiện tại.
7. **Writer bàn giao rõ trạng thái trước review** (file đã đổi, lệnh đã chạy và kết quả, phần chưa kiểm tra). Reviewer phải báo nếu working tree thay đổi sau snapshot bàn giao.
8. **Không tự stage/commit/push khi kết thúc phiên.**

---

## 7. Tài liệu liên quan

- `TASKS.md` — danh sách công việc và trạng thái.
- `HANDOFF.md` — bàn giao giữa các phiên.
- `docs/requirements.md` — các quyết định MVP.
- `docs/architecture.md` — kiến trúc web app bán vé + phân tích repo tham khảo (bản r2).
- `docs/database-design.md` — thiết kế MySQL 8.4, Mermaid ERD (bản r2).
- `docs/feature-mapping.md` — ma trận tính năng + bằng chứng mã nguồn (bản r2).
- `docs/integration-plan.md` — 13 bước triển khai + bộ ca test bắt buộc (bản r2).
- `docs/ai-tooling.md` — bộ skill AI đã cài trong workspace (nguồn, license, cách xác minh IDE).
- `THIRD-PARTY-NOTICES.md` — thông báo bản quyền và giấy phép cho nội dung third-party đã sao chép.

---

## 8. AI Skills đã cài trong workspace

Workspace có đúng **10 skill** trong `.agents/skills/` (9 skill nguồn ngoài + `run-tests` riêng của dự án). Claude Code nhận diện qua bản trỏ trong `.claude/skills/` (riêng `code-review` mang tên `repo-code-review`). Chỉ đọc `SKILL.md` phù hợp với tình huống hiện tại; **không nạp tất cả trong mọi lượt**. Việc một công cụ có tự discovery/invoke skill hay không phụ thuộc runtime và phải được xác minh trong phiên mới; luôn có thể làm theo skill bằng cách đọc file tương ứng.

| Tình huống | Skill cần đọc |
|---|---|
| Xây tính năng/fix bug theo test-first, integration test hoặc red–green | `.agents/skills/tdd/SKILL.md` |
| Bug khó, failure chưa rõ nguyên nhân hoặc regression hiệu năng | `.agents/skills/diagnosing-bugs/SKILL.md` |
| Review branch/PR/WIP hoặc thay đổi từ một mốc Git | `.agents/skills/code-review/SKILL.md` |
| Nhận finding/review feedback và cần kiểm chứng trước khi sửa | `.agents/skills/receiving-code-review/SKILL.md` |
| Trước khi tuyên bố hoàn tất/fixed/passing hoặc trước commit/PR | `.agents/skills/verification-before-completion/SKILL.md` |
| Có spec cho task nhiều bước và cần lập implementation plan trước code | `.agents/skills/writing-plans/SKILL.md` |
| Chạy test (PHPUnit trong stack verify, test JS jsdom) và báo kết quả | `.agents/skills/run-tests/SKILL.md` |
| Chọn hướng thẩm mỹ, font, màu, bố cục khi làm mới hoặc làm lại giao diện | `.agents/skills/frontend-design/SKILL.md` |
| Rà, chỉnh giao diện có sẵn (critique, audit, polish, typeset, layout, adapt…) | `.agents/skills/impeccable/SKILL.md` — không chạy launcher/engine, không bật hook (thư mục `scripts/` không được cài; `docs/ai-tooling.md` mục 3.7) |
| Người dùng hỏi tìm/so sánh/cài skill mới | `.agents/skills/find-skills/SKILL.md` — chỉ tìm và đề xuất; **không chạy `npx skills add`**; kiểm duyệt nội dung rồi chờ người dùng duyệt từng skill (`docs/ai-tooling.md` mục 3.8, bản trỏ `.claude/skills/find-skills/`) |

**Quy tắc dùng skill trong dự án:**

1. **Lệnh PHP/Composer/test phải chạy trong Docker** — `php` chưa cài trên host. Chọn đúng service và compose project của task hiện tại; không tự dựng, dừng hoặc đổi stack khi người dùng chưa cho phép.
2. **Mọi kết quả kiểm tra phải ghi đúng thực tế** — xem mục 6.7. Khi skill yêu cầu "watch it fail" / "regression test passes", phải dán output thật, không diễn tả suông.
3. **Khi kết thúc một task có dùng skill, cập nhật `TASKS.md` (đổi trạng thái) và `HANDOFF.md` (snapshot + lịch sử phiên)** nếu phạm vi lượt làm việc cho phép — xem mục 6.3 + 6.8.
4. **Không tự ý cài thêm skill** — mục 6.6. Bộ hiện tại là tối thiểu. Cài thêm chỉ khi người dùng yêu cầu rõ.
5. **Không copy `AGENTS.md` / `CLAUDE.md` / config riêng của repo nguồn** vào workspace. Repo nguồn ở `research/mattpocock-skills/`, đã gitignore.
6. **Skill `diagnosing-bugs` có script `scripts/hitl-loop.template.sh`** — chỉ là template. Copy rồi sửa khi cần, không chạy nguyên bản.

### 8.1. Codex runtime routing

1. Codex dùng cơ chế discovery skill cấp project từ `.agents/skills/<name>/SKILL.md`; không sao chép sáu skill sang `.codex/skills/` và không tạo skill thứ bảy chỉ để làm router.
2. Khi yêu cầu khớp một skill trong bảng trên, Codex phải thông báo tên skill trước khi áp dụng, sau đó chỉ đọc `SKILL.md` và tài nguyên cần thiết của skill đó. Việc skill xuất hiện trong danh sách khả dụng không được tính là đã sử dụng.
3. Với TDD hoặc chẩn đoán bug, Codex phải chỉ rõ lệnh hoặc script nào đóng vai trò test harness và chỉ báo harness đã chạy khi có output thật. Mọi lệnh Docker, DB và PHPUnit vẫn cần phê duyệt riêng cho lượt hiện tại.
4. Ponytail được áp dụng qua các nguyên tắc trong `AGENTS.md`, đặc biệt là đọc trước khi sửa, thay đổi nhỏ nhất nhưng đầy đủ, tái sử dụng pattern hiện có và kiểm chứng trước khi báo hoàn tất. Không tuyên bố plugin/hook Ponytail đã chạy nếu runtime không có bằng chứng gọi cơ chế đó.
5. Cuối task, báo ngắn gọn cơ chế đã thực sự dùng (`skill`, `test harness`, `Ponytail`, `sub-agent`) và bằng chứng tương ứng; cơ chế không chạy phải ghi là chưa dùng khi người dùng hỏi.
6. Sau khi thêm, xóa hoặc đổi metadata skill, bắt đầu phiên Codex mới hoặc reload workspace để runtime discovery lại danh sách skill.

### 8.2. Graphify (knowledge graph code, cài mức user — không thuộc bộ skill workspace)

Chi tiết cài đặt, phạm vi và cách gỡ: `docs/ai-tooling.md` mục 3.6.

1. Khi có `graphify-out/graph.json`, dùng `graphify query` / `graphify path` / `graphify explain` để định hướng **trước khi** grep rộng hoặc mở nhiều file (luồng đi qua đâu, cái gì phụ thuộc cái gì, test nào chạm tới code). Tra một symbol cụ thể thì grep vẫn rẻ hơn.
2. Graph chỉ là bản đồ: **vẫn đọc file thật trước khi sửa** (mục 6.1). Graph không thể hiện điều kiện rẽ nhánh, thứ tự gọi, liên kết JS → API PHP hay controller → view; cạnh `INFERRED` phải kiểm lại trong code.
3. Sau khi sửa code PHP/JS, chạy `graphify update .` (chỉ AST, không tốn token LLM) để graph không bị cũ. Nếu `graphify` không có trong PATH, dùng `python -m graphify update .`.
4. **Không chạy `/graphify .` không cờ** hoặc dựng graph cho `docs/`/file `.md` khi chưa được người dùng duyệt — bước semantic extraction dùng sub-agent đọc tài liệu và tốn nhiều token. Phạm vi quét đã lưu ở `graphify-out/.graphify_build.json`.
5. `graphify-out/` là output sinh tự động, đã gitignore — không commit, không trích dẫn như nguồn sự thật thay cho code.
