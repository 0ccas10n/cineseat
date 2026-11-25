<?php

declare(strict_types=1);

namespace App\Tests\Feature\Models;

use App\Enums\BookingStatus;
use App\Enums\HoldStatus;
use App\Enums\PaymentStatus;
use App\Enums\ShowtimeSeatStatus;
use App\Enums\ShowtimeStatus;
use App\Enums\TicketStatus;
use PHPUnit\Framework\Attributes\DataProvider;

final class EnumCheckConstraintTest extends ModelTestCase
{
    #[DataProvider('constraints')]
    public function test_enum_cases_equal_check_constraint_values(string $enum, string $constraint): void
    {
        $row = $this->connection->selectOne(
            'SELECT CHECK_CLAUSE FROM information_schema.CHECK_CONSTRAINTS
             WHERE CONSTRAINT_SCHEMA = DATABASE() AND CONSTRAINT_NAME = ?',
            [$constraint],
        );

        self::assertNotNull($row, "Thiếu CHECK constraint {$constraint}");
        $clause = stripslashes($row->CHECK_CLAUSE);
        preg_match_all("/_utf8mb4'([^']*)'/", $clause, $matches);

        $constraintValues = $matches[1];
        self::assertNotSame([], $constraintValues, "Không trích được giá trị từ {$constraint}");

        $enumValues = array_column($enum::cases(), 'value');
        sort($constraintValues);
        sort($enumValues);

        self::assertSame($constraintValues, $enumValues);
    }

    public static function constraints(): array
    {
        return [
            'booking' => [BookingStatus::class, 'ck_bookings_status'],
            'hold' => [HoldStatus::class, 'ck_seat_holds_status'],
            'payment' => [PaymentStatus::class, 'ck_payment_transactions_status'],
            'showtime' => [ShowtimeStatus::class, 'ck_showtimes_status'],
            'ticket' => [TicketStatus::class, 'ck_tickets_state'],
            'showtime seat' => [ShowtimeSeatStatus::class, 'ck_showtime_seats_status'],
        ];
    }
}
