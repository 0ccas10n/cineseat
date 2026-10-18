-- database/migrations/2026_10_18_002_scheduling_inventory.up.sql
--
-- Đợt 2 — Scheduling + Inventory (theo docs/database-design.md mục 4, dòng 62-69).
-- 3 bảng nghiệp vụ: showtimes, price_rules, showtime_seats.
--
-- Quy tắc (AGENTS.md mục 3.4 + docs/integration-plan.md mục 1):
-- - InnoDB, charset utf8mb4, collation utf8mb4_0900_ai_ci.
-- - id PK BIGINT UNSIGNED AUTO_INCREMENT; created_at + updated_at DATETIME(6) NULL.
-- - FK cùng kiểu dữ liệu, có index.
-- - Không cascade trừ khi dictionary nói rõ (mặc định ON DELETE RESTRICT).
--
-- Thứ tự tạo theo phụ thuộc FK (cha trước, con sau):
--   1. showtimes        (FK → movies, rooms)
--   2. price_rules      (FK → cinemas, seat_types)
--   3. showtime_seats   (FK → showtimes, seats, seat_types)
--
-- Lưu ý MySQL DDL implicit commit: từng CREATE TABLE là 1 transaction.
-- Lưu ý FK hold_id/booking_id trên showtime_seats: hoãn thêm ở đợt 2
-- (chỉ tạo 2 cột BIGINT UNSIGNED NULL không FK). FK sẽ thêm ở đợt 3
-- khi bảng seat_holds/bookings đã tồn tại (đã chốt trong
-- docs/plans/2026-10-18-wave2-scheduling-inventory.md mục "Điểm cần
-- người dùng chốt" #1, cách A). KHÔNG tạo bảng stub. KHÔNG tắt
-- foreign_key_checks.
-- Lưu ý PriceRule overlap cùng priority: DB KHÔNG chặn (theo
-- database-design.md dòng 65). PriceRuleService (chưa thuộc đợt nào
-- — sẽ ở bước 4 integration-plan.md) sẽ reject khi dùng.

SET time_zone = '+00:00';

-- 1. showtimes ==========================================================
CREATE TABLE IF NOT EXISTS showtimes (
    id                          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    movie_id                    BIGINT UNSIGNED NOT NULL,
    room_id                     BIGINT UNSIGNED NOT NULL,
    starts_at                   DATETIME(6)     NOT NULL,
    ends_at                     DATETIME(6)     NOT NULL,
    occupied_until              DATETIME(6)     NOT NULL,
    sales_open_at               DATETIME(6)     NULL DEFAULT NULL,
    sales_close_at              DATETIME(6)     NULL DEFAULT NULL,
    movie_title_snapshot        VARCHAR(200)    NOT NULL,
    duration_minutes_snapshot   SMALLINT UNSIGNED NOT NULL,
    cleanup_minutes             SMALLINT UNSIGNED NOT NULL DEFAULT 30,
    layout_version              INT             NOT NULL DEFAULT 1,
    format                      VARCHAR(20)     NOT NULL DEFAULT '2D',
    language                    VARCHAR(20)     NOT NULL DEFAULT 'vi',
    status                      VARCHAR(16)     NOT NULL DEFAULT 'draft',
    created_at                  DATETIME(6)     NULL DEFAULT NULL,
    updated_at                  DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_showtimes_id_room (id, room_id),
    KEY idx_showtimes_room_window (room_id, status, starts_at, occupied_until),
    KEY idx_showtimes_movie_starts (movie_id, status, starts_at),
    KEY idx_showtimes_status_starts (status, starts_at),
    CONSTRAINT fk_showtimes_movie FOREIGN KEY (movie_id) REFERENCES movies (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_showtimes_room FOREIGN KEY (room_id) REFERENCES rooms (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_showtimes_starts_lt_ends CHECK (starts_at < ends_at),
    CONSTRAINT ck_showtimes_ends_le_occupied CHECK (ends_at <= occupied_until),
    CONSTRAINT ck_showtimes_sales_open_lt_close CHECK (sales_open_at IS NULL OR sales_open_at < sales_close_at),
    CONSTRAINT ck_showtimes_sales_close_le_starts CHECK (sales_close_at IS NULL OR sales_close_at <= starts_at),
    CONSTRAINT ck_showtimes_status CHECK (status IN ('draft','open','closed','cancelled','completed')),
    CONSTRAINT ck_showtimes_duration_pos CHECK (duration_minutes_snapshot > 0),
    CONSTRAINT ck_showtimes_cleanup_nonneg CHECK (cleanup_minutes >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 2. price_rules =======================================================
-- Lưu ý: DB KHÔNG chặn 2 rule cùng (cinema_id, seat_type_id, format,
-- priority) có khoảng valid_from/valid_until trùng. PriceRuleService
-- (chưa thuộc đợt nào) sẽ reject khi dùng.
CREATE TABLE IF NOT EXISTS price_rules (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    cinema_id       BIGINT UNSIGNED NOT NULL,
    seat_type_id    BIGINT UNSIGNED NOT NULL,
    format          VARCHAR(20)     NOT NULL DEFAULT '2D',
    valid_from      DATETIME(6)     NULL DEFAULT NULL,
    valid_until     DATETIME(6)     NULL DEFAULT NULL,
    weekday_mask    SMALLINT UNSIGNED NULL DEFAULT NULL,
    local_start_time TIME           NULL DEFAULT NULL,
    local_end_time  TIME            NULL DEFAULT NULL,
    price_vnd       BIGINT          NOT NULL,
    priority        INT             NOT NULL DEFAULT 0,
    is_active       TINYINT(1)      NOT NULL DEFAULT 1,
    created_at      DATETIME(6)     NULL DEFAULT NULL,
    updated_at      DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_price_rules_cinema_active_window (cinema_id, is_active, valid_from, valid_until),
    CONSTRAINT fk_price_rules_cinema FOREIGN KEY (cinema_id) REFERENCES cinemas (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_price_rules_seat_type FOREIGN KEY (seat_type_id) REFERENCES seat_types (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_price_rules_price_nonneg CHECK (price_vnd >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 3. showtime_seats ====================================================
-- Lưu ý: KHÔNG FK trên hold_id/booking_id — chờ bảng seat_holds/bookings
-- ở đợt 3 (TASKS.md 3.3.1). Sẽ thêm FK trong migration đợt 3 (sửa
-- TASKS.md 3.3.1 để bao gồm thêm FK này).
--
-- Lưu ý cho bước 4: Khi ShowtimePublisher::publish() resolve giá cho
-- từng (showtime, seat), nếu KHÔNG xác định được giá hợp lệ (thiếu
-- rule hoặc ≥2 rule cùng priority trùng khoảng) → throw
-- IndeterminatePriceException + ROLLBACK. KHÔNG tự tạo quy tắc giá
-- mới. KHÔNG mặc định price_vnd = 0. (Quyết định kiến trúc đã chốt;
-- chưa code ở đợt 2.)
CREATE TABLE IF NOT EXISTS showtime_seats (
    showtime_id            BIGINT UNSIGNED NOT NULL,
    seat_id                BIGINT UNSIGNED NOT NULL,
    room_id                BIGINT UNSIGNED NOT NULL,
    seat_type_id           BIGINT UNSIGNED NOT NULL,
    seat_code_snapshot     VARCHAR(16)     NOT NULL,
    row_label_snapshot     VARCHAR(8)      NOT NULL,
    col_index_snapshot     SMALLINT        NOT NULL,
    seat_type_snapshot     VARCHAR(50)     NOT NULL,
    price_vnd              BIGINT          NOT NULL DEFAULT 0,
    status                 VARCHAR(16)     NOT NULL DEFAULT 'available',
    hold_id                BIGINT UNSIGNED NULL DEFAULT NULL,
    booking_id             BIGINT UNSIGNED NULL DEFAULT NULL,
    expires_at             DATETIME(6)     NULL DEFAULT NULL,
    version                BIGINT          NOT NULL DEFAULT 1,
    created_at             DATETIME(6)     NULL DEFAULT NULL,
    updated_at             DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (showtime_id, seat_id),
    KEY idx_showtime_seats_status_expires (status, expires_at),
    KEY idx_showtime_seats_hold (hold_id),
    KEY idx_showtime_seats_booking (booking_id),
    CONSTRAINT fk_showtime_seats_showtime_room FOREIGN KEY (showtime_id, room_id)
        REFERENCES showtimes (id, room_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_showtime_seats_seat_room FOREIGN KEY (seat_id, room_id)
        REFERENCES seats (id, room_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_showtime_seats_seat_type FOREIGN KEY (seat_type_id) REFERENCES seat_types (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_showtime_seats_status CHECK (status IN ('available','held','pending_payment','sold','blocked')),
    CONSTRAINT ck_showtime_seats_price_nonneg CHECK (price_vnd >= 0),
    CONSTRAINT ck_showtime_seats_available_nulls CHECK (
        (status = 'available' AND hold_id IS NULL AND booking_id IS NULL AND expires_at IS NULL)
        OR status <> 'available'
    ),
    CONSTRAINT ck_showtime_seats_blocked_nulls CHECK (
        (status = 'blocked' AND hold_id IS NULL AND booking_id IS NULL AND expires_at IS NULL)
        OR status <> 'blocked'
    ),
    CONSTRAINT ck_showtime_seats_held_nulls CHECK (
        (status = 'held' AND hold_id IS NOT NULL AND booking_id IS NULL AND expires_at IS NOT NULL)
        OR status <> 'held'
    ),
    CONSTRAINT ck_showtime_seats_pending_nulls CHECK (
        (status = 'pending_payment' AND hold_id IS NOT NULL AND booking_id IS NOT NULL AND expires_at IS NOT NULL)
        OR status <> 'pending_payment'
    ),
    CONSTRAINT ck_showtime_seats_sold_nulls CHECK (
        (status = 'sold' AND booking_id IS NOT NULL AND expires_at IS NULL)
        OR status <> 'sold'
    )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
