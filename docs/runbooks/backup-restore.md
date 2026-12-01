# Runbook: sao lưu và khôi phục database

Áp dụng cho ca O01 (`docs/integration-plan.md`), stack Docker Compose của dự án. Sao lưu là **thủ công**: chưa có lịch
tự động, chưa đẩy bản sao ra ngoài máy, không có khôi phục theo thời điểm.

## Phải giữ những gì

| Thứ | Mất thì sao |
|---|---|
| File dump database | Mất toàn bộ dữ liệu |
| `CINEMA_APP_KEYS` (mọi khóa còn được dữ liệu tham chiếu) | Khóa hợp lệ nhưng không phải khóa đã mã hóa: link xem đơn vẫn mở, **vé không còn mã QR** (đã diễn tập); theo code, thư đang chờ gửi không giải mã được. Trống hoặc sai định dạng: theo code, production trả 503 cho mọi request, môi trường khác trả 503 ở trang xem đơn (chưa diễn tập) |
| `APP_KEY` | Theo cách Laravel mã hóa cookie: phiên đang mở của khách và người đăng nhập mất (chưa diễn tập) |

Hai khóa nằm trong `.env`. Sao lưu chúng **riêng** với file dump (ví dụ trình quản lý mật khẩu), không đưa vào repo,
không gửi cùng nơi với dump. File dump chứa dữ liệu khách.

## Sao lưu

Làm bước 1 và 2 của [migration.md](migration.md): dừng `app`, `worker`, `scheduler`, kiểm cả ba đã dừng, dump vào file
mới, `cp` ra `../cinema_booking_backups`, kiểm `dump-ok` và dòng `-- Dump completed`.

Chỉ khi đây là sao lưu định kỳ (không phải bước chuẩn bị khôi phục) mới bật lại:

```powershell
docker compose start app worker scheduler
```

Dump khi ứng dụng vẫn chạy (`--single-transaction`) chưa được diễn tập.

## Khôi phục trên database của ứng dụng

**Chỉ khôi phục vào database rỗng** (đây là cách đã diễn tập). Nạp đè lên database đang có để lại các bảng được tạo sau
lúc sao lưu, ví dụ do migration dở.

Mất dữ liệu phát sinh sau thời điểm dump, gồm cả giao dịch mà cổng thanh toán đã thu: đối chiếu trên trang quản trị của
cổng trước khi mở bán lại.

Một lệnh nào không cho kết quả mong đợi thì **dừng**, giữ `app`, `worker`, `scheduler` đang tắt.

1. Chọn file sẽ nạp **trước khi xóa gì**, và kiểm nó trọn vẹn: dòng cuối bắt đầu bằng `-- Dump completed`. Nếu còn thời
   gian, nạp thử file này vào stack diễn tập (mục dưới) trước.

   ```powershell
   $backup = "before-migrate-YYYYMMDD-HHMMSS.sql"
   ```

   ```powershell
   Get-Content "../cinema_booking_backups/$backup" | Select-Object -Last 1
   ```

2. Dừng ghi và kiểm cả ba đã dừng:

   ```powershell
   docker compose stop app worker scheduler
   ```

   ```powershell
   docker compose ps -a app worker scheduler
   ```

3. Nếu `db` còn chạy được, sao lưu cả trạng thái hỏng sang file **khác** (bước 2 của [migration.md](migration.md), tên
   file riêng), kiểm dòng cuối. Không bật lại dịch vụ.

4. Bỏ database hỏng. **Thao tác mất dữ liệu, cần người phụ trách duyệt.** Hai lệnh dưới chỉ xóa volume MySQL, giữ
   volume `vendor/` (diễn tập xóa volume của stack riêng bằng `down -v`, chưa chạy đúng hai lệnh này trên dev):

   ```powershell
   docker compose --profile dev down
   ```

   ```powershell
   docker volume rm cinema_booking_mysql_data
   ```

5. Dựng riêng MySQL trên volume mới, chờ `healthy`, rồi kiểm database đích đúng tên và **có 0 bảng**:

   ```powershell
   docker compose up -d --wait db
   ```

   ```powershell
   docker compose exec db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u"$MYSQL_USER" "$MYSQL_DATABASE" -e "SELECT DATABASE(); SELECT COUNT(*) AS tables_now FROM information_schema.tables WHERE table_schema = DATABASE()"'
   ```

6. Nạp bản sao lưu. Không in `restore-ok` thì làm lại từ bước 4:

   ```powershell
   docker compose cp "../cinema_booking_backups/$backup" "db:/tmp/$backup"
   ```

   ```powershell
   docker compose exec -e BACKUP=$backup db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u"$MYSQL_USER" "$MYSQL_DATABASE" < "/tmp/$BACKUP" && echo restore-ok'
   ```

7. Kiểm kết quả. Số bảng (lệnh ở bước 5) phải bằng số `CREATE TABLE` trong file:

   ```powershell
   (Select-String -Path "../cinema_booking_backups/$backup" -Pattern '^CREATE TABLE').Count
   ```

   ```powershell
   docker compose run --rm --no-deps app php artisan migrate:status
   ```

   `migrate:status` toàn `Ran` **chưa** chứng minh dữ liệu đủ. Còn `Pending` nghĩa là code mới hơn bản sao lưu hoặc bản
   sao lưu chụp lúc migration dở: làm theo [migration.md](migration.md).

8. Bật lại với `.env` chứa đúng hai khóa lúc sao lưu, rồi kiểm `GET /health` (chỉ chứng minh kết nối được database), số
   dòng các bảng đơn, vé, thanh toán, thư đang chờ (`jobs` về 0) và một link xem đơn có mã QR:

   ```powershell
   docker compose --profile dev up -d --wait
   ```

