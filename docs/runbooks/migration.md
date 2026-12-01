# Runbook: migration lỗi giữa chừng

Áp dụng cho TASKS 3.1.5. Dự án **không tự phát hiện** migration chạy dở (quyết định M8a): người vận hành làm theo
tài liệu này.

## Vì sao có trạng thái dở

MySQL commit ngầm từng câu DDL, còn Laravel chỉ ghi vào bảng `migrations` sau khi `up()` chạy xong. Lỗi, mất kết nối
hay bị dừng giữa chừng để lại bảng, chỉ mục đã tạo trong khi `migrate:status` vẫn báo migration đó `Pending`.
`Pending` không có nghĩa là database chưa bị đổi.

## Trước khi chạy migrate trên database có dữ liệu

1. Dừng mọi tiến trình ghi, kể cả web (khách đặt vé, phiên đăng nhập, IPN và webhook đều ghi database), rồi kiểm cả
   ba đã dừng:

   ```powershell
   docker compose stop app worker scheduler
   ```

   ```powershell
   docker compose ps -a app worker scheduler
   ```

   Từ lúc này lệnh `artisan` chạy trong container dùng một lần (`run --rm --no-deps`), không mở cổng web. Trong thời
   gian này cổng thanh toán gọi về sẽ không được; đối soát chạy lại sau khi bật `scheduler`.

2. Sao lưu vào file **mới** (không ghi đè bản cũ), chạy các lệnh trong cùng một cửa sổ PowerShell; thư mục
   `../cinema_booking_backups` phải có sẵn:

   ```powershell
   $backup = "before-migrate-$(Get-Date -Format yyyyMMdd-HHmmss).sql"
   ```

   ```powershell
   docker compose exec -e BACKUP=$backup db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysqldump --single-transaction --no-tablespaces -u"$MYSQL_USER" "$MYSQL_DATABASE" > "/tmp/$BACKUP" && echo dump-ok'
   ```

   ```powershell
   docker compose cp "db:/tmp/$backup" "../cinema_booking_backups/$backup"
   ```

   ```powershell
   Get-Content "../cinema_booking_backups/$backup" | Select-Object -Last 1
   ```

   Chỉ đi tiếp khi lệnh thứ hai in `dump-ok` và dòng cuối của file trên máy bắt đầu bằng `-- Dump completed`. File
   chứa dữ liệu khách: giữ ngoài repo, không gửi đi đâu.

3. Ghi lại trạng thái, rồi chạy migrate:

   ```powershell
   docker compose run --rm --no-deps app php artisan migrate:status
   ```

   ```powershell
   docker compose run --rm --no-deps app php artisan migrate
   ```

Chỉ khi `migrate` thành công và `migrate:status` không còn `Pending` mới bật lại, rồi kiểm `GET /health`:

```powershell
docker compose start app worker scheduler
```

## Khi `migrate` lỗi

Không chạy lại ngay, không sửa tay bảng `migrations`, giữ `app`, `worker` và `scheduler` đang dừng cho tới khi sửa
xong và kiểm lại schema. Ghi lại thông báo lỗi, chạy lại `migrate:status`, rồi mở phiên MySQL (gõ `SELECT DATABASE();` để chắc đúng database):

```powershell
docker compose exec db sh -c 'MYSQL_PWD="$MYSQL_PASSWORD" mysql -u"$MYSQL_USER" "$MYSQL_DATABASE"'
```

Mở file của migration đầu tiên còn `Pending` trong `database/migrations/`, đối chiếu từng đối tượng nó tạo bằng
`SHOW TABLES;` và `SHOW CREATE TABLE <bảng>;`.

| Migration | Còn gì sau lỗi | Xử lý trước khi chạy lại |
|---|---|---|
| `2026_11_24_000001_create_sessions_table` | `sessions`, có thể thiếu chỉ mục | Bảng do chính lần chạy này tạo và `SELECT COUNT(*)` bằng 0: `DROP TABLE sessions;` |
| `2026_11_24_000002_create_cache_table` | một phần `cache`, `cache_locks` | Như trên, từng bảng |
| `2026_11_24_000003_create_jobs_table` | một phần `jobs`, `job_batches`, `failed_jobs` | Như trên, từng bảng |
| `2026_11_29_000004_payment_provider_payos` | CHECK đã đổi ở bảng đầu, chưa đổi ở bảng sau | Không dọn: `up()` chạy lại được. Sửa nguyên nhân rồi chạy lại |
| Migration mới hơn | Đọc `up()` và `down()` | Chỉ gỡ đối tượng mà `up()` vừa tạo. Cột hay dữ liệu đã bị sửa hoặc xóa thì khôi phục từ bản sao lưu |

Bảng có dòng dữ liệu, hoặc không chắc nó do lần chạy này tạo: **dừng**, không `DROP`. Không dùng `migrate:rollback`,
`migrate:fresh`, `migrate:refresh` hay `db:wipe` để dọn.

Sau khi dọn, sửa nguyên nhân rồi làm lại bước 3 ở trên.

## Database rỗng nạp baseline dở

Trên database rỗng, `migrate` nạp `database/schema/mysql-schema.sql` trước. Lệnh lỗi trong lúc nạp thì **không dùng lại
database đó**, dù lần chạy sau báo gì:

- Thường bị từ chối với `Refusing to migrate a non-empty database without migration history. Run cinema:baseline-mark.`.
  **Không** làm theo gợi ý đó: `cinema:baseline-mark` dành cho database cũ đã đủ 001–009.
- File nạp ghi lịch sử `migrations` trước `schema_migrations`. Dừng đúng khoảng này thì lần chạy sau được chấp nhận,
  `migrate:status` và `GET /health` đều bình thường trong khi lịch sử 001–009 còn thiếu.

Chỉ khi chắc database **rỗng trước lần chạy hỏng** và không có dữ liệu nào cần giữ: xóa các bảng vừa nạp (hoặc tạo
lại database bằng tài khoản có quyền), rồi chạy lại `migrate`. Xóa database hay volume là thao tác mất dữ liệu, cần
người phụ trách duyệt.

Nạp xong, chạy trong phiên MySQL; baseline hiện tại cho `9`:

```sql
SELECT COUNT(*) FROM schema_migrations;
```

## Database cũ (001–009)

Xem README, mục "Database cũ thiếu migration hoặc lệch checksum".

## Khôi phục và những gì đã diễn tập

Khôi phục từ bản sao lưu: [backup-restore.md](backup-restore.md).

M8b (01/12/2026) đã chạy trên stack diễn tập: `stop`, `ps -a`, dump, `cp`, kiểm dòng cuối, `migrate:status`, `migrate`,
và một migration `000002` dở xử lý theo bảng trên. Chưa diễn tập: các migration khác dở, baseline nạp dở, database cũ.
Lỗi từ `artisan migrate` được ghi log với tiền tố `[http] storage failure`; phần lỗi SQL in ngay sau đó.
