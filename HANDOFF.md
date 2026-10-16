# HANDOFF.md

File này dùng để bàn giao giữa các phiên làm việc (cùng người dùng nhưng khác agent, hoặc cùng agent nhưng khác thời điểm). **Mỗi phiên kết thúc, agent cập nhật file này.**

---

## Công việc hiện tại (snapshot)

**Phiên đang thực hiện:** Phiên 4 — Chốt Apache + mod_php, hoàn tất giai đoạn 1.

**Trạng thái:** ✅ Hoàn tất. Web server chốt dứt điểm (Apache + mod_php), `docs/architecture.md` + `docs/integration-plan.md` đã sửa cho khớp, Composer pin `2.8.12@sha256:5248900a…` trong Dockerfile, README + HANDOFF cập nhật, build lại + 6 ca test đạt. Sẵn sàng commit `chore: bootstrap Docker development environment` và bước vào giai đoạn 2 (lõi MVC).

---

## Kết quả kiểm tra gần nhất

### Môi trường host (xác minh cuối phiên 3)

- `docker --version` → `Docker version 29.8.0, build 88096ef`
- `docker compose version` → `Docker Compose version v5.5.1` (v2 plugin)
- `docker info` → **Engine chạy OK**, context `desktop-linux` (Linux trên WSL2)
- Git: 2.46.0 (Windows); Node.js: 24.20.0; npm: 11.19.0

### Docker — giai đoạn 1 (xác minh thực tế bằng `docker compose`)

- `docker compose up -d --build` → **thành công** (≈ 6.5 phút từ build lần đầu).
- `docker compose ps`:
  - `cinema_booking_app` (image `cinema_booking_app:dev`) — `Up`, bind `127.0.0.1:8080->80/tcp`.
  - `cinema_booking_db` (image `mysql:8.4.11`) — `Up (healthy)`, không publish cổng ra host.
- **Phiên bản trong container:**
  - PHP **8.4.13** (CLI), Composer **2.8.12**, Apache **2.4.65 (Debian)**, MySQL **8.4.11**.
  - Extension `pdo_mysql` có sẵn (`docker compose exec app php -m` → `pdo_mysql`).
- **MySQL charset/collation mặc định server:** `utf8mb4 / utf8mb4_0900_ai_ci` (đúng khuyến nghị trong AGENTS.md mục 3.4).
- **Healthcheck MySQL:** `mysqladmin ping -ucinema_app` chạy trong `db`, status `(healthy)`. Volume `cinema_booking_mysql_data` được tạo lần đầu.
- **PDO + SELECT 1:**
  ```
  $ docker compose exec app php /var/www/html/scripts/db_check.php
  PDO kết nối MySQL OK
  Server version: 8.4.11
  SELECT 1 trả về: 1
  ```
  User kết nối là `cinema_app` (KHÔNG dùng `root`), đúng yêu cầu phiên 3.
- **HTTP:**
  - `GET http://localhost:8080/` → **200**, Content-Type `text/html; charset=utf-8`, body chứa `<h1>Cinema Booking</h1>` (UTF-8 hiển thị đúng khi xem bằng trình duyệt hoặc PowerShell 7).
  - `GET /.env` → **404**.
  - `GET /docker/` → **404**.
  - `GET /app/` → **404**.
  - `GET /scripts/` → **404**.
  - `GET /composer.json` → **404**.
  - `GET /../.env` (path traversal) → **404** (Apache chuẩn hóa URL, không cho đi ra ngoài DocumentRoot).
  - `GET /index.php` → **200**.
  - `GET /.htaccess` → **403** (Apache mặc định cấm đọc `.ht*`).
- **Cổng 8080:** rảnh khi bắt đầu phiên, chỉ bind `127.0.0.1` (không public ra mạng ngoài).

### Container và volume của dự án KHÁC — giữ nguyên, không đụng

