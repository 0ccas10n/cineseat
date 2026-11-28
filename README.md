# Cinema Booking

Web app bán vé xem phim — PHP thuần (MVC tự viết), MySQL, Apache, jQuery + AJAX.

Trạng thái hiện tại: **giai đoạn 2 — lõi MVC tối thiểu hoàn tất** (Request → public/index.php → Router → Controller → View). Chưa có model/DB, danh sách phim hay đặt vé. Xem `TASKS.md` để biết các giai đoạn tiếp theo.

## Yêu cầu

- Docker Desktop với WSL2 (đã xác minh: v29.8.0, context `desktop-linux`).
- Không cần PHP, Composer, MySQL client trên host — tất cả chạy trong container.
- Cổng `8080` rảnh trên host (chỉ bind `127.0.0.1`).
- Cổng `3306` rảnh trên host (MySQL không publish ra host).

## Cấu trúc

```
cinema_booking/
├── public/                  # DocumentRoot của Apache (điểm vào duy nhất)
│   ├── index.php            # Front controller (Request → Router → Controller → View)
│   ├── .htaccess            # Rewrite về index.php, cấm file ẩn
│   └── assets/              # CSS/JS tĩnh (Bootstrap 5 CDN ở layout)
├── app/
│   ├── Core/                # Lớp nền tảng MVC
│   │   ├── Request.php      # Đóng gói HTTP request (capture/forTest)
│   │   ├── Router.php       # exact match theo (method, path); 404/405/Allow
│   │   └── View.php         # Render + escape HTML + layout
│   ├── Controllers/         # HomeController (index, notFound, methodNotAllowed)
│   └── Views/
│       ├── home/index.php   # Trang chủ
│       ├── errors/404.php   # Trang lỗi 404
│       ├── errors/405.php   # Trang lỗi 405
│       └── layouts/main.php # Layout dùng chung (Bootstrap 5)
├── routes/
│   └── web.php              # Đăng ký route + handler 404/405
├── config/
│   └── app.php              # Cấu hình từ env (CINEMA_APP_*)
├── tests/
│   └── Unit/                # PHPUnit 10.5 (Router, View, HomeController)
├── scripts/                  # Script PHP CLI ngoài public/ (db_check, helper PS, ...)
├── docker/
│   ├── php/Dockerfile        # PHP 8.4 + Apache + pdo_mysql + zip + Composer 2.8.12
│   ├── php/000-default.conf  # (đính kèm trong image)
│   └── apache/000-default.conf  # VirtualHost: chỉ phục vụ public/
├── vendor/                   # (gitignore) — Composer deps (PHPUnit 10.5)
├── compose.yaml              # Docker Compose V2: app + db
├── phpunit.xml               # Cấu hình PHPUnit
├── composer.json             # PSR-4: App\ → app/, App\Tests\ → tests/
├── .env                      # (gitignore) biến môi trường local
├── .env.example              # mẫu cho .env
├── .dockerignore
├── AGENTS.md                 # quy tắc cho AI agent
├── TASKS.md                  # danh sách công việc
├── HANDOFF.md                # bàn giao giữa các phiên
└── docs/                     # tài liệu kỹ thuật
```

## Khởi động

```bash
# 1. Copy .env (chỉ làm lần đầu)
copy .env.example .env       # Windows cmd/powershell
# hoặc: cp .env.example .env  (bash)

# 2. Build image app và khởi động
docker compose up -d --build

# 3. Kiểm tra trạng thái
docker compose ps
```

## Mở ứng dụng

Sau khi `docker compose up` thành công, mở trình duyệt tại:

**<http://localhost:8080>**

Phải thấy trang "Cinema Booking" (chỉ HTML tĩnh, chưa có logic nghiệp vụ).

## Lệnh thường dùng

