-- database/migrations/2026_10_19_004_payments_tickets_operations.down.sql
--
-- Đợt 4 — Rollback. Drop theo thứ tự NGƯỢC phụ thuộc FK:
--   1. Drop FK ngược bookings.confirmed_payment_id (trước khi drop
--      payment_transactions — nếu không, drop bảng cha fail).
--   2. Drop 9 bảng theo thứ tự ngược (con trước, cha sau):
--      audit_logs → idempotency_keys → outbox_messages → booking_access_tokens
--      → tickets → refunds → payment_reviews → payment_notifications
--      → payment_transactions.
--
-- Lưu ý: MySQL DDL implicit commit (đã xác minh ở đợt 1 task 3.1.5) — nếu
-- 1 trong 10 bước fail, schema ở trạng thái dở. Phục hồi: chạy file này
-- theo từng khối từ dưới lên tới bước fail.
--
-- Phạm vi BỊ LOẠI TRỪ (xem up.sql): KHÔNG touch active_session_id, cap
-- attempts, CHECK clock skew vì đã không tạo.

-- 1. Drop FK ngược ===================================================
ALTER TABLE bookings DROP FOREIGN KEY fk_bookings_confirmed_payment;

-- 2. Drop 9 bảng theo thứ tự ngược phụ thuộc =========================
DROP TABLE IF EXISTS audit_logs;
DROP TABLE IF EXISTS idempotency_keys;
DROP TABLE IF EXISTS outbox_messages;
DROP TABLE IF EXISTS booking_access_tokens;
DROP TABLE IF EXISTS tickets;
DROP TABLE IF EXISTS refunds;
DROP TABLE IF EXISTS payment_reviews;
DROP TABLE IF EXISTS payment_notifications;
DROP TABLE IF EXISTS payment_transactions;