- `docker ps -a` cho thấy `streamverse-db` (Postgres 16, đã dừng) — **KHÔNG xóa**, **KHÔNG khởi động lại**.
- Volume `streamverse_postgres_data` — **KHÔNG xóa**.
- Có 1 container rất cũ `stupefied_shirley` (hello-world) — đã Exited 10 ngày, không liên quan.

### Git

- `git status --short` cuối phiên 3:
  ```
   M HANDOFF.md
  ?? .dockerignore
  ?? .env.example
  ?? README.md
  ?? compose.yaml
  ?? docker/
  ?? public/
  ?? scripts/
  ```
- `.env` được `.gitignore` xác nhận không track (line 35).
- 3 commit trước đó (phiên 1–2) vẫn nguyên vẹn trên `main`.
- **Chưa commit** các thay đổi của phiên 3 — theo yêu cầu của người dùng.

### Lưu ý vận hành

- MySQL log có warning: `'sha256_password' is deprecated and will be removed in a future release`. Đây là warning từ bản thân image mysql:8.4.11 — không lỗi và không chặn giai đoạn 1. Có thể bật `caching_sha2_password` ở phiên sau nếu muốn tắt warning.
- Build lần đầu mất ~6.5 phút vì phải `apt-get update` + cài `libssl-dev` + biên dịch `pdo_mysql` + copy Composer image. Những lần build sau chỉ thay đổi layer cuối nên nhanh hơn.

---

## Bước tiếp theo (dự kiến)

1. **Ngay trong phiên 3 (đã hoàn tất):**
   - ✅ Tạo `Dockerfile` (PHP 8.4 + Apache + pdo_mysql + Composer 2.8).
   - ✅ Tạo `compose.yaml` (app + db, healthcheck, named volume, không publish MySQL).
   - ✅ Tạo `docker/apache/000-default.conf` (chỉ phục vụ `public/`).
   - ✅ Tạo `docker/mysql/init.sql` (placeholder rỗng có comment — schema làm ở giai đoạn 3).
   - ✅ Tạo `.env.example` + `.env` (gitignore) với mật khẩu local mạnh.
   - ✅ Tạo `.dockerignore` (loại trừ `research/`, `repo_clone/`, `.agents/`, `docs/`, `*.log`, `vendor/`, env files).
   - ✅ Tạo `public/index.php` (front controller tối thiểu, hiển thị "Cinema Booking").
   - ✅ Tạo `scripts/db_check.php` (CLI test PDO + SELECT 1).
   - ✅ Tạo `README.md` (hướng dẫn khởi động, lệnh thường dùng, ca test đã chạy).
   - ✅ Build & khởi động bằng Docker Compose; xác minh 6 ca test thực tế.
   - ✅ Sửa `HANDOFF.md`: bỏ điều kiện "xác minh UI mới được dựng Docker".

2. **Phiên 4 (dự kiến):** Lõi MVC (`app/Core/{Router,Controller,Model,View,Database}.php`, `routes/web.php`, `public/.htaccess`) theo `docs/integration-plan.md` mục 2 bước 2 + tài liệu `docs/architecture.md` mục 3 (ranh giới MVC).

3. **Phiên 5 (dự kiến):** Identity & phân quyền (PDO session, login/logout/password_hash, roles, CSRF, rate limit) theo `docs/integration-plan.md` mục 2 bước 2 và ca test A01–A05.

---

## Quyết định kiến trúc đã chốt

| Hạng mục | Quyết định |
|---|---|
| Backend | PHP thuần, MVC tự viết |
| Database | MySQL |
| Web server | Apache (mod_php) |
| CSS framework | Bootstrap 5 |
| Frontend | jQuery + AJAX |
| Môi trường dev | Docker Compose (PHP + Apache + MySQL đều trong container) |
| Thanh toán | Mock (giả lập, không gọi cổng thật) |
| Phân quyền | User + Admin |
| Repo tham khảo | Phân tích cả 3 để học UI/luồng. Tự viết lại PHP thuần MVC. Tái sử dụng file cụ thể chỉ khi đã kiểm tra license. |
| Không cài trên host | PHP, Composer, XAMPP, Laragon |

