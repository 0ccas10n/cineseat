<?php

declare(strict_types=1);

namespace App\Tests\Feature\Auth;

use App\Models\Booking;
use App\Models\Cinema;
use App\Models\Movie;
use App\Models\Room;
use App\Models\SeatHold;
use App\Models\Showtime;
use App\Models\UserSession;
use App\Services\VisitorService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use PDOException;

final class LoginTest extends AuthTestCase
{
    public function test_login_keeps_guest_holds_and_bookings(): void
    {
        $guest = $this->guest(withVisitor: true);
        $visitorId = $guest->json('visitor_id');
        $user = $this->createUser();
        $suffix = bin2hex(random_bytes(5));
        $now = CarbonImmutable::now('UTC');

        $cinema = Cinema::create(['code' => "cinema-$suffix", 'name' => 'Rạp kiểm thử', 'address' => 'Verify']);
        $room = Room::create([
            'cinema_id' => $cinema->id,
            'code' => "room-$suffix",
            'name' => 'Phòng kiểm thử',
            'row_count' => 1,
            'col_count' => 1,
        ]);
        $movie = Movie::create(['slug' => "movie-$suffix", 'title' => 'Phim kiểm thử', 'duration_minutes' => 90]);
        $showtime = Showtime::create([
            'movie_id' => $movie->id,
            'room_id' => $room->id,
            'status' => 'open',
            'starts_at' => $now->addHour(),
            'ends_at' => $now->addMinutes(150),
            'occupied_until' => $now->addHours(3),
            'movie_title_snapshot' => $movie->title,
            'duration_minutes_snapshot' => 90,
        ]);
        $hold = SeatHold::create([
            'public_code' => "hold-$suffix",
            'session_id' => $visitorId,
            'showtime_id' => $showtime->id,
            'status' => 'active',
            'expires_at' => $now->addMinutes(5),
            'hard_expires_at' => $now->addMinutes(10),
        ]);
        $booking = Booking::create([
            'public_code' => "booking-$suffix",
            'user_id' => null,
            'session_id' => $visitorId,
            'showtime_id' => $showtime->id,
            'hold_id' => $hold->id,
            'customer_name' => $user->full_name,
            'customer_email' => $user->email,
            'expires_at' => $now->addMinutes(5),
            'subtotal_vnd' => 100_000,
            'discount_vnd' => 0,
            'total_vnd' => 100_000,
            'status' => 'pending_payment',
        ]);

        $authenticated = $this->login($user, $guest);

        self::assertSame($visitorId, $this->sessionData($authenticated)[VisitorService::SESSION_KEY]);
        self::assertSame($user->id, UserSession::findOrFail($visitorId)->user_id);
        self::assertSame($visitorId, $hold->refresh()->session_id);
        self::assertSame($visitorId, $booking->refresh()->session_id);
    }

    public function test_login_regenerates_session_and_keeps_visitor(): void
    {
        $user = $this->createUser();
        $guest = $this->guest(withVisitor: true);
        $oldId = $this->sessionId($guest);
        $oldCookie = $this->cookie($guest);
        $oldToken = $this->csrf($guest);

        $authenticated = $this->login($user, $guest);

        self::assertNotSame($oldId, $this->sessionId($authenticated));
        self::assertNotSame($oldToken, $this->csrf($authenticated));
        self::assertSame($guest->json('visitor_id'), $this->sessionData($authenticated)[VisitorService::SESSION_KEY]);
        $marker = $this->sessionData($authenticated)[VisitorService::AUTH_STARTED_AT] ?? '';
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{6}$/', $marker);

        $this->newBrowser($oldCookie)->get('/__p4/auth/session')->assertExactJson(['user_id' => null]);
        $this->newBrowser($this->cookie($authenticated))
            ->get('/__p4/auth/session')
            ->assertExactJson(['user_id' => $user->id]);
    }

    public function test_post_without_csrf_is_403(): void
    {
        $guest = $this->guest();

        $this->newBrowser($this->cookie($guest))
            ->post('/login', ['email' => $this->email(), 'password' => self::PASSWORD])
            ->assertForbidden()
            ->assertContent('CSRF token không hợp lệ.');
    }

