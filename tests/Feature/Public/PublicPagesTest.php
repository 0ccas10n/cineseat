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
        $this->get('/health')->assertOk()->assertHeaderMissing('Set-Cookie');
        $this->assertSame($sessions, DB::table('sessions')->count());

        $visitors = UserSession::query()->count();
        $slug = $this->createMovie();
        $this->statements = [];

        foreach (['/', '/movies?slug=' . $slug] as $uri) {
            $response = $this->get($uri)->assertOk()->assertSessionMissing(VisitorService::SESSION_KEY);

            // Khách mới: cookie phiên và XSRF-TOKEN của Laravel (Q-P5-14), không có visitor.
            $names = array_map(static fn (Cookie $cookie): string => $cookie->getName(), $response->headers->getCookies());
            sort($names);
            $this->assertSame(['XSRF-TOKEN', 'cinema_session'], $names, $uri);
        }

        $this->assertSame($visitors, UserSession::query()->count());
        $this->assertSame([], $this->writes('user_sessions'));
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

    #[DataProvider('userStatuses')]
    public function test_nav_follows_account_status_through_web(string $status, string $shown, string $hidden): void
    {
        $user = User::query()->create([
            'email' => 'p5-' . bin2hex(random_bytes(8)) . '@example.com',
            'password_hash' => 'x',
            'full_name' => 'P5 Nav',
            'status' => $status,
        ]);
        $visitor = $this->createVisitor((int) $user->id, CarbonImmutable::now('UTC')->addHour());

        $body = (string) $this->withSession([
            Auth::guard()->getName() => $user->id,
            VisitorService::SESSION_KEY => $visitor->id,
            VisitorService::AUTH_STARTED_AT => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
        ])->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('href="' . $shown . '"', $body);
        $this->assertStringNotContainsString('href="' . $hidden . '"', $body);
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
