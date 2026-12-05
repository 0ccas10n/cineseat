<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auth;

use App\Console\Commands\CreateAccount;
use App\Services\AuthService;
use App\Tests\Support\VerifyDatabaseIdentity;
use App\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `cinema:create-account` trên DB verify: tạo mới kèm vai trò, cấp vai trò cho tài khoản đã có mà không đổi
 * mật khẩu, từ chối mật khẩu không khớp/ngắn và vai trò lạ. Dọn theo đuôi email riêng của test.
 */
final class CreateAccountCommandTest extends TestCase
{
    private const DOMAIN = '@create-account.test';
    private const PASSWORD = 'admin-pass-for-tests';

    protected function setUp(): void
    {
        parent::setUp();
        VerifyDatabaseIdentity::assert(DB::connection()->getPdo());
        $this->assertSame(0, $this->userCount(), 'DB verify đã có tài khoản của test này; dừng để không xóa nhầm.');
    }

    protected function tearDown(): void
    {
        DB::delete("DELETE ur FROM user_roles ur JOIN users u ON u.id = ur.user_id WHERE u.email LIKE '%" . self::DOMAIN . "'");
        DB::delete("DELETE FROM users WHERE email LIKE '%" . self::DOMAIN . "'");
        parent::tearDown();
    }

    public function test_creates_admin_with_customer_and_admin_roles(): void
    {
        $exit = $this->runCommand(['email' => 'Boss' . self::DOMAIN, '--name' => 'Chủ rạp', '--role' => 'admin'], [self::PASSWORD, self::PASSWORD]);

        $this->assertSame(0, $exit);
        $this->assertSame(['admin', 'customer'], $this->roles('boss' . self::DOMAIN));
        $hash = (string) DB::scalar('SELECT password_hash FROM users WHERE email = ?', ['boss' . self::DOMAIN]);
        $this->assertTrue(Hash::driver('bcrypt')->check(self::PASSWORD, $hash));
    }

    public function test_existing_account_gets_role_without_password_prompt_and_rerun_is_noop(): void
    {
        app(AuthService::class)->register('staff' . self::DOMAIN, 'original-password', 'Nhân viên', null);
        $hashBefore = DB::scalar('SELECT password_hash FROM users WHERE email = ?', ['staff' . self::DOMAIN]);

        for ($run = 0; $run < 2; $run++) {
            $this->assertSame(0, $this->runCommand(['email' => 'staff' . self::DOMAIN, '--role' => 'staff'], []));
        }

        $this->assertSame(['customer', 'staff'], $this->roles('staff' . self::DOMAIN));
        $this->assertSame($hashBefore, DB::scalar('SELECT password_hash FROM users WHERE email = ?', ['staff' . self::DOMAIN]));
    }

    public function test_refuses_bad_input_without_creating_anything(): void
    {
        $email = 'a' . self::DOMAIN;
        $this->assertSame(2, $this->runCommand(['email' => $email, '--name' => 'A', '--role' => 'root'], []), 'vai trò lạ');
        $this->assertSame(2, $this->runCommand(['email' => $email, '--role' => 'admin'], []), 'thiếu họ tên');
        $this->assertSame(2, $this->runCommand(['email' => $email, '--name' => 'A', '--role' => 'admin'], [self::PASSWORD, 'something-else-entirely']), 'không khớp');
        $this->assertSame(2, $this->runCommand(['email' => $email, '--name' => 'A', '--role' => 'admin'], ['short-pass1', 'short-pass1']), 'admin mật khẩu 11 ký tự');
        $this->assertSame(2, $this->runCommand(['email' => 'not-an-email', '--name' => 'A'], [self::PASSWORD, self::PASSWORD]), 'email sai');

        $this->assertSame(0, $this->userCount());
        $this->assertSame(0, (int) DB::scalar("SELECT COUNT(*) FROM users WHERE email = 'not-an-email'"));
    }

    /**
     * Chạy lệnh qua CommandTester để trả lời câu hỏi mật khẩu (dự án không cài Mockery nên không dùng expectsQuestion).
     *
     * @param array<string,string> $arguments
     * @param list<string> $inputs
     */
    private function runCommand(array $arguments, array $inputs): int
    {
        $command = $this->app->make(CreateAccount::class);
        $command->setLaravel($this->app);
        $tester = new CommandTester($command);
        $tester->setInputs($inputs);

        return $tester->execute($arguments);
    }

    private function userCount(): int
    {
        return (int) DB::scalar("SELECT COUNT(*) FROM users WHERE email LIKE '%" . self::DOMAIN . "'");
    }

    /** @return list<string> */
    private function roles(string $email): array
    {
        return array_map(
            static fn ($row): string => (string) $row->code,
            DB::select('SELECT r.code FROM user_roles ur JOIN roles r ON r.id = ur.role_id JOIN users u ON u.id = ur.user_id WHERE u.email = ? ORDER BY r.code', [$email])
        );
    }
}
