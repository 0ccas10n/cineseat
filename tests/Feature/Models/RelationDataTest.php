<?php

declare(strict_types=1);

namespace App\Tests\Feature\Models;

use App\Enums\BookingStatus;
use App\Models\Booking;
use App\Models\BookingConcession;
use App\Models\BookingItem;
use App\Models\Cinema;
use App\Models\Concession;
use App\Models\Genre;
use App\Models\Movie;
use App\Models\PaymentTransaction;
use App\Models\Role;
use App\Models\Room;
use App\Models\Seat;
use App\Models\SeatHold;
use App\Models\SeatType;
use App\Models\Showtime;
use App\Models\ShowtimeSeat;
use App\Models\Ticket;
use App\Models\User;
use App\Models\UserSession;
use Carbon\CarbonImmutable;

// Dùng cùng một chuỗi liên kết thật để kiểm tra truy vấn và JSON trên DB verify.
final class RelationDataTest extends ModelTestCase
{
    public function test_chain_relations_resolve(): void
    {
        [
            'cinema' => $cinema,
            'seatType' => $seatType,
            'room' => $room,
            'seat' => $seat,
            'movie' => $movie,
            'genre' => $genre,
            'showtime' => $showtime,
            'showtimeSeat' => $showtimeSeat,
            'user' => $user,
            'role' => $role,
            'session' => $session,
            'hold' => $hold,
            'booking' => $booking,
            'item' => $item,
            'concession' => $concession,
            'bookingConcession' => $bookingConcession,
            'payment' => $payment,
            'ticket' => $ticket,
        ] = $this->createChain();

        self::assertSame($cinema->id, $room->cinema?->id);
        self::assertSame($room->id, $seat->room?->id);
        self::assertSame($seatType->id, $seat->seatType?->id);
        self::assertSame($movie->id, $showtime->movie?->id);
        self::assertSame($room->id, $showtime->room?->id);
        self::assertSame($showtime->id, $showtimeSeat->showtime?->id);
        self::assertSame($seat->id, $showtimeSeat->seat?->id);
        self::assertSame($seatType->id, $showtimeSeat->seatType?->id);
        self::assertSame($hold->id, $showtimeSeat->hold?->id);
        self::assertSame($user->id, $session->user?->id);
        self::assertSame($session->id, $hold->visitorSession?->id);
        self::assertSame($showtime->id, $hold->showtime?->id);
        self::assertSame($user->id, $booking->user?->id);
        self::assertSame($session->id, $booking->visitorSession?->id);
        self::assertSame($showtime->id, $booking->showtime?->id);
        self::assertSame($hold->id, $booking->hold?->id);
        self::assertSame($booking->id, $item->booking?->id);
        self::assertSame($booking->id, $bookingConcession->booking?->id);
        self::assertSame($concession->id, $bookingConcession->concession?->id);
        self::assertSame($booking->id, $payment->booking?->id);
        self::assertSame($item->id, $ticket->bookingItem?->id);

        self::assertCount(1, $showtime->seats);
        self::assertSame($seat->id, $showtime->seats->first()->seat_id);
        self::assertCount(1, $hold->showtimeSeats);
        self::assertSame($seat->id, $hold->showtimeSeats->first()->seat_id);
        self::assertSame([$item->id], $booking->items->modelKeys());
        self::assertSame([$ticket->id], $booking->tickets->modelKeys());
        self::assertSame([$payment->id], $booking->payments->modelKeys());
        self::assertSame([$bookingConcession->id], $booking->concessions->modelKeys());
        self::assertSame([$seat->id], $room->seats->modelKeys());
        self::assertSame([$showtime->id], $movie->showtimes->modelKeys());
        self::assertSame([$role->id], $user->roles->modelKeys());
        self::assertSame([$genre->id], $movie->genres->modelKeys());

        $userRoleCreatedAt = $this->connection->table('user_roles')
            ->where('user_id', $user->id)
            ->where('role_id', $role->id)
            ->value('created_at');
        $movieGenreCreatedAt = $this->connection->table('movie_genres')
            ->where('movie_id', $movie->id)
            ->where('genre_id', $genre->id)
            ->value('created_at');
        self::assertSame('2026-11-25 12:00:00.123456', $userRoleCreatedAt);
        self::assertSame('2026-11-25 12:00:00.123456', $movieGenreCreatedAt);

        $userRolePivotCreatedAt = $user->roles->first()->pivot->created_at;
        $movieGenrePivotCreatedAt = $movie->genres->first()->pivot->created_at;
        self::assertSame('2026-11-25T12:00:00.123456Z', $userRolePivotCreatedAt->toIso8601ZuluString('microsecond'));
        self::assertSame('2026-11-25T12:00:00.123456Z', $movieGenrePivotCreatedAt->toIso8601ZuluString('microsecond'));
        self::assertInstanceOf(CarbonImmutable::class, $userRolePivotCreatedAt);
        self::assertInstanceOf(CarbonImmutable::class, $movieGenrePivotCreatedAt);

        self::assertSame($session->id, $hold->refresh()->getRawOriginal('active_session_id'));
        self::assertSame($booking->id, $payment->refresh()->getRawOriginal('active_booking_id'));
        self::assertSame(BookingStatus::PendingPayment, $booking->status);
        self::assertIsInt($booking->total_vnd);
    }

    public function test_chain_serializes_to_json(): void
    {
        $json = json_encode($this->createChain(), JSON_THROW_ON_ERROR);

        self::assertDoesNotMatchRegularExpression('/"(?:password_hash|sid_hash|qr_token_hash|qr_token_ciphertext)"\s*:/', $json);
    }

