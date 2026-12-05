> **NHÁP — CHƯA DUYỆT, CHƯA XÁC MINH.** Account 2 soạn tối 26/11/2026 (chỉ đọc source, không chạy lệnh) khi P4 chưa đóng. Kiểm lại với code trước khi dùng.

# Tăng tốc test trước P5: 5 cách, xếp theo lợi ích/rủi ro

## Điều đọc được từ code

- **Không có file php.ini nào trong `docker/`.** Thư mục chỉ có `php/Dockerfile`, `apache/000-default.conf` và `mysql/init.sql`. Comment trong Dockerfile ghi "Không cài Xdebug/opcache". Như vậy không có cấu hình riêng nào cho opcache. Với PHP 8.4, image chính thức không bật opcache sẵn.
- **Mỗi request dựng một app mới.** `tests/Support/LegacyHttpDispatch.php:309-337`: mỗi lần gọi `dispatchLegacy()`, `loginCookie()`, `guestCookie()` hay `startLegacySession()` đều chạy `require bootstrap/app.php`, rồi `Kernel::bootstrap()`, rồi `flush()` và `gc_collect_cycles()`. Class của framework đã nạp thì giữ lại trong tiến trình. Nhưng file config, file route và provider thì được nạp lại mỗi request, và không có opcache nên mỗi lần đều phải biên dịch lại.
- **Có nhiều tiến trình con.** Khoảng 50 file test dùng `proc_open`/`exec`, ví dụ `ProcessRunnerTrait`, các test `*CliTest`, `FrontControllerBootTest`, `Wave*Test`. Mỗi tiến trình con trả trọn 8,5–10 giây boot.
- **Mã nguồn và `vendor/` bind-mount từ ổ Windows** (`compose.verify.yaml:74`). Mọi lần stat hay đọc file đều đi qua lớp chia sẻ file của Docker Desktop.
- **MySQL verify bật binlog** (`compose.verify.yaml:96-106`) với cài đặt bền vững mặc định. Mỗi lần commit đều fsync, và từ P4 request nào cũng ghi một hàng `sessions`.
- **`verify_run.sh` cấm config cache** (`LaravelOverrideProbe`). Vì vậy `config:cache`/`route:cache` bị loại.

**Ước đoán:** tôi chưa đo xem 22 phút tốn vào boot, vào I/O của bind-mount hay vào MySQL. Lợi ích ghi cho từng cách bên dưới đều là **ước đoán** cho tới khi đo.

## Bước 0: đo trước (làm một lần, không sửa file nào)

Tôi chưa chạy lệnh nào dưới đây. Mỗi lệnh Docker hoặc PHPUnit cần bạn duyệt riêng.

```bash
P=<project>; DC="docker compose -f compose.verify.yaml -p $P"
# opcache có được nạp không
$DC exec -T app sh -c 'php -m | grep -i opcache; php -r "var_dump(ini_get(\"opcache.enable_cli\"));"'
# Thời gian boot CLI (chạy 3 lần, lấy trung vị)
$DC exec -T app sh -c 'for i in 1 2 3; do /usr/bin/time -f %e php artisan --version; done'
# Thời gian từng ca (verify_run.sh chuyển tiếp "$@" sang phpunit)
$DC exec -T app sh scripts/verify_run.sh --testsuite integration --log-junit storage/junit-before.xml
```

Sắp `junit-before.xml` theo `time` giảm dần, lấy 20 ca chậm nhất. Từ đó biết phần nào chiếm thời gian: tiến trình con, ca dùng `dispatchLegacy`, hay ca nặng DB. Sau mỗi thay đổi, chạy lại với `junit-after.xml`. Số tests, failures, errors và skipped **phải trùng khớp** với bản trước. Đây là tiêu chí "không che lỗi" dùng chung cho cả 5 cách.

---

## 1. Bật opcache cho CLI, có file cache. Lợi ích cao, rủi ro thấp

- **Đổi file:**
  - `docker/php/Dockerfile`: thêm `RUN docker-php-ext-enable opcache` và `COPY` một file ini mới.
  - File mới `docker/php/conf.d/opcache-cli.ini`:
    - `opcache.enable_cli=1`
    - `opcache.file_cache=/tmp/opcache`: phải nằm trong container, không đặt trên bind-mount.
    - `opcache.validate_timestamps=1`
    - `opcache.revalidate_freq=0`
- **Vì sao nhanh hơn:**
  - Trong cùng tiến trình PHPUnit, các lần `require` lại config và route lấy bytecode từ bộ nhớ dùng chung (shm) thay vì biên dịch lại.
  - Tiến trình con lấy bytecode từ file cache thay vì biên dịch lại vendor.
  - **Ước đoán:** boot CLI giảm rõ rệt. Phần stat file trên bind-mount vẫn còn, nên sẽ không giảm hết.
- **Đo:** chạy lại lệnh `time php artisan --version` và `--filter HoldApiTest` (một class dùng `dispatchLegacy`), trước và sau.
- **Rủi ro che lỗi:** thấp, vì vẫn kiểm timestamp nên không chạy code cũ.
  - **Không** đặt `validate_timestamps=0`, nếu không sửa file trên host sẽ không có hiệu lực.
  - Dev stack (Apache) dùng chung image `cinema_booking_app:dev` nên cũng được bật opcache. Đó là thay đổi hành vi ngoài phạm vi test.
- **Hoàn tác:** revert hai file rồi `up -d --build`.

## 2. Nới độ bền MySQL, chỉ cho stack verify. Lợi ích chưa rõ, rủi ro rất thấp