```bash
# Khởi động (build nếu cần)
docker compose up -d --build

# Dừng (giữ dữ liệu, container dừng không xóa)
docker compose stop

# Xóa container + network (giữ volume dữ liệu)
docker compose down

# Xem log theo dõi (tail)
docker compose logs -f

# Log riêng từng service
docker compose logs -f app
docker compose logs -f db

# Vào shell container PHP
docker compose exec app bash

# Chạy PHP CLI trong container
docker compose exec app php -v
docker compose exec app php -m | findstr pdo_mysql

# Chạy Composer trong container
docker compose exec app composer --version
docker compose exec app composer install

# Chạy PHPUnit trong container (test giai đoạn 2)
docker compose exec app vendor/bin/phpunit

# Kiểm tra PDO + MySQL
docker compose exec app php /var/www/html/scripts/db_check.php

# Truy cập MySQL trong container db
docker compose exec db mysql -ucinema_app -p
```

### Job định kỳ và cập nhật từ bản dùng `bin/scheduler.php` (P10)

Service `scheduler` chạy `php artisan schedule:work`: mỗi 30 giây (thực tế chậm hơn nếu máy boot PHP chậm) chạy
`cinema:expire-holds`, `cinema:expire-bookings`, `cinema:reconcile-payments`; log có dòng bộ đếm như
`expired_holds=0 showtimes=0`.

Máy đang chạy compose cũ phải dừng `scheduler` **trước** khi lấy code mới, rồi tạo lại container (`start`/`restart`
giữ lệnh cũ trỏ tới script đã xóa):

```powershell
docker compose stop scheduler
```

Sau đó lấy code mới (`git pull` hoặc đổi nhánh), rồi:

```powershell
docker compose up -d --no-deps app scheduler
```

Nếu đang dùng profile `dev`:

```powershell
docker compose --profile dev up -d --no-deps worker
```

Kiểm tra `scheduler` là `healthy` (khoảng 1–2 phút) và log có bộ đếm:

```powershell
docker compose logs --tail 40 scheduler
```

## Cổng và bí mật

- Web chỉ bind `127.0.0.1:8080` trên host (không public ra mạng ngoài).
- MySQL KHÔNG publish cổng ra host — chỉ truy cập từ container `app` qua
  compose network nội bộ.
- Mật khẩu đặt trong `.env` (gitignore). Khi commit nhớ KHÔNG commit `.env`.

## Ca test đã chạy

Xem chi tiết trong `HANDOFF.md` mục "Kết quả kiểm tra gần nhất".

### Giai đoạn 1 (Docker tối thiểu)

- [x] `docker compose up -d --build` thành công.
- [x] `docker compose exec app php -v` chạy.
- [x] `docker compose exec app composer --version` chạy.
- [x] `pdo_mysql` có trong danh sách extension.
- [x] MySQL healthy (`docker compose ps`).
- [x] `php scripts/db_check.php` — PDO kết nối + SELECT 1 OK.
- [x] HTTP 200 tại `http://localhost:8080/`, body chứa "Cinema Booking".
- [x] File nhạy cảm (`.env`, `docker/`, `app/`) không truy cập được qua HTTP.

### Giai đoạn 2 (Lõi MVC tối thiểu) — xác minh cuối phiên 5 (16/10/2026 22:23)

PHPUnit (trong container):
- [x] `vendor/bin/phpunit` → 12/12 test, 28 assertion, OK.
  - 3 file test: `tests/Unit/Core/RouterTest.php` (4 ca), `tests/Unit/Core/ViewTest.php` (5 ca), `tests/Unit/Controllers/HomeControllerTest.php` (3 ca).
  - Có bằng chứng red → green (log cùng phiên): 4 errors "Class not found" → 2 failures về hợp đồng → 1 failure assertion sai seam → 4/4 OK.
- [x] `php -l` cho mọi file `.php` trong `app/`, `public/`, `routes/`, `config/`, `scripts/` đều `No syntax errors detected`.

