-- database/migrations/2026_10_23_006_showtime_seats_row_index_snapshot.down.sql
--
-- Gỡ cột snapshot vị trí hàng vật lý.
--
-- MySQL 8.4 KHÔNG có `DROP COLUMN IF EXISTS` (đã kiểm chứng trên server
-- 8.4.11: ERROR 1064 ... gần 'IF EXISTS <col>'). Cũng KHÔNG có
-- `DROP CHECK IF EXISTS`. Vì vậy câu này KHÔNG idempotent: chạy down khi up
-- chưa từng apply sẽ lỗi. Đây là hành vi được chọn có chủ đích — theo quy ước
-- repo, down chỉ chạy cho version đã ghi trong `schema_migrations`, và
-- `bin/migrate.php` chỉ xoá metadata SAU khi client exit 0.
--
-- Thứ tự BẮT BUỘC: bỏ CHECK trước rồi mới bỏ cột, cùng một ALTER. Bỏ cột
-- trước sẽ khiến CHECK không còn đối tượng để tham chiếu.
--
-- CẢNH BÁO: `DROP COLUMN` là MẤT DỮ LIỆU của cột đã chụp. Không chạy down
-- trên DB đang có suất đã publish — snapshot đó là lịch sử bán, không tái
-- dựng được từ `seats` hiện tại (xem up.sql).

SET time_zone = '+00:00';

ALTER TABLE showtime_seats
    DROP CHECK ck_showtime_seats_row_index_positive,
    DROP COLUMN row_index_snapshot;