-- database/migrations/2026_10_18_003_holds_bookings_concessions.up.sql
--
-- Đợt 3 — Holds + Bookings + Concessions (theo docs/database-design.md mục 4, dòng 67-69).
-- 5 bảng nghiệp vụ + 2 FK bổ sung trên showtime_seats (đã trì hoãn ở đợt 2 theo cách A).
--
-- Phụ thuộc: yêu cầu schema đợt 1+2 đã apply (user_sessions/showtimes/price_rules/showtime_seats
-- v.v. đã có). bin/migrate.php chạy tuần tự, sẽ fail nếu thiếu schema đợt trước.
--
-- Quy tắc: InnoDB, utf8mb4, utf8mb4_0900_ai_ci. id PK BIGINT UNSIGNED AUTO_INCREMENT;
-- created_at + updated_at DATETIME(6) NULL. FK cùng kiểu dữ liệu, ON DELETE RESTRICT.
--
-- Thứ tự tạo theo phụ thuộc FK (cha trước, con sau):
--   1. concessions           (không FK nghiệp vụ)
--   2. seat_holds            (FK → user_sessions, showtimes)
--   3. bookings              (FK → users, user_sessions, showtimes, seat_holds)
--   4. booking_items         (FK → bookings, showtimes, showtime_seats)
--   5. booking_concessions   (FK → bookings, concessions)
--   6. ALTER TABLE showtime_seats ADD 2 FK bổ sung (hold_id, booking_id)
--
-- Lưu ý: MySQL DDL implicit commit từng CREATE TABLE + ALTER TABLE. KHÔNG có
-- transaction ngầm bảo đảm atomic toàn file; nếu 1 trong 2 ALTER fail, schema
-- ở trạng thái dở (5 bảng mới đã commit, 0/2 FK bổ sung). Đây là giới hạn đã
-- xác minh ở đợt 1 task 3.1.5 — KHÔNG phải nhận định "1 file SQL = 1 transaction".
-- Phục hồi: chạy down-script (đã viết tay theo thứ tự ngược phụ thuộc) rồi
-- xử lý orphan (nếu có) rồi up lại.
--
-- Orphan check: BẮT BUỘC chạy trước ALTER (xem plan task 1 step 1).
-- Composite FK yêu cầu UQ `(id, showtime_id)` trên cả seat_holds và bookings.
-- Hai UQ này được khai báo ngay khi CREATE TABLE (vì cả 2 bảng đều tạo mới
-- ở đợt 3). MySQL tự tạo thêm composite index `(hold_id, showtime_id)` và
-- `(booking_id, showtime_id)` nếu cần; index đơn cột `(hold_id)`/`(booking_id)`
-- đã có từ đợt 2 — giữ nguyên.

SET time_zone = '+00:00';

