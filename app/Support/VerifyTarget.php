<?php

declare(strict_types=1);

namespace App\Support;

/** Danh tính DB mà `scripts/verify_run.sh` được phép migrate và seed. */
final class VerifyTarget
{
    // Chỉ đọc; chạy trên kết nối ghi của Laravel, tức đúng đích của `artisan migrate` và `db:seed`.
    public const QUERY = 'SELECT DATABASE() AS database_name, CURRENT_USER() AS account, '
        . 'VERSION() AS version, @@server_uuid AS server_uuid';

    private const DATABASE = 'cinema_booking_test';
    private const ACCOUNT = 'cinema_app@%';
    private const VERSION = '8.4.11';

    /**
     * @param array<string, mixed> $identity một hàng của `QUERY`
     * @return string|null lý do từ chối; null khi đúng đích
     */
    public static function mismatch(array $identity, string $serverUuid): ?string
    {
        if (($identity['database_name'] ?? null) !== self::DATABASE) {
            return 'Connected database identity does not match ' . self::DATABASE . '.';
        }
        if (($identity['account'] ?? null) !== self::ACCOUNT) {
            return 'Authenticated database account does not match ' . self::ACCOUNT . '.';
        }
        if (($identity['version'] ?? null) !== self::VERSION) {
            return 'Database server version does not match ' . self::VERSION . '.';
        }
        if ($serverUuid === '' || ($identity['server_uuid'] ?? null) !== $serverUuid) {
            return 'Database server UUID does not match CINEMA_VERIFY_SERVER_UUID.';
        }

        return null;
    }
}