Sau khi bật, `scheduler` thu hồi các lượt giữ ghế và đơn đã quá hạn trong thời gian ngừng.

## Diễn tập trên stack riêng

Dùng `compose.drill.yaml`: project `cbm8bdrill`, volume và network riêng, không publish cổng, source chỉ đọc, `.env`
bị che, `vendor/` của dev chỉ đọc (volume `cinema_booking_vendor` phải có sẵn). Không chạm database dev. **Mọi lệnh
trong mục này dùng `docker @dc`**, không dùng `docker compose` trần.

1. Tạo file env **ngoài repo** (ví dụ `..\cinema_booking_backups\drill.env`) với giá trị ngẫu nhiên:
   `MYSQL_ROOT_PASSWORD`, `CINEMA_DB_PASSWORD`, `CINEMA_DB_NAME=cinema_booking_test`, `CINEMA_DB_USER=cinema_app`,
   `CINEMA_APP_ENV=test`, `APP_KEY=base64:…`, `CINEMA_APP_KEYS=k1:…`, `CINEMA_PAYMENT_PROVIDERS=fake`,
   `CINEMA_APP_URL=http://app`, `CINEMA_MAIL_DSN=smtp://mailpit:1025`, `CINEMA_MAIL_FROM=no-reply@example.com`.

2. Đặt biến và **kiểm cô lập**. Chạy lại lệnh kiểm trước mỗi lần `up`, `run`, `down -v`; mã thoát khác 0 thì dừng:

   ```powershell
   $drillEnv = '..\cinema_booking_backups\drill.env'
   ```

   ```powershell
   $dc = @('compose','--env-file',$drillEnv,'-p','cbm8bdrill','-f','compose.yaml','-f','compose.drill.yaml','--profile','dev')
   ```

   ```powershell
   pwsh -File scripts/drill/check.ps1 -EnvFile $drillEnv
   ```

3. Chuẩn bị `storage/`, dựng từ volume rỗng, nạp schema và dữ liệu (worker dừng để thư nằm lại hàng đợi). Lệnh `up`
   ở đây không dùng `--wait`: trước khi `migrate`, `worker` chưa có bảng nên báo `unhealthy`.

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

4. Dừng ghi, chụp trạng thái, sao lưu vào file `drill-*`:

   ```powershell
   docker @dc stop app worker scheduler
   ```

   ```powershell
   docker @dc run --rm --no-deps -T app php scripts/drill/restore_check.php > ..\cinema_booking_backups\drill-before.txt
   ```

   ```powershell
   $backup = "drill-$(Get-Date -Format yyyyMMdd-HHmmss).sql"
   ```

   ```powershell
   docker @dc exec -e BACKUP=$backup db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysqldump --single-transaction --no-tablespaces -u"$MYSQL_USER" "$MYSQL_DATABASE" > "/tmp/$BACKUP" && echo dump-ok'
   ```

   ```powershell
   docker @dc cp "db:/tmp/$backup" "../cinema_booking_backups/$backup"
   ```

   ```powershell
   Get-Content "../cinema_booking_backups/$backup" | Select-Object -Last 1
   ```

5. Xóa **chỉ** stack diễn tập (kiểm cô lập ở bước 2 trước), dựng lại MySQL rỗng và nạp:

   ```powershell
   docker @dc down -v
   ```

   ```powershell
   docker @dc up -d --no-build --wait db
   ```

   ```powershell
   docker @dc exec db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u"$MYSQL_USER" "$MYSQL_DATABASE" -e "SELECT DATABASE(); SELECT COUNT(*) AS tables_now FROM information_schema.tables WHERE table_schema = DATABASE()"'
   ```

   ```powershell
   docker @dc cp "../cinema_booking_backups/$backup" "db:/tmp/$backup"
   ```

   ```powershell
   docker @dc exec -e BACKUP=$backup db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u"$MYSQL_USER" "$MYSQL_DATABASE" < "/tmp/$BACKUP" && echo restore-ok'
   ```

6. So trạng thái. `Compare-Object` không in gì và lệnh kiểm có mã thoát 0:

   ```powershell
   docker @dc run --rm --no-deps -T app php scripts/drill/restore_check.php > ..\cinema_booking_backups\drill-after.txt
   ```

   ```powershell
   Compare-Object (Get-Content ..\cinema_booking_backups\drill-before.txt) (Get-Content ..\cinema_booking_backups\drill-after.txt)
   ```

7. Làm lại lệnh đầu của bước 3, bật mọi service và kiểm ứng dụng (số cuối là số dòng `failed_jobs` trong file
   `drill-before.txt`; `seed.php data` tạo một dòng):

   ```powershell
   docker @dc up -d --no-build --wait
   ```

   ```powershell
   docker @dc exec app php scripts/drill/verify_restore.php same-key 1
   ```

## Đo tải (O04)

Trên stack diễn tập đang chạy (bước 2 và 3 ở trên). Đọc bộ đếm deadlock cần quyền `PROCESS`, chỉ cấp trong MySQL của
stack diễn tập:

```powershell
"GRANT PROCESS ON *.* TO 'cinema_app'@'%';" | docker @dc exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot'
```

```powershell
docker @dc exec app php scripts/drill/seed.php showtimes 30
```

Chạy từng kịch bản (`read`, `hold_distinct`, `hold_contended`, `hold_spread`, `book_pay`); mã thoát khác 0 nghĩa là mã
trạng thái hoặc chủ ghế không đúng, số đo lượt đó không dùng được:

```powershell
docker @dc run --rm --no-deps -T app php scripts/drill/load_test.php hold_contended
```

## Dọn

Kiểm cô lập (bước 2), rồi:

```powershell
docker @dc down -v
```

Sau đó xóa file env và các file `drill-*` trong `../cinema_booking_backups`.
