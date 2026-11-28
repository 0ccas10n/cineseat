<?php

declare(strict_types=1);

namespace App\Database;

use RuntimeException;

final class LegacyBaseline
{
    public const MARKER = '2026_11_24_000000_legacy_baseline_001_009';

    private const VERSIONS = [
        '2026_10_17_001_init_identity_catalog',
        '2026_10_18_002_scheduling_inventory',
        '2026_10_18_003_holds_bookings_concessions',
        '2026_10_19_004_payments_tickets_operations',
        '2026_10_20_005_auth_rate_limits',
        '2026_10_23_006_showtime_seats_row_index_snapshot',
        '2026_11_03_007_seat_holds_active_session',
        '2026_11_04_008_idempotency_lease_token',
        '2026_11_16_009_payment_provider_fake',
    ];

    /** @return array<string, string> */
    public static function expectedVersions(string $dir): array
    {
        $files = scandir($dir);
        if ($files === false) {
            throw new RuntimeException('Cannot list legacy migration files.');
        }

        $versions = [];
        foreach ($files as $file) {
            // Mẫu version và checksum của công cụ migrate cũ đã ghi vào `schema_migrations`.
            if (preg_match('/^(\d{4}(?:_\d{2}){2}_\d{3}_[a-z0-9_]+)\.up\.sql$/', $file, $match) !== 1) {
                continue;
            }

            $checksum = hash_file('sha256', $dir . DIRECTORY_SEPARATOR . $file);
            if ($checksum === false) {
                throw new RuntimeException("Cannot calculate checksum for legacy migration {$match[1]}.");
            }
            $versions[$match[1]] = $checksum;
        }

        if (array_keys($versions) !== self::VERSIONS) {
            throw new RuntimeException('Legacy migration files incomplete: expected the fixed versions 001 through 009.');
        }

        return $versions;
    }

    /**
     * @param array<string, string> $expected
     * @param array<string, string> $applied
     */
    public static function mismatch(array $expected, array $applied): ?string
    {
        foreach ($expected as $version => $checksum) {
            if (!array_key_exists($version, $applied)) {
                return "Missing legacy migration: {$version}.";
            }
            if ($applied[$version] !== $checksum) {
                return "Legacy migration checksum mismatch: {$version}.";
            }
        }

        $extra = array_diff_key($applied, $expected);

        return $extra === [] ? null : 'Unexpected legacy migration: ' . array_key_first($extra) . '.';
    }
}