---

## Lưu ý cho phiên sau

- **Container đang chạy + 1 stopped:** Trước khi `docker compose up`, kiểm tra `docker ps -a` để xem cổng 8080 có bị chiếm không. Nếu có, đổi port trong `docker-compose.yml`.
- **Tài liệu kỹ thuật (do người dùng cung cấp, bản r2, bắt buộc đọc trước khi code):**
  - `docs/requirements.md` — quyết định MVP (agent viết).
  - `docs/architecture.md` — kiến trúc web app bán vé + phân tích repo tham khảo, có dấu vết commit SHA cố định (vicinema `5b29008…`, Nurek54 `f59f5eba…`, popcorn `692928b5…`).
  - `docs/database-design.md` — thiết kế MySQL 8.4, có Mermaid ERD, 12 quan hệ chính, có `seat_holds`, `payment_transactions`, `refunds`, `outbox_messages`.
  - `docs/feature-mapping.md` — ma trận tính năng + bằng chứng mã nguồn (V/L/P), phân biệt SRC/TEST-SRC/CLAIM/RUN/NEW, quyết định ADAPT/REWRITE/CONCEPT/DEFER.
  - `docs/integration-plan.md` — 13 bước triển khai có điều kiện hoàn thành, 3 mốc demo, bộ fixture, bộ ca test bắt buộc.
- **Repo tham khảo (đã gitignore `repo_clone/`):**
  - vicinema (.NET) và Nurek54 (Java) — học pattern, viết lại bằng PHP thuần. Cả hai đều MIT.
  - popcorn-palace (MERN) — **KHÔNG có LICENSE**, không được tái sử dụng code, chỉ tham khảo UI/UX.
- **Đường dẫn repo_clone/:** các repo được extract lồng 2 cấp (ví dụ `repo_clone/vicinema-dev/vicinema-dev/`). Khi cần đọc file, nhớ thêm một cấp.
- **Tài liệu `AGENTS.md`:** đã ghi rõ quy tắc cho agent. Phiên sau KHÔNG ĐƯỢC tự ý cài skill/hook/MCP mới.
- **Tài liệu `TASKS.md`:** đã chia 7 giai đoạn. Cập nhật trạng thái khi xong việc.
- **Bộ skill AI đã cài (3 skill, 9 file trong `.agents/skills/`):**
  - `tdd` (test-driven red → green, có `tests.md` + `mocking.md`)
  - `diagnosing-bugs` (6-pha diagnosis loop, có `scripts/hitl-loop.template.sh`)
  - `code-review` (2 trục Standards + Spec, song song sub-agent)
  - Nguồn: `mattpocock/skills` commit `49dd158` v1.3.1, license MIT. Ghi đầy đủ trong `docs/ai-tooling.md`.
  - **Trạng thái IDE tự phát hiện skill: chưa xác minh bằng UI** (vẫn chưa mở Customize/Customizations). Việc xác minh UI không chặn dựng Docker.

- **Mâu thuẫn tài liệu đã giải quyết ở phiên 4:**
  - `docs/architecture.md` (bản r2) đề xuất **Nginx + PHP-FPM**; trong khi
    `docs/requirements.md` mục 2 + `AGENTS.md` mục 1 chốt **Apache + mod_php**.
  - Quyết định phiên 4: **giữ Apache + mod_php** cho toàn bộ dự án (đồng bộ
    với `requirements.md` + `AGENTS.md` + cấu hình thực tế đang chạy).
  - Đã sửa `docs/architecture.md` mục 3 (cột HTTP → "Apache 2.4 + mod_php";
    dòng Dev + đoạn đóng gói + mô tả upload) và `docs/integration-plan.md`
    mục 2 bước 1 ("Apache 2.4 + mod_php / MySQL 8.4; Composer 2.8.12
    autoload"). HTTPS vẫn là yêu cầu cho môi trường triển khai (TLS ở
    reverse proxy hoặc `mod_ssl` trên Apache).

