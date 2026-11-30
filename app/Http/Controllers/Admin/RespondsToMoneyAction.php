<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Responses\AdminResponses;
use App\Services\Audit\AuditActor;
use App\Support\ExceptionSummary;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Throwable;

/** Phần chung của route ghi tiền: actor lấy từ phiên, mọi response `no-store`, lỗi lạ chỉ lộ mã cố định. */
trait RespondsToMoneyAction
{
    private function actor(Request $request): AuditActor
    {
        // Request id do server sinh, không nhận từ client.
        return AuditActor::forRequest($request, bin2hex(random_bytes(16)), 'staff', (int) Auth::id());
    }

    /** @param array<string,mixed> $data */
    private function done(array $data = []): Response
    {
        return AdminResponses::json(200, ['ok' => true] + $data)->header('Cache-Control', 'no-store');
    }

    private function refused(int $status, string $code): Response
    {
        return AdminResponses::jsonError($status, $code)->header('Cache-Control', 'no-store');
    }

    /** Log không mang dữ liệu người vận hành nhập (`ExceptionSummary` đã che). */
    private function unavailable(string $context, Throwable $e, string $code = 'service_unavailable'): Response
    {
        error_log("[{$context}] failure: " . ExceptionSummary::of($e));

        return $this->refused(503, $code);
    }
}
