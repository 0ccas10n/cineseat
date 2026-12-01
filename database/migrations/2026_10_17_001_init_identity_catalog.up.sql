-- database/migrations/2026_10_17_001_init_identity_catalog.up.sql
--
-- Đợt 1 — Identity + Catalog (theo docs/database-design.md mục 3, dictionary).
-- 11 bảng nghiệp vụ:
--   roles, users, user_roles, user_sessions,
--   cinemas, rooms, seat_types, seats,
--   movies, genres, movie_genres.
--
-- Quy tắc (AGENTS.md mục 3.4 + docs/integration-plan.md mục 1):
-- - InnoDB, charset utf8mb4, collation utf8mb4_0900_ai_ci.
-- - Mọi bảng có `id` PK auto-increment BIGINT UNSIGNED (trừ `users` vẫn BIGINT
--   unsigned theo dictionary mục 3 không ghi rõ signed/unsigned nhưng toàn dự
--   án dùng BIGINT UNSIGNED cho ID nội bộ — áp dụng thống nhất).
-- - Tên bảng số ít, snake_case.
-- - created_at + updated_at DATETIME(6) NULL, theo giờ DB (UTC; session MySQL
--   đặt UTC nhờ compose.yaml — khi chạy migration từ container app, MySQL
--   session mặc định theo host; migrator sẽ set time_zone = '+00:00' cho
--   session migration để đảm bảo DATETIME(6) là UTC).
-- - Khóa ngoại: cùng kiểu dữ liệu, có index.
-- - Không cascade trừ khi dictionary nói rõ (mục 3 ghi user_roles chỉ cascade
--   khi "thực sự xoá user chưa có chứng từ" → giữ ON DELETE RESTRICT mặc
--   định để service quyết định; không cascade trong schema).
--
-- Thứ tự tạo theo phụ thuộc FK (cha trước, con sau):
--   1. roles
--   2. cinemas
--   3. seat_types
--   4. genres
--   5. users
--   6. rooms
--   7. movies
--   8. user_roles
--   9. user_sessions
--  10. seats
--  11. movie_genres
--
-- Lưu ý MySQL DDL implicit commit: từng CREATE TABLE là một transaction riêng
-- (không thể ROLLBACK xuyên nhiều bảng). Down-migration phải viết tay và
-- chạy trên cinema_booking_test.

SET time_zone = '+00:00';

