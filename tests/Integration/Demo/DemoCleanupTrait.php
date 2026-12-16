<?php

declare(strict_types=1);

namespace App\Tests\Integration\Demo;

use App\Services\Demo\DemoDataSeeder;
use Illuminate\Support\Facades\DB;

/**
 * Dọn dữ liệu demo do test tạo, theo khóa tự nhiên (rạp `DEMO-*`, email `@demo.test`, phim và combo demo), và
 * so số dòng mọi bảng với trước test. Chỉ dùng trên DB verify.
 */
trait DemoCleanupTrait
{
    /** Chỉ true sau khi setUp xác minh DB verify và không có dữ liệu demo sẵn: setUp bị từ chối thì tearDown không được dọn. */
    private bool $demoPurgeAllowed = false;

    private function demoRowCount(): int
    {
        return $this->scalar("SELECT (SELECT COUNT(*) FROM users WHERE email LIKE '%@demo.test') + (SELECT COUNT(*) FROM cinemas WHERE code LIKE 'DEMO-%') + (SELECT COUNT(*) FROM movies WHERE title IN (" . $this->quoted(array_column(DemoDataSeeder::MOVIES, 0)) . ")) + (SELECT COUNT(*) FROM concessions WHERE sku LIKE 'DEMO-%')");
    }

    private function purgeDemoRows(): void
    {
        $db = DB::connection();
        $cinemas = "(SELECT id FROM cinemas WHERE code LIKE 'DEMO-%')";
        $rooms = "(SELECT id FROM rooms WHERE cinema_id IN {$cinemas})";
        $showtimes = "(SELECT id FROM showtimes WHERE room_id IN {$rooms})";
        $bookings = "(SELECT id FROM bookings WHERE showtime_id IN {$showtimes})";
        $transactions = "(SELECT id FROM payment_transactions WHERE booking_id IN {$bookings})";
        $users = "(SELECT id FROM users WHERE email LIKE '%@demo.test')";

        // Job thư của đơn demo nằm trong `jobs` hoặc `failed_jobs`; khớp theo bookingId trong payload đã tuần tự hóa.
        foreach ($db->select("SELECT id FROM bookings WHERE showtime_id IN {$showtimes}") as $booking) {
            $like = '%bookingId";i:' . (int) $booking->id . ';%';
            $db->delete("DELETE FROM jobs WHERE REPLACE(payload, '\\\\', '') LIKE ?", [$like]);
            $db->delete("DELETE FROM failed_jobs WHERE REPLACE(payload, '\\\\', '') LIKE ?", [$like]);
        }
        // bookings và payment_transactions tham chiếu vòng nhau (confirmed_payment_id) nên tắt kiểm FK trong lúc dọn.
        $db->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            $this->deleteDemoRows($db, $cinemas, $rooms, $showtimes, $bookings, $transactions, $users);
        } finally {
            $db->statement('SET FOREIGN_KEY_CHECKS=1');
        }
    }

    private function deleteDemoRows($db, string $cinemas, string $rooms, string $showtimes, string $bookings, string $transactions, string $users): void
    {
        foreach ([
            "DELETE FROM refunds WHERE transaction_id IN {$transactions}",
            "DELETE FROM payment_reviews WHERE transaction_id IN {$transactions}",
            "DELETE FROM payment_notifications WHERE transaction_id IN {$transactions}",
            "DELETE FROM tickets WHERE booking_id IN {$bookings}",
            "DELETE FROM booking_access_tokens WHERE booking_id IN {$bookings}",
            "DELETE FROM booking_concessions WHERE booking_id IN {$bookings}",
            "DELETE FROM booking_items WHERE booking_id IN {$bookings}",
            "DELETE FROM showtime_seats WHERE showtime_id IN {$showtimes}",
            "DELETE FROM payment_transactions WHERE booking_id IN {$bookings}",
            "DELETE FROM audit_logs WHERE actor_user_id IN {$users}",
            "DELETE FROM bookings WHERE showtime_id IN {$showtimes}",
            "DELETE FROM seat_holds WHERE showtime_id IN {$showtimes}",
            "DELETE FROM user_sessions WHERE user_id IN {$users}",
            "DELETE FROM showtimes WHERE room_id IN {$rooms}",
            "DELETE FROM seats WHERE room_id IN {$rooms}",
            "DELETE FROM rooms WHERE cinema_id IN {$cinemas}",
            "DELETE FROM price_rules WHERE cinema_id IN {$cinemas}",
            "DELETE FROM cinemas WHERE code LIKE 'DEMO-%'",
            'DELETE FROM movies WHERE title IN (' . $this->quoted(array_column(DemoDataSeeder::MOVIES, 0)) . ')',
            "DELETE FROM concessions WHERE sku LIKE 'DEMO-%'",
            "DELETE FROM user_roles WHERE user_id IN {$users}",
            "DELETE FROM users WHERE email LIKE '%@demo.test'",
        ] as $sql) {
            $db->statement($sql);
        }
    }

    /** @return array<string,int> */
    private function tableCounts(): array
    {
        $counts = [];
        foreach (DB::select('SHOW TABLES') as $row) {
            $table = (string) array_values((array) $row)[0];
            $counts[$table] = (int) DB::scalar("SELECT COUNT(*) FROM `{$table}`");
        }
        ksort($counts);

        return $counts;
    }

    private function scalar(string $sql): int
    {
        return (int) DB::scalar($sql);
    }

    /** @param list<string> $values */
    private function quoted(array $values): string
    {
        return implode(',', array_map(fn (string $v) => DB::connection()->getPdo()->quote($v), $values));
    }

    private function restoreEnv(string $name, string|false $value): void
    {
        $value === false ? putenv($name) : putenv("{$name}={$value}");
    }
}
