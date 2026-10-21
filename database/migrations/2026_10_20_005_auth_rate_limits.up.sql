-- Rate limit cho login và register
-- 3 scope độc lập: session (user_sessions.id), ip (canonical), email_ip (hash)

CREATE TABLE IF NOT EXISTS auth_rate_limits (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    action       VARCHAR(16)     NOT NULL COMMENT 'login|register',
    scope        VARCHAR(16)     NOT NULL COMMENT 'session|ip|email_ip',
    scope_key    VARCHAR(128)    NOT NULL COMMENT 'session id|string IP|hex64 hash',
    window_start DATETIME(6)     NOT NULL COMMENT 'UTC, đầu window',
    count        INT UNSIGNED    NOT NULL DEFAULT 0,
    created_at   DATETIME(6)     NULL DEFAULT NULL,
    updated_at   DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_auth_rate_limits_window_start (window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Thêm UNIQUE KEY nếu chưa có (idempotent: an toàn khi re-run)
-- Dùng stored procedure để tránh lỗi khi key đã tồn tại
DROP PROCEDURE IF EXISTS add_rate_limit_unique_key;
DELIMITER $$
CREATE PROCEDURE add_rate_limit_unique_key()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.statistics
        WHERE table_schema = DATABASE()
          AND table_name = 'auth_rate_limits'
          AND index_name = 'uq_auth_rate_limits_window'
    ) THEN
        ALTER TABLE auth_rate_limits
            ADD UNIQUE KEY uq_auth_rate_limits_window (action, scope, scope_key, window_start);
    END IF;
END$$
DELIMITER ;
CALL add_rate_limit_unique_key();
DROP PROCEDURE IF EXISTS add_rate_limit_unique_key;
