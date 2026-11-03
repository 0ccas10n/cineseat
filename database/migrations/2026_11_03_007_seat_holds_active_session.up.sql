-- database/migrations/2026_11_03_007_seat_holds_active_session.up.sql
--
-- Một hold `active` cho mỗi (suất, session) — điều kiện trước khi HoldService
-- được dùng (hoãn từ đợt 3, xem ghi chú trong 2026_10_18_003 và
-- docs/plans/2026-11-03-hold-service.md Task 1).
--
-- Cách làm: cột generated STORED `active_session_id` = session_id khi
-- status = 'active', ngược lại NULL; UQ (showtime_id, active_session_id).
-- MySQL cho nhiều NULL trong UNIQUE nên hold released/expired/consumed, và
-- hold không có session (fixture cũ), không bị chặn.
--
-- Đây là lớp chặn cuối: HoldService vẫn tự kiểm hold active dưới khóa
-- showtime. UQ bắt mọi đường ghi khác (bug, script tay) vi phạm quy tắc.
--
-- Không thêm CHECK "active ⇒ session_id NOT NULL": fixture Wave3Test chèn hold
-- active không có session; ràng buộc đó do service bảo đảm.
--
-- Một câu ALTER duy nhất. Giới hạn đã biết (Task 3.1.5): nếu tiến trình dừng
-- sau khi ALTER commit mà trước khi migrator ghi `schema_migrations`, schema và
-- metadata có thể lệch nhau.

SET time_zone = '+00:00';

ALTER TABLE seat_holds
    ADD COLUMN active_session_id BIGINT UNSIGNED
        GENERATED ALWAYS AS (IF(status = 'active', session_id, NULL)) STORED
        COMMENT 'session_id khi hold active, NULL khi khác; phục vụ UQ một hold active/session/suất',
    ADD UNIQUE KEY uq_seat_holds_showtime_active_session (showtime_id, active_session_id);
