<?php

declare(strict_types=1);

namespace App\Tests\Feature\Identity;

use App\Services\VisitorService;
use App\Tests\Feature\Models\ModelTestCase;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;

final class VisitorServiceTest extends ModelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Dùng khóa riêng cho fixture và tránh lottery dọn session của lượt khác.
        config(['app.key' => 'base64:' . base64_encode(random_bytes(32)), 'session.lottery' => [0, 100]]);
        $this->withoutExceptionHandling();

        Route::middleware(['web'])->group(static function (): void {
            Route::get('/__p4/identity/visitor', static function (VisitorService $visitors) {
                return response()->json(['visitor_id' => $visitors->current()?->id]);
            })->middleware('visitor');

            Route::get('/__p4/identity/current', static function (VisitorService $visitors) {
                return response()->json(['visitor_id' => $visitors->current()?->id]);
            });

            Route::post('/__p4/identity/revoke', static function (VisitorService $visitors) {
                $visitors->revoke();

                return response()->noContent();
            });

            Route::get('/__p4/identity/public', static function (Request $request) {
                return response()->json(['session_id' => $request->session()->getId()]);
            });
        });
    }

    public function test_ensure_creates_visitor_once_per_session(): void
    {
        $visitors = $this->connection->table('user_sessions');
        $before = $visitors->count();

        $first = $this->get('/__p4/identity/visitor')->assertOk();
        $visitorId = $first->json('visitor_id');
        self::assertIsInt($visitorId);
        $cookie = $first->getCookie('cinema_session', false);
        self::assertNotNull($cookie, 'Request đầu phải phát cookie cinema_session.');

        // Buộc request thứ hai đọc lại session từ cookie và kho lưu trữ.
        $this->app['session']->flush();
        $this->withUnencryptedCookie('cinema_session', $cookie->getValue())
            ->get('/__p4/identity/visitor')
            ->assertOk()
            ->assertExactJson(['visitor_id' => $visitorId]);

        self::assertSame($before + 1, $visitors->count());
        $sidHash = $visitors->where('id', $visitorId)->value('sid_hash');
        self::assertIsString($sidHash);
        self::assertSame(32, strlen($sidHash));
    }

    #[DataProvider('invalidVisitorStates')]
    public function test_current_is_null_when_revoked_or_expired(bool $revoked, bool $expired): void
    {
        $visitorId = $this->insertVisitor($revoked, $expired);

        $this->withSession([VisitorService::SESSION_KEY => $visitorId])
            ->get('/__p4/identity/current')
            ->assertOk()
            ->assertExactJson(['visitor_id' => null]);
    }

    /** @return array<string, array{bool, bool}> */
    public static function invalidVisitorStates(): array
    {
        return [
            'revoked' => [true, false],
            'expired' => [false, true],
        ];
    }

    public function test_revoke_sets_revoked_at_and_forgets_key(): void
    {
        $visitorId = $this->insertVisitor();
        $csrfToken = bin2hex(random_bytes(20));

        $this->withSession([VisitorService::SESSION_KEY => $visitorId, '_token' => $csrfToken])
            ->post('/__p4/identity/revoke', ['_token' => $csrfToken])
            ->assertNoContent()
            ->assertSessionMissing(VisitorService::SESSION_KEY);

        $revokedAt = $this->connection->table('user_sessions')->where('id', $visitorId)->value('revoked_at');
        self::assertNotNull($revokedAt);
    }

    public function test_revoke_marks_a_just_expired_visitor_as_revoked(): void
    {
        $visitorId = $this->insertVisitor(expired: true);
        $this->withSession([VisitorService::SESSION_KEY => $visitorId]);
        $visitors = $this->app->make(VisitorService::class);
        self::assertNull($visitors->current());

        // Gọi service trực tiếp để middleware web không xóa ID hết hạn trước revoke().
        $visitors->revoke();

        self::assertNotNull($this->connection->table('user_sessions')->where('id', $visitorId)->value('revoked_at'));
        self::assertFalse($this->app['session']->has(VisitorService::SESSION_KEY));
    }

    public function test_public_route_without_visitor_middleware_creates_no_visitor(): void
    {
        $before = $this->connection->table('user_sessions')->count();

        $response = $this->get('/__p4/identity/public')->assertOk();

        self::assertSame($before, $this->connection->table('user_sessions')->count());
        self::assertTrue(
            $this->connection->table('sessions')->where('id', $response->json('session_id'))->exists(),
            'Route web công khai phải lưu Laravel session.'
        );
    }

    private function insertVisitor(bool $revoked = false, bool $expired = false): int
    {
        $now = CarbonImmutable::now('UTC');
        $expiresAt = $expired ? $now->subSecond() : $now->addDay();

        return $this->connection->table('user_sessions')->insertGetId([
            'sid_hash' => random_bytes(32),
            'expires_at' => $expiresAt->format('Y-m-d H:i:s.u'),
            'revoked_at' => $revoked ? $now->format('Y-m-d H:i:s.u') : null,
        ]);
    }
}
