<?php

declare(strict_types=1);

namespace App\Http\Controllers\Booking;

use App\Http\Responses\PublicResponses;
use App\Services\IdempotencyService;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** JSON, thời gian và header Idempotency-Key chung của API giữ ghế/đặt vé. */
trait FormatsBookingResponses
{
    /** @param array<string,mixed> $payload */
    private function json(int $status, array $payload): Response
    {
        return PublicResponses::json($payload, $status, JSON_UNESCAPED_UNICODE);
    }

    /** @param array<string,mixed> $extra */
    private function error(int $status, string $error, array $extra = []): Response
    {
        return $this->json($status, ['ok' => false, 'error' => $error] + $extra);
    }

    /** `Y-m-d H:i:s[.u]` UTC từ DB → RFC 3339 microsecond `…Z` như API admin. */
    private function rfc3339(string $value): string
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }

    /** @return string|false|null null = không gửi header; false = gửi nhưng sai dạng. */
    private function idempotencyKey(Request $request): string|false|null
    {
        $key = $request->server('HTTP_IDEMPOTENCY_KEY');
        if ($key === null) {
            return null;
        }

        return is_string($key) && preg_match(IdempotencyService::KEY_PATTERN, $key) === 1 ? $key : false;
    }
}
