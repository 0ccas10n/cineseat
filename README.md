# Cinema Booking

Web app bán vé xem phim: Laravel 13 (PHP 8.4, Blade), MySQL 8.4, Apache, Bootstrap 5 và jQuery. Toàn bộ PHP, Composer
và MySQL chạy trong Docker.

Trạng thái công việc ở `TASKS.md`, bàn giao ở `HANDOFF.md`.

## Yêu cầu

- Docker Desktop (Compose V2). Không cần PHP, Composer hay MySQL trên host.
- Cổng `8080` rảnh trên host; profile `dev` cần thêm cổng `8025` (Mailpit). Cả hai chỉ bind `127.0.0.1`.
- Node.js trên host chỉ để chạy test JavaScript.

## Cài lần đầu

1. Tạo `.env` rồi đổi hai mật khẩu mẫu:

   ```powershell
   Copy-Item .env.example .env
   ```

2. Dựng image, khởi động và cài dependency:

   ```powershell
   docker compose up -d --build
   ```

   ```powershell
   docker compose exec app composer install
   ```

3. Tạo hai khóa, dán vào `.env` (`APP_KEY` và `CINEMA_APP_KEYS`):

   ```powershell
   docker compose exec app php -r 'echo "base64:".base64_encode(random_bytes(32)), PHP_EOL;'
   ```

   ```powershell
   docker compose exec app php -r 'echo "k1:".base64_encode(random_bytes(32)), PHP_EOL;'
   ```

4. Nạp biến môi trường mới vào container:

   ```powershell
   docker compose --profile dev up -d
   ```

5. Chuẩn bị database theo đúng trường hợp ở mục dưới.
6. Mở <http://localhost:8080>. `GET /health` trả 200 khi đọc được database. Thư dev xem ở <http://localhost:8025>.

## Database

Xem trước câu lệnh với `php artisan migrate --pretend`. Sao lưu database có dữ liệu trước khi chạy migrate.

### Database rỗng

```powershell
docker compose exec app php artisan migrate
```

Lệnh này nạp `database/schema/mysql-schema.sql` rồi chạy migration còn lại.

`php artisan db:seed` chỉ chạy được trên database test `cinema_booking_test`. Database dev bị từ chối, nên thêm ba vai
trò bằng tay (đăng ký tài khoản cần vai trò `customer`):

```sql
INSERT INTO roles (code, name, created_at, updated_at) VALUES
  ('admin', 'Quản trị viên', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)),
  ('staff', 'Nhân viên rạp', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)),
  ('customer', 'Khách hàng', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6));
```

Gán quyền quản trị cho một tài khoản đã đăng ký (thay email):

```sql
INSERT INTO user_roles (user_id, role_id, created_at)
SELECT u.id, r.id, UTC_TIMESTAMP(6) FROM users u JOIN roles r ON r.code = 'admin'
WHERE u.email = 'ban@example.com';
```

Chạy SQL bằng:

```powershell
docker compose exec db mysql -ucinema_app -p cinema_booking
```

### Database cũ đã đủ migration 001–009

Database do công cụ `bin/migrate.php` cũ tạo, chưa có bảng `migrations`:

```powershell
docker compose exec app php artisan cinema:baseline-mark
```

```powershell
docker compose exec app php artisan migrate
```

`cinema:baseline-mark` chỉ ghi dấu mốc sau khi `schema_migrations` đủ đúng chín bản và checksum khớp.

### Database cũ thiếu migration hoặc lệch checksum

Khi `cinema:baseline-mark` báo `Missing legacy migration` hay `checksum mismatch`: dừng lại, không sửa tay bảng lịch
sử. Lấy bản code trước khi gỡ công cụ cũ (commit `d4e105e`), chạy `php bin/migrate.php up` để nâng database lên đủ
009, rồi quay lại bản mới và làm như mục trên. Lệch checksum nghĩa là file SQL đã áp khác file trong repo, cần so lại
trước khi làm gì tiếp.

## Tiến trình nền

| Service | Lệnh | Việc |
|---|---|---|
| `scheduler` | `php artisan schedule:work` | Mỗi 30 giây: `cinema:expire-holds`, `cinema:expire-bookings`, `cinema:reconcile-payments` |
| `worker` (profile `dev`) | `php artisan queue:work database` | Gửi email xác nhận đặt vé |

Cả hai đọc code một lần lúc khởi động. Sau khi đổi code, khởi động lại:

```powershell
docker compose --profile dev restart worker scheduler
```

Kiểm tra trạng thái và log (phải `healthy` sau khoảng 1–2 phút):

```powershell
docker compose --profile dev ps
```

```powershell
docker compose logs --tail 40 scheduler worker
```

Thư gửi lỗi nằm trong `failed_jobs`:

```powershell
docker compose exec app php artisan queue:failed
```