---

## Lịch sử phiên

### Phiên 1 (15:50, ngày 16/10/2026)
- Kiểm tra công cụ: có Git, Docker, Node, npm. Thiếu PHP, Composer, MySQL client trên host.
- Chốt phạm vi MVP: PHP thuần + MVC, Bootstrap 5, mock payment, User + Admin.
- Phân tích sơ bộ 3 repo tham khảo: phát hiện vicinema = .NET, Nurek54 = Spring, popcorn-palace chưa rõ.
- Phân tích sơ bộ 2 repo AI skills: mattpocock/skills và affaan-m/ECC là tài liệu AI, không phải code đặt vé.
- Quyết định phương án A: toàn bộ PHP + Apache + MySQL chạy trong Docker.

### Phiên 2 (17:00, ngày 16/10/2026)
- Hướng dẫn người dùng mở Docker Desktop, xác minh Engine chạy OK (16 CPUs, 15.28 GiB).
- `git init` thư mục dự án, đổi branch `master` → `main`.
- Tạo file tài liệu `AGENTS.md`, `TASKS.md`, `HANDOFF.md`, `docs/requirements.md`, `.gitignore`.
- Dọn `research/` rỗng (do clone bị kill giữa chừng); người dùng tự move 3 repo từ file zip vào `repo_clone/`.
- Phân tích sơ bộ code 3 repo:
  - vicinema (.NET 10 + React 19 + PostgreSQL + Redis + SignalR): Clean Architecture, 110+ file .cs trong Domain, MIT (template chưa thay year/author).
  - Nurek54 (Java 17 + Spring Boot 3.2 + Vanilla JS + Vite + JSON file): 23 file .java, REST layered, MIT 2026 Nurek54.
  - popcorn-palace (MERN + Tailwind + Stripe + Resend + TMDB + MongoDB): không có LICENSE — chỉ tham khảo UI/UX.
- Viết `docs/feature-mapping.md` + `docs/reference-repositories.md` (bản r1 của agent).
- **Người dùng cung cấp 4 file tài liệu kỹ thuật (bản r2) trong thư mục `New folder/`:** `architecture.md`, `database-design.md`, `feature-mapping.md`, `integration-plan.md` — chất lượng cao hơn nhiều so với bản r1, có dấu vết commit SHA, ma trận SRC/TEST-SRC/CLAIM/RUN, ERD, 13 bước triển khai.
- Di chuyển 4 file từ `New folder/` → `docs/`, xóa `New folder/`, xóa 2 file r1 cũ (`docs/feature-mapping.md` + `docs/reference-repositories.md` của agent).
- `repo_clone/` đã được thêm vào `.gitignore`.
- Cập nhật `HANDOFF.md` (ghi Docker context `desktop-linux`, 16 CPUs, 15.28 GiB).
- Cài 3 skill AI từ `mattpocock/skills` v1.3.1 (commit `49dd158`) vào `.agents/skills/`: `tdd`, `diagnosing-bugs`, `code-review`. Giữ nguyên license MIT, ghi nguồn trong `docs/ai-tooling.md`. **Trạng thái IDE tự phát hiện skill: chưa xác minh bằng UI** — người dùng cần mở Customize (Cursor) / Customizations (Antigravity) để kiểm.
- Xác minh tài liệu chính thức: `cursor.com/docs/skills` và `antigravity.google/docs/skills?tab=ide` đều dùng `.agents/skills/` làm workspace skill dir.

