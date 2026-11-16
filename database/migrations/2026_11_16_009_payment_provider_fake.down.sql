-- database/migrations/2026_11_16_009_payment_provider_fake.down.sql
--
-- Gỡ 009 theo thứ tự ngược. Preflight chạy TRƯỚC mọi ALTER (kể cả gỡ active_booking_id):
-- còn dòng provider='fake' ở payment_transactions hoặc refunds ⇒ SIGNAL, không đổi gì —
-- thu hẹp CHECK sẽ thất bại giữa chừng với các dòng đó, mà DDL đã chạy trước thì không
-- rollback được.
--
-- Không idempotent (MySQL 8.4 không có DROP CHECK/INDEX IF EXISTS): chỉ chạy cho version
-- đã ghi trong schema_migrations, như các down khác. Cột generated nên DROP không mất dữ
-- liệu gốc (status/booking_id còn nguyên); sau khi gỡ, DB không còn chặn hai attempt
-- đang xử lý cùng booking.

SET time_zone = '+00:00';

DROP PROCEDURE IF EXISTS payment_provider_fake_down_preflight;
DELIMITER $$
CREATE PROCEDURE payment_provider_fake_down_preflight()
BEGIN
    DECLARE fake_payments INT;
    DECLARE fake_refunds INT;
    SELECT COUNT(*) INTO fake_payments FROM payment_transactions WHERE provider = 'fake';
    SELECT COUNT(*) INTO fake_refunds FROM refunds WHERE provider = 'fake';
    IF fake_payments > 0 OR fake_refunds > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = '009 down: con provider=fake trong payment_transactions hoac refunds; khong doi gi.';
    END IF;
END$$
DELIMITER ;
CALL payment_provider_fake_down_preflight();
DROP PROCEDURE payment_provider_fake_down_preflight;

ALTER TABLE payment_transactions
    DROP INDEX uq_payment_transactions_active_booking,
    DROP COLUMN active_booking_id;

ALTER TABLE refunds DROP CHECK ck_refunds_provider;

ALTER TABLE payment_transactions
    DROP CHECK ck_payment_transactions_provider,
    ADD CONSTRAINT ck_payment_transactions_provider CHECK (provider IN ('momo', 'vnpay'));
