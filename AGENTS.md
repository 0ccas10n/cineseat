# AGENTS.md

Tài liệu hướng dẫn chung cho AI agent (Cursor, Antigravity và các agent tương đương) khi làm việc với dự án `cinema_booking`. Mục tiêu: mọi agent đọc file này là hiểu công nghệ, nguyên tắc và cách kiểm tra dự án.

---

## 1. Công nghệ và môi trường

| Hạng mục | Công nghệ |
|---|---|
| Ngôn ngữ backend | PHP (chạy trong container) |
| Kiến trúc | MVC tự viết, PHP thuần (không dùng framework) |
| Database | MySQL (chạy trong container) |
| Web server | Apache (chạy trong container, PHP như module Apache) |
| Frontend | HTML, CSS, JavaScript, jQuery, AJAX |
| CSS framework | Bootstrap 5 |
| Công cụ phụ | Composer (chạy trong container PHP), Node.js trên host (chỉ khi cần build asset) |
| Môi trường phát triển | Docker Compose |
| Git | Bắt buộc — mỗi phiần commit rõ ràng |

**Không cài PHP, Composer, XAMPP, Laragon trên Windows host.** Toàn bộ chạy trong container.

---

## 2. Cấu trúc thư mục dự kiến (chuẩn MVC PHP thuần)

```
cinema_booking/
├── docker/                  # Cấu hình Docker
│   ├── apache/
│   │   └── 000-default.conf # Virtual host
│   ├── php/
│   │   └── Dockerfile       # Image PHP + Apache + extension
│   └── mysql/
│       └── init.sql         # Script khởi tạo schema
├── public/                  # DocumentRoot của Apache
│   ├── index.php            # Front controller
│   ├── assets/
│   │   ├── css/
│   │   ├── js/
│   │   └── img/
│   └── .htaccess            # URL rewrite
├── app/
│   ├── Core/                # Lớp nền tảng MVC
│   │   ├── Router.php
│   │   ├── Controller.php
│   │   ├── Model.php
│   │   ├── View.php
│   │   └── Database.php
│   ├── Controllers/
│   ├── Models/
│   └── Views/
├── config/
│   ├── app.php              # Cấu hình chung
│   └── database.php         # Cấu hình DB
├── routes/
│   └── web.php              # Khai báo route
├── storage/                 # Cache, log (không commit)
├── tests/                   # Test thủ công hoặc tự động
├── docs/                    # Tài liệu dự án
├── AGENTS.md                # File này
├── TASKS.md                 # Danh sách công việc
├── HANDOFF.md               # Bàn giao giữa các phiên
├── docker-compose.yml
├── .gitignore
└── README.md
```

**Nguyên tắc:** `public/` là điểm vào duy nhất của web. Toàn bộ code PHP nằm ngoài `public/` (trừ `index.php`).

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

### 5.3. Kiểm tra chức năng

- Mở `http://localhost:8080` (port có thể thay đổi) trên trình duyệt → phải thấy trang chủ.
- Mở `http://localhost:8080/<route-mới>` sau khi thêm route → phải truy cập được.
- Test AJAX: mở DevTools → Network, kiểm tra request trả về 200 và JSON đúng cấu trúc.

---

## 6. Quy tắc cho AI agent khi làm việc

1. **Trước khi sửa code, đọc** file liên quan để hiểu ngữ cảnh. Không sửa mù.
2. **Trước khi thêm file mới, kiểm tra** xem đã có file cùng chức năng chưa.
3. **Mỗi thay đổi lớn, cập nhật** `HANDOFF.md` (mục "Công việc hiện tại") và `TASKS.md` (đổi trạng thái).
4. **Khi tạo file mới, dùng tiếng Việt trong comment** giải thích mục đích. Tên biến/hàm bằng tiếng Anh.
5. **Không tự ý chạy** `docker compose down -v` (mất dữ liệu) — phải hỏi người dùng.
6. **Không tự ý cài** skill, hook, MCP mới — phải hỏi.
7. **Khi không chắc, hỏi người dùng** trước khi đoán. Tuyệt đối không bịa kết quả kiểm tra.
8. **Mỗi phiên kết thúc, cập nhật `HANDOFF.md`** để phiên sau (agent khác) tiếp tục được.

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

Workspace có **3 skill** trong `.agents/skills/` (theo Agent Skills open standard, Cursor tự động nạp khi khởi động). Chi tiết đầy đủ ở `docs/ai-tooling.md`.

| Skill | Đường dẫn | Khi nào dùng |
|---|---|---|
| `tdd` | `.agents/skills/tdd/SKILL.md` | Trước khi viết Model/Service/Controller mới ở giai đoạn 2–7; đặc biệt bước 5 (giữ ghế), 7 (payment contract), 11 (TMDB importer) theo `docs/integration-plan.md`. |
| `diagnosing-bugs` | `.agents/skills/diagnosing-bugs/SKILL.md` | Khi gặp bug khó (race, callback trùng, IPN sai chữ ký, suất chiếu overlap); dùng cho các ca test ở `docs/integration-plan.md` mục 4. |
| `code-review` | `.agents/skills/code-review/SKILL.md` | Trước khi merge nhánh vào `main`, hoặc khi người dùng yêu cầu "review branch/PR/commit X". Hai trục: Standards (chuẩn dự án + smell baseline Fowler) + Spec (so với issue/spec gốc). |

**Quy tắc dùng skill trong dự án:**

1. **Lệnh PHP/Composer/test phải chạy trong Docker** — `php` chưa cài trên host. Mọi test command đều qua `docker compose exec php …` (xem mục 5.1–5.2). Hiện tại (16/10/2026) `docker compose` chưa dựng, nên `tdd` chưa chạy được test thật.
2. **Mọi kết quả kiểm tra phải ghi đúng thực tế** — xem mục 6.7. Khi skill yêu cầu "watch it fail" / "regression test passes", phải dán output thật, không diễn tả suông.
3. **Khi kết thúc một task có dùng skill, cập nhật `TASKS.md` (đổi trạng thái) và `HANDOFF.md` (snapshot + lịch sử phiên)** — xem mục 6.3 + 6.8.
4. **Không tự ý cài thêm skill** — mục 6.6. Bộ hiện tại là tối thiểu. Cài thêm chỉ khi người dùng yêu cầu rõ.
5. **Không copy `AGENTS.md` / `CLAUDE.md` / config riêng của repo nguồn** vào workspace. Repo nguồn ở `research/mattpocock-skills/`, đã gitignore.
6. **Skill `diagnosing-bugs` có script `scripts/hitl-loop.template.sh`** — chỉ là template. Copy rồi sửa khi cần, không chạy nguyên bản.
