<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Xóa ba bảng không còn code nào đọc/ghi: auth_rate_limits (thay bằng RateLimiter của Laravel trên `cache`),
// outbox_messages (thay bằng hàng đợi `jobs`), job_batches (stub Laravel, dự án không dùng Bus::batch).
// down() tạo lại bảng rỗng đúng DDL cũ; dữ liệu đã xóa không khôi phục được.
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('auth_rate_limits');
        Schema::dropIfExists('outbox_messages');
        Schema::dropIfExists('job_batches');
    }

    public function down(): void
    {
        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS auth_rate_limits (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                action VARCHAR(16) NOT NULL COMMENT 'login|register',
                scope VARCHAR(16) NOT NULL COMMENT 'session|ip|email_ip',
                scope_key VARCHAR(128) NOT NULL COMMENT 'session id|string IP|hex64 hash',
                window_start DATETIME(6) NOT NULL COMMENT 'UTC, đầu window',
                count INT UNSIGNED NOT NULL DEFAULT 0,
                created_at DATETIME(6) NULL,
                updated_at DATETIME(6) NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_auth_rate_limits_window (action, scope, scope_key, window_start),
                KEY idx_auth_rate_limits_window_start (window_start)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        DB::statement(<<<'SQL'
            CREATE TABLE IF NOT EXISTS outbox_messages (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                event_type VARCHAR(64) NOT NULL,
                aggregate_type VARCHAR(64) NOT NULL,
                aggregate_id BIGINT UNSIGNED NOT NULL,
                dedupe_key VARCHAR(128) NOT NULL,
                payload_ciphertext BLOB NOT NULL,
                key_id VARCHAR(64) NOT NULL,
                status VARCHAR(16) NOT NULL DEFAULT 'pending',
                attempts INT NOT NULL DEFAULT 0,
                available_at DATETIME(6) NOT NULL,
                locked_until DATETIME(6) NULL,
                locked_by VARCHAR(64) NULL,
                provider_message_id VARCHAR(128) NULL,
                last_error TEXT NULL,
                created_at DATETIME(6) NOT NULL,
                sent_at DATETIME(6) NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_outbox_messages_dedupe_key (dedupe_key),
                KEY idx_outbox_messages_status_available (status, available_at),
                KEY idx_outbox_messages_status_locked (status, locked_until),
                CONSTRAINT ck_outbox_messages_attempts_nonneg CHECK (attempts >= 0),
                CONSTRAINT ck_outbox_messages_status CHECK (status IN ('pending', 'processing', 'sent', 'dead'))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci
            SQL);

        if (!Schema::hasTable('job_batches')) {
            // Cùng cột với batches.stub trong 2026_11_24_000003_create_jobs_table.
            Schema::create('job_batches', function (Blueprint $table) {
                $table->string('id')->primary();
                $table->string('name');
                $table->integer('total_jobs');
                $table->integer('pending_jobs');
                $table->integer('failed_jobs');
                $table->longText('failed_job_ids');
                $table->mediumText('options')->nullable();
                $table->integer('cancelled_at')->nullable();
                $table->integer('created_at');
                $table->integer('finished_at')->nullable();
            });
        }
    }
};
