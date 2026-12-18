<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\BookingMailResendRequest;
use App\Services\Admin\BookingMailResendService;
use App\Services\Crypto\TokenVault;
use Illuminate\Database\Connection;
use Illuminate\Http\Response;

/** `POST /api/admin/bookings/resend-mail`: xếp một mail xác nhận mới cho đơn đã thanh toán. */
final class BookingMailController
{
    use RespondsToAdminAction;

    public function __construct(private readonly Connection $connection)
    {
    }

    public function resend(BookingMailResendRequest $request): Response
    {
        return $this->run('bookings.resend-mail', function () use ($request): array {
            // Dựng TokenVault ở đây (không inject vào constructor): thiếu khóa thì thành 503 của `run`, không phải 500
            // trước cả bước kiểm tra đầu vào.
            (new BookingMailResendService($this->connection, app(TokenVault::class)))->resend($request->bookingCode());

            return [200, ['outcome' => 'queued']];
        });
    }
}
