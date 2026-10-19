-- database/migrations/2026_10_19_004_payments_tickets_operations.up.sql
--
-- Đợt 4 — Payments + Tickets + Operations (theo docs/database-design.md mục 5).
-- 9 bảng nghiệp vụ + 1 FK ngược bookings.confirmed_payment_id.
--
-- Phụ thuộc: yêu cầu schema đợt 1+2+3 đã apply (users, bookings,
-- booking_items, showtimes, showtime_seats đã có). bin/migrate.php chạy
-- tuần tự, sẽ fail nếu thiếu schema đợt trước.
--
-- Quy tắc: InnoDB, utf8mb4, utf8mb4_0900_ai_ci. id PK BIGINT UNSIGNED
-- AUTO_INCREMENT; created_at + updated_at DATETIME(6) NULL. FK cùng kiểu
-- dữ liệu, ON DELETE RESTRICT (mặc định ở một số FK đặc biệt).
--
-- Thứ tự tạo theo phụ thuộc FK (cha trước, con sau):
--   1. payment_transactions    (FK → bookings; tự chứa UQ (id, booking_id))
--   2. payment_notifications   (FK → payment_transactions)
--   3. payment_reviews         (FK → payment_transactions, users)
--   4. refunds                 (FK → payment_transactions, payment_reviews, users)
--   5. tickets                 (composite FK → booking_items; FK → users SET NULL)
--   6. booking_access_tokens   (FK → bookings CASCADE)
--   7. outbox_messages         (không FK nghiệp vụ)
--   8. idempotency_keys        (không FK nghiệp vụ)
--   9. audit_logs              (FK → users SET NULL)
--  10. ALTER TABLE bookings ADD CONSTRAINT fk_bookings_confirmed_payment
--      (composite reverse FK → payment_transactions)
--
-- Lưu ý: MySQL DDL implicit commit từng CREATE TABLE + ALTER TABLE (đã
-- xác minh ở đợt 1 task 3.1.5). Nếu 1 trong 10 bước fail, schema ở trạng
-- thái dở; phục hồi bằng down-script đã viết tay theo thứ tự ngược phụ
-- thuộc.
--
-- Composite FK yêu cầu UQ `(id, booking_id)` trên payment_transactions
-- (dictionary dòng 88) và UQ `(id, booking_id, showtime_id, seat_id)` trên
-- booking_items (đã có ở đợt 3). MySQL tự tạo thêm composite index nếu
-- cần.
--
-- Phạm vi BỊ LOẠI TRỪ (đã chốt phiên 13, 19/10/2026):
-- - KHÔNG `active_session_id` + UQ trên seat_holds (hoãn sang migration
--   bổ sung riêng, phải xử lý trước khi HoldService chạy).
-- - KHÔNG cap `attempts` trên outbox_messages.
-- - KHÔNG CHECK clock skew trên audit_logs.created_at.
-- - KHÔNG seed/runWave4/Wave4SeedTest/Model/Service/Controller/UI.

SET time_zone = '+00:00';

