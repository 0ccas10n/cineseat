<?php

declare(strict_types=1);

namespace App\Tests\Feature\Auth;

use App\Models\User;
use App\Models\UserSession;
use App\Services\VisitorService;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;

final class VisitorSessionTest extends AuthTestCase
{
    public function test_late_session_write_after_logout_cannot_restore_authentication(): void
    {
        $authenticated = $this->authenticated($this->createUser());
        $oldId = $this->sessionId($authenticated);
        $oldCookie = $this->cookie($authenticated);
        $visitorId = $this->sessionData($authenticated)[VisitorService::SESSION_KEY];
        $sessions = $this->connection->table('sessions');
        $payload = (clone $sessions)->where('id', $oldId)->value('payload');
        self::assertIsString($payload);

        $this->submit('/logout', $authenticated)->assertStatus(302);
        self::assertNotNull(UserSession::findOrFail($visitorId)->revoked_at);
        self::assertFalse((clone $sessions)->where('id', $oldId)->exists());

        $guest = $this->newBrowser($oldCookie)->get('/__p4/auth/session')
            ->assertOk()
            ->assertExactJson(['user_id' => null]);
        self::assertSame($oldId, $this->sessionId($guest));

        // Fixture mô phỏng request đang chạy ghi payload đã đọc vào hàng guest vừa tạo.
        self::assertSame(1, $sessions->where('id', $oldId)->update(['payload' => $payload]));

        $replay = $this->newBrowser($oldCookie)->get('/__p4/auth/session')
            ->assertOk()
            ->assertExactJson(['user_id' => null]);
        self::assertNotSame($oldId, $this->sessionId($replay));
        self::assertArrayNotHasKey(VisitorService::SESSION_KEY, $this->sessionData($replay));
    }

    public function test_externally_revoked_visitor_logs_out_authenticated_user(): void
    {
        $authenticated = $this->authenticated($this->createUser());
        $visitor = UserSession::findOrFail($this->sessionData($authenticated)[VisitorService::SESSION_KEY]);
        $visitor->fill(['revoked_at' => CarbonImmutable::now('UTC')])->save();

        $this->assertSessionWasInvalidated($this->sessionId($authenticated), $this->cookie($authenticated));
    }

    public function test_visitor_owned_by_a_different_user_logs_out_authenticated_user(): void
    {
        $authenticated = $this->authenticated($this->createUser());
        $visitor = UserSession::findOrFail($this->sessionData($authenticated)[VisitorService::SESSION_KEY]);
        $visitor->fill(['user_id' => $this->createUser()->id])->save();

        $this->assertSessionWasInvalidated($this->sessionId($authenticated), $this->cookie($authenticated));
    }

    public function test_authenticated_session_without_visitor_logs_out(): void
    {
        $authenticated = $this->authenticated($this->createUser());
        $id = $this->sessionId($authenticated);
        $attributes = $this->sessionData($authenticated);
        unset($attributes[VisitorService::SESSION_KEY]);
        self::assertSame(
            1,
            $this->connection->table('sessions')->where('id', $id)
                ->update(['payload' => base64_encode(serialize($attributes))]),
        );

        $this->assertSessionWasInvalidated($id, $this->cookie($authenticated));
    }

