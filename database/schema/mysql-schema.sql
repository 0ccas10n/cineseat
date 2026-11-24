/*M!999999\- enable the sandbox mode */ 
/*!40103 SET @OLD_TIME_ZONE=@@TIME_ZONE */;
/*!40103 SET TIME_ZONE='+00:00' */;
/*!40014 SET @OLD_UNIQUE_CHECKS=@@UNIQUE_CHECKS, UNIQUE_CHECKS=0 */;
/*!40014 SET @OLD_FOREIGN_KEY_CHECKS=@@FOREIGN_KEY_CHECKS, FOREIGN_KEY_CHECKS=0 */;
/*!40101 SET @OLD_SQL_MODE=@@SQL_MODE, SQL_MODE='NO_AUTO_VALUE_ON_ZERO' */;
/*M!100616 SET @OLD_NOTE_VERBOSITY=@@NOTE_VERBOSITY, NOTE_VERBOSITY=0 */;
DROP TABLE IF EXISTS `audit_logs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `audit_logs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `actor_user_id` bigint unsigned DEFAULT NULL,
  `actor_kind` varchar(16) NOT NULL,
  `action` varchar(64) NOT NULL,
  `entity_type` varchar(64) NOT NULL,
  `entity_id` bigint unsigned NOT NULL,
  `before_safe` json DEFAULT NULL,
  `after_safe` json DEFAULT NULL,
  `request_id` varchar(64) DEFAULT NULL,
  `ip_truncated` varchar(45) DEFAULT NULL,
  `created_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_audit_logs_entity` (`entity_type`,`entity_id`,`created_at`),
  KEY `idx_audit_logs_actor_created` (`actor_user_id`,`created_at`),
  CONSTRAINT `fk_audit_logs_actor` FOREIGN KEY (`actor_user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `ck_audit_logs_actor_kind` CHECK ((`actor_kind` in (_utf8mb4'guest',_utf8mb4'user',_utf8mb4'staff',_utf8mb4'system')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `auth_rate_limits`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `auth_rate_limits` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `action` varchar(16) NOT NULL COMMENT 'login|register',
  `scope` varchar(16) NOT NULL COMMENT 'session|ip|email_ip',
  `scope_key` varchar(128) NOT NULL COMMENT 'session id|string IP|hex64 hash',
  `window_start` datetime(6) NOT NULL COMMENT 'UTC, đầu window',
  `count` int unsigned NOT NULL DEFAULT '0',
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_auth_rate_limits_window` (`action`,`scope`,`scope_key`,`window_start`),
  KEY `idx_auth_rate_limits_window_start` (`window_start`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `booking_access_tokens`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `booking_access_tokens` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` bigint unsigned NOT NULL,
  `token_hash` binary(32) NOT NULL,
  `purpose` varchar(32) NOT NULL DEFAULT 'view_booking',
  `expires_at` datetime(6) NOT NULL,
  `revoked_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_booking_access_tokens_token_hash` (`token_hash`),
  KEY `idx_booking_access_tokens_booking_purpose` (`booking_id`,`purpose`),
  CONSTRAINT `fk_booking_access_tokens_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`) ON DELETE CASCADE ON UPDATE RESTRICT,
  CONSTRAINT `ck_booking_access_tokens_purpose` CHECK ((`purpose` = _utf8mb4'view_booking'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `booking_concessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `booking_concessions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` bigint unsigned NOT NULL,
  `concession_id` bigint unsigned NOT NULL,
  `sku_snapshot` varchar(64) NOT NULL,
  `name_snapshot` varchar(150) NOT NULL,
  `quantity` int NOT NULL,
  `unit_price_vnd` bigint NOT NULL,
  `line_total_vnd` bigint NOT NULL,
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_booking_concessions_booking_concession` (`booking_id`,`concession_id`),
  KEY `fk_booking_concessions_concession` (`concession_id`),
  CONSTRAINT `fk_booking_concessions_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_booking_concessions_concession` FOREIGN KEY (`concession_id`) REFERENCES `concessions` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_booking_concessions_line_eq_qty_unit` CHECK ((`line_total_vnd` = (`quantity` * `unit_price_vnd`))),
  CONSTRAINT `ck_booking_concessions_line_nonneg` CHECK ((`line_total_vnd` >= 0)),
  CONSTRAINT `ck_booking_concessions_quantity_range` CHECK ((`quantity` between 1 and 20))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `booking_items`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `booking_items` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `booking_id` bigint unsigned NOT NULL,
  `showtime_id` bigint unsigned NOT NULL,
  `seat_id` bigint unsigned NOT NULL,
  `seat_code_snapshot` varchar(16) NOT NULL,
  `seat_type_snapshot` varchar(50) NOT NULL,
  `ticket_type_snapshot` varchar(50) NOT NULL DEFAULT 'standard',
  `unit_price_vnd` bigint NOT NULL,
  `discount_vnd` bigint NOT NULL DEFAULT '0',
  `final_price_vnd` bigint NOT NULL,
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_booking_items_booking_seat` (`booking_id`,`seat_id`),
  UNIQUE KEY `uq_booking_items_id_booking_showtime_seat` (`id`,`booking_id`,`showtime_id`,`seat_id`),
  KEY `fk_booking_items_booking_showtime` (`booking_id`,`showtime_id`),
  KEY `fk_booking_items_showtime_seat` (`showtime_id`,`seat_id`),
  CONSTRAINT `fk_booking_items_booking_showtime` FOREIGN KEY (`booking_id`, `showtime_id`) REFERENCES `bookings` (`id`, `showtime_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_booking_items_showtime_seat` FOREIGN KEY (`showtime_id`, `seat_id`) REFERENCES `showtime_seats` (`showtime_id`, `seat_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_booking_items_final_eq_unit_minus_discount` CHECK ((`final_price_vnd` = (`unit_price_vnd` - `discount_vnd`))),
  CONSTRAINT `ck_booking_items_final_nonneg` CHECK ((`final_price_vnd` >= 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `bookings`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `bookings` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `public_code` varchar(48) NOT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `session_id` bigint unsigned DEFAULT NULL,
  `showtime_id` bigint unsigned NOT NULL,
  `hold_id` bigint unsigned DEFAULT NULL,
  `customer_name` varchar(150) NOT NULL,
  `customer_email` varchar(254) NOT NULL,
  `customer_phone` varchar(20) DEFAULT NULL,
  `subtotal_vnd` bigint NOT NULL,
  `discount_vnd` bigint NOT NULL DEFAULT '0',
  `total_vnd` bigint NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'VND',
  `status` varchar(16) NOT NULL DEFAULT 'pending_payment',
  `expires_at` datetime(6) NOT NULL,
  `confirmed_at` datetime(6) DEFAULT NULL,
  `confirmed_payment_id` bigint unsigned DEFAULT NULL,
  `version` bigint NOT NULL DEFAULT '1',
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_bookings_public_code` (`public_code`),
  UNIQUE KEY `uq_bookings_id_showtime` (`id`,`showtime_id`),
  UNIQUE KEY `uq_bookings_hold_id` (`hold_id`),
  KEY `idx_bookings_user_created` (`user_id`,`created_at`),
  KEY `idx_bookings_status_expires` (`status`,`expires_at`),
  KEY `fk_bookings_session` (`session_id`),
  KEY `fk_bookings_showtime` (`showtime_id`),
  KEY `fk_bookings_confirmed_payment` (`confirmed_payment_id`,`id`),
  CONSTRAINT `fk_bookings_confirmed_payment` FOREIGN KEY (`confirmed_payment_id`, `id`) REFERENCES `payment_transactions` (`id`, `booking_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_bookings_hold` FOREIGN KEY (`hold_id`) REFERENCES `seat_holds` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_bookings_session` FOREIGN KEY (`session_id`) REFERENCES `user_sessions` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_bookings_showtime` FOREIGN KEY (`showtime_id`) REFERENCES `showtimes` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_bookings_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_bookings_confirmed_payment_required` CHECK ((((`status` = _utf8mb4'confirmed') and (`confirmed_payment_id` is not null)) or ((`status` <> _utf8mb4'confirmed') and (`confirmed_payment_id` is null)))),
  CONSTRAINT `ck_bookings_currency_vnd` CHECK ((`currency` = _utf8mb4'VND')),
  CONSTRAINT `ck_bookings_status` CHECK ((`status` in (_utf8mb4'pending_payment',_utf8mb4'confirmed',_utf8mb4'expired',_utf8mb4'cancelled'))),
  CONSTRAINT `ck_bookings_total_eq_subtotal_minus_discount` CHECK ((`total_vnd` = (`subtotal_vnd` - `discount_vnd`))),
  CONSTRAINT `ck_bookings_total_nonneg` CHECK ((`total_vnd` >= 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `cache`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `cache` (
  `key` varchar(255) NOT NULL,
  `value` mediumtext NOT NULL,
  `expiration` bigint NOT NULL,
  PRIMARY KEY (`key`),
  KEY `cache_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `cache_locks`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `cache_locks` (
  `key` varchar(255) NOT NULL,
  `owner` varchar(255) NOT NULL,
  `expiration` bigint NOT NULL,
  PRIMARY KEY (`key`),
  KEY `cache_locks_expiration_index` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `cinemas`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `cinemas` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(32) NOT NULL,
  `name` varchar(150) NOT NULL,
  `address` varchar(500) NOT NULL,
  `timezone` varchar(64) NOT NULL DEFAULT 'Asia/Ho_Chi_Minh',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cinemas_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `concessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `concessions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `sku` varchar(64) NOT NULL,
  `name` varchar(150) NOT NULL,
  `price_vnd` bigint NOT NULL,
  `image_path` varchar(500) DEFAULT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_concessions_sku` (`sku`),
  CONSTRAINT `ck_concessions_price_nonneg` CHECK ((`price_vnd` >= 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `failed_jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `failed_jobs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `uuid` varchar(255) NOT NULL,
  `connection` varchar(255) NOT NULL,
  `queue` varchar(255) NOT NULL,
  `payload` longtext NOT NULL,
  `exception` longtext NOT NULL,
  `failed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `failed_jobs_uuid_unique` (`uuid`),
  KEY `failed_jobs_connection_queue_failed_at_index` (`connection`,`queue`,`failed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `genres`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `genres` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tmdb_id` int DEFAULT NULL,
  `name` varchar(80) NOT NULL,
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_genres_tmdb_id` (`tmdb_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `idempotency_keys`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `idempotency_keys` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `actor_scope_hash` binary(32) NOT NULL,
  `route` varchar(100) NOT NULL,
  `key_hash` binary(32) NOT NULL,
  `request_hash` binary(32) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'processing',
  `resource_type` varchar(64) DEFAULT NULL,
  `resource_id` bigint unsigned DEFAULT NULL,
  `lease_until` datetime(6) DEFAULT NULL,
  `lease_token` binary(16) DEFAULT NULL COMMENT 'fencing token của lease hiện tại; đổi mỗi lần claim/takeover, NULL khi completed/failed',
  `expires_at` datetime(6) NOT NULL,
  `http_status` int DEFAULT NULL,
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_idempotency_keys_actor_route_key` (`actor_scope_hash`,`route`,`key_hash`),
  KEY `idx_idempotency_keys_route_expires` (`route`,`expires_at`),
  CONSTRAINT `ck_idempotency_keys_http_status` CHECK (((`http_status` is null) or ((`http_status` >= 100) and (`http_status` < 600)))),
  CONSTRAINT `ck_idempotency_keys_status` CHECK ((`status` in (_utf8mb4'processing',_utf8mb4'completed',_utf8mb4'failed')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `job_batches`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `job_batches` (
  `id` varchar(255) NOT NULL,
  `name` varchar(255) NOT NULL,
  `total_jobs` int NOT NULL,
  `pending_jobs` int NOT NULL,
  `failed_jobs` int NOT NULL,
  `failed_job_ids` longtext NOT NULL,
  `options` mediumtext,
  `cancelled_at` int DEFAULT NULL,
  `created_at` int NOT NULL,
  `finished_at` int DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `jobs`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `jobs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `queue` varchar(255) NOT NULL,
  `payload` longtext NOT NULL,
  `attempts` smallint unsigned NOT NULL,
  `reserved_at` int unsigned DEFAULT NULL,
  `available_at` int unsigned NOT NULL,
  `created_at` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `jobs_queue_index` (`queue`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `migrations` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) NOT NULL,
  `batch` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `movie_genres`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `movie_genres` (
  `movie_id` bigint unsigned NOT NULL,
  `genre_id` bigint unsigned NOT NULL,
  `created_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`movie_id`,`genre_id`),
  KEY `idx_movie_genres_genre` (`genre_id`),
  CONSTRAINT `fk_movie_genres_genre` FOREIGN KEY (`genre_id`) REFERENCES `genres` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_movie_genres_movie` FOREIGN KEY (`movie_id`) REFERENCES `movies` (`id`) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `movies`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `movies` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tmdb_id` int DEFAULT NULL,
  `slug` varchar(200) NOT NULL,
  `title` varchar(255) NOT NULL,
  `original_title` varchar(255) DEFAULT NULL,
  `overview` text,
  `duration_minutes` smallint unsigned NOT NULL,
  `release_date` date DEFAULT NULL,
  `age_rating` varchar(16) DEFAULT NULL,
  `poster_path` varchar(500) DEFAULT NULL,
  `backdrop_path` varchar(500) DEFAULT NULL,
  `trailer_key` varchar(100) DEFAULT NULL,
  `metadata_locale` varchar(10) DEFAULT NULL,
  `metadata_synced_at` datetime(6) DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'draft',
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_movies_slug` (`slug`),
  UNIQUE KEY `uq_movies_tmdb_id` (`tmdb_id`),
  KEY `idx_movies_status_release` (`status`,`release_date`),
  CONSTRAINT `ck_movies_duration` CHECK ((`duration_minutes` > 0)),
  CONSTRAINT `ck_movies_status` CHECK ((`status` in (_utf8mb4'draft',_utf8mb4'published',_utf8mb4'archived')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `outbox_messages`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `outbox_messages` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `event_type` varchar(64) NOT NULL,
  `aggregate_type` varchar(64) NOT NULL,
  `aggregate_id` bigint unsigned NOT NULL,
  `dedupe_key` varchar(128) NOT NULL,
  `payload_ciphertext` blob NOT NULL,
  `key_id` varchar(64) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `attempts` int NOT NULL DEFAULT '0',
  `available_at` datetime(6) NOT NULL,
  `locked_until` datetime(6) DEFAULT NULL,
  `locked_by` varchar(64) DEFAULT NULL,
  `provider_message_id` varchar(128) DEFAULT NULL,
  `last_error` text,
  `created_at` datetime(6) NOT NULL,
  `sent_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_outbox_messages_dedupe_key` (`dedupe_key`),
  KEY `idx_outbox_messages_status_available` (`status`,`available_at`),
  KEY `idx_outbox_messages_status_locked` (`status`,`locked_until`),
  CONSTRAINT `ck_outbox_messages_attempts_nonneg` CHECK ((`attempts` >= 0)),
  CONSTRAINT `ck_outbox_messages_status` CHECK ((`status` in (_utf8mb4'pending',_utf8mb4'processing',_utf8mb4'sent',_utf8mb4'dead')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `payment_notifications`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `payment_notifications` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `provider` varchar(16) NOT NULL,
  `event_key` binary(32) NOT NULL,
  `merchant_ref` varchar(64) NOT NULL,
  `transaction_id` bigint unsigned DEFAULT NULL,
  `source` varchar(8) NOT NULL,
  `observed_amount_vnd` bigint DEFAULT NULL,
  `signature_valid` tinyint(1) NOT NULL,
  `payload_hash` binary(32) NOT NULL,
  `safe_payload` json NOT NULL,
  `received_at` datetime(6) NOT NULL,
  `processed_at` datetime(6) DEFAULT NULL,
  `result_code` varchar(64) DEFAULT NULL,
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payment_notifications_provider_event` (`provider`,`event_key`),
  KEY `idx_payment_notifications_tx_received` (`transaction_id`,`received_at`),
  CONSTRAINT `fk_payment_notifications_tx` FOREIGN KEY (`transaction_id`) REFERENCES `payment_transactions` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_payment_notifications_source` CHECK ((`source` in (_utf8mb4'ipn',_utf8mb4'query')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `payment_reviews`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `payment_reviews` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `transaction_id` bigint unsigned NOT NULL,
  `reason` varchar(32) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'open',
  `resolution_code` varchar(64) DEFAULT NULL,
  `action_reference` varchar(128) DEFAULT NULL,
  `notes` text,
  `resolved_by` bigint unsigned DEFAULT NULL,
  `resolved_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payment_reviews_tx_reason` (`transaction_id`,`reason`),
  KEY `idx_payment_reviews_status_created` (`status`,`created_at`),
  KEY `fk_payment_reviews_resolver` (`resolved_by`),
  CONSTRAINT `fk_payment_reviews_resolver` FOREIGN KEY (`resolved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_payment_reviews_tx` FOREIGN KEY (`transaction_id`) REFERENCES `payment_transactions` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_payment_reviews_reason` CHECK ((`reason` in (_utf8mb4'late_capture',_utf8mb4'duplicate_capture',_utf8mb4'amount_mismatch',_utf8mb4'unknown_outcome'))),
  CONSTRAINT `ck_payment_reviews_status` CHECK ((`status` in (_utf8mb4'open',_utf8mb4'investigating',_utf8mb4'refund_required',_utf8mb4'resolved')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `payment_transactions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `payment_transactions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `public_code` varchar(48) NOT NULL,
  `booking_id` bigint unsigned NOT NULL,
  `provider` varchar(16) NOT NULL,
  `merchant_account_code` varchar(64) NOT NULL,
  `protocol_version` varchar(16) NOT NULL,
  `merchant_ref` varchar(64) NOT NULL,
  `gateway_transaction_id` varchar(64) DEFAULT NULL,
  `amount_vnd` bigint NOT NULL,
  `captured_amount_vnd` bigint DEFAULT NULL,
  `currency` char(3) NOT NULL DEFAULT 'VND',
  `status` varchar(16) NOT NULL DEFAULT 'pending',
  `gateway_expires_at` datetime(6) DEFAULT NULL,
  `local_closed_at` datetime(6) DEFAULT NULL,
  `request_id` varchar(64) NOT NULL,
  `provider_created_at` datetime(6) DEFAULT NULL,
  `provider_created_at_raw` varchar(64) DEFAULT NULL,
  `payment_url_ciphertext` blob,
  `encryption_key_id` varchar(64) NOT NULL,
  `provider_paid_at` datetime(6) DEFAULT NULL,
  `captured_observed_at` datetime(6) DEFAULT NULL,
  `last_queried_at` datetime(6) DEFAULT NULL,
  `next_reconcile_at` datetime(6) DEFAULT NULL,
  `reconciliation_state` varchar(16) NOT NULL DEFAULT 'pending',
  `reconcile_locked_until` datetime(6) DEFAULT NULL,
  `reconcile_locked_by` varchar(64) DEFAULT NULL,
  `failure_code` varchar(64) DEFAULT NULL,
  `version` bigint NOT NULL DEFAULT '1',
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  `active_booking_id` bigint unsigned GENERATED ALWAYS AS (if((`status` in (_utf8mb4'creating',_utf8mb4'pending',_utf8mb4'unknown')),`booking_id`,NULL)) STORED COMMENT 'booking_id khi attempt creating/pending/unknown, NULL khi khac; phuc vu UQ mot attempt dang xu ly/booking',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_payment_transactions_public_code` (`public_code`),
  UNIQUE KEY `uq_payment_transactions_provider_merchant_ref` (`provider`,`merchant_account_code`,`merchant_ref`),
  UNIQUE KEY `uq_payment_transactions_request_id` (`request_id`),
  UNIQUE KEY `uq_payment_transactions_id_booking` (`id`,`booking_id`),
  UNIQUE KEY `uq_payment_transactions_provider_gateway_tx` (`provider`,`merchant_account_code`,`gateway_transaction_id`),
  UNIQUE KEY `uq_payment_transactions_active_booking` (`active_booking_id`),
  KEY `idx_payment_transactions_booking_created` (`booking_id`,`created_at`),
  KEY `idx_payment_transactions_recon_next` (`reconciliation_state`,`next_reconcile_at`),
  CONSTRAINT `fk_payment_transactions_booking` FOREIGN KEY (`booking_id`) REFERENCES `bookings` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_payment_transactions_amount_positive` CHECK ((`amount_vnd` > 0)),
  CONSTRAINT `ck_payment_transactions_captured_positive_or_null` CHECK (((`captured_amount_vnd` is null) or (`captured_amount_vnd` > 0))),
  CONSTRAINT `ck_payment_transactions_currency_vnd` CHECK ((`currency` = _utf8mb4'VND')),
  CONSTRAINT `ck_payment_transactions_failed_or_expired_no_captured` CHECK (((`status` not in (_utf8mb4'failed',_utf8mb4'expired')) or (`captured_amount_vnd` is null))),
  CONSTRAINT `ck_payment_transactions_provider` CHECK ((`provider` in (_utf8mb4'momo',_utf8mb4'vnpay',_utf8mb4'fake'))),
  CONSTRAINT `ck_payment_transactions_recon_state` CHECK ((`reconciliation_state` in (_utf8mb4'pending',_utf8mb4'settled',_utf8mb4'manual_review'))),
  CONSTRAINT `ck_payment_transactions_status` CHECK ((`status` in (_utf8mb4'creating',_utf8mb4'pending',_utf8mb4'unknown',_utf8mb4'succeeded',_utf8mb4'failed',_utf8mb4'expired'))),
  CONSTRAINT `ck_payment_transactions_succeeded_requires_captured` CHECK (((`status` <> _utf8mb4'succeeded') or (`captured_amount_vnd` is not null)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `price_rules`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `price_rules` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `cinema_id` bigint unsigned NOT NULL,
  `seat_type_id` bigint unsigned NOT NULL,
  `format` varchar(20) NOT NULL DEFAULT '2D',
  `valid_from` datetime(6) DEFAULT NULL,
  `valid_until` datetime(6) DEFAULT NULL,
  `weekday_mask` smallint unsigned DEFAULT NULL,
  `local_start_time` time DEFAULT NULL,
  `local_end_time` time DEFAULT NULL,
  `price_vnd` bigint NOT NULL,
  `priority` int NOT NULL DEFAULT '0',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_price_rules_cinema_active_window` (`cinema_id`,`is_active`,`valid_from`,`valid_until`),
  KEY `fk_price_rules_seat_type` (`seat_type_id`),
  CONSTRAINT `fk_price_rules_cinema` FOREIGN KEY (`cinema_id`) REFERENCES `cinemas` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_price_rules_seat_type` FOREIGN KEY (`seat_type_id`) REFERENCES `seat_types` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_price_rules_price_nonneg` CHECK ((`price_vnd` >= 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `refunds`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `refunds` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `public_code` varchar(48) NOT NULL,
  `transaction_id` bigint unsigned NOT NULL,
  `review_id` bigint unsigned DEFAULT NULL,
  `amount_vnd` bigint NOT NULL,
  `currency` char(3) NOT NULL DEFAULT 'VND',
  `refund_ref` varchar(64) NOT NULL,
  `provider` varchar(16) NOT NULL,
  `merchant_account_code` varchar(64) NOT NULL,
  `provider_refund_id` varchar(64) DEFAULT NULL,
  `execution_mode` varchar(16) NOT NULL DEFAULT 'manual',
  `reason` varchar(255) NOT NULL,
  `status` varchar(20) NOT NULL DEFAULT 'requested',
  `requested_by` bigint unsigned DEFAULT NULL,
  `approved_by` bigint unsigned DEFAULT NULL,
  `executed_by` bigint unsigned DEFAULT NULL,
  `evidence_reference` varchar(255) DEFAULT NULL,
  `provider_result_code` varchar(64) DEFAULT NULL,
  `provider_refunded_at` datetime(6) DEFAULT NULL,
  `confirmed_at` datetime(6) DEFAULT NULL,
  `lease_until` datetime(6) DEFAULT NULL,
  `next_check_at` datetime(6) DEFAULT NULL,
  `version` bigint NOT NULL DEFAULT '1',
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_refunds_public_code` (`public_code`),
  UNIQUE KEY `uq_refunds_refund_ref` (`refund_ref`),
  UNIQUE KEY `uq_refunds_provider_merchant_refund` (`provider`,`merchant_account_code`,`provider_refund_id`),
  KEY `idx_refunds_tx_status` (`transaction_id`,`status`),
  KEY `idx_refunds_status_next` (`status`,`next_check_at`),
  KEY `fk_refunds_review` (`review_id`),
  KEY `fk_refunds_requested_by` (`requested_by`),
  KEY `fk_refunds_approved_by` (`approved_by`),
  KEY `fk_refunds_executed_by` (`executed_by`),
  CONSTRAINT `fk_refunds_approved_by` FOREIGN KEY (`approved_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_refunds_executed_by` FOREIGN KEY (`executed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_refunds_requested_by` FOREIGN KEY (`requested_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_refunds_review` FOREIGN KEY (`review_id`) REFERENCES `payment_reviews` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `fk_refunds_tx` FOREIGN KEY (`transaction_id`) REFERENCES `payment_transactions` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_refunds_amount_positive` CHECK ((`amount_vnd` > 0)),
  CONSTRAINT `ck_refunds_currency_vnd` CHECK ((`currency` = _utf8mb4'VND')),
  CONSTRAINT `ck_refunds_execution_mode` CHECK ((`execution_mode` = _utf8mb4'manual')),
  CONSTRAINT `ck_refunds_provider` CHECK ((`provider` in (_utf8mb4'momo',_utf8mb4'vnpay',_utf8mb4'fake'))),
  CONSTRAINT `ck_refunds_status` CHECK ((`status` in (_utf8mb4'requested',_utf8mb4'approved',_utf8mb4'processing',_utf8mb4'unknown',_utf8mb4'succeeded',_utf8mb4'failed',_utf8mb4'rejected',_utf8mb4'cancelled')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `roles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `roles` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(32) NOT NULL,
  `name` varchar(100) NOT NULL,
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_roles_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `rooms`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `rooms` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `cinema_id` bigint unsigned NOT NULL,
  `code` varchar(32) NOT NULL,
  `name` varchar(100) NOT NULL,
  `row_count` smallint unsigned NOT NULL,
  `col_count` smallint unsigned NOT NULL,
  `layout_version` int NOT NULL DEFAULT '1',
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_rooms_cinema_code` (`cinema_id`,`code`),
  KEY `idx_rooms_cinema_active` (`cinema_id`,`is_active`),
  CONSTRAINT `fk_rooms_cinema` FOREIGN KEY (`cinema_id`) REFERENCES `cinemas` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_rooms_dims` CHECK (((`row_count` > 0) and (`col_count` > 0)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `schema_migrations`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `schema_migrations` (
  `version` varchar(64) NOT NULL,
  `applied_at` datetime(6) NOT NULL,
  `checksum` char(64) NOT NULL,
  PRIMARY KEY (`version`),
  KEY `idx_schema_migrations_applied_at` (`applied_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `seat_holds`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `seat_holds` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `public_code` varchar(48) NOT NULL,
  `session_id` bigint unsigned DEFAULT NULL,
  `showtime_id` bigint unsigned NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `expires_at` datetime(6) NOT NULL,
  `hard_expires_at` datetime(6) NOT NULL,
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  `active_session_id` bigint unsigned GENERATED ALWAYS AS (if((`status` = _utf8mb4'active'),`session_id`,NULL)) STORED COMMENT 'session_id khi hold active, NULL khi khác; phục vụ UQ một hold active/session/suất',
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_seat_holds_public_code` (`public_code`),
  UNIQUE KEY `uq_seat_holds_id_showtime` (`id`,`showtime_id`),
  UNIQUE KEY `uq_seat_holds_showtime_active_session` (`showtime_id`,`active_session_id`),
  KEY `idx_seat_holds_status_expires` (`status`,`expires_at`),
  KEY `idx_seat_holds_session_status` (`session_id`,`status`),
  CONSTRAINT `fk_seat_holds_session` FOREIGN KEY (`session_id`) REFERENCES `user_sessions` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_seat_holds_showtime` FOREIGN KEY (`showtime_id`) REFERENCES `showtimes` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_seat_holds_expires_le_hard` CHECK ((`expires_at` <= `hard_expires_at`)),
  CONSTRAINT `ck_seat_holds_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'consumed',_utf8mb4'released',_utf8mb4'expired')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `seat_types`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `seat_types` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `code` varchar(32) NOT NULL,
  `name` varchar(50) NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_seat_types_code` (`code`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `seats`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `seats` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `room_id` bigint unsigned NOT NULL,
  `seat_type_id` bigint unsigned NOT NULL,
  `code` varchar(16) NOT NULL,
  `row_label` varchar(8) NOT NULL,
  `row_index` smallint unsigned NOT NULL,
  `col_index` smallint unsigned NOT NULL,
  `is_active` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_seats_room_code` (`room_id`,`code`),
  UNIQUE KEY `uq_seats_room_row_col` (`room_id`,`row_index`,`col_index`),
  UNIQUE KEY `uq_seats_id_room` (`id`,`room_id`),
  KEY `idx_seats_room_active` (`room_id`,`is_active`),
  KEY `idx_seats_seat_type` (`seat_type_id`),
  CONSTRAINT `fk_seats_room` FOREIGN KEY (`room_id`) REFERENCES `rooms` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_seats_seat_type` FOREIGN KEY (`seat_type_id`) REFERENCES `seat_types` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_seats_coords` CHECK (((`row_index` > 0) and (`col_index` > 0)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `sessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `sessions` (
  `id` varchar(255) NOT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `ip_address` varchar(45) DEFAULT NULL,
  `user_agent` text,
  `payload` longtext NOT NULL,
  `last_activity` int NOT NULL,
  PRIMARY KEY (`id`),
  KEY `sessions_user_id_index` (`user_id`),
  KEY `sessions_last_activity_index` (`last_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `showtime_seats`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `showtime_seats` (
  `showtime_id` bigint unsigned NOT NULL,
  `seat_id` bigint unsigned NOT NULL,
  `room_id` bigint unsigned NOT NULL,
  `seat_type_id` bigint unsigned NOT NULL,
  `seat_code_snapshot` varchar(16) NOT NULL,
  `row_label_snapshot` varchar(8) NOT NULL,
  `col_index_snapshot` smallint NOT NULL,
  `seat_type_snapshot` varchar(50) NOT NULL,
  `price_vnd` bigint NOT NULL DEFAULT '0',
  `status` varchar(16) NOT NULL DEFAULT 'available',
  `hold_id` bigint unsigned DEFAULT NULL,
  `booking_id` bigint unsigned DEFAULT NULL,
  `expires_at` datetime(6) DEFAULT NULL,
  `version` bigint NOT NULL DEFAULT '1',
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  `row_index_snapshot` smallint unsigned DEFAULT NULL COMMENT 'Vị trí hàng vật lý chụp lúc tạo inventory; NULL = inventory cũ không có nguồn lịch sử',
  PRIMARY KEY (`showtime_id`,`seat_id`),
  KEY `idx_showtime_seats_status_expires` (`status`,`expires_at`),
  KEY `idx_showtime_seats_hold` (`hold_id`),
  KEY `idx_showtime_seats_booking` (`booking_id`),
  KEY `fk_showtime_seats_showtime_room` (`showtime_id`,`room_id`),
  KEY `fk_showtime_seats_seat_room` (`seat_id`,`room_id`),
  KEY `fk_showtime_seats_seat_type` (`seat_type_id`),
  KEY `fk_showtime_seats_hold` (`hold_id`,`showtime_id`),
  KEY `fk_showtime_seats_booking` (`booking_id`,`showtime_id`),
  CONSTRAINT `fk_showtime_seats_booking` FOREIGN KEY (`booking_id`, `showtime_id`) REFERENCES `bookings` (`id`, `showtime_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_showtime_seats_hold` FOREIGN KEY (`hold_id`, `showtime_id`) REFERENCES `seat_holds` (`id`, `showtime_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_showtime_seats_seat_room` FOREIGN KEY (`seat_id`, `room_id`) REFERENCES `seats` (`id`, `room_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_showtime_seats_seat_type` FOREIGN KEY (`seat_type_id`) REFERENCES `seat_types` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_showtime_seats_showtime_room` FOREIGN KEY (`showtime_id`, `room_id`) REFERENCES `showtimes` (`id`, `room_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_showtime_seats_available_nulls` CHECK ((((`status` = _utf8mb4'available') and (`hold_id` is null) and (`booking_id` is null) and (`expires_at` is null)) or (`status` <> _utf8mb4'available'))),
  CONSTRAINT `ck_showtime_seats_blocked_nulls` CHECK ((((`status` = _utf8mb4'blocked') and (`hold_id` is null) and (`booking_id` is null) and (`expires_at` is null)) or (`status` <> _utf8mb4'blocked'))),
  CONSTRAINT `ck_showtime_seats_held_nulls` CHECK ((((`status` = _utf8mb4'held') and (`hold_id` is not null) and (`booking_id` is null) and (`expires_at` is not null)) or (`status` <> _utf8mb4'held'))),
  CONSTRAINT `ck_showtime_seats_pending_nulls` CHECK ((((`status` = _utf8mb4'pending_payment') and (`hold_id` is not null) and (`booking_id` is not null) and (`expires_at` is not null)) or (`status` <> _utf8mb4'pending_payment'))),
  CONSTRAINT `ck_showtime_seats_price_nonneg` CHECK ((`price_vnd` >= 0)),
  CONSTRAINT `ck_showtime_seats_row_index_positive` CHECK (((`row_index_snapshot` is null) or (`row_index_snapshot` > 0))),
  CONSTRAINT `ck_showtime_seats_sold_nulls` CHECK ((((`status` = _utf8mb4'sold') and (`booking_id` is not null) and (`expires_at` is null)) or (`status` <> _utf8mb4'sold'))),
  CONSTRAINT `ck_showtime_seats_status` CHECK ((`status` in (_utf8mb4'available',_utf8mb4'held',_utf8mb4'pending_payment',_utf8mb4'sold',_utf8mb4'blocked')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `showtimes`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `showtimes` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `movie_id` bigint unsigned NOT NULL,
  `room_id` bigint unsigned NOT NULL,
  `starts_at` datetime(6) NOT NULL,
  `ends_at` datetime(6) NOT NULL,
  `occupied_until` datetime(6) NOT NULL,
  `sales_open_at` datetime(6) DEFAULT NULL,
  `sales_close_at` datetime(6) DEFAULT NULL,
  `movie_title_snapshot` varchar(200) NOT NULL,
  `duration_minutes_snapshot` smallint unsigned NOT NULL,
  `cleanup_minutes` smallint unsigned NOT NULL DEFAULT '30',
  `layout_version` int NOT NULL DEFAULT '1',
  `format` varchar(20) NOT NULL DEFAULT '2D',
  `language` varchar(20) NOT NULL DEFAULT 'vi',
  `status` varchar(16) NOT NULL DEFAULT 'draft',
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_showtimes_id_room` (`id`,`room_id`),
  KEY `idx_showtimes_room_window` (`room_id`,`status`,`starts_at`,`occupied_until`),
  KEY `idx_showtimes_movie_starts` (`movie_id`,`status`,`starts_at`),
  KEY `idx_showtimes_status_starts` (`status`,`starts_at`),
  CONSTRAINT `fk_showtimes_movie` FOREIGN KEY (`movie_id`) REFERENCES `movies` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_showtimes_room` FOREIGN KEY (`room_id`) REFERENCES `rooms` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `ck_showtimes_cleanup_nonneg` CHECK ((`cleanup_minutes` >= 0)),
  CONSTRAINT `ck_showtimes_duration_pos` CHECK ((`duration_minutes_snapshot` > 0)),
  CONSTRAINT `ck_showtimes_ends_le_occupied` CHECK ((`ends_at` <= `occupied_until`)),
  CONSTRAINT `ck_showtimes_sales_close_le_starts` CHECK (((`sales_close_at` is null) or (`sales_close_at` <= `starts_at`))),
  CONSTRAINT `ck_showtimes_sales_open_lt_close` CHECK (((`sales_open_at` is null) or (`sales_open_at` < `sales_close_at`))),
  CONSTRAINT `ck_showtimes_starts_lt_ends` CHECK ((`starts_at` < `ends_at`)),
  CONSTRAINT `ck_showtimes_status` CHECK ((`status` in (_utf8mb4'draft',_utf8mb4'open',_utf8mb4'closed',_utf8mb4'cancelled',_utf8mb4'completed')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `tickets`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `tickets` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `public_code` varchar(48) NOT NULL,
  `booking_item_id` bigint unsigned NOT NULL,
  `booking_id` bigint unsigned NOT NULL,
  `showtime_id` bigint unsigned NOT NULL,
  `seat_id` bigint unsigned NOT NULL,
  `qr_token_hash` binary(32) NOT NULL,
  `qr_token_ciphertext` blob NOT NULL,
  `state` varchar(20) NOT NULL DEFAULT 'issued',
  `qr_key_id` varchar(64) NOT NULL,
  `issued_at` datetime(6) NOT NULL,
  `checked_in_at` datetime(6) DEFAULT NULL,
  `checked_in_by` bigint unsigned DEFAULT NULL,
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_tickets_public_code` (`public_code`),
  UNIQUE KEY `uq_tickets_booking_item` (`booking_item_id`),
  UNIQUE KEY `uq_tickets_showtime_seat` (`showtime_id`,`seat_id`),
  UNIQUE KEY `uq_tickets_qr_token_hash` (`qr_token_hash`),
  KEY `idx_tickets_booking` (`booking_id`),
  KEY `fk_tickets_booking_item_composite` (`booking_item_id`,`booking_id`,`showtime_id`,`seat_id`),
  KEY `fk_tickets_checked_in_by` (`checked_in_by`),
  CONSTRAINT `fk_tickets_booking_item_composite` FOREIGN KEY (`booking_item_id`, `booking_id`, `showtime_id`, `seat_id`) REFERENCES `booking_items` (`id`, `booking_id`, `showtime_id`, `seat_id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_tickets_checked_in_by` FOREIGN KEY (`checked_in_by`) REFERENCES `users` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT,
  CONSTRAINT `ck_tickets_checked_in_requires_at` CHECK (((`state` <> _utf8mb4'checked_in') or (`checked_in_at` is not null))),
  CONSTRAINT `ck_tickets_state` CHECK ((`state` in (_utf8mb4'issued',_utf8mb4'checked_in',_utf8mb4'void')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `user_roles`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `user_roles` (
  `user_id` bigint unsigned NOT NULL,
  `role_id` bigint unsigned NOT NULL,
  `created_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`user_id`,`role_id`),
  KEY `idx_user_roles_role` (`role_id`),
  CONSTRAINT `fk_user_roles_role` FOREIGN KEY (`role_id`) REFERENCES `roles` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `fk_user_roles_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `user_sessions`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `user_sessions` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `sid_hash` binary(32) NOT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `payload` blob,
  `expires_at` datetime(6) NOT NULL,
  `revoked_at` datetime(6) DEFAULT NULL,
  `rotated_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_user_sessions_sid_hash` (`sid_hash`),
  KEY `idx_user_sessions_expires_at` (`expires_at`),
  KEY `idx_user_sessions_user_revoked` (`user_id`,`revoked_at`),
  CONSTRAINT `fk_user_sessions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
DROP TABLE IF EXISTS `users`;
/*!40101 SET @saved_cs_client     = @@character_set_client */;
/*!40101 SET character_set_client = utf8mb4 */;
CREATE TABLE `users` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `email` varchar(254) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `full_name` varchar(150) NOT NULL,
  `phone` varchar(20) DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'active',
  `email_verified_at` datetime(6) DEFAULT NULL,
  `created_at` datetime(6) DEFAULT NULL,
  `updated_at` datetime(6) DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_email` (`email`),
  KEY `idx_users_status` (`status`),
  CONSTRAINT `ck_users_status` CHECK ((`status` in (_utf8mb4'active',_utf8mb4'locked')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
/*!40101 SET character_set_client = @saved_cs_client */;
/*!40103 SET TIME_ZONE=@OLD_TIME_ZONE */;

/*!40101 SET SQL_MODE=@OLD_SQL_MODE */;
/*!40014 SET FOREIGN_KEY_CHECKS=@OLD_FOREIGN_KEY_CHECKS */;
/*!40014 SET UNIQUE_CHECKS=@OLD_UNIQUE_CHECKS */;
/*M!100616 SET NOTE_VERBOSITY=@OLD_NOTE_VERBOSITY */;

/*M!999999\- enable the sandbox mode */ 
SET @OLD_AUTOCOMMIT=@@AUTOCOMMIT, @@AUTOCOMMIT=0;
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (1,'2026_11_24_000000_legacy_baseline_001_009',1);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (2,'2026_11_24_000001_create_sessions_table',2);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (3,'2026_11_24_000002_create_cache_table',2);
INSERT INTO `migrations` (`id`, `migration`, `batch`) VALUES (4,'2026_11_24_000003_create_jobs_table',2);
COMMIT;
SET AUTOCOMMIT=@OLD_AUTOCOMMIT;
INSERT INTO `schema_migrations` (`version`, `applied_at`, `checksum`) VALUES ('2026_10_17_001_init_identity_catalog', '2026-11-24 14:26:53.105718', 'e52632548c156f51205d004cec233973233f7db2e5c25f2c29b600e9b6d9e415');
INSERT INTO `schema_migrations` (`version`, `applied_at`, `checksum`) VALUES ('2026_10_18_002_scheduling_inventory', '2026-11-24 14:26:53.559284', '48fc78d85818b5f0d49fea7010864b4743d06c20bad6a3cf42b315d23fe2b2bb');
INSERT INTO `schema_migrations` (`version`, `applied_at`, `checksum`) VALUES ('2026_10_18_003_holds_bookings_concessions', '2026-11-24 14:26:54.826671', 'ce1cbc21b580c842e0f24983b33f0ae3fe510e5d6f8e27dabce1a6f100f4f1f6');
INSERT INTO `schema_migrations` (`version`, `applied_at`, `checksum`) VALUES ('2026_10_19_004_payments_tickets_operations', '2026-11-24 14:26:56.430798', 'ba65ca9b0a6f226826c30dc2f5921a1910df5ad1defde0119cff1106a458eeb2');
INSERT INTO `schema_migrations` (`version`, `applied_at`, `checksum`) VALUES ('2026_10_20_005_auth_rate_limits', '2026-11-24 14:26:56.656693', 'd80b2b81b6fec0e5a3c460dd228f6a4beb724465631c65c3d10463e696a94850');
INSERT INTO `schema_migrations` (`version`, `applied_at`, `checksum`) VALUES ('2026_10_23_006_showtime_seats_row_index_snapshot', '2026-11-24 14:26:57.002215', '2e7d2211a26948df7165999ae443e5322165fcbd6f24368c3e339d4a0ebe44ae');
INSERT INTO `schema_migrations` (`version`, `applied_at`, `checksum`) VALUES ('2026_11_03_007_seat_holds_active_session', '2026-11-24 14:26:57.308380', '85e9e5f637a4bf946284acc228c0c0e10ceb6e84643957c624cfb6bc4bd11de2');
INSERT INTO `schema_migrations` (`version`, `applied_at`, `checksum`) VALUES ('2026_11_04_008_idempotency_lease_token', '2026-11-24 14:26:57.507579', 'b40afe63da42694ccbdb389dc3e2d214ca757f70ded1e47e733e371d9e4ca9f2');
INSERT INTO `schema_migrations` (`version`, `applied_at`, `checksum`) VALUES ('2026_11_16_009_payment_provider_fake', '2026-11-24 14:26:58.548817', '421af7a0cdf03b1ae3f80516b42d45489773a07de7760f6746f035cb6696c44f');