-- 1. payment_transactions =============================================
-- Dictionary dòng 88: 5 UQ (public_code; provider+merchant_account_code
-- +merchant_ref; provider+merchant_account_code+gateway_transaction_id;
-- request_id; id+booking_id) + 2 index (booking_id,created_at) và
-- (reconciliation_state,next_reconcile_at) + CHECK allowlist status,
-- amount > 0, currency VND, captured NULL hoặc > 0, status succeeded bắt
-- buộc captured NOT NULL, failure/expired captured IS NULL.
CREATE TABLE IF NOT EXISTS payment_transactions (
    id                          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_code                 VARCHAR(48)     NOT NULL,
    booking_id                  BIGINT UNSIGNED NOT NULL,
    provider                    VARCHAR(16)     NOT NULL,
    merchant_account_code       VARCHAR(64)     NOT NULL,
    protocol_version            VARCHAR(16)     NOT NULL,
    merchant_ref                VARCHAR(64)     NOT NULL,
    gateway_transaction_id      VARCHAR(64)     NULL DEFAULT NULL,
    amount_vnd                  BIGINT          NOT NULL,
    captured_amount_vnd         BIGINT          NULL DEFAULT NULL,
    currency                    CHAR(3)         NOT NULL DEFAULT 'VND',
    status                      VARCHAR(16)     NOT NULL DEFAULT 'pending',
    gateway_expires_at          DATETIME(6)     NULL DEFAULT NULL,
    local_closed_at             DATETIME(6)     NULL DEFAULT NULL,
    request_id                  VARCHAR(64)     NOT NULL,
    provider_created_at         DATETIME(6)     NULL DEFAULT NULL,
    provider_created_at_raw     VARCHAR(64)     NULL DEFAULT NULL,
    payment_url_ciphertext      BLOB            NULL DEFAULT NULL,
    encryption_key_id           VARCHAR(64)     NOT NULL,
    provider_paid_at            DATETIME(6)     NULL DEFAULT NULL,
    captured_observed_at        DATETIME(6)     NULL DEFAULT NULL,
    last_queried_at             DATETIME(6)     NULL DEFAULT NULL,
    next_reconcile_at           DATETIME(6)     NULL DEFAULT NULL,
    reconciliation_state        VARCHAR(16)     NOT NULL DEFAULT 'pending',
    reconcile_locked_until      DATETIME(6)     NULL DEFAULT NULL,
    reconcile_locked_by         VARCHAR(64)     NULL DEFAULT NULL,
    failure_code                VARCHAR(64)     NULL DEFAULT NULL,
    version                     BIGINT          NOT NULL DEFAULT 1,
    created_at                  DATETIME(6)     NULL DEFAULT NULL,
    updated_at                  DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payment_transactions_public_code (public_code),
    UNIQUE KEY uq_payment_transactions_provider_merchant_ref
        (provider, merchant_account_code, merchant_ref),
    UNIQUE KEY uq_payment_transactions_provider_gateway_tx
        (provider, merchant_account_code, gateway_transaction_id),
    UNIQUE KEY uq_payment_transactions_request_id (request_id),
    UNIQUE KEY uq_payment_transactions_id_booking (id, booking_id),
    KEY idx_payment_transactions_booking_created (booking_id, created_at),
    KEY idx_payment_transactions_recon_next
        (reconciliation_state, next_reconcile_at),
    CONSTRAINT fk_payment_transactions_booking FOREIGN KEY (booking_id)
        REFERENCES bookings (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_payment_transactions_provider CHECK
        (provider IN ('momo','vnpay')),
    CONSTRAINT ck_payment_transactions_amount_positive CHECK (amount_vnd > 0),
    CONSTRAINT ck_payment_transactions_currency_vnd CHECK (currency = 'VND'),
    CONSTRAINT ck_payment_transactions_captured_positive_or_null CHECK
        (captured_amount_vnd IS NULL OR captured_amount_vnd > 0),
    CONSTRAINT ck_payment_transactions_status CHECK
        (status IN ('creating','pending','unknown','succeeded','failed','expired')),
    CONSTRAINT ck_payment_transactions_recon_state CHECK
        (reconciliation_state IN ('pending','settled','manual_review')),
    CONSTRAINT ck_payment_transactions_succeeded_requires_captured CHECK
        (status <> 'succeeded' OR captured_amount_vnd IS NOT NULL),
    CONSTRAINT ck_payment_transactions_failed_or_expired_no_captured CHECK
        (status NOT IN ('failed','expired') OR captured_amount_vnd IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 2. payment_notifications ===========================================
-- Dictionary dòng 89: UQ (provider,event_key) + index (transaction_id,
-- received_at). event_key BINARY(32) NOT NULL.
CREATE TABLE IF NOT EXISTS payment_notifications (
    id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    provider                VARCHAR(16)     NOT NULL,
    event_key               BINARY(32)      NOT NULL,
    merchant_ref            VARCHAR(64)     NOT NULL,
    transaction_id          BIGINT UNSIGNED NULL DEFAULT NULL,
    source                  VARCHAR(8)      NOT NULL,
    observed_amount_vnd     BIGINT          NULL DEFAULT NULL,
    signature_valid         TINYINT(1)      NOT NULL,
    payload_hash            BINARY(32)      NOT NULL,
    safe_payload            JSON            NOT NULL,
    received_at             DATETIME(6)     NOT NULL,
    processed_at            DATETIME(6)     NULL DEFAULT NULL,
    result_code             VARCHAR(64)     NULL DEFAULT NULL,
    created_at              DATETIME(6)     NULL DEFAULT NULL,
    updated_at              DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payment_notifications_provider_event
        (provider, event_key),
    KEY idx_payment_notifications_tx_received (transaction_id, received_at),
    CONSTRAINT fk_payment_notifications_tx FOREIGN KEY (transaction_id)
        REFERENCES payment_transactions (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_payment_notifications_source CHECK
        (source IN ('ipn','query'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 3. payment_reviews =================================================
-- Dictionary dòng 90: UQ (transaction_id, reason) + index (status, created_at).
CREATE TABLE IF NOT EXISTS payment_reviews (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    transaction_id      BIGINT UNSIGNED NOT NULL,
    reason              VARCHAR(32)     NOT NULL,
    status              VARCHAR(20)     NOT NULL DEFAULT 'open',
    resolution_code     VARCHAR(64)     NULL DEFAULT NULL,
    action_reference    VARCHAR(128)    NULL DEFAULT NULL,
    notes               TEXT            NULL DEFAULT NULL,
    resolved_by         BIGINT UNSIGNED NULL DEFAULT NULL,
    resolved_at         DATETIME(6)     NULL DEFAULT NULL,
    created_at          DATETIME(6)     NULL DEFAULT NULL,
    updated_at          DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_payment_reviews_tx_reason (transaction_id, reason),
    KEY idx_payment_reviews_status_created (status, created_at),
    CONSTRAINT fk_payment_reviews_tx FOREIGN KEY (transaction_id)
        REFERENCES payment_transactions (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_payment_reviews_resolver FOREIGN KEY (resolved_by)
        REFERENCES users (id) ON DELETE SET NULL ON UPDATE RESTRICT,
    CONSTRAINT ck_payment_reviews_reason CHECK
        (reason IN ('late_capture','duplicate_capture','amount_mismatch','unknown_outcome')),
    CONSTRAINT ck_payment_reviews_status CHECK
        (status IN ('open','investigating','refund_required','resolved'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 4. refunds =========================================================
-- Dictionary dòng 91: 3 UQ (public_code, refund_ref,
-- provider+merchant_account_code+provider_refund_id) + 2 index
-- (transaction_id,status) và (status,next_check_at). FK tới payment_transactions,
-- payment_reviews (SET NULL) và 3 actor FK tới users (SET NULL). execution_mode
-- cố định 'manual' trong MVP.
CREATE TABLE IF NOT EXISTS refunds (
    id                          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_code                 VARCHAR(48)     NOT NULL,
    transaction_id              BIGINT UNSIGNED NOT NULL,
    review_id                   BIGINT UNSIGNED NULL DEFAULT NULL,
    amount_vnd                  BIGINT          NOT NULL,
    currency                    CHAR(3)         NOT NULL DEFAULT 'VND',
    refund_ref                  VARCHAR(64)     NOT NULL,
    provider                    VARCHAR(16)     NOT NULL,
    merchant_account_code       VARCHAR(64)     NOT NULL,
    provider_refund_id          VARCHAR(64)     NULL DEFAULT NULL,
    execution_mode              VARCHAR(16)     NOT NULL DEFAULT 'manual',
    reason                      VARCHAR(255)    NOT NULL,
    status                      VARCHAR(20)     NOT NULL DEFAULT 'requested',
    requested_by                BIGINT UNSIGNED NULL DEFAULT NULL,
    approved_by                 BIGINT UNSIGNED NULL DEFAULT NULL,
    executed_by                 BIGINT UNSIGNED NULL DEFAULT NULL,
    evidence_reference          VARCHAR(255)    NULL DEFAULT NULL,
    provider_result_code        VARCHAR(64)     NULL DEFAULT NULL,
    provider_refunded_at        DATETIME(6)     NULL DEFAULT NULL,
    confirmed_at                DATETIME(6)     NULL DEFAULT NULL,
    lease_until                 DATETIME(6)     NULL DEFAULT NULL,
    next_check_at               DATETIME(6)     NULL DEFAULT NULL,
    version                     BIGINT          NOT NULL DEFAULT 1,
    created_at                  DATETIME(6)     NULL DEFAULT NULL,
    updated_at                  DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_refunds_public_code (public_code),
    UNIQUE KEY uq_refunds_refund_ref (refund_ref),
    UNIQUE KEY uq_refunds_provider_merchant_refund
        (provider, merchant_account_code, provider_refund_id),
    KEY idx_refunds_tx_status (transaction_id, status),
    KEY idx_refunds_status_next (status, next_check_at),
    CONSTRAINT fk_refunds_tx FOREIGN KEY (transaction_id)
        REFERENCES payment_transactions (id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_refunds_review FOREIGN KEY (review_id)
        REFERENCES payment_reviews (id) ON DELETE SET NULL ON UPDATE RESTRICT,
    CONSTRAINT fk_refunds_requested_by FOREIGN KEY (requested_by)
        REFERENCES users (id) ON DELETE SET NULL ON UPDATE RESTRICT,
    CONSTRAINT fk_refunds_approved_by FOREIGN KEY (approved_by)
        REFERENCES users (id) ON DELETE SET NULL ON UPDATE RESTRICT,
    CONSTRAINT fk_refunds_executed_by FOREIGN KEY (executed_by)
        REFERENCES users (id) ON DELETE SET NULL ON UPDATE RESTRICT,
    CONSTRAINT ck_refunds_amount_positive CHECK (amount_vnd > 0),
    CONSTRAINT ck_refunds_currency_vnd CHECK (currency = 'VND'),
    CONSTRAINT ck_refunds_execution_mode CHECK (execution_mode = 'manual'),
    CONSTRAINT ck_refunds_status CHECK
        (status IN ('requested','approved','processing','unknown','succeeded','failed','rejected','cancelled'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 5. tickets =========================================================
-- Dictionary dòng 92: 4 UQ (public_code, booking_item_id, showtime_id+seat_id,
-- qr_token_hash) + composite FK (booking_item_id, booking_id, showtime_id,
-- seat_id) → booking_items tương ứng. state allowlist. CHECK checked_in có
-- checked_in_at.
CREATE TABLE IF NOT EXISTS tickets (
    id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    public_code             VARCHAR(48)     NOT NULL,
    booking_item_id         BIGINT UNSIGNED NOT NULL,
    booking_id              BIGINT UNSIGNED NOT NULL,
    showtime_id             BIGINT UNSIGNED NOT NULL,
    seat_id                 BIGINT UNSIGNED NOT NULL,
    qr_token_hash           BINARY(32)      NOT NULL,
    qr_token_ciphertext     BLOB            NOT NULL,
    state                   VARCHAR(20)     NOT NULL DEFAULT 'issued',
    qr_key_id               VARCHAR(64)     NOT NULL,
    issued_at               DATETIME(6)     NOT NULL,
    checked_in_at           DATETIME(6)     NULL DEFAULT NULL,
    checked_in_by           BIGINT UNSIGNED NULL DEFAULT NULL,
    created_at              DATETIME(6)     NULL DEFAULT NULL,
    updated_at              DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_tickets_public_code (public_code),
    UNIQUE KEY uq_tickets_booking_item (booking_item_id),
    UNIQUE KEY uq_tickets_showtime_seat (showtime_id, seat_id),
    UNIQUE KEY uq_tickets_qr_token_hash (qr_token_hash),
    KEY idx_tickets_booking (booking_id),
    CONSTRAINT fk_tickets_booking_item_composite
        FOREIGN KEY (booking_item_id, booking_id, showtime_id, seat_id)
        REFERENCES booking_items (id, booking_id, showtime_id, seat_id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_tickets_checked_in_by FOREIGN KEY (checked_in_by)
        REFERENCES users (id) ON DELETE SET NULL ON UPDATE RESTRICT,
    CONSTRAINT ck_tickets_state CHECK
        (state IN ('issued','checked_in','void')),
    CONSTRAINT ck_tickets_checked_in_requires_at CHECK
        (state <> 'checked_in' OR checked_in_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 6. booking_access_tokens ===========================================
-- Dictionary dòng 93: FK tới bookings CASCADE (khi booking xoá, token xoá
-- theo — phù hợp vì token chỉ phục vụ view booking đó). UQ (token_hash)
-- + index (booking_id, purpose). purpose cố định 'view_booking' trong MVP.
CREATE TABLE IF NOT EXISTS booking_access_tokens (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    booking_id      BIGINT UNSIGNED NOT NULL,
    token_hash      BINARY(32)      NOT NULL,
    purpose         VARCHAR(32)     NOT NULL DEFAULT 'view_booking',
    expires_at      DATETIME(6)     NOT NULL,
    revoked_at      DATETIME(6)     NULL DEFAULT NULL,
    created_at      DATETIME(6)     NULL DEFAULT NULL,
    updated_at      DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_booking_access_tokens_token_hash (token_hash),
    KEY idx_booking_access_tokens_booking_purpose (booking_id, purpose),
    CONSTRAINT fk_booking_access_tokens_booking FOREIGN KEY (booking_id)
        REFERENCES bookings (id) ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT ck_booking_access_tokens_purpose CHECK (purpose = 'view_booking')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 7. outbox_messages =================================================
-- Dictionary dòng 95: UQ (dedupe_key) + 2 index (status, available_at)
-- và (status, locked_until). KHÔNG cap attempts (đã chốt phiên 13).
CREATE TABLE IF NOT EXISTS outbox_messages (
    id                      BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    event_type              VARCHAR(64)     NOT NULL,
    aggregate_type          VARCHAR(64)     NOT NULL,
    aggregate_id            BIGINT UNSIGNED NOT NULL,
    dedupe_key              VARCHAR(128)    NOT NULL,
    payload_ciphertext      BLOB            NOT NULL,
    key_id                  VARCHAR(64)     NOT NULL,
    status                  VARCHAR(16)     NOT NULL DEFAULT 'pending',
    attempts                INT             NOT NULL DEFAULT 0,
    available_at            DATETIME(6)     NOT NULL,
    locked_until            DATETIME(6)     NULL DEFAULT NULL,
    locked_by               VARCHAR(64)     NULL DEFAULT NULL,
    provider_message_id     VARCHAR(128)    NULL DEFAULT NULL,
    last_error              TEXT            NULL DEFAULT NULL,
    created_at              DATETIME(6)     NOT NULL,
    sent_at                 DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_outbox_messages_dedupe_key (dedupe_key),
    KEY idx_outbox_messages_status_available (status, available_at),
    KEY idx_outbox_messages_status_locked (status, locked_until),
    CONSTRAINT ck_outbox_messages_status CHECK
        (status IN ('pending','processing','sent','dead')),
    CONSTRAINT ck_outbox_messages_attempts_nonneg CHECK (attempts >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 8. idempotency_keys ===============================================
-- Dictionary dòng 96: UQ (actor_scope_hash, route, key_hash). http_status
-- NULL hoặc 100-599. resource_type/id lưu tham chiếu resource an toàn.
CREATE TABLE IF NOT EXISTS idempotency_keys (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_scope_hash    BINARY(32)      NOT NULL,
    route               VARCHAR(100)    NOT NULL,
    key_hash            BINARY(32)      NOT NULL,
    request_hash        BINARY(32)      NOT NULL,
    status              VARCHAR(16)     NOT NULL DEFAULT 'processing',
    resource_type       VARCHAR(64)     NULL DEFAULT NULL,
    resource_id         BIGINT UNSIGNED NULL DEFAULT NULL,
    lease_until         DATETIME(6)     NULL DEFAULT NULL,
    expires_at          DATETIME(6)     NOT NULL,
    http_status         INT             NULL DEFAULT NULL,
    created_at          DATETIME(6)     NULL DEFAULT NULL,
    updated_at          DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_idempotency_keys_actor_route_key
        (actor_scope_hash, route, key_hash),
    KEY idx_idempotency_keys_route_expires (route, expires_at),
    CONSTRAINT ck_idempotency_keys_status CHECK
        (status IN ('processing','completed','failed')),
    CONSTRAINT ck_idempotency_keys_http_status CHECK
        (http_status IS NULL OR (http_status >= 100 AND http_status < 600))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 9. audit_logs =====================================================
-- Dictionary dòng 97: 2 index (entity_type, entity_id, created_at) và
-- (actor_user_id, created_at). actor_kind allowlist. FK actor_user_id SET
-- NULL. KHÔNG CHECK clock skew (đã chốt phiên 13).
CREATE TABLE IF NOT EXISTS audit_logs (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    actor_user_id       BIGINT UNSIGNED NULL DEFAULT NULL,
    actor_kind          VARCHAR(16)     NOT NULL,
    action              VARCHAR(64)     NOT NULL,
    entity_type         VARCHAR(64)     NOT NULL,
    entity_id           BIGINT UNSIGNED NOT NULL,
    before_safe         JSON            NULL DEFAULT NULL,
    after_safe          JSON            NULL DEFAULT NULL,
    request_id          VARCHAR(64)     NULL DEFAULT NULL,
    ip_truncated        VARCHAR(45)     NULL DEFAULT NULL,
    created_at          DATETIME(6)     NOT NULL,
    PRIMARY KEY (id),
    KEY idx_audit_logs_entity (entity_type, entity_id, created_at),
    KEY idx_audit_logs_actor_created (actor_user_id, created_at),
    CONSTRAINT fk_audit_logs_actor FOREIGN KEY (actor_user_id)
        REFERENCES users (id) ON DELETE SET NULL ON UPDATE RESTRICT,
    CONSTRAINT ck_audit_logs_actor_kind CHECK
        (actor_kind IN ('guest','user','staff','system'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 10. FK ngược: bookings.confirmed_payment_id → payment_transactions ====
-- Composite FK (confirmed_payment_id, id) → payment_transactions (id, booking_id).
-- Cột nguồn thứ 2 là `id` (theo dictionary dòng 66; đã sửa lỗi báo cáo r2
-- trước viết sai thành `showtime_id`). UQ đích `(id, booking_id)` đã có
-- trên payment_transactions ở bước 1. CHECK confirmed_payment_id ↔ status
-- đã có ở đợt 3; FK này thêm ràng buộc "attempt thuộc đúng booking".
-- Phải chạy preflight orphan check (xem plan task 1 step 1) trước khi apply.
ALTER TABLE bookings
    ADD CONSTRAINT fk_bookings_confirmed_payment
    FOREIGN KEY (confirmed_payment_id, id)
    REFERENCES payment_transactions (id, booking_id)
    ON DELETE RESTRICT ON UPDATE RESTRICT;
