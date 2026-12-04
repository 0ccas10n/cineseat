<?php

declare(strict_types=1);

namespace App\Tests\Feature\Auth;

use App\Models\Role;
use App\Models\User;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\Attributes\DataProvider;

/** Đăng nhập xong đi đâu, và menu trang khách hiện link quản trị theo quyền thật của tài khoản. */
final class LoginRedirectTest extends AuthTestCase
{
    public function test_admin_goes_to_dashboard(): void
    {
        $this->assertRedirectLocation($this->loginAs($this->userWithRole('admin')), '/admin');
    }

    public function test_staff_goes_to_checkin(): void
    {
        $this->assertRedirectLocation($this->loginAs($this->userWithRole('staff')), '/staff/checkin');
    }

    public function test_return_to_wins_over_role_home(): void
    {
        $response = $this->loginAs($this->userWithRole('admin'), '/showtimes/seats?showtime_id=7');

        $this->assertRedirectLocation($response, '/showtimes/seats?showtime_id=7');
    }

    #[DataProvider('unsafeReturnTo')]
    public function test_unsafe_return_to_falls_back(string $returnTo): void
    {
        $this->assertRedirectLocation($this->loginAs($this->createUser(), $returnTo), '/');
    }

    public static function unsafeReturnTo(): iterable
    {
        yield 'protocol-relative' => ['//evil.example/x'];
        yield 'backslash' => ['/\\evil.example'];
        yield 'absolute' => ['https://evil.example/'];
        yield 'relative' => ['movies'];
        yield 'login loop' => ['/login'];
        yield 'logout' => ['/logout?x=1'];
        yield 'newline' => ["/movies\r\nX: y"];
    }

    public function test_login_form_keeps_same_origin_referer_only(): void
    {
        $page = $this->newBrowser()->withHeader('Referer', url('/movies?slug=abc'))->get('/login');
        $page->assertOk()->assertSee('name="return_to" value="/movies?slug=abc"', false);

        $foreign = $this->newBrowser()->withHeader('Referer', 'http://evil.example/movies')->get('/login');
        $foreign->assertOk()->assertSee('name="return_to" value=""', false);
    }

    public function test_failed_login_keeps_return_to(): void
    {
        $guest = $this->guest();
        $response = $this->submit('/login', $guest, [
            'email' => $this->email(),
            'password' => self::PASSWORD,
            'return_to' => '/movies?slug=abc',
        ]);

        $response->assertSee('name="return_to" value="/movies?slug=abc"', false);
    }

    #[DataProvider('menuByRole')]
    public function test_customer_pages_show_links_by_permission(?string $role, bool $admin, bool $checkin): void
    {
        $user = $role === null ? $this->createUser() : $this->userWithRole($role);
        $home = $this->newBrowser($this->cookie($this->authenticated($user)))->get('/');

        $home->assertOk()->assertSee($user->full_name);
        self::assertSame($admin, str_contains($home->getContent(), 'href="/admin"'));
        self::assertSame($checkin, str_contains($home->getContent(), 'href="/staff/checkin"'));
    }

    public static function menuByRole(): iterable
    {
        yield 'customer' => [null, false, false];
        yield 'staff' => ['staff', false, true];
        yield 'admin' => ['admin', true, true];
    }

    private function loginAs(User $user, ?string $returnTo = null): \Illuminate\Testing\TestResponse
    {
        $form = ['email' => $user->email, 'password' => self::PASSWORD];
        if ($returnTo !== null) {
            $form['return_to'] = $returnTo;
        }

        return $this->submit('/login', $this->guest(), $form);
    }

    private function userWithRole(string $code): User
    {
        $user = $this->createUser();
        $role = Role::firstOrCreate(['code' => $code], ['name' => $code]);
        $user->roles()->attach($role->id, ['created_at' => CarbonImmutable::now('UTC')]);

        return $user;
    }
}