-- 1. roles ============================================================
-- Mô tả (database-design.md mục 3): id PK; code VARCHAR(32); name VARCHAR(100);
--   UQ(code). Seed customer/admin/staff.
CREATE TABLE IF NOT EXISTS roles (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code        VARCHAR(32)     NOT NULL,
    name        VARCHAR(100)    NOT NULL,
    created_at  DATETIME(6)     NULL DEFAULT NULL,
    updated_at  DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_roles_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 2. cinemas =========================================================
-- Mô tả: id PK; code VARCHAR(32); name VARCHAR(150); address VARCHAR(500);
--   timezone VARCHAR(64); is_active (BOOL). UQ(code); default timezone
--   'Asia/Ho_Chi_Minh'.
CREATE TABLE IF NOT EXISTS cinemas (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code        VARCHAR(32)     NOT NULL,
    name        VARCHAR(150)    NOT NULL,
    address     VARCHAR(500)    NOT NULL,
    timezone    VARCHAR(64)     NOT NULL DEFAULT 'Asia/Ho_Chi_Minh',
    is_active   TINYINT(1)      NOT NULL DEFAULT 1,
    created_at  DATETIME(6)     NULL DEFAULT NULL,
    updated_at  DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_cinemas_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 3. seat_types =====================================================
-- Mô tả: id PK; code (standard/vip); name VARCHAR(50); is_active. UQ(code).
CREATE TABLE IF NOT EXISTS seat_types (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    code        VARCHAR(32)     NOT NULL,
    name        VARCHAR(50)     NOT NULL,
    is_active   TINYINT(1)      NOT NULL DEFAULT 1,
    created_at  DATETIME(6)     NULL DEFAULT NULL,
    updated_at  DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_seat_types_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 4. genres ==========================================================
-- Mô tả: id PK; tmdb_id INT NULL; name VARCHAR(80). UQ(tmdb_id).
-- (Không dùng tên tiếng Việt làm khóa bền vững — không UQ name.)
CREATE TABLE IF NOT EXISTS genres (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tmdb_id     INT             NULL DEFAULT NULL,
    name        VARCHAR(80)     NOT NULL,
    created_at  DATETIME(6)     NULL DEFAULT NULL,
    updated_at  DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_genres_tmdb_id (tmdb_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 5. users ===========================================================
-- Mô tả: id PK; email VARCHAR(254); password_hash VARCHAR(255);
--   full_name VARCHAR(150); phone VARCHAR(20) NULL; status (active/locked);
--   email_verified_at NULL. UQ(email) — đã chuẩn hoá; không cho phép email
--   rỗng. Dictionary không phân biệt user_status CHECK; thêm CHECK allowlist
--   để chống giá trị rác.
--
-- Về ký tự phone: hiện tại chưa có ràng buộc format VN cụ thể (dictionary ghi
-- VARCHAR(20) cho đủ quốc tế), nên để VARCHAR(20) không CHECK định dạng.
-- Service layer sẽ validate định dạng khi cần.
CREATE TABLE IF NOT EXISTS users (
    id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    email             VARCHAR(254)    NOT NULL,
    password_hash     VARCHAR(255)    NOT NULL,
    full_name         VARCHAR(150)    NOT NULL,
    phone             VARCHAR(20)     NULL DEFAULT NULL,
    status            VARCHAR(16)     NOT NULL DEFAULT 'active',
    email_verified_at DATETIME(6)     NULL DEFAULT NULL,
    created_at        DATETIME(6)     NULL DEFAULT NULL,
    updated_at        DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_users_email (email),
    KEY idx_users_status (status),
    CONSTRAINT ck_users_status CHECK (status IN ('active','locked'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 6. rooms ===========================================================
-- Mô tả: id PK; cinema_id FK cinemas; code VARCHAR(32); name VARCHAR(100);
--   row_count, col_count SMALLINT; layout_version INT; is_active.
--   UQ(cinema_id,code); index(cinema_id,is_active); row/col > 0.
CREATE TABLE IF NOT EXISTS rooms (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    cinema_id       BIGINT UNSIGNED NOT NULL,
    code            VARCHAR(32)     NOT NULL,
    name            VARCHAR(100)    NOT NULL,
    row_count       SMALLINT UNSIGNED NOT NULL,
    col_count       SMALLINT UNSIGNED NOT NULL,
    layout_version  INT             NOT NULL DEFAULT 1,
    is_active       TINYINT(1)      NOT NULL DEFAULT 1,
    created_at      DATETIME(6)     NULL DEFAULT NULL,
    updated_at      DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_rooms_cinema_code (cinema_id, code),
    KEY idx_rooms_cinema_active (cinema_id, is_active),
    CONSTRAINT fk_rooms_cinema FOREIGN KEY (cinema_id) REFERENCES cinemas (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_rooms_dims CHECK (row_count > 0 AND col_count > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 7. movies ==========================================================
-- Mô tả: id PK; tmdb_id INT NULL; slug VARCHAR(200); title/original_title;
--   overview TEXT; duration_minutes SMALLINT; release_date DATE NULL;
--   age_rating VARCHAR(16); poster_path/backdrop_path; trailer_key NULL;
--   metadata_locale VARCHAR(10); metadata_synced_at NULL;
--   status draft/published/archived.
--   UQ(tmdb_id), UQ(slug); index(status,release_date); duration > 0 trước
--   publish (CHECK level schema, không đợi publish hook).
--   Dictionary không phân biệt age_rating allowlist trong schema (chỉ ghi
--   "VARCHAR(16)"), không thêm CHECK để khỏi khóa việc mở rộng sang P/13/...
CREATE TABLE IF NOT EXISTS movies (
    id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tmdb_id             INT             NULL DEFAULT NULL,
    slug                VARCHAR(200)    NOT NULL,
    title               VARCHAR(255)    NOT NULL,
    original_title      VARCHAR(255)    NULL DEFAULT NULL,
    overview            TEXT            NULL,
    duration_minutes    SMALLINT UNSIGNED NOT NULL,
    release_date        DATE            NULL DEFAULT NULL,
    age_rating          VARCHAR(16)     NULL DEFAULT NULL,
    poster_path         VARCHAR(500)    NULL DEFAULT NULL,
    backdrop_path       VARCHAR(500)    NULL DEFAULT NULL,
    trailer_key         VARCHAR(100)    NULL DEFAULT NULL,
    metadata_locale     VARCHAR(10)     NULL DEFAULT NULL,
    metadata_synced_at  DATETIME(6)     NULL DEFAULT NULL,
    status              VARCHAR(16)     NOT NULL DEFAULT 'draft',
    created_at          DATETIME(6)     NULL DEFAULT NULL,
    updated_at          DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_movies_tmdb_id (tmdb_id),
    UNIQUE KEY uq_movies_slug (slug),
    KEY idx_movies_status_release (status, release_date),
    CONSTRAINT ck_movies_duration CHECK (duration_minutes > 0),
    CONSTRAINT ck_movies_status CHECK (status IN ('draft','published','archived'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 8. user_roles ======================================================
-- Mô tả: user_id FK users; role_id FK roles; PK(user_id,role_id).
-- Dictionary: "chỉ cascade bảng nối khi thực sự xoá user chưa có chứng từ".
-- Schema mặc định RESTRICT; service quyết định cascade (khi xoá user chưa
-- có booking/... thì service xoá user_roles trước rồi users).
CREATE TABLE IF NOT EXISTS user_roles (
    user_id     BIGINT UNSIGNED NOT NULL,
    role_id     BIGINT UNSIGNED NOT NULL,
    created_at  DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (user_id, role_id),
    KEY idx_user_roles_role (role_id),
    CONSTRAINT fk_user_roles_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_user_roles_role FOREIGN KEY (role_id) REFERENCES roles (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 9. user_sessions ===================================================
-- Mô tả: id PK; sid_hash BINARY(32); user_id FK users NULL; payload BLOB;
--   expires_at DATETIME(6); revoked_at NULL; rotated_at NULL.
--   UQ(sid_hash); index(expires_at), (user_id, revoked_at).
--   Dictionary: payload là BLOB. Cookie chỉ giữ secret session ngẫu nhiên.
--   sid_hash là BINARY(32) — sha256 size cố định. expires_at NOT NULL.
CREATE TABLE IF NOT EXISTS user_sessions (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    sid_hash    BINARY(32)      NOT NULL,
    user_id     BIGINT UNSIGNED NULL DEFAULT NULL,
    payload     BLOB            NULL,
    expires_at  DATETIME(6)     NOT NULL,
    revoked_at  DATETIME(6)     NULL DEFAULT NULL,
    rotated_at  DATETIME(6)     NULL DEFAULT NULL,
    created_at  DATETIME(6)     NULL DEFAULT NULL,
    updated_at  DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_user_sessions_sid_hash (sid_hash),
    KEY idx_user_sessions_expires_at (expires_at),
    KEY idx_user_sessions_user_revoked (user_id, revoked_at),
    CONSTRAINT fk_user_sessions_user FOREIGN KEY (user_id) REFERENCES users (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 10. seats ==========================================================
-- Mô tả: id PK; room_id FK rooms; seat_type_id FK seat_types;
--   code VARCHAR(16); row_label VARCHAR(8); row_index, col_index SMALLINT;
--   is_active.
--   UQ(room_id,code), UQ(room_id,row_index,col_index), UQ(id,room_id) — chú ý
--   UQ(id,room_id) chính là PK với id là PK toàn cục (id là PK, room_id đã
--   có index nhờ FK); dictionary mục 3 ghi "UQ(id,room_id)" có lẽ muốn ý
--   "khóa chính gồm id+room_id" (chống đại diện ghế ở nhiều phòng với cùng
--   id). Tuy nhiên id là AUTO_INCREMENT duy nhất — không cần thêm UQ.
--   Trao đổi: tạo UQ(id,room_id) là dư thừa nhưng tôn trọng dictionary.
--   row_index/col_index > 0 (CHECK).
CREATE TABLE IF NOT EXISTS seats (
    id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    room_id         BIGINT UNSIGNED NOT NULL,
    seat_type_id    BIGINT UNSIGNED NOT NULL,
    code            VARCHAR(16)     NOT NULL,
    row_label       VARCHAR(8)      NOT NULL,
    row_index       SMALLINT UNSIGNED NOT NULL,
    col_index       SMALLINT UNSIGNED NOT NULL,
    is_active       TINYINT(1)      NOT NULL DEFAULT 1,
    created_at      DATETIME(6)     NULL DEFAULT NULL,
    updated_at      DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_seats_room_code (room_id, code),
    UNIQUE KEY uq_seats_room_row_col (room_id, row_index, col_index),
    UNIQUE KEY uq_seats_id_room (id, room_id),
    KEY idx_seats_room_active (room_id, is_active),
    KEY idx_seats_seat_type (seat_type_id),
    CONSTRAINT fk_seats_room FOREIGN KEY (room_id) REFERENCES rooms (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_seats_seat_type FOREIGN KEY (seat_type_id) REFERENCES seat_types (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_seats_coords CHECK (row_index > 0 AND col_index > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- 11. movie_genres ===================================================
-- Mô tả: movie_id FK movies; genre_id FK genres; PK(movie_id,genre_id).
CREATE TABLE IF NOT EXISTS movie_genres (
    movie_id    BIGINT UNSIGNED NOT NULL,
    genre_id    BIGINT UNSIGNED NOT NULL,
    created_at  DATETIME(6)     NULL DEFAULT NULL,
    PRIMARY KEY (movie_id, genre_id),
    KEY idx_movie_genres_genre (genre_id),
    CONSTRAINT fk_movie_genres_movie FOREIGN KEY (movie_id) REFERENCES movies (id)
        ON DELETE CASCADE ON UPDATE RESTRICT,
    CONSTRAINT fk_movie_genres_genre FOREIGN KEY (genre_id) REFERENCES genres (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