```powershell
docker compose exec app php artisan queue:retry all
```

## Lấy code mới

```powershell
docker compose exec app composer install
```

```powershell
docker compose exec app composer dump-autoload
```

Sau đó chạy migrate nếu có migration mới và khởi động lại `worker`, `scheduler`. Khi `compose.yaml` đổi lệnh của một
service, dừng service đó trước khi lấy code, rồi tạo lại bằng `docker compose up -d --no-deps <service>` (`restart`
giữ lệnh cũ).

## Test

Test chạy trên stack verify tách biệt (`compose.verify.yaml`, MySQL riêng, không publish cổng), không chạy trên stack
dev. Đặt `<project>` là tên project verify.

```powershell
docker compose -f compose.verify.yaml -p <project> up -d --wait db app
```

Với server mới, tạo một lần database phụ và quyền đọc cho race test:

```powershell
Get-Content scripts/verify_guard_db.sql | docker compose -f compose.verify.yaml -p <project> exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot'
```

Lấy UUID của server vừa tạo (ghi lại trong `HANDOFF.md`, các lượt sau so với giá trị đã ghi):

```powershell
docker compose -f compose.verify.yaml -p <project> exec -T db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -N -u"$MYSQL_USER" -e "SELECT @@server_uuid"'
```

Kiểm đích, migrate, seed rồi chạy test (thêm `--filter <Tên>` để thu hẹp):

```powershell
docker compose -f compose.verify.yaml -p <project> exec -T -e CINEMA_VERIFY_SERVER_UUID=<uuid> app sh scripts/verify_run.sh
```

Chạy từng bộ, không chạy hai bộ cùng lúc (`unit`, `feature`, `integration`):

```powershell
docker compose -f compose.verify.yaml -p <project> exec -T -e CINEMA_VERIFY_SERVER_UUID=<uuid> app vendor/bin/phpunit --testsuite feature
```

Test destructive xóa bảng, chỉ chạy trên một project verify mới có database rỗng:

```powershell
docker compose -f compose.verify.yaml -p <project-moi> exec -T -e CINEMA_VERIFY_SERVER_UUID=<uuid> -e CINEMA_DESTRUCTIVE_DB_OK=1 app vendor/bin/phpunit -c phpunit.destructive.xml
```

Test JavaScript chạy trên host bằng jsdom (xem `.agents/skills/run-tests/SKILL.md`):

```bash
NODE_PATH=storage/logs/jsdom/node_modules node tests/JavaScript/CheckoutPageTest.mjs
```

## Cấu trúc

```
cinema_booking/
├── public/            # DocumentRoot; index.php kiểm khóa và cấu hình rồi boot Laravel
├── artisan
├── bootstrap/app.php  # Route, middleware, xử lý lỗi
├── routes/            # web, public, admin, staff, account, booking, payment, fallback, console
├── app/
│   ├── Http/          # Controllers, Middleware, Requests, Responses, Routing
│   ├── Services/      # Nghiệp vụ: giữ ghế, đặt vé, thanh toán, vé, check-in
│   ├── Models/ Enums/ Jobs/ Mail/ Queue/ Console/ Contracts/ Database/ Support/ Providers/
├── config/            # Cấu hình Laravel; config/cinema/ là cấu hình nghiệp vụ
├── database/          # schema/ (dump), migrations/, seeders/
├── resources/views/   # Blade
├── tests/             # Unit, Feature, Integration, JavaScript, Support
├── scripts/           # verify_run.sh và script phụ
├── docker/ compose.yaml compose.verify.yaml
└── docs/
```

Request không khớp route nào do `App\Http\Controllers\UnmatchedController` trả lời (guard theo vùng rồi 404/405).
Thêm route mới thì khai báo thêm trong `App\Http\Routing\AllowedMethods`; route quản trị và staff cần thêm quyền
trong `config/cinema/permissions.php`.

## Cổng và bí mật

- Web bind `127.0.0.1:8080`; MySQL không publish ra host.
- Mật khẩu và khóa nằm trong `.env` (đã gitignore). Không commit `.env`.
- `APP_ENV` của ứng dụng là `CINEMA_APP_ENV`. Production bắt buộc có `APP_KEY`, `CINEMA_APP_KEYS`, và không được bật
  cổng thanh toán `fake`.
- Production bắt buộc HTTPS: kết thúc TLS ở reverse proxy hoặc trên Apache.
- Không chạy `docker compose down -v`: lệnh này xóa volume dữ liệu.

## Tài liệu liên quan

- `AGENTS.md`: quy tắc cho AI agent.
- `docs/requirements.md`, `docs/architecture.md`, `docs/database-design.md`: quyết định và thiết kế.
- `THIRD-PARTY-NOTICES.md`: giấy phép của phần mềm bên thứ ba.