HTTP (qua Apache trong container):
- [x] `GET /` → 200, `text/html; charset=UTF-8`, body chứa "Cinema Booking" + "Chào mừng".
- [x] `GET /?test=1` → 200, giống `GET /` (query string không phá match).
- [x] `GET /khong-ton-tai` → 404, body trang lỗi 404.
- [x] `POST /` → 405 + header `Allow: GET`, body trang lỗi 405.
- [x] `GET /assets/css/app.css` → 200, `text/css`.
- [x] `GET /assets/js/app.js` → 200, `text/javascript`.
- [x] `GET /.env` → 403 (cấm file ẩn).
- [x] `GET /vendor/`, `/app/`, `/scripts/`, `/composer.json` → 404 (ngoài DocumentRoot).
- [x] `php scripts/db_check.php` → `PDO kết nối MySQL OK / Server 8.4.11 / SELECT 1 = 1`.

Git:
- [x] `git diff --check` → không in gì (không có whitespace error).
- [x] `git status --short` → 3 file sửa (`.gitignore`, `docker/php/Dockerfile`, `public/index.php`) + 25 file untracked.

## Tài liệu liên quan

- `AGENTS.md` — quy tắc cho AI agent.
- `TASKS.md` — danh sách task theo 7 giai đoạn.
- `HANDOFF.md` — bàn giao giữa các phiên.
- `docs/integration-plan.md` — kế hoạch triển khai 13 bước.
- `docs/architecture.md` — kiến trúc và quyết định kỹ thuật.
- `docs/ai-tooling.md` — bộ skill AI đã cài.

## Ghi chú

- **Schema và migration:** `docker/mysql/init.sql` được mount vào
  `/docker-entrypoint-initdb.d/01-init.sql` của container MySQL.
  Image `mysql:8.4` chỉ chạy các script này **một lần duy nhất ở lần
  khởi tạo đầu tiên** của data directory (khi volume `cinema_booking_mysql_data`
  còn rỗng). Khi volume đã có dữ liệu, MySQL bỏ qua hoàn toàn các file
  trong thư mục này — kể cả khi nội dung file đã thay đổi.
  Do đó, **mọi thay đổi schema sau giai đoạn 3 (Database) phải thực hiện
  qua công cụ migration** (vd. file SQL có version + tool chạy tuần tự),
  không sửa trực tiếp `init.sql` với kỳ vọng nó được áp lại.
  **Không xóa volume `cinema_booking_mysql_data` để cập nhật schema** —
  xóa volume = mất toàn bộ dữ liệu nghiệp vụ (bookings, payments, ...).
  Cách chuẩn là viết migration thêm/sửa cột/bảng và chạy bằng
  `docker compose exec app php bin/migrate.php` (sẽ có ở giai đoạn 3).
- **Client SQL của migrator:** `up`/`down` chạy mọi file `.sql` qua client
  `mysql` mặc định `/usr/bin/mysql` (image `app` cài `default-mysql-client`).
  Override bằng `--sql-client=<path>` khi cần.
  - **Giới hạn cần biết:** `--sql-client` là **đường dẫn executable do người
    vận hành tin cậy chọn** — migrator KHÔNG kiểm chữ ký, không allowlist
    executable và không chống được binary độc hại. Ai đó có quyền truyền cờ
    này thì đã có quyền chạy code trong container `app`. Chỉ dùng với binary
    bạn tin và đã kiểm.
  - Preflight chỉ xác nhận client **chạy được** (`--version` ra output, exit 0).
    Việc client có **thật sự là client MySQL** không được xác thực: không
    dùng chuỗi `--version` làm bằng chứng. Lỗi kết nối thật phát sinh khi
    apply và vẫn chặn metadata.
  - Mật khẩu **không** nằm trong argv/log: option file tạm ngoài repo, quyền
    0600, xoá trong `finally`.
- **HTTPS:** Phiên bản dev hiện tại dùng HTTP thuần trên `127.0.0.1`.
  Ở môi trường triển khai, **HTTPS là bắt buộc**: TLS có thể terminate
  ở reverse proxy (Nginx/Caddy/Traefik đặt trước Apache) hoặc cấu hình
  trực tiếp trên Apache với `mod_ssl`. Xem `docs/architecture.md` mục 3.
- **Không commit `.env`**, vendor/, storage/logs, public/uploads thật.