-- 1. concessions =========================================================
CREATE TABLE IF NOT EXISTS concessions (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sku             VARCHAR(64)     NOT NULL,
    name            VARCHAR(150)    NOT NULL,
    price_vnd       BIGINT          NOT NULL,
    image_path      VARCHAR(500)    NULL DEFAULT NULL,
    is_active       TINYINT(1)      NOT NULL DEFAULT 1,
    created_at      DATETIME(6)     NULL DEFAULT NULL,
    updated_at      DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_concessions_sku (sku),
    CONSTRAINT ck_concessions_price_nonneg CHECK (price_vnd >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 2. seat_holds =========================================================
-- Lưu ý: KHÔNG có cột `active_session_id` (generated) + UQ ở đợt 3 — hoãn
-- sang migration bổ sung trước khi HoldService được sử dụng (xem plan
-- Q1, đã chốt ngày 18/10/2026).
CREATE TABLE IF NOT EXISTS seat_holds (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_code         VARCHAR(48)     NOT NULL,
    session_id          BIGINT UNSIGNED NULL DEFAULT NULL,
    showtime_id         BIGINT UNSIGNED NOT NULL,
    status              VARCHAR(16)     NOT NULL DEFAULT 'active',
    expires_at          DATETIME(6)     NOT NULL,
    hard_expires_at     DATETIME(6)     NOT NULL,
    created_at          DATETIME(6)     NULL DEFAULT NULL,
    updated_at          DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_seat_holds_public_code (public_code),
    UNIQUE KEY uq_seat_holds_id_showtime (id, showtime_id),
    KEY idx_seat_holds_status_expires (status, expires_at),
    KEY idx_seat_holds_session_status (session_id, status),
    CONSTRAINT fk_seat_holds_session FOREIGN KEY (session_id) REFERENCES user_sessions (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_seat_holds_showtime FOREIGN KEY (showtime_id) REFERENCES showtimes (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_seat_holds_status CHECK (status IN ('active','consumed','released','expired')),
    CONSTRAINT ck_seat_holds_expires_le_hard CHECK (expires_at <= hard_expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 3. bookings ===========================================================
-- Lưu ý confirmed_payment_id: nullable, FK ngược payment_transactions thêm ở đợt 4.
CREATE TABLE IF NOT EXISTS bookings (
    id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_code             VARCHAR(48)     NOT NULL,
    user_id                 BIGINT UNSIGNED NULL DEFAULT NULL,
    session_id              BIGINT UNSIGNED NULL DEFAULT NULL,
    showtime_id             BIGINT UNSIGNED NOT NULL,
    hold_id                 BIGINT UNSIGNED NULL DEFAULT NULL,
    customer_name           VARCHAR(150)    NOT NULL,
    customer_email          VARCHAR(254)    NOT NULL,
    customer_phone          VARCHAR(20)     NULL DEFAULT NULL,
    subtotal_vnd            BIGINT          NOT NULL,
    discount_vnd            BIGINT          NOT NULL DEFAULT 0,
    total_vnd               BIGINT          NOT NULL,
    currency                CHAR(3)         NOT NULL DEFAULT 'VND',
    status                  VARCHAR(16)     NOT NULL DEFAULT 'pending_payment',
    expires_at              DATETIME(6)     NOT NULL,
    confirmed_at            DATETIME(6)     NULL DEFAULT NULL,
    confirmed_payment_id    BIGINT UNSIGNED NULL DEFAULT NULL,
    version                 BIGINT          NOT NULL DEFAULT 1,
    created_at              DATETIME(6)     NULL DEFAULT NULL,
    updated_at              DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_bookings_public_code (public_code),
    UNIQUE KEY uq_bookings_hold_id (hold_id),
    UNIQUE KEY uq_bookings_id_showtime (id, showtime_id),
    KEY idx_bookings_user_created (user_id, created_at),
    KEY idx_bookings_status_expires (status, expires_at),
    CONSTRAINT fk_bookings_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_bookings_session FOREIGN KEY (session_id) REFERENCES user_sessions (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_bookings_showtime FOREIGN KEY (showtime_id) REFERENCES showtimes (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_bookings_hold FOREIGN KEY (hold_id) REFERENCES seat_holds (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_bookings_status CHECK (status IN ('pending_payment','confirmed','expired','cancelled')),
    CONSTRAINT ck_bookings_currency_vnd CHECK (currency = 'VND'),
    CONSTRAINT ck_bookings_total_nonneg CHECK (total_vnd >= 0),
    CONSTRAINT ck_bookings_total_eq_subtotal_minus_discount CHECK (total_vnd = subtotal_vnd - discount_vnd),
    CONSTRAINT ck_bookings_confirmed_payment_required CHECK (
        (status = 'confirmed' AND confirmed_payment_id IS NOT NULL)
        OR (status <> 'confirmed' AND confirmed_payment_id IS NULL)
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 4. booking_items ======================================================
-- Lưu ý: KHÔNG có cột quantity (1 hàng = 1 ghế theo dictionary).
CREATE TABLE IF NOT EXISTS booking_items (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id          BIGINT UNSIGNED NOT NULL,
    showtime_id         BIGINT UNSIGNED NOT NULL,
    seat_id             BIGINT UNSIGNED NOT NULL,
    seat_code_snapshot  VARCHAR(16)     NOT NULL,
    seat_type_snapshot  VARCHAR(50)     NOT NULL,
    ticket_type_snapshot VARCHAR(50)    NOT NULL DEFAULT 'standard',
    unit_price_vnd      BIGINT          NOT NULL,
    discount_vnd        BIGINT          NOT NULL DEFAULT 0,
    final_price_vnd     BIGINT          NOT NULL,
    created_at          DATETIME(6)     NULL DEFAULT NULL,
    updated_at          DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_booking_items_booking_seat (booking_id, seat_id),
    UNIQUE KEY uq_booking_items_id_booking_showtime_seat (id, booking_id, showtime_id, seat_id),
    CONSTRAINT fk_booking_items_booking_showtime FOREIGN KEY (booking_id, showtime_id)
        REFERENCES bookings (id, showtime_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_booking_items_showtime_seat FOREIGN KEY (showtime_id, seat_id)
        REFERENCES showtime_seats (showtime_id, seat_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_booking_items_final_eq_unit_minus_discount CHECK (final_price_vnd = unit_price_vnd - discount_vnd),
    CONSTRAINT ck_booking_items_final_nonneg CHECK (final_price_vnd >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 5. booking_concessions ================================================
-- Lưu ý: có cột quantity 1..20 (theo chính sách dictionary dòng 69).
CREATE TABLE IF NOT EXISTS booking_concessions (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id          BIGINT UNSIGNED NOT NULL,
    concession_id       BIGINT UNSIGNED NOT NULL,
    sku_snapshot        VARCHAR(64)     NOT NULL,
    name_snapshot       VARCHAR(150)    NOT NULL,
    quantity            INT             NOT NULL,
    unit_price_vnd      BIGINT          NOT NULL,
    line_total_vnd      BIGINT          NOT NULL,
    created_at          DATETIME(6)     NULL DEFAULT NULL,
    updated_at          DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_booking_concessions_booking_concession (booking_id, concession_id),
    CONSTRAINT fk_booking_concessions_booking FOREIGN KEY (booking_id) REFERENCES bookings (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_booking_concessions_concession FOREIGN KEY (concession_id) REFERENCES concessions (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_booking_concessions_quantity_range CHECK (quantity BETWEEN 1 AND 20),
    CONSTRAINT ck_booking_concessions_line_eq_qty_unit CHECK (line_total_vnd = quantity * unit_price_vnd),
    CONSTRAINT ck_booking_concessions_line_nonneg CHECK (line_total_vnd >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 6. Bổ sung 2 FK trên showtime_seats (đã trì hoãn ở đợt 2 theo cách A) ===
-- Lưu ý: phải chạy preflight orphan check trước. Nếu có orphan, MySQL sẽ
-- reject ALTER đầu tiên và 5 bảng mới đã implicit-commit từ các câu
-- CREATE TABLE trước sẽ ở lại schema. Phục hồi: chạy down-script.
ALTER TABLE showtime_seats
    ADD CONSTRAINT fk_showtime_seats_hold FOREIGN KEY (hold_id, showtime_id)
        REFERENCES seat_holds (id, showtime_id) ON DELETE RESTRICT ON UPDATE RESTRICT;

ALTER TABLE showtime_seats
    ADD CONSTRAINT fk_showtime_seats_booking FOREIGN KEY (booking_id, showtime_id)
        REFERENCES bookings (id, showtime_id) ON DELETE RESTRICT ON UPDATE RESTRICT;
