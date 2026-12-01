# Runbook: sao lưu và khôi phục database

Áp dụng cho ca O01 (`docs/integration-plan.md`), stack Docker Compose của dự án. Sao lưu là **thủ công**: chưa có lịch
tự động, chưa đẩy bản sao ra ngoài máy, không có khôi phục theo thời điểm.

## Phải giữ những gì

| Thứ | Mất thì sao |
|---|---|
| File dump database | Mất toàn bộ dữ liệu |
| `CINEMA_APP_KEYS` (mọi khóa còn được dữ liệu tham chiếu) | Link xem đơn vẫn mở nhưng **vé không còn mã QR** (đã diễn tập); theo code, thư đang chờ gửi không giải mã được |
| `APP_KEY` | Theo cách Laravel mã hóa cookie: phiên đang mở của khách và người đăng nhập mất (chưa diễn tập) |

Hai khóa nằm trong `.env`. Sao lưu chúng **riêng** với file dump (ví dụ trình quản lý mật khẩu), không đưa vào repo,
không gửi cùng nơi với dump. File dump chứa dữ liệu khách.

## Sao lưu

Làm bước 1 và 2 của [migration.md](migration.md): dừng `app`, `worker`, `scheduler`, dump vào file mới, `cp` ra
`../cinema_booking_backups`, kiểm `dump-ok` và dòng `-- Dump completed`. Xong thì:

```powershell
docker compose start app worker scheduler
```

Dump khi ứng dụng vẫn chạy (`--single-transaction`) chưa được diễn tập.

## Khôi phục

**Chỉ khôi phục vào database rỗng** (đây là cách đã diễn tập). Nạp đè lên database đang có để lại các bảng được tạo sau
lúc sao lưu, ví dụ do migration dở.

Mất dữ liệu phát sinh sau thời điểm dump, gồm cả giao dịch mà cổng thanh toán đã thu: đối chiếu trên trang quản trị của
cổng trước khi mở bán lại.

1. Dừng ghi:

   ```powershell
   docker compose stop app worker scheduler
   ```

2. Bỏ database hỏng. **Thao tác mất dữ liệu, cần người phụ trách duyệt**; sao lưu cả trạng thái hỏng trước (mục "Sao
   lưu") nếu `db` còn chạy được. Hai lệnh dưới chỉ xóa volume MySQL, giữ volume `vendor/` (diễn tập xóa volume của stack
   riêng bằng `down -v`, chưa chạy đúng hai lệnh này trên dev):

   ```powershell
   docker compose --profile dev down
   ```

   ```powershell
   docker volume rm cinema_booking_mysql_data
   ```

3. Dựng riêng MySQL trên volume mới và chờ `healthy`:

   ```powershell
   docker compose up -d --wait db
   ```

4. Nạp bản sao lưu (thay tên file):

   ```powershell
   $backup = "before-migrate-YYYYMMDD-HHMMSS.sql"
   ```

   ```powershell
   docker compose cp "../cinema_booking_backups/$backup" "db:/tmp/$backup"
   ```

   ```powershell
   docker compose exec -e BACKUP=$backup db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u"$MYSQL_USER" "$MYSQL_DATABASE" < "/tmp/$BACKUP" && echo restore-ok'
   ```

5. Kiểm schema. Còn `Pending` nghĩa là code mới hơn bản sao lưu: làm theo [migration.md](migration.md).

   ```powershell
   docker compose run --rm --no-deps app php artisan migrate:status
   ```

6. Bật lại với `.env` chứa đúng hai khóa lúc sao lưu, rồi kiểm `GET /health`, thư đang chờ (`jobs` về 0) và một link xem
   đơn có mã QR:

   ```powershell
   docker compose --profile dev up -d --wait
   ```

Sau khi bật, `scheduler` thu hồi các lượt giữ ghế và đơn đã quá hạn trong thời gian ngừng.

## Diễn tập trên stack riêng

Dùng `compose.drill.yaml`: project `cbm8bdrill`, volume và network riêng, không publish cổng, `vendor/` của dev chỉ đọc
(volume `cinema_booking_vendor` phải có sẵn). Không chạm database dev.

1. Tạo file env **ngoài repo** với giá trị ngẫu nhiên: `MYSQL_ROOT_PASSWORD`, `CINEMA_DB_PASSWORD`,
   `CINEMA_DB_NAME=cinema_booking_test`, `CINEMA_DB_USER=cinema_app`, `CINEMA_APP_ENV=test`, `APP_KEY=base64:…`,
   `CINEMA_APP_KEYS=k1:…`, `CINEMA_PAYMENT_PROVIDERS=fake`, `CINEMA_APP_URL=http://app`,
   `CINEMA_MAIL_DSN=smtp://mailpit:1025`, `CINEMA_MAIL_FROM=no-reply@example.com`. `--env-file` thay cho `.env`. Biến
   `CINEMA_*`, `MYSQL_*`, `APP_KEY` đang đặt trong shell thắng file env: phải không có.

2. Đặt biến dùng cho mọi lệnh (PowerShell):

   ```powershell
   $dc = @('compose','--env-file','..\cinema_booking_backups\drill.env','-p','cbm8bdrill','-f','compose.yaml','-f','compose.drill.yaml','--profile','dev')
   ```

3. Kiểm cô lập **trước mọi `up` và `down -v`**: chỉ có volume `cbm8bdrill_*` cùng `cinema_booking_vendor`, network
   `cbm8bdrill_net`, và không service nào có `ports` hay `container_name`:

   ```powershell
   $c = docker @dc config --format json | ConvertFrom-Json; $c.name; $c.volumes.PSObject.Properties.Value.name; $c.networks.PSObject.Properties.Value.name; $c.services.PSObject.Properties | ForEach-Object { "$($_.Name) ports=$($_.Value.ports.Count) name=$($_.Value.container_name)" }
   ```

4. Chuẩn bị `storage/`, dựng từ volume rỗng, nạp schema và dữ liệu:

   ```powershell
   docker @dc run --rm --no-deps app sh -c 'mkdir -p storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/testing storage/framework/views storage/logs && chmod -R 0777 storage'
   ```

   ```powershell
   docker @dc up -d --no-build
   ```

   ```powershell
   docker @dc exec app php artisan migrate
   ```

   ```powershell
   docker @dc exec app php artisan db:seed
   ```

   ```powershell
   docker @dc stop worker
   ```

   ```powershell
   docker @dc exec app php scripts/drill/seed.php showtimes 3
   ```

   ```powershell
   docker @dc exec app php scripts/drill/seed.php data 1
   ```

5. Dừng ghi, chụp trạng thái, sao lưu theo mục "Sao lưu" (thay `docker compose` bằng `docker @dc`, tên file bắt đầu
   `drill-`):

   ```powershell
   docker @dc stop app worker scheduler
   ```

   ```powershell
   docker @dc run --rm --no-deps -T app php scripts/drill/restore_check.php > ..\cinema_booking_backups\drill-before.txt
   ```

6. Xóa **chỉ** stack diễn tập (`down -v`), làm lại lệnh đầu của bước 4, rồi khôi phục theo bước 3–5 mục "Khôi phục".
7. Chạy lại `restore_check.php` ra file thứ hai; `Compare-Object` hai file phải không in gì và mã thoát bằng 0.
8. Bật mọi service và kiểm ứng dụng:

   ```powershell
   docker @dc up -d --no-build --wait
   ```

   ```powershell
   docker @dc exec app php scripts/drill/verify_restore.php same-key
   ```

9. Dọn: `docker @dc down -v` (sau bước kiểm cô lập) và xóa file env, file dump diễn tập.
