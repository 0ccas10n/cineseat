<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Support\ExceptionSummary;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use PDOException;
use Throwable;

/**
 * `GET /health`: ứng dụng còn đọc được DB hay không. Route nằm ngoài nhóm `web` nên không đọc, không ghi
 * phiên. Lỗi chỉ ghi tóm tắt đã che; body không bao giờ chứa DSN, mật khẩu hay message của exception.
 */
final class HealthController
{
    public function __invoke(): Response
    {
        try {
            $row = DB::connection()->selectOne('SELECT NOW() AS `now`');
            if ($row === null || !isset($row->now)) {
                throw new PDOException('SELECT NOW() returned no rows');
            }

            return response(view('health.index', [
                'page_title' => 'Health — Cinema Booking',
                'db_now' => (string) $row->now,
                'nav_guest' => true,
            ])->render());
        } catch (Throwable $error) {
            $kind = $error instanceof PDOException ? 'DB failure' : 'unexpected failure';
            error_log("[health] {$kind}: " . ExceptionSummary::of($error));

            return response(view('health.unavailable', ['page_title' => '503 — Service Unavailable'])->render(), 503);
        }
    }
}
