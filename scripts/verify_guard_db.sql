-- scripts/verify_guard_db.sql — chuẩn bị server verify: tạo database RỖNG `cinema_booking`
-- và cấp quyền đọc `performance_schema` cho race test (mục cuối file).
--
-- VÌ SAO CẦN:
-- 3 test guardrail (Wave1SeedTest / Wave2SeedTest / Wave3SeedTest
-- ::testRunnerRefusesWrongActualDatabaseOnPdo) mở PDO trỏ database `cinema_booking`
-- để chứng minh seed runner TỪ CHỐI khi `SELECT DATABASE()` lệch với dbName.
-- Ở stack dev, database `cinema_booking` tồn tại nên các test đó chạy được đúng
-- ý nghĩa. Trên server verify MỚI, database đó không có ⇒ PDO ném
-- "Access denied"/"unknown database" ⇒ test ERROR thay vì assert đúng hành vi.
--
-- AN TOÀN:
--   - Database này KHÔNG có schema nào: không migrate, không seed, không dữ liệu.
--     Test chỉ cần kết nối được rồi runner phải từ chối.
--   - Cấp QUYỀN TỐI THIỂU: chỉ `SELECT`. Đo thật trên server verify — bỏ hết
--     grant thì 2 test ERROR (`1044 Access denied`); chỉ grant `SELECT` thì
--     `OK (3 tests, 21 assertions)`. Runner chạy `SELECT DATABASE()` rồi thoát
--     ngay, KHÔNG cần quyền ghi. Cấp CREATE/ALTER/DROP/… chỉ để test có thêm
--     đường phá dữ liệu mà không cần.
--   - KHÔNG có `DROP`/`TRUNCATE`/`DELETE`/`ALTER` ⇒ chạy lại script này không thể
--     phá dữ liệu đang có. `CREATE DATABASE IF NOT EXISTS` + `GRANT` là idempotent.
--   - KHÔNG đụng database nào khác (`cinema_booking_test` do compose tạo).
--   - KHÔNG chứa mật khẩu. Chạy bằng root của container `db` (biến
--     MYSQL_ROOT_PASSWORD đã có sẵn trong container đó), SAU khi db healthy:
--
--     Get-Content scripts/verify_guard_db.sql | docker compose -f compose.verify.yaml -p <project> exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot'
--     (POSIX: docker compose -f compose.verify.yaml -p <project> exec -T db sh -c 'MYSQL_PWD="$MYSQL_ROOT_PASSWORD" mysql -uroot' < scripts/verify_guard_db.sql)

CREATE DATABASE IF NOT EXISTS `cinema_booking`
  DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;

-- Idempotent và không phụ thuộc grant cũ: GRANT là set-based, chạy lại chỉ
-- chốt lại đúng quyền này, không nhân bản. Muốn siết lại từ grant rộng hơn
-- đã cấp trước đó thì REVOKE thủ công (không đưa vào file: REVOKE lỗi khi
-- chưa có grant nào, làm script không idempotent).
GRANT SELECT ON `cinema_booking`.* TO 'cinema_app'@'%';

-- Race test (ShowtimeCancellerTest, HoldServiceRaceTest) đọc ba bảng này để thấy
-- worker đang chờ đúng record khóa trước khi nhả, thay vì đoán bằng sleep.
-- Thiếu quyền ⇒ test ERROR `1142 SELECT command denied`. Chỉ SELECT đúng ba bảng,
-- không cấp PROCESS: worker dùng chung account `cinema_app` nên vẫn thấy thread của nhau.
GRANT SELECT ON `performance_schema`.`data_locks` TO 'cinema_app'@'%';
GRANT SELECT ON `performance_schema`.`data_lock_waits` TO 'cinema_app'@'%';
GRANT SELECT ON `performance_schema`.`threads` TO 'cinema_app'@'%';

FLUSH PRIVILEGES;