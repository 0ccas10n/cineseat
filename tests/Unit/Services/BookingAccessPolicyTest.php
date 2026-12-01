<?php

declare(strict_types=1);

namespace App\Tests\Unit\Services;

use App\Services\BookingAccessPolicy;
use PHPUnit\Framework\TestCase;

/**
 * @group unit
 *
 * Ownership (M1b, TASKS 8.2): user khớp `user_id`, hoặc cùng `session_id` khi `user_id` NULL.
 */
final class BookingAccessPolicyTest extends TestCase
{
    public function testOwnerMatchesWhenUserIdEqual(): void
    {
        $booking = ['user_id' => 9, 'session_id' => 5];
        $this->assertTrue(BookingAccessPolicy::canAccess($booking, 9, 999));
    }

    public function testOwnerDoesNotMatchDifferentUserId(): void
    {
        $booking = ['user_id' => 9, 'session_id' => 5];
        $this->assertFalse(BookingAccessPolicy::canAccess($booking, 10, 5));
    }

    public function testGuestBookingMatchesSameSessionRegardlessOfCurrentUserId(): void
    {
        // Session được rotate khi login (giữ id), đơn guest cũ vẫn user_id NULL.
        $booking = ['user_id' => null, 'session_id' => 5];
        $this->assertTrue(BookingAccessPolicy::canAccess($booking, 9, 5));
        $this->assertTrue(BookingAccessPolicy::canAccess($booking, null, 5));
    }

    public function testGuestBookingDoesNotMatchDifferentSession(): void
    {
        $booking = ['user_id' => null, 'session_id' => 5];
        $this->assertFalse(BookingAccessPolicy::canAccess($booking, null, 6));
        $this->assertFalse(BookingAccessPolicy::canAccess($booking, 9, 6));
    }

    public function testUserOwnedBookingNeverMatchesByGuestSession(): void
    {
        $booking = ['user_id' => 9, 'session_id' => 5];
        $this->assertFalse(BookingAccessPolicy::canAccess($booking, null, 5));
    }
}
