<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\UserSession;
use App\Services\Auth\AlreadyAuthenticatedException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;

final class VisitorService
{
    public const SESSION_KEY = 'visitor_id';

    public const AUTH_STARTED_AT = 'auth_started_at';

    private const TOUCH_INTERVAL_SECONDS = 60;

    public function current(): ?UserSession
    {
        $visitorId = session()->get(self::SESSION_KEY);
        if (!is_int($visitorId)) {
            return null;
        }

        $visitor = UserSession::query()->find($visitorId);
        if ($visitor === null || !$this->isActive($visitor)) {
            return null;
        }

        return $visitor;
    }

    public function isActive(UserSession $visitor): bool
    {
        return $visitor->revoked_at === null && $visitor->expires_at > CarbonImmutable::now('UTC');
    }

    public function ensure(): UserSession
    {
        $visitor = $this->current();
        if ($visitor !== null) {
            return $visitor;
        }

        // shortcut: hai request đầu chạy song song trong cùng session có thể tạo hai visitor, nâng cấp khi các request này có thể gắn hold hoặc booking vào hai visitor khác nhau.
        $userId = Auth::id();
        // Giữ định dạng BINARY(32) độc lập với ID phiên Laravel.
        $visitor = UserSession::query()->create([
            'sid_hash' => random_bytes(32),
            'user_id' => $userId,
            'expires_at' => $this->idleExpiry($userId !== null),
        ]);
        session()->put(self::SESSION_KEY, $visitor->id);

        return $visitor;
    }

    public function touch(UserSession $visitor): void
    {
        $expiresAt = $this->idleExpiry($visitor->user_id !== null);
        // shortcut: mốc gia hạn gần nhất suy từ expires_at trừ TTL hiện tại nên lệch khi TTL guest/auth khác nhau hoặc đổi cấu hình, thêm cột last_seen_at khi cần mốc chính xác.
        if ($expiresAt <= $visitor->expires_at->addSeconds(self::TOUCH_INTERVAL_SECONDS)) {
            return;
        }

        $visitor->expires_at = $expiresAt;
        $visitor->save();
    }

    public function attachUser(UserSession $visitor, int $userId): void
    {
        // Điều kiện nằm trong câu UPDATE để hai lần đăng nhập đồng thời không cùng nhận một visitor.
        $updated = UserSession::query()
            ->whereKey($visitor->id)
            ->whereNull('revoked_at')
            ->where(static function ($query) use ($userId): void {
                $query->whereNull('user_id')->orWhere('user_id', $userId);
            })
            ->update(['user_id' => $userId, 'updated_at' => $visitor->freshTimestampString()]);
        if ($updated === 0) {
            throw new AlreadyAuthenticatedException();
        }

        $visitor->user_id = $userId;
        $visitor->syncOriginalAttribute('user_id');
    }

    public function detachUser(UserSession $visitor, int $userId): void
    {
        UserSession::query()
            ->whereKey($visitor->id)
            ->where('user_id', $userId)
            ->update(['user_id' => null, 'updated_at' => $visitor->freshTimestampString()]);

        $visitor->user_id = null;
        $visitor->syncOriginalAttribute('user_id');
    }

    public function revoke(): void
    {
        // Thu hồi theo ID thay vì current() để visitor vừa hết hạn cũng không dùng lại được.
        $visitorId = session()->get(self::SESSION_KEY);
        if (is_int($visitorId)) {
            $now = (new UserSession())->freshTimestampString();
            UserSession::query()
                ->whereKey($visitorId)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $now, 'updated_at' => $now]);
        }

        session()->forget(self::SESSION_KEY);
    }

    private function idleExpiry(bool $authenticated): CarbonImmutable
    {
        $ttlKey = $authenticated ? 'ttl_auth_idle_seconds' : 'ttl_guest_idle_seconds';

        return CarbonImmutable::now('UTC')->addSeconds((int) config('cinema.app.session.' . $ttlKey));
    }
}
