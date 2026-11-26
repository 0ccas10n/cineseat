<?php

declare(strict_types=1);

namespace App\Tests\Feature\Public;

use App\Models\User;
use App\Models\UserSession;
use App\Services\VisitorService;
use App\Tests\Feature\Models\ModelTestCase;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Cookie;

/** Hợp đồng phiên, cookie và nav của trang công khai trên route Laravel. */
final class PublicPagesTest extends ModelTestCase
{
    /** @var list<string> */
    private array $statements = [];

    protected function setUp(): void
    {
        parent::setUp();

        DB::listen(function ($query): void {
            $this->statements[] = $query->sql;
        });
    }

    public function test_public_pages_no_session_write(): void
    {
        $sessions = DB::table('sessions')->count();
        $this->statements = [];
        $this->get('/health')->assertOk()->assertHeaderMissing('Set-Cookie');
        // Không đọc cũng không ghi bảng phiên, kể cả cập nhật hàng có sẵn.
        $this->assertSame([], array_values(preg_grep('/`(user_)?sessions`/', $this->statements)));
        $this->assertSame($sessions, DB::table('sessions')->count());

        $visitors = UserSession::query()->count();
        $slug = $this->createMovie();
        $this->statements = [];

        foreach (['/', '/movies?slug=' . $slug, '/showtimes/seats?showtime_id=1'] as $uri) {
            $response = $this->get($uri)->assertSessionMissing(VisitorService::SESSION_KEY);
            // Suất mẫu có thể đã hết hạn bán: trang ghế trả 404 vẫn phải giữ hợp đồng phiên.
            $this->assertContains($response->getStatusCode(), str_starts_with($uri, '/showtimes') ? [200, 404] : [200], $uri);

            // Khách mới: cookie phiên và XSRF-TOKEN của Laravel (Q-P5-14), không có visitor.
            $names = array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies());
            sort($names);
            $this->assertSame(['XSRF-TOKEN', 'cinema_session'], $names, $uri);
        }

        $this->assertSame($visitors, UserSession::query()->count());
        $this->assertSame([], $this->writes('user_sessions'));
    }

    public static function publicApis(): iterable
    {
        yield 'seat api' => ['/api/showtime-seats?showtime_id=9223372036854775807', 404];
        yield 'concessions' => ['/api/concessions', 200];
    }

    /** API ngoài nhóm `web` (Q-P5-2): kể cả khi gửi cookie phiên đăng nhập thật. */
    #[DataProvider('publicApis')]
    public function test_api_outside_web_sets_no_cookie_and_no_sessions_row(string $uri, int $status): void
    {
        $user = User::query()->create([
            'email' => 'p5-' . bin2hex(random_bytes(8)) . '@example.com',
            'password_hash' => 'x', 'full_name' => 'P5 Api', 'status' => 'active',
        ]);
        $sessionId = $this->saveSession((int) $user->id);
        $before = (array) DB::table('sessions')->where('id', $sessionId)->first();
        $count = DB::table('sessions')->count();

        foreach ([[], ['cinema_session' => $sessionId]] as $cookies) {
            $this->statements = [];
            $response = $this->withCookies($cookies)->get($uri)->assertStatus($status);

            $this->assertSame([], $response->headers->getCookies(), $uri);
            $this->assertSame([], array_values(preg_grep('/`(user_)?sessions`/', $this->statements)), $uri);
        }

        $this->assertSame($count, DB::table('sessions')->count());
        $this->assertSame($before, (array) DB::table('sessions')->where('id', $sessionId)->first());
    }

    public function test_existing_visitor_is_still_extended(): void
    {
        $visitor = $this->createVisitor(null, CarbonImmutable::now('UTC')->addSeconds(60));

        $this->withSession([VisitorService::SESSION_KEY => $visitor->id])->get('/')->assertOk();

        $this->assertTrue(UserSession::query()->find($visitor->id)->expires_at > $visitor->expires_at);
    }

    public static function userStatuses(): iterable
    {
        yield 'đang hoạt động' => ['active', '/logout', '/login'];
        yield 'bị khóa giữa phiên' => ['locked', '/login', '/logout'];
    }

    /** Cùng một kiểu phiên đã lưu, menu của route Laravel và route cũ (404 có layout) phải giống nhau. */
    #[DataProvider('userStatuses')]
    public function test_nav_follows_account_status_and_matches_legacy(string $status, string $shown, string $hidden): void
    {
        $user = User::query()->create([
            'email' => 'p5-' . bin2hex(random_bytes(8)) . '@example.com',
            'password_hash' => 'x',
            'full_name' => 'P5 Nav',
            'status' => $status,
        ]);

        $laravel = $this->navOf('/', $this->saveSession((int) $user->id), 200);
        $legacy = $this->navOf('/khong-co', $this->saveSession((int) $user->id), 404);

        $this->assertSame($legacy, $laravel);
        $this->assertStringContainsString('href="' . $shown . '"', $laravel);
        $this->assertStringNotContainsString('href="' . $hidden . '"', $laravel);
    }

    /** Ghi phiên đã đăng nhập xuống bảng `sessions` và trả ID cho cookie, như request trước để lại. */
    private function saveSession(int $userId): string
    {
        $visitor = $this->createVisitor($userId, CarbonImmutable::now('UTC')->addHour());
        $store = $this->app['session']->driver();
        $store->flush();
        $store->setId(null);
        // Handler của request trước còn cờ `exists` nên sẽ UPDATE (0 hàng) thay vì INSERT.
        $store->getHandler()->setExists(false);
        $store->start();
        $store->put([
            Auth::guard()->getName() => $userId,
            VisitorService::SESSION_KEY => $visitor->id,
            VisitorService::AUTH_STARTED_AT => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
        ]);
        $store->save();
        $id = $store->getId();
        $this->assertTrue(DB::table('sessions')->where('id', $id)->exists());
        // Request kế tiếp phải đọc phiên từ DB, không dùng dữ liệu còn trong bộ nhớ test.
        $store->flush();
        Auth::forgetGuards();

        return $id;
    }

    private function navOf(string $path, string $sessionId, int $status): string
    {
        $body = (string) $this->withCookie('cinema_session', $sessionId)->get($path)
            ->assertStatus($status)->getContent();
        Auth::forgetGuards();
        $this->app['session']->driver()->flush();
        $this->assertSame(1, preg_match('#<nav class="navbar.*?</nav>#s', $body, $match), $path);

        return trim((string) preg_replace(['/\s+/', '/> </'], [' ', '><'], $match[0]));
    }

    /** @return list<string> câu ghi lên `$table` kể từ lần xóa danh sách gần nhất */
    private function writes(string $table): array
    {
        return array_values(array_filter(
            $this->statements,
            static fn (string $sql): bool => preg_match('/^(insert|update|delete)\b/i', $sql) === 1
                && str_contains($sql, '`' . $table . '`')
        ));
    }

    private function createMovie(): string
    {
        $slug = 'p5-pages-' . bin2hex(random_bytes(4));
        DB::table('movies')->insert([
            'slug' => $slug, 'title' => 'P5 Pages', 'duration_minutes' => 100, 'status' => 'published',
        ]);

        return $slug;
    }

    private function createVisitor(?int $userId, CarbonImmutable $expiresAt): UserSession
    {
        return UserSession::query()->create([
            'sid_hash' => random_bytes(32),
            'user_id' => $userId,
            'expires_at' => $expiresAt,
        ])->refresh();
    }
}
