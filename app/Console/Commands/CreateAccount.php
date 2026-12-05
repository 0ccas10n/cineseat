<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use App\Services\Auth\ValidationException;
use App\Services\AuthService;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Throwable;

/**
 * Tạo tài khoản hoặc cấp vai trò từ dòng lệnh, vì chưa có trang quản lý tài khoản.
 * Email chưa có: hỏi mật khẩu ẩn hai lần rồi đăng ký qua AuthService (kèm vai trò customer) và gắn thêm vai trò.
 * Email đã có: chỉ gắn thêm vai trò, không đổi mật khẩu. Exit: 0 ổn, 1 lỗi, 2 sai tham số/mật khẩu.
 */
final class CreateAccount extends Command
{
    public const ROLES = ['admin', 'staff', 'customer'];

    /** Tài khoản admin/staff cần mật khẩu dài hơn mức 8 ký tự của đăng ký thường. */
    public const MIN_PRIVILEGED_PASSWORD_LENGTH = 12;

    protected $signature = 'cinema:create-account
        {email : Email đăng nhập}
        {--name= : Họ tên (bắt buộc khi tạo mới)}
        {--role=customer : admin, staff hoặc customer}';

    protected $description = 'Tạo tài khoản (admin/staff/customer) hoặc cấp vai trò cho tài khoản đã có';

    public function handle(AuthService $auth): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $roleCode = (string) $this->option('role');
        if (!in_array($roleCode, self::ROLES, true)) {
            $this->error('[create-account] --role phải là một trong: ' . implode(', ', self::ROLES));

            return 2;
        }

        try {
            $role = Role::query()->where('code', $roleCode)->first();
            if ($role === null) {
                $this->error("[create-account] Thiếu vai trò '{$roleCode}' trong database. Chạy: php artisan db:seed");

                return 1;
            }

            $user = User::query()->where('email', $email)->first();
            if ($user === null) {
                $user = $this->register($auth, $email);
                if ($user === null) {
                    return 2;
                }
                $this->info("[create-account] Đã tạo tài khoản {$email}.");
            } else {
                $this->line("[create-account] {$email} đã có, giữ nguyên mật khẩu.");
            }

            if ($user->roles()->where('roles.id', $role->id)->exists()) {
                $this->line("[create-account] {$email} đã có vai trò {$roleCode}.");
            } else {
                $user->roles()->attach($role->id, ['created_at' => CarbonImmutable::now('UTC')]);
                $this->info("[create-account] Đã cấp vai trò {$roleCode} cho {$email}.");
            }
        } catch (Throwable $e) {
            $this->error('[create-account] ' . get_class($e) . ': ' . $e->getMessage());

            return 1;
        }

        return 0;
    }

    private function register(AuthService $auth, string $email): ?User
    {
        $name = trim((string) $this->option('name'));
        if ($name === '') {
            $this->error('[create-account] Tài khoản mới cần --name="Họ tên".');

            return null;
        }

        $password = (string) $this->secret('Mật khẩu');
        if ((string) $this->secret('Nhập lại mật khẩu') !== $password) {
            $this->error('[create-account] Hai lần nhập mật khẩu không khớp.');

            return null;
        }
        if ($this->option('role') !== 'customer' && mb_strlen($password) < self::MIN_PRIVILEGED_PASSWORD_LENGTH) {
            $this->error('[create-account] Tài khoản admin/staff cần mật khẩu tối thiểu ' . self::MIN_PRIVILEGED_PASSWORD_LENGTH . ' ký tự.');

            return null;
        }

        try {
            return $auth->register($email, $password, $name, null);
        } catch (ValidationException $e) {
            $this->error('[create-account] ' . $e->getMessage());

            return null;
        }
    }
}
