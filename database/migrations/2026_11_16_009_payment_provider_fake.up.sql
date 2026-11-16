-- database/migrations/2026_11_16_009_payment_provider_fake.up.sql
--
-- M2a (TASKS 9.1, requirements.md Q7) — schema cho payment core:
--   1. Nới CHECK provider của payment_transactions cho 'fake' (chỉ dev/test; production
--      chặn ở registry + PaymentService, không ở DB).
--   2. Thêm mới ck_refunds_provider — 004 chưa CHECK refunds.provider.
--   3. Cột generated active_booking_id + UQ: tối đa một attempt creating/pending/unknown
--      mỗi booking (database-design.md mục 5; 004 chưa tạo). Lớp chặn cuối dưới DB;
--      PaymentService vẫn tự kiểm dưới khóa booking trước khi ghi.
--
-- Preflight chạy TRƯỚC mọi ALTER: DDL MySQL commit ngầm từng câu nên kiểm trước là cách
-- duy nhất để không đổi schema một phần khi dữ liệu không hợp lệ. Nếu SIGNAL, client
-- (--batch, không --force) dừng tại CALL: procedure còn lại tới lần chạy sau
-- (`DROP PROCEDURE IF EXISTS` ở đầu dọn), không ALTER nào đã chạy.
--
-- Cột active_booking_id không trùng cột dẫn đầu của index nào đang có nên không ảnh
-- hưởng index ngầm của FK (khác 007 phải gỡ/tạo lại fk_seat_holds_showtime).

SET time_zone = '+00:00';

DROP PROCEDURE IF EXISTS payment_provider_fake_preflight;
DELIMITER $$
CREATE PROCEDURE payment_provider_fake_preflight()
BEGIN
    DECLARE bad_refunds INT;
    DECLARE dup_active INT;
    SELECT COUNT(*) INTO bad_refunds FROM refunds
        WHERE provider IS NULL OR provider NOT IN ('momo', 'vnpay');
    IF bad_refunds > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = '009 preflight: refunds co provider ngoai momo/vnpay; dung truoc moi ALTER.';
    END IF;
    -- 004 cho phep nhieu attempt dang xu ly cung booking (chua co UQ active_booking_id).
    -- ALTER cuoi (them UQ) se fail giua chung (1062) neu con du lieu nhu vay — kiem truoc.
    SELECT COUNT(*) INTO dup_active FROM (
        SELECT booking_id FROM payment_transactions
        WHERE status IN ('creating', 'pending', 'unknown')
        GROUP BY booking_id HAVING COUNT(*) > 1
    ) d;
    IF dup_active > 0 THEN
        SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = '009 preflight: co booking voi >1 attempt dang xu ly; dung truoc moi ALTER.';
    END IF;
END$$
DELIMITER ;
CALL payment_provider_fake_preflight();
DROP PROCEDURE payment_provider_fake_preflight;

ALTER TABLE payment_transactions
    DROP CHECK ck_payment_transactions_provider,
    ADD CONSTRAINT ck_payment_transactions_provider CHECK (provider IN ('momo', 'vnpay', 'fake'));

ALTER TABLE refunds
    ADD CONSTRAINT ck_refunds_provider CHECK (provider IN ('momo', 'vnpay', 'fake'));

ALTER TABLE payment_transactions
    ADD COLUMN active_booking_id BIGINT UNSIGNED
        GENERATED ALWAYS AS (IF(status IN ('creating', 'pending', 'unknown'), booking_id, NULL)) STORED
        COMMENT 'booking_id khi attempt creating/pending/unknown, NULL khi khac; phuc vu UQ mot attempt dang xu ly/booking',
    ADD UNIQUE KEY uq_payment_transactions_active_booking (active_booking_id);
