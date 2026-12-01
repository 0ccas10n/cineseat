-- database/migrations/2026_11_03_007_seat_holds_active_session.down.sql
--
-- Gỡ UQ một hold active/session/suất và cột generated.
--
-- Không idempotent (MySQL 8.4 không có DROP INDEX/COLUMN IF EXISTS): chỉ chạy
-- cho version đã ghi trong `schema_migrations`, như các down khác.
-- Cột là generated nên DROP không mất dữ liệu gốc (status/session_id còn nguyên).
-- Sau khi gỡ, DB không còn chặn hai hold active cùng session + suất.
--
-- Sau 007 up, MySQL đã bỏ index ngầm `fk_seat_holds_showtime` (do 003 tạo) vì UQ
-- (showtime_id, active_session_id) thay được, nên FK đang dựa vào UQ; DROP INDEX
-- trực tiếp sẽ lỗi 1553. Vì vậy: gỡ FK trước, rồi dùng một câu để gỡ UQ + cột và tạo
-- lại FK y hệt 003. MySQL tạo lại index ngầm cùng tên; up lần sau lại tự bỏ index đó,
-- nên chu kỳ up/down lặp được mà không sinh index thừa.
-- shortcut: giữa hai câu bảng không có FK showtime (implicit commit); chỉ chạy down khi không có ghi đồng thời — cần migration bù nếu phải rollback trên DB đang phục vụ.

SET time_zone = '+00:00';

ALTER TABLE seat_holds DROP FOREIGN KEY fk_seat_holds_showtime;

ALTER TABLE seat_holds
    DROP INDEX uq_seat_holds_showtime_active_session,
    DROP COLUMN active_session_id,
    ADD CONSTRAINT fk_seat_holds_showtime FOREIGN KEY (showtime_id) REFERENCES showtimes (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT;
