<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Admin\DashboardRequest;
use App\Http\Responses\AdminResponses;
use App\Services\Admin\AdminDashboard;
use App\Services\Payment\PaymentGatewayRegistry;
use App\Support\ExceptionSummary;
use Illuminate\Database\Connection;
use Illuminate\Http\Response;
use Throwable;

/** JSON của trang tổng quan quản trị: danh sách rạp, rạp và ngày đang xem, số liệu. */
final class DashboardController
{
    public function __construct(private readonly Connection $connection)
    {
    }

    public function summary(DashboardRequest $request): Response
    {
        try {
            $dashboard = new AdminDashboard($this->connection, app(PaymentGatewayRegistry::class));
            $cinemas = $dashboard->cinemas();
            $cinema = $request->cinemaId() === null
                ? ($cinemas[0] ?? null)
                : (array_column($cinemas, null, 'id')[$request->cinemaId()] ?? null);
            if ($cinema === null && $request->cinemaId() !== null) {
                return $this->respond(404, ['ok' => false, 'error' => 'cinema_not_found']);
            }
            $date = $cinema === null ? null : $request->day() ?? $dashboard->today($cinema['timezone']);
            $payload = [
                'ok' => true,
                'cinemas' => $cinemas,
                'cinema_id' => $cinema['id'] ?? null,
                'date' => $date,
                'summary' => $cinema === null ? null : $dashboard->summary($cinema['id'], $date),
                'trend' => $cinema === null ? null : $dashboard->trend($cinema['id'], $date),
            ];
            if ($cinema !== null) {
                // Hai lần đọc là hai snapshot: ngày đang xem lấy đúng số của thẻ để thẻ và cột cuối không lệch.
                $payload['trend'][6] = ['date' => $date, 'net_vnd' => $payload['summary']['net_vnd'],
                    'tickets_sold' => $payload['summary']['tickets_sold']];
            }
        } catch (Throwable $e) {
            error_log('[admin.dashboard] failure: ' . ExceptionSummary::of($e));

            return $this->respond(503, ['ok' => false, 'error' => 'service_unavailable']);
        }

        return $this->respond(200, $payload);
    }

    /** @param array<string,mixed> $payload */
    private function respond(int $status, array $payload): Response
    {
        return AdminResponses::json($status, $payload)->header('Cache-Control', 'no-store');
    }
}