    public function test_visitor_idle_expiry_slides_only_after_throttle_window(): void
    {
        $start = CarbonImmutable::now('UTC')->startOfSecond();
        Carbon::setTestNow($start);

        try {
            $guest = $this->guest(withVisitor: true);
            $visitor = UserSession::findOrFail($guest->json('visitor_id'));
            $initialExpiry = $visitor->expires_at;
            $updates = 0;

            $this->connection->beforeExecuting(static function (string $sql) use (&$updates): void {
                if (preg_match('/^update `user_sessions` set /i', $sql) === 1) {
                    $updates++;
                }
            });

            Carbon::setTestNow($start->addSeconds(30));
            $early = $this->newBrowser($this->cookie($guest))->get('/__p4/auth/session')->assertOk();
            self::assertSame(0, $updates);
            self::assertTrue($visitor->refresh()->expires_at->equalTo($initialExpiry));

            Carbon::setTestNow($start->addSeconds(61));
            $renewed = $this->newBrowser($this->cookie($early))->get('/__p4/auth/session')->assertOk();
            self::assertSame(1, $updates, 'Visitor còn hạn phải được gia hạn sau 60 giây.');
            self::assertTrue($visitor->refresh()->expires_at->equalTo($initialExpiry->addSeconds(61)));

            Carbon::setTestNow($start->addSeconds(90));
            $this->newBrowser($this->cookie($renewed))->get('/__p4/auth/session')->assertOk();
            self::assertSame(1, $updates, 'Chờ quá 60 giây tính từ lần gia hạn gần nhất mới ghi tiếp.');
            self::assertTrue($visitor->refresh()->expires_at->equalTo($initialExpiry->addSeconds(61)));
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_guest_session_holding_user_owned_visitor_is_not_touched_and_drops_visitor(): void
    {
        $start = CarbonImmutable::now('UTC')->startOfSecond();
        Carbon::setTestNow($start);

        try {
            [$guest, $visitor] = $this->guestHoldingVisitorOwnedBy($this->createUser());
            $expiresAt = $visitor->expires_at;
            $updatedAt = $visitor->updated_at;

            // Vượt cửa sổ chống ghi dồn để touch() thật sự ghi nếu middleware vẫn chấp nhận visitor.
            Carbon::setTestNow($start->addSeconds(61));
            $response = $this->newBrowser($this->cookie($guest))->get('/__p4/auth/session')
                ->assertOk()
                ->assertExactJson(['user_id' => null]);

            $visitor->refresh();
            self::assertTrue($visitor->expires_at->equalTo($expiresAt), 'Guest không được gia hạn visitor của user khác.');
            self::assertTrue($visitor->updated_at->equalTo($updatedAt));
            self::assertNotSame(
                $visitor->id,
                $this->sessionData($response)[VisitorService::SESSION_KEY] ?? null,
            );
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_login_from_guest_session_holding_user_owned_visitor_attaches_fresh_visitor(): void
    {
        $owner = $this->createUser();
        $other = $this->createUser();
        [$guest, $visitor] = $this->guestHoldingVisitorOwnedBy($owner);

        $response = $this->login($other, $guest);

        $newVisitorId = $this->sessionData($response)[VisitorService::SESSION_KEY] ?? null;
        self::assertIsInt($newVisitorId);
        self::assertNotSame($visitor->id, $newVisitorId);
        self::assertSame($other->id, (int) UserSession::findOrFail($newVisitorId)->user_id);
        self::assertSame($owner->id, (int) $visitor->refresh()->user_id);
        $this->newBrowser($this->cookie($response))->get('/__p4/auth/session')
            ->assertOk()
            ->assertExactJson(['user_id' => $other->id]);
    }

    /**
     * Mô phỏng payload guest được ghi lại sau khi visitor đã gắn user (login song song kết thúc
     * sau, hoặc detachUser lỗi bị nuốt).
     *
     * @return array{0: TestResponse, 1: UserSession}
     */
    private function guestHoldingVisitorOwnedBy(User $owner): array
    {
        $guest = $this->guest(withVisitor: true);
        $visitorId = $guest->json('visitor_id');
        self::assertSame($visitorId, $this->sessionData($guest)[VisitorService::SESSION_KEY]);
        self::assertSame(1, UserSession::query()->whereKey($visitorId)->update(['user_id' => $owner->id]));

        return [$guest, UserSession::findOrFail($visitorId)];
    }

    private function assertSessionWasInvalidated(string $id, string $cookie): void
    {
        $response = $this->newBrowser($cookie)->get('/__p4/auth/session')
            ->assertOk()
            ->assertExactJson(['user_id' => null]);

        self::assertNotSame($id, $this->sessionId($response));
        self::assertArrayNotHasKey(VisitorService::SESSION_KEY, $this->sessionData($response));
        self::assertFalse($this->connection->table('sessions')->where('id', $id)->exists());
    }
}