### Phiên 3 (19:11, ngày 16/10/2026) — Dựng môi trường Docker tối thiểu
- Sửa `HANDOFF.md` ở phiên trước: bỏ điều kiện "xác minh 3 skill xuất hiện trong UI IDE mới được dựng Docker"; giữ trạng thái IDE là `chưa xác minh bằng UI` cho mục đích bàn giao, không chặn Docker.
- Kiểm tra môi trường host: Docker 29.8.0, Compose v5.5.1, cổng 8080 rảnh. Phát hiện có 1 container cũ `ecstatic_benz` (php:8.4.13-apache, 5 phút trước) và `streamverse-db` (Postgres 16, dừng 10 ngày, thuộc dự án khác) → giữ nguyên, **không xóa volume** `streamverse_postgres_data`.
- Tạo các file cấu hình:
  - `docker/php/Dockerfile` — base `php:8.4.13-apache`, cài `pdo_mysql`, copy Composer 2.8, bật `mod_rewrite` + `mod_headers`, gắn `000-default.conf`. Pin tag cụ thể, không dùng `latest`.
  - `compose.yaml` (chuẩn V2, đặt tên này thay `docker-compose.yml` theo khuyến nghị Docker Compose V2) — service `app` + `db` + volume `cinema_booking_mysql_data` + network `cinema_booking_net`. Web bind `127.0.0.1:8080:80`. MySQL không publish cổng ra host. App dùng user `cinema_app`, không dùng root. Healthcheck `mysqladmin ping`. Dependency `depends_on: db: condition: service_healthy`.
  - `docker/apache/000-default.conf` — DocumentRoot `/var/www/html/public`, `<Directory /var/www/html> Require all denied` để chặn truy cập ngoài `public/` (ca O02).
  - `docker/mysql/init.sql` — placeholder rỗng có comment, gắn vào `compose.yaml` qua mount `./docker/mysql/init.sql:/docker-entrypoint-initdb.d/01-init.sql:ro` để giai đoạn 3 (Database) không phải sửa compose.
  - `.env` (gitignore) + `.env.example` — biến `CINEMA_APP_ENV`, `CINEMA_DB_*`, `MYSQL_*`. Mật khẩu local dài ≥16 ký tự, không log ra báo cáo.
  - `.dockerignore` — loại `.git`, `.env*`, `research/`, `repo_clone/`, `.agents/`, `docs/`, `README.md`, `AGENTS.md`, `HANDOFF.md`, `TASKS.md`, `THIRD-PARTY-NOTICES.md`, `vendor/`, `node_modules/`, `*.log`, IDE, OS junk.
  - `public/index.php` — front controller tối thiểu, in `<h1>Cinema Booking</h1>`.
  - `scripts/db_check.php` — CLI test PDO + SELECT 1, thoát mã 0/1, **không in mật khẩu**.
  - `README.md` — cấu trúc, lệnh khởi động/dừng/log, ca test đã chạy, ghi chú schema/migration (init.sql chỉ chạy lần đầu, không xóa volume) và HTTPS, ghi chú `.env` không commit.
- Build & chạy thực tế bằng `docker compose up -d --build` (~6.5 phút). Cả 2 container `cinema_booking_app` + `cinema_booking_db` đều `Up`, `db` đạt `(healthy)`.
- 6 ca test xác minh thực tế (xem "Kết quả kiểm tra gần nhất" ở trên): PHP/Composer/pdo_mysql/MySQL/PDO/SELECT 1/HTTP 200/Cinema Booking/path traversal và tất cả URL ngoài `public/` đều 404.
- Cập nhật `TASKS.md` (1.1–1.3, 1.5–1.7 ✅; 1.4 🟡 vì file rỗng chỉ là placeholder) và `HANDOFF.md` (snapshot phiên 3, kết quả kiểm tra, lịch sử phiên 3, ghi chú mâu thuẫn web server).
- **Mâu thuẫn phát hiện ở phiên 3 (chưa chốt lúc đó):** `docs/architecture.md` mục 3 đề xuất Nginx + PHP-FPM, trong khi `docs/requirements.md` mục 2 + `AGENTS.md` + `README.md` đi theo Apache + mod_php. Đã được giải quyết ở phiên 4 (xem "Lưu ý cho phiên sau").
- Chưa commit, không push, không xóa volume.

