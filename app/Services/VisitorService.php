<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\UserSession;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;

final class VisitorService
{
    public const SESSION_KEY = 'visitor_id';

    public const AUTH_STARTED_AT = 'auth_started_at';

    public function current(): ?UserSession
    {
        $visitorId = session()->get(self::SESSION_KEY);
        if (!is_int($visitorId)) {
            return null;
        }

        $visitor = UserSession::query()->find($visitorId);
        if ($visitor === null || $visitor->revoked_at !== null || $visitor->expires_at <= CarbonImmutable::now('UTC')) {
            return null;
        }

        return $visitor;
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
        $visitor->expires_at = $this->idleExpiry($visitor->user_id !== null);
        $visitor->save();
    }

    public function attachUser(UserSession $visitor, int $userId): void
    {
        $visitor->user_id = $userId;
        $visitor->save();
    }

    public function revoke(): void
    {
        $visitor = $this->current();
        if ($visitor !== null) {
            $visitor->revoked_at = CarbonImmutable::now('UTC');
            $visitor->save();
        }

        session()->forget(self::SESSION_KEY);
    }

    private function idleExpiry(bool $authenticated): CarbonImmutable
    {
        $ttlKey = $authenticated ? 'ttl_auth_idle_seconds' : 'ttl_guest_idle_seconds';

        return CarbonImmutable::now('UTC')->addSeconds((int) config('cinema.app.session.' . $ttlKey));
    }
}
