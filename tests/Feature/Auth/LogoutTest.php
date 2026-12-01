<?php

declare(strict_types=1);

namespace App\Tests\Feature\Auth;

use App\Models\UserSession;
use App\Services\VisitorService;
use Illuminate\Database\QueryException;
use PDOException;

final class LogoutTest extends AuthTestCase
{
    public function test_logout_revokes_visitor_and_invalidates_session(): void
    {
        $authenticated = $this->authenticated($this->createUser());
        $oldId = $this->sessionId($authenticated);
        $oldToken = $this->csrf($authenticated);
        $visitorId = $this->sessionData($authenticated)[VisitorService::SESSION_KEY];

        $logout = $this->assertRedirectLocation($this->submit('/logout', $authenticated), '/');

        self::assertNotNull(UserSession::findOrFail($visitorId)->revoked_at);
        self::assertFalse($this->connection->table('sessions')->where('id', $oldId)->exists());
        self::assertNotSame($oldId, $this->sessionId($logout));
        self::assertNotSame($oldToken, $this->csrf($logout));
        self::assertArrayNotHasKey(VisitorService::SESSION_KEY, $this->sessionData($logout));
        self::assertArrayNotHasKey(VisitorService::AUTH_STARTED_AT, $this->sessionData($logout));
    }

    public function test_old_cookie_after_logout_is_guest_and_gets_new_visitor(): void
    {
        $authenticated = $this->authenticated($this->createUser());
        $oldCookie = $this->cookie($authenticated);
        $oldVisitor = $this->sessionData($authenticated)[VisitorService::SESSION_KEY];

        $this->assertRedirectLocation($this->submit('/logout', $authenticated), '/');

        $replay = $this->newBrowser($oldCookie)->get('/__p4/auth/session')
            ->assertOk()
            ->assertExactJson(['user_id' => null]);
        $guest = $this->newBrowser($this->cookie($replay))->get('/__p4/auth/visitor')->assertOk();
        $guest->assertJsonPath('user_id', null);
        $newVisitor = $guest->json('visitor_id');
        self::assertIsInt($newVisitor);
        self::assertNotSame($oldVisitor, $newVisitor);
        self::assertNull(UserSession::findOrFail($newVisitor)->user_id);
        self::assertNotNull(UserSession::findOrFail($oldVisitor)->revoked_at);
    }

    public function test_logout_storage_failure_while_revoking_visitor_keeps_authenticated_session(): void
    {
        $user = $this->createUser();
        $authenticated = $this->authenticated($user);
        $visitor = UserSession::findOrFail($this->sessionData($authenticated)[VisitorService::SESSION_KEY]);
        $before = $visitor->getAttributes();
        $failed = false;

        $this->connection->beforeExecuting(static function (string $sql, array $bindings) use (&$failed): void {
            if (preg_match('/^update `user_sessions` set `revoked_at`\s*=/i', $sql) === 1) {
                $failed = true;
                throw new QueryException('mysql', $sql, $bindings, new PDOException('simulated revoke failure'));
            }
        });

        $response = $this->submit('/logout', $authenticated);

        self::assertTrue($failed, 'Ca 503 phải đi qua câu lệnh thu hồi visitor.');
        $response->assertServiceUnavailable();
        self::assertSame($before, $visitor->refresh()->getAttributes());
        $next = $this->newBrowser($this->cookie($authenticated))->get('/__p4/auth/session')
            ->assertOk()
            ->assertExactJson(['user_id' => $user->id]);
        self::assertSame($visitor->id, $this->sessionData($next)[VisitorService::SESSION_KEY]);
    }

    public function test_guest_get_logout_redirects_to_relative_home(): void
    {
        $this->assertRedirectLocation($this->newBrowser()->get('/logout'), '/');
    }
}
