-- database/migrations/2026_10_23_006_showtime_seats_row_index_snapshot.up.sql
--
-- Vị trí hàng vật lý cho inventory (docs/database-design.md mục "Vị trí hàng
-- vật lý — row_index_snapshot").
--
-- Vì sao thêm: `row_label_snapshot` chỉ là NHÃN, không phải vị trí. Phòng có
-- hành lang/lối đi thì thứ tự nhãn không khớp thứ tự hàng vật lý. Cột này
-- chụp lại `seats.row_index` tại đúng thời điểm inventory được tạo, để sơ đồ
-- bán tái dựng đúng hình hạng giống lúc publish.
--
-- Kiểu dữ liệu: SMALLINT UNSIGNED — KHỚP `seats.row_index` trong
-- `2026_10_17_001_init_identity_catalog.up.sql` dòng 242. `showtime_seats`
-- đã có `col_index_snapshot SMALLINT` (đợt 2) nên nhóm `*_snapshot` cùng
-- miền giá trị.
--
-- NULLABLE + KHÔNG backfill: inventory đã tồn tại không có nguồn lịch sử đáng
-- tin cậy. Đọc `seats` HIỆN TẠI để điền dữ liệu quá khứ là sai về snapshot —
-- layout/giá có thể đã đổi sau lúc publish, mà sơ đồ bán phải theo đúng
-- snapshot đó (xem `docs/database-design.md` mục 4 và
-- `app/Models/ShowtimeSeat.php` docblock). Dữ liệu cũ giữ NULL và consumer
-- fallback cả suất về thứ tự nhãn.
--
-- CHECK chỉ ràng buộc giá trị CÓ MẶT: NULL hoặc > 0 — cùng ý với
-- `ck_seats_coords` của bảng `seats`.
--
-- Một câu ALTER duy nhất (ADD COLUMN + ADD CONSTRAINT) để không có DDL thứ hai
-- để implicit-commit. Lưu ý: điều này KHÔNG loại bỏ giới hạn đã xác minh ở
-- Task 3.1.5 — nếu tiến trình bị gián đoạn sau khi ALTER commit mà trước khi
-- migrator ghi `schema_migrations`, schema và metadata vẫn có thể lệch nhau.

SET time_zone = '+00:00';

ALTER TABLE showtime_seats
    ADD COLUMN row_index_snapshot SMALLINT UNSIGNED NULL DEFAULT NULL
        COMMENT 'Vị trí hàng vật lý chụp lúc tạo inventory; NULL = inventory cũ không có nguồn lịch sử',
    ADD CONSTRAINT ck_showtime_seats_row_index_positive
        CHECK (row_index_snapshot IS NULL OR row_index_snapshot > 0);