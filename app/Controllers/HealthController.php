<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Support\ExceptionSummary;
use App\Core\Request;
use App\Core\Response;
use App\Core\View;
use App\Legacy\Models\HealthModel;
use PDOException;
use Throwable;

/**
 * HealthController — endpoint GET /health.
 *
 * Theo yêu cầu giai đoạn 2, mục 3:
 * - Controller gọi HealthModel, KHÔNG truy vấn DB trực tiếp.
 * - Khi DB thất bại, trả Response với HTTP 503, body chỉ thông báo tối thiểu
 *   ("service unavailable"). KHÔNG lộ mật khẩu, DSN, stack trace, exception
 *   message chi tiết ra response.
 * - Khi DB thành công, trả Response 200 với HTML render từ View.
 */
final class HealthController
{
    public function __construct(
        private readonly View $view,
        private readonly HealthModel $model
    ) {
    }

    public function check(Request $request): Response
    {
        try {
            $data = $this->model->now();
        } catch (PDOException $e) {
            // Log nội bộ để debug; KHÔNG đẩy sang response.
            error_log('[health] DB failure: ' . ExceptionSummary::of($e));
            return Response::serviceUnavailable(
                $this->renderUnavailable()
            );
        } catch (Throwable $e) {
            // Mọi lỗi khác (NullPointer, ...) cũng che lại.
            error_log('[health] unexpected failure: ' . ExceptionSummary::of($e));
            return Response::serviceUnavailable(
                $this->renderUnavailable()
            );
        }

        $html = $this->view->setLayout('main')->render('health/index', [
            'page_title' => 'Health — Cinema Booking',
            'db_now' => $data['now'],
        ]);

        return Response::ok($html);
    }

    private function renderUnavailable(): string
    {
        // Render ngoài layout để không phụ thuộc Bootstrap, tránh lỗi dây chuyền.
        $this->view->setLayout('');
        return $this->view->render('health/unavailable', [
            'page_title' => '503 — Service Unavailable',
        ]);
    }
}
