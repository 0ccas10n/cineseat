<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Role;
use App\Models\User;
use App\Services\Auth\AccountLockedException;
use App\Services\Auth\AlreadyAuthenticatedException;
use App\Services\Auth\EmailTakenException;
use App\Services\Auth\GoogleEmailTakenException;
use App\Services\Auth\GoogleIdentity;
use App\Services\Auth\InvalidCredentialsException;
use App\Services\Auth\ServiceUnavailableException;
use App\Services\Auth\ValidationException;
use App\Support\PhoneNumber;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PDOException;

final class AuthService
{
    // Hash bcrypt cost 12 để lượt thử với email chưa đăng ký vẫn kiểm tra mật khẩu.
    private const DUMMY_PASSWORD_HASH = '$2y$12$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2uheWG/igi.';

    public function __construct(private readonly VisitorService $visitors)
    {
    }

    public function login(string $email, #[\SensitiveParameter] string $password): User
    {
        if (Auth::check()) {
            throw new AlreadyAuthenticatedException();
        }
        self::validateLogin($email, $password);

        try {
            $user = User::query()->where('email', strtolower(trim($email)))->first();
            if ($user === null) {
                Hash::check($password, self::DUMMY_PASSWORD_HASH);
                throw new InvalidCredentialsException();
            }
            if ($user->status !== 'active') {
                throw new AccountLockedException();
            }
            // Tài khoản chỉ dùng Google không có mật khẩu: vẫn băm hash giả để thời gian phản hồi như email lạ.
            if ($user->password_hash === null) {
                Hash::check($password, self::DUMMY_PASSWORD_HASH);
                throw new InvalidCredentialsException();
            }
            if (!Hash::check($password, $user->password_hash)) {
                throw new InvalidCredentialsException();
            }

            $this->startSession($user);

            return $user;
        } catch (PDOException $e) {
            throw new ServiceUnavailableException(previous: $e);
        }
    }

    /**
     * Đăng nhập bằng danh tính Google (Q21): tìm theo `sub`, chưa có thì tạo tài khoản `customer` không mật khẩu.
     * Email trùng tài khoản mật khẩu thì từ chối, không tự liên kết (D2).
     */
    public function loginWithGoogle(GoogleIdentity $identity): User
    {
        if (Auth::check()) {
            throw new AlreadyAuthenticatedException();
        }
        if (!$identity->emailVerified) {
            throw new ValidationException('email', 'Email Google chưa được xác minh');
        }

        try {
            $user = User::query()->where('google_sub', $identity->sub)->first()
                ?? $this->createGoogleUser($identity);
            if ($user->status !== 'active') {
                throw new AccountLockedException();
            }
            $this->startSession($user);

            return $user;
        } catch (PDOException $e) {
            throw new ServiceUnavailableException(previous: $e);
        }
    }

    private function createGoogleUser(GoogleIdentity $identity): User
    {
        if (User::query()->where('email', $identity->email)->exists()) {
            throw new GoogleEmailTakenException();
        }
        $name = $identity->name !== '' ? $identity->name : explode('@', $identity->email)[0];

        try {
            return DB::transaction(static function () use ($identity, $name): User {
                $user = User::query()->create([
                    'email' => $identity->email,
                    'password_hash' => null,
                    'google_sub' => $identity->sub,
                    'full_name' => mb_substr($name, 0, 150),
                    // Ghi rõ: model vừa tạo không mang giá trị mặc định của cột, mà ngay sau đó phải kiểm `status`.
                    'status' => 'active',
                    'email_verified_at' => CarbonImmutable::now('UTC'),
                ]);
                $role = Role::query()->where('code', 'customer')->first();
                if ($role === null) {
                    throw new ServiceUnavailableException();
                }
                $user->roles()->attach($role->id, ['created_at' => CarbonImmutable::now('UTC')]);

                return $user;
            });
        } catch (UniqueConstraintViolationException $exception) {
            $detail = (string) ($exception->errorInfo[2] ?? '');
            // Tab khác vừa tạo user cùng `sub`: dùng luôn user đó.
            if (str_contains($detail, 'uq_users_google_sub')) {
                $user = User::query()->where('google_sub', $identity->sub)->first();
                if ($user !== null) {
                    return $user;
                }
            }
            if (str_contains($detail, 'uq_users_email')) {
                throw new GoogleEmailTakenException();
            }
            throw new ServiceUnavailableException(previous: $exception);
        }
    }

    /** Gắn visitor hiện tại với user rồi mở phiên đăng nhập; lỗi storage thì trả phiên guest về như cũ. */
    private function startSession(User $user): void
    {
        // Ghi DB trước khi đổi trạng thái auth trong bộ nhớ, để lỗi storage giữ nguyên phiên guest.
        $visitor = $this->visitors->ensure();
        $previousUserId = $visitor->user_id;
        $this->visitors->attachUser($visitor, $user->id);

        try {
            // Auth::login() xoay ID phiên và xóa hàng session cũ nên vẫn có thể lỗi storage.
            Auth::login($user);
            session()->regenerate();
            session()->put(
                VisitorService::AUTH_STARTED_AT,
                CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
            );
        } catch (PDOException $error) {
            // Chỉ bù cho lỗi storage; lỗi lập trình để nguyên, visitor còn user_id thì middleware tự bỏ khỏi phiên guest.
            Auth::logout();
            if ($previousUserId === null) {
                try {
                    $this->visitors->detachUser($visitor, $user->id);
                } catch (PDOException) {
                    // Giữ lỗi gốc; visitor kẹt user_id sẽ bị ValidateVisitorSession bỏ khỏi phiên guest, hold/booking cũ vẫn gắn visitor đó.
                }
            }
            throw $error;
        }
    }

    public function register(
        string $email,
        #[\SensitiveParameter] string $password,
        string $fullName,
        ?string $phone
    ): User {
        self::validateRegistration($email, $password, $fullName, $phone);
        $email = strtolower(trim($email));

        try {
            if (User::query()->where('email', $email)->exists()) {
                throw new EmailTakenException();
            }
            $passwordHash = Hash::driver('bcrypt')->make($password, ['rounds' => 12]);

            return DB::transaction(static function () use ($email, $passwordHash, $fullName, $phone): User {
                $user = User::query()->create([
                    'email' => $email,
                    'password_hash' => $passwordHash,
                    'full_name' => trim($fullName),
                    'phone' => $phone,
                ]);
                $role = Role::query()->where('code', 'customer')->first();
                if ($role === null) {
                    throw new ServiceUnavailableException();
                }

                $user->roles()->attach($role->id, ['created_at' => CarbonImmutable::now('UTC')]);

                return $user;
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (str_contains((string) ($exception->errorInfo[2] ?? ''), 'uq_users_email')) {
                throw new EmailTakenException();
            }
            throw new ServiceUnavailableException(previous: $exception);
        } catch (PDOException $e) {
            throw new ServiceUnavailableException(previous: $e);
        }
    }

    public function logout(): void
    {
        // Thu hồi trước: lỗi storage khi đó trả 503 mà phiên đăng nhập vẫn nguyên vẹn.
        $this->visitors->revoke();
        Auth::logout();
        session()->invalidate();
        session()->regenerateToken();
    }

    public static function validateLogin(string $email, #[\SensitiveParameter] string $password): void
    {
        if (trim($email) === '' || $password === '') {
            throw new ValidationException('email', 'Email và password là bắt buộc');
        }
    }

    public static function validateRegistration(
        string $email,
        #[\SensitiveParameter] string $password,
        string $fullName,
        ?string $phone
    ): void {
        if (filter_var(trim($email), FILTER_VALIDATE_EMAIL) === false) {
            throw new ValidationException('email', 'Email không hợp lệ');
        }
        if (strlen($password) < 8) {
            throw new ValidationException('password', 'Password tối thiểu 8 ký tự');
        }
        $nameLength = mb_strlen(trim($fullName));
        if ($nameLength < 1 || $nameLength > 150) {
            throw new ValidationException('full_name', 'Họ tên phải 1-150 ký tự');
        }
        if ($phone !== null && (strlen($phone) > 20 || !PhoneNumber::isValid($phone))) {
            throw new ValidationException('phone', 'Số điện thoại không hợp lệ (ví dụ 0901234567)');
        }
    }
}
