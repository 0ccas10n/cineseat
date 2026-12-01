<?php

declare(strict_types=1);

namespace App\Tests\Feature\Auth;

use App\Models\Role;
use App\Models\User;
use App\Services\VisitorService;

final class RegisterTest extends AuthTestCase
{
    public function test_register_validation_renders_form_with_original_message(): void
    {
        $guest = $this->guest();
        $form = $this->registration();
        $form['password'] = 'Short!';

        $this->submit('/register', $guest, $form)
            ->assertUnprocessable()
            ->assertHeaderMissing('Location')
            ->assertSeeText('Password tối thiểu 8 ký tự')
            ->assertSee('name="_token"', false)
            ->assertSee($form['email'])
            ->assertDontSee($form['password']);

        self::assertFalse(User::where('email', $form['email'])->exists());
    }

    public function test_register_form_uses_persisted_laravel_csrf_token(): void
    {
        $before = $this->connection->table('user_sessions')->count();

        $form = $this->newBrowser()->get('/register')->assertOk();

        $form->assertSee('name="_token"', false)->assertSee($this->csrf($form));
        self::assertArrayNotHasKey(VisitorService::SESSION_KEY, $this->sessionData($form));
        self::assertSame($before, $this->connection->table('user_sessions')->count());
    }

    public function test_register_without_customer_role_rolls_back_user_and_role_link(): void
    {
        $customer = Role::firstOrCreate(['code' => 'customer'], ['name' => 'Khách hàng']);
        $links = $this->connection->table('user_roles');
        // Gỡ liên kết bị khóa ngoại RESTRICT trong transaction fixture trước khi xóa role.
        (clone $links)->where('role_id', $customer->id)->delete();
        self::assertTrue($customer->delete());
        $linksBefore = $links->count();
        $form = $this->registration();
        $this->assertDatabaseMissing('roles', ['code' => 'customer'], 'mysql');

        $this->submit('/register', $this->guest(), $form)->assertServiceUnavailable();

        $this->assertDatabaseMissing('users', ['email' => $form['email']], 'mysql');
        self::assertSame($linksBefore, $links->count());
    }
}