    private function createChain(): array
    {
        $suffix = bin2hex(random_bytes(5));
        $startsAt = '2026-11-25 12:00:00.123456';
        $expiresAt = '2026-11-25 11:30:00.123456';
        $cinema = Cinema::create(['code' => "cinema-$suffix", 'name' => 'Rạp verify', 'address' => 'Verify']);
        $seatType = SeatType::create(['code' => "standard-$suffix", 'name' => 'Standard']);
        $room = Room::create([
            'cinema_id' => $cinema->id, 'code' => "room-$suffix", 'name' => 'Phòng verify',
            'row_count' => 1, 'col_count' => 1,
        ]);
        $seat = Seat::create([
            'room_id' => $room->id, 'seat_type_id' => $seatType->id, 'code' => "A-$suffix",
            'row_label' => 'A', 'row_index' => 1, 'col_index' => 1,
        ]);
        $movie = Movie::create(['slug' => "movie-$suffix", 'title' => 'Phim verify', 'duration_minutes' => 90]);
        $genre = Genre::create(['name' => "Genre $suffix"]);
        $movie->genres()->attach($genre->id, ['created_at' => $startsAt]);
        $showtime = Showtime::create([
            'movie_id' => $movie->id, 'room_id' => $room->id, 'status' => 'open',
            'starts_at' => $startsAt, 'ends_at' => '2026-11-25 13:30:00.123456',
            'occupied_until' => '2026-11-25 14:00:00.123456',
            'movie_title_snapshot' => $movie->title, 'duration_minutes_snapshot' => 90,
        ]);
        $showtimeSeat = ShowtimeSeat::create([
            'showtime_id' => $showtime->id, 'seat_id' => $seat->id, 'room_id' => $room->id,
            'seat_type_id' => $seatType->id, 'seat_code_snapshot' => $seat->code,
            'row_label_snapshot' => 'A', 'row_index_snapshot' => 1, 'col_index_snapshot' => 1,
            'seat_type_snapshot' => $seatType->name, 'price_vnd' => 100_000,
            'status' => 'available', 'hold_id' => null, 'booking_id' => null, 'expires_at' => null,
        ]);
        $user = User::create([
            'email' => "user-$suffix@example.test", 'password_hash' => 'fixture-hash', 'full_name' => 'Khách verify',
        ]);
        $role = Role::create(['code' => "customer-$suffix", 'name' => 'Khách hàng']);
        $user->roles()->attach($role->id, ['created_at' => $startsAt]);
        $session = UserSession::create([
            'user_id' => $user->id, 'sid_hash' => "\xFF" . random_bytes(31), 'expires_at' => $expiresAt,
        ]);
        $hold = SeatHold::create([
            'public_code' => "hold-$suffix", 'session_id' => $session->id, 'showtime_id' => $showtime->id,
            'status' => 'active', 'expires_at' => $expiresAt, 'hard_expires_at' => '2026-11-25 11:45:00.123456',
            'active_session_id' => 999999,
        ]);
        // CHECK của trạng thái held yêu cầu đổi cả ba thuộc tính trong cùng một UPDATE.
        $showtimeSeat->status = 'held';
        $showtimeSeat->hold_id = $hold->id;
        $showtimeSeat->expires_at = $expiresAt;
        $showtimeSeat->save();

        $booking = Booking::create([
            'public_code' => "booking-$suffix", 'user_id' => $user->id, 'session_id' => $session->id,
            'showtime_id' => $showtime->id, 'hold_id' => $hold->id, 'confirmed_payment_id' => null,
            'customer_name' => $user->full_name, 'customer_email' => $user->email, 'expires_at' => $expiresAt,
            'subtotal_vnd' => 120_000, 'discount_vnd' => 10_000, 'total_vnd' => 110_000, 'status' => 'pending_payment',
        ]);
        $item = BookingItem::create([
            'booking_id' => $booking->id, 'showtime_id' => $showtime->id, 'seat_id' => $seat->id,
            'seat_code_snapshot' => $seat->code, 'seat_type_snapshot' => $seatType->name,
            'unit_price_vnd' => 100_000, 'discount_vnd' => 10_000, 'final_price_vnd' => 90_000,
        ]);
        $concession = Concession::create(['sku' => "popcorn-$suffix", 'name' => 'Bắp rang', 'price_vnd' => 20_000]);
        $bookingConcession = BookingConcession::create([
            'booking_id' => $booking->id, 'concession_id' => $concession->id,
            'sku_snapshot' => $concession->sku, 'name_snapshot' => $concession->name,
            'quantity' => 1, 'unit_price_vnd' => 20_000, 'line_total_vnd' => 20_000,
        ]);
        $payment = PaymentTransaction::create([
            'public_code' => "payment-$suffix", 'booking_id' => $booking->id, 'provider' => 'fake',
            'merchant_account_code' => "verify-$suffix", 'protocol_version' => '1', 'merchant_ref' => "ref-$suffix",
            'amount_vnd' => 110_000, 'currency' => 'VND', 'status' => 'pending', 'request_id' => "request-$suffix",
            'encryption_key_id' => 'verify', 'active_booking_id' => 999999,
        ]);
        $ticket = Ticket::create([
            'public_code' => "ticket-$suffix", 'booking_item_id' => $item->id, 'booking_id' => $item->booking_id,
            'showtime_id' => $item->showtime_id, 'seat_id' => $item->seat_id, 'state' => 'issued',
            'issued_at' => $startsAt, 'qr_token_hash' => "\xFF" . random_bytes(31),
            'qr_token_ciphertext' => "\xFF" . random_bytes(32), 'qr_key_id' => 'verify',
        ]);

        return compact(
            'cinema', 'seatType', 'room', 'seat', 'movie', 'genre', 'showtime', 'showtimeSeat', 'user', 'role',
            'session', 'hold', 'booking', 'item', 'concession', 'bookingConcession', 'payment', 'ticket',
        );
    }
}
