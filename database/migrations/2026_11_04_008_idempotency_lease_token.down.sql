-- database/migrations/2026_11_04_008_idempotency_lease_token.down.sql
--
-- Gỡ cột fencing token `idempotency_keys.lease_token`.
--
-- Không idempotent (MySQL 8.4 không có DROP COLUMN IF EXISTS): chỉ chạy cho
-- version đã ghi trong `schema_migrations`, như các down khác.
-- Mất token của hàng `processing` còn lại — chỉ dùng dev/verify; bảng chưa có
-- dữ liệu production. Sau khi up lại, hàng đó bị takeover với `lease_token <=> NULL`
-- khi lease hết hạn.

SET time_zone = '+00:00';

ALTER TABLE idempotency_keys
    DROP COLUMN lease_token;