    public function test_same_origin_fetch_site_is_accepted_without_token(): void
    {
        // Q-P4-3 r3 chấp nhận Sec-Fetch-Site same-origin thay token cho route Laravel; cross-site vẫn 403.
        $user = $this->createUser();
        $guest = $this->guest();
        $form = ['email' => $user->email, 'password' => self::PASSWORD];

        $this->newBrowser($this->cookie($guest))
            ->withHeader('Sec-Fetch-Site', 'cross-site')
            ->post('/login', $form)
            ->assertForbidden()
            ->assertContent('CSRF token không hợp lệ.');
        $this->assertRedirectLocation(
            $this->newBrowser($this->cookie($guest))->withHeader('Sec-Fetch-Site', 'same-origin')->post('/login', $form),
            '/',
        );
    }

    public function test_locked_account_cannot_login(): void
    {
        $user = $this->createUser('locked');
        $guest = $this->guest(withVisitor: true);

        $this->submit('/login', $guest, ['email' => $user->email, 'password' => self::PASSWORD])
            ->assertStatus(423)
            ->assertSeeText('Tài khoản đã bị khoá.');

        $this->newBrowser($this->cookie($guest))->get('/__p4/auth/session')->assertExactJson(['user_id' => null]);
        self::assertNull(UserSession::findOrFail($guest->json('visitor_id'))->user_id);
    }

    public function test_login_cannot_take_over_a_visitor_owned_by_another_user(): void
    {
        $guest = $this->guest(withVisitor: true);
        $visitor = UserSession::findOrFail($guest->json('visitor_id'));
        $owner = $this->createUser();
        $candidate = $this->createUser();
        $connection = $this->connection;
        $raced = false;

        // Dựng race qua hook vì gán chủ trước request thì R2-01 bỏ visitor ở middleware, không còn đi tới UPDATE có điều kiện.
        $connection->beforeExecuting(static function (string $sql) use ($connection, $visitor, $owner, &$raced): void {
            if (!$raced && preg_match('/^update `user_sessions` set `user_id`\s*=/i', $sql) === 1) {
                $raced = true;
                $connection->table('user_sessions')->where('id', $visitor->id)->update(['user_id' => $owner->id]);
            }
        });

        $response = $this->submit('/login', $guest, ['email' => $candidate->email, 'password' => self::PASSWORD]);

        self::assertTrue($raced, 'Ca 409 phải đi qua câu lệnh gắn user có điều kiện sau khi login kia thắng.');
        $response->assertConflict();

        self::assertSame($owner->id, $visitor->refresh()->user_id);
        $this->newBrowser($this->cookie($guest))->get('/__p4/auth/session')
            ->assertOk()
            ->assertExactJson(['user_id' => null]);
    }

    public function test_login_storage_failure_while_attaching_visitor_keeps_guest_session(): void
    {
        $guest = $this->guest(withVisitor: true);
        $visitor = UserSession::findOrFail($guest->json('visitor_id'));
        $user = $this->createUser();
        $failed = false;

        $this->connection->beforeExecuting(static function (string $sql, array $bindings) use (&$failed): void {
            if (preg_match('/^update `user_sessions` set `user_id`\s*=/i', $sql) === 1) {
                $failed = true;
                throw new QueryException('mysql', $sql, $bindings, new PDOException('simulated attach failure'));
            }
        });

        $response = $this->submit('/login', $guest, ['email' => $user->email, 'password' => self::PASSWORD]);

        self::assertTrue($failed, 'Ca 503 phải đi qua câu lệnh gắn user vào visitor.');
        $response->assertServiceUnavailable();
        self::assertNull($visitor->refresh()->user_id);
        self::assertSame($this->sessionId($guest), $this->sessionId($response));
        $this->newBrowser($this->cookie($response))->get('/__p4/auth/session')
            ->assertOk()
            ->assertExactJson(['user_id' => null]);
    }
}