### Phiên 4 (19:29, ngày 16/10/2026) — Chốt Apache + mod_php, hoàn tất giai đoạn 1
- Người dùng chốt dứt điểm: **giữ Apache + mod_php** cho toàn bộ dự án (đồng bộ với `docs/requirements.md` mục 2 + `AGENTS.md` mục 1, không đổi sang Nginx + PHP-FPM).
- Sửa `docs/architecture.md`:
  - Cột "HTTP" trong bảng kiến trúc → "Apache 2.4 + mod_php, cùng origin"; ghi chú "HTTPS ở môi trường triển khai (TLS terminate ở reverse proxy hoặc trực tiếp trên Apache ở production)".
  - Cột "Nền" + "Dev" cập nhật cho khớp (dùng chung image `app` cho worker/scheduler khi cần; `app` (Apache + mod_php), `db`, sau này thêm `worker`/`scheduler`/`mailpit` (chỉ dev)).
  - Đoạn "PHP/MySQL/... là stack ứng dụng; Docker Compose đóng gói Apache (mod_php), MySQL và tiến trình PHP CLI" — bỏ Nginx/PHP-FPM.
  - Đoạn upload: "chặn source/config/log/backup/references khỏi Apache (bằng `<Directory /var/www/html> Require all denied` ở môi trường dev, tương đương cho production) và image production".
- Sửa `docs/integration-plan.md` mục 2 bước 1: "Apache 2.4 + mod_php / MySQL 8.4; Composer 2.8.12 autoload; ...".
- Pin Composer chính xác hơn trong `docker/php/Dockerfile`:
  - Trước: `composer:2.8` (chỉ pin minor). Docker Compose V2 cho phép pin `tag@digest`.
  - Sau: `composer:2.8.12@sha256:5248900ab8b5f7f880c2d62180e40960cd87f60149ec9a1abfd62ac72a02577c`. Tag `2.8.12` đã xác minh trên Docker Hub API (tag_status="active", last_pushed 2025-10-27, last_pulled 2026-10-16). Digest trùng với digest đã pull ở phiên 3 — chỉ là làm rõ ý đồ pin patch.
  - **Không nâng phiên bản khác** (PHP vẫn `8.4.13`, MySQL vẫn `8.4.11`, Apache vẫn `2.4.65`).
- Bỏ ghi chú "Mâu thuẫn đã xử lý với tài liệu" trong `README.md`; thay bằng 2 ghi chú mới:
  - **Schema và migration:** `docker/mysql/init.sql` chỉ chạy khi volume `cinema_booking_mysql_data` rỗng (lần khởi tạo đầu tiên). Mọi thay đổi schema sau giai đoạn 3 phải qua công cụ migration; **không xóa volume** để cập nhật schema.
  - **HTTPS:** dev dùng HTTP thuần; production bắt buộc HTTPS (TLS ở reverse proxy hoặc `mod_ssl`).
- Cập nhật `TASKS.md`: đánh dấu giai đoạn 1 hoàn tất, bổ sung dòng tiến độ phiên 4.
- Cập nhật `HANDOFF.md`: tường thuật quyết định chốt ở phần "Lưu ý cho phiên sau" + lịch sử phiên 4.
- Build lại image `app` với tag Composer mới, chạy lại 6 ca test: PHP/Composer/pdo_mysql/MySQL/PDO/SELECT 1/HTTP 200/path traversal 404 — đều đạt.
- Không thay đổi authentication plugin MySQL (warning `sha256_password deprecated` trong log chỉ ghi nhận, không có bằng chứng đủ để kết luận nguyên nhân — cần tìm hiểu thêm ở giai đoạn sau nếu muốn).
- Commit mới: `chore: bootstrap Docker development environment` (sau khi review, stage đúng, xác minh `.env` không bị stage).