- **Đổi file:** `compose.verify.yaml`, phần `db.command`, thêm:
  - `--innodb-flush-log-at-trx-commit=2`
  - `--sync-binlog=0`

  **Giữ binlog** để lỗi kiểu 1419 với trigger vẫn tái hiện được. Đừng dùng `--skip-log-bin`.
- **Đo:**
  - `$DC exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot -e "SHOW VARIABLES WHERE Variable_name IN (\"sync_binlog\",\"innodb_flush_log_at_trx_commit\")"'`
  - So thời gian các ca nặng DB trong junit, ví dụ `Wave4Test`, `PaymentReconcilerTest`.
- **Rủi ro che lỗi:** gần như không. Thay đổi này chỉ ảnh hưởng độ bền khi server crash, không đổi isolation hay locking. Test race vẫn chạy như cũ.
  - **Ước đoán:** lợi ích phụ thuộc vào lượng fsync trong VM của Docker Desktop. Có thể không đáng kể.
- **Hoàn tác:** xóa hai cờ rồi `up -d db`.

## 3. Đưa I/O file ra khỏi ổ Windows. Lợi ích cao (ước đoán), rủi ro trung bình về vận hành

- **Phương án A, không đổi file nào:** clone repo vào filesystem của WSL2 (ext4) rồi chạy compose từ đó. Thường đây là cách giảm boot mạnh nhất trên Docker Desktop cho Windows. Hiện tôi chưa có số đo cho repo này.
- **Phương án B:** trong `compose.verify.yaml`, thêm volume tên riêng `- vendor_verify:/var/www/html/vendor`, rồi chạy `composer install` trong container.
- **Đo:** `time php artisan --version` và thời gian cả suite feature (khoảng 3–4 phút, đủ ngắn để so).
- **Rủi ro che lỗi:**
  - Với phương án B, `vendor/` trong volume có thể lệch với `composer.lock` và chạy test trên dependency cũ. Mỗi lần chạy phải kiểm tra bằng `composer install --dry-run`, hoặc chạy `composer install` trước test.
  - IDE trên host sẽ không thấy `vendor/` mới.
- **Hoàn tác:**
  - A: quay lại dùng thư mục cũ.
  - B: xóa dòng volume. Teardown `down -v` chỉ xóa volume của project verify đó, nhưng vẫn cần bạn duyệt.

## 4. Chia shard qua nhiều stack verify chạy song song. Lợi ích cao, rủi ro trung bình

- **Đổi file:** không cần sửa code. Có thể thêm một script điều phối nếu muốn.
- **Cách làm:**
  - Chạy 2–3 project `-p v1`, `-p v2`… cùng lúc. Mỗi project có MySQL riêng nên ràng buộc DB `cinema_booking_test` vẫn đúng.
  - Mỗi project chạy một nhóm thư mục, ví dụ `verify_run.sh tests/Integration/Admin tests/Integration/Booking …`.
  - **Lưu ý:** khi truyền đường dẫn, phần `<exclude>tests/Integration/Destructive</exclude>` của testsuite không còn tác dụng, nên tuyệt đối không truyền thư mục Destructive.
  - Mỗi stack cần `CINEMA_VERIFY_SERVER_UUID` của riêng nó.
- **Đo:**
  - Thời gian thực tế (wall-clock) cả lô so với 22 phút.
  - Tổng số tests của các shard phải bằng con số trong `junit-before.xml`.
- **Rủi ro:**
  - Các stack dùng chung bind-mount nên ghi chung `storage/` (Blade đã biên dịch, log). **Ước đoán:** có thể sinh lỗi chập chờn.
  - Test race và timeout bị tranh CPU. Trường hợp này thường làm test **fail giả** hơn là che lỗi.
  - Số shard nên ≤ số CPU cấp cho Docker Desktop.
- **Hoàn tác:** quay lại chạy một stack.

## 5. Dùng lại một app cho mỗi test thay vì mỗi request. Lợi ích lớn cho integration, rủi ro che lỗi cao nhất

- **Đổi file:** `tests/Support/LegacyHttpDispatch.php`. Cache `Application` theo từng ca test trong `bootLegacyApp()` và chỉ release ở `#[After]`. Trước mỗi request phải reset `auth` guard, session driver, `request`, cookie queue và `Database`.
- **Đo:** junit của các class dùng `dispatchLegacy` (`Admin*`, `HoldApiTest`, `BookingApiTest`, `LegacyAuthBridgeTest`).
- **Rủi ro che lỗi:** **cao**. Hợp đồng hiện tại ("mỗi lần gọi dựng app mới", Q-P4-1) cố ý mô phỏng tiến trình sạch như Apache.
  - Singleton còn sống giữa các request có thể giữ user đăng nhập, visitor, bộ đếm rate limit hoặc token CSRF.
  - Hậu quả là test về logout, xoay phiên, hết hạn tuyệt đối hay CSRF có thể xanh sai.
  - Đây là thay đổi quyết định đã chốt nên cần bạn duyệt lại.
  - Nếu làm, chỉ áp dụng cho test chỉ đọc, ví dụ dùng một cờ opt-in cho từng class.
- **Hoàn tác:** revert file.

---

**Thứ tự đề xuất:** làm Bước 0, rồi 1, rồi 2, rồi 3. Đo lại sau mỗi bước, chỉ xét tới 4 khi vẫn chưa đủ nhanh, và chỉ cân nhắc 5 nếu bạn chấp nhận mở lại Q-P4-1.

**Phần chưa kiểm tra:** tôi chưa chạy lệnh nào nên chưa có số đo nào. Tôi chưa xác nhận opcache đã được nạp trong container hay chưa. Tỉ lệ thời gian giữa tiến trình con, dispatch và DB cũng chưa rõ.
