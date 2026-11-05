-- database/migrations/2026_11_04_008_idempotency_lease_token.up.sql
--
-- Fencing token cho lease idempotency (F1a, TASKS 13.1; plan
-- docs/plans/2026-11-04-f1a-idempotency-lease.md S1).
--
-- Schema 004 chỉ có `lease_until`: không phân biệt được chủ lease cũ và chủ
-- mới sau khi lease hết hạn. `lease_token` (16 byte ngẫu nhiên) đổi mỗi lần
-- claim/takeover; complete/fail chỉ ghi được khi `lease_token = :mine`, nên
-- chủ cũ bị takeover không thể ghi đè kết quả. NULL khi completed/failed.
--
-- Một câu ALTER duy nhất. Giới hạn đã biết (Task 3.1.5): nếu tiến trình dừng
-- sau khi ALTER commit mà trước khi migrator ghi `schema_migrations`, schema và
-- metadata có thể lệch nhau.

SET time_zone = '+00:00';

ALTER TABLE idempotency_keys
    ADD COLUMN lease_token BINARY(16) NULL DEFAULT NULL
        COMMENT 'fencing token của lease hiện tại; đổi mỗi lần claim/takeover, NULL khi completed/failed'
        AFTER lease_until;
