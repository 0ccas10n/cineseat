<?php

declare(strict_types=1);

namespace App\Http\Controllers\Staff;

use App\Http\Requests\Admin\FormBody;
use App\Http\Responses\AdminResponses;
use App\Services\Audit\AuditActor;
use App\Services\Ticket\TicketCheckinService;
use Illuminate\Database\Connection;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Throwable;

/** Trang quét vé và API check-in; đăng nhập, quyền và CSRF đã được AdminGate kiểm. */
final class CheckinController
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function page(Request $request): Response
    {
        // shortcut: ngoài vùng /staff thì staff vào bằng bookmark, thêm menu staff toàn cục khi có thêm trang staff.
        try {
            return AdminResponses::writablePage($request, 'staff.checkin', [
                'page_title' => 'Check-in vé',
                'staff_nav' => true,
                // Người vào được /admin (cùng quyền với route `GET /admin`) giữ menu quản trị đầy đủ.
                'admin_nav' => Gate::allows('bookings.view'),
            ], '[staff.checkin] unavailable: invalid CSRF token');
        } catch (Throwable $failure) {
            error_log('[staff.checkin] unavailable: ' . $failure::class);

            return AdminResponses::unavailablePage();
        }
    }

    public function checkIn(Request $request): Response
    {
        try {
            $userId = (int) Auth::id();
            // Request id do server sinh, không nhận từ client.
            $actor = AuditActor::forRequest($request, bin2hex(random_bytes(16)), 'staff', $userId);
            $token = FormBody::of($request)['token'] ?? null;
            $service = new TicketCheckinService($this->connection, (string) config('cinema.app.timezone', 'UTC'));
            $result = $service->checkIn(is_string($token) ? $token : '', $userId, $actor);
            $status = match ($result['outcome']) {
                'checked_in' => 200,
                'already_checked_in', 'ticket_void' => 409,
                'not_in_window' => 422,
                'ticket_not_found' => 404,
            };
            $data = ['ok' => $status === 200, 'result' => $result['outcome']];
            if (isset($result['ticket'])) {
                $data['ticket'] = $result['ticket'];
            }

            return $this->json($status, $data);
        } catch (Throwable $failure) {
            error_log('[staff.checkin] unavailable: ' . $failure::class);

            return $this->json(503, ['ok' => false, 'result' => 'service_unavailable']);
        }
    }

    /** @param array<string,mixed> $data */
    private function json(int $status, array $data): Response
    {
        return new Response(
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $status,
            ['Content-Type' => 'application/json; charset=utf-8', 'Cache-Control' => 'no-store']
        );
    }
}
