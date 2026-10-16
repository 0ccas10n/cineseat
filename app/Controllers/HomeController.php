<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\View;

/**
 * HomeController — xử lý route trang chủ và trang lỗi.
 *
 * Giai đoạn 2 chỉ render trang welcome tối giản, chưa có danh sách phim.
 * Controller không truy cập DB (theo ranh giới MVC trong docs/architecture.md).
 */
final class HomeController
{
    public function __construct(
        private readonly View $view
    ) {
    }

    public function index(Request $request): string
    {
        $this->view->setLayout('main');
        return $this->view->render('home/index', [
            'page_title' => 'Cinema Booking',
            'page_description' => 'Đặt vé xem phim online — nhanh chóng và dễ dàng.',
        ]);
    }

    public function notFound(Request $request): string
    {
        $this->view->setLayout('');
        return $this->view->render('errors/404', [
            'page_title' => '404 — Không tìm thấy trang',
        ]);
    }

    public function methodNotAllowed(Request $request, array $allowed): string
    {
        $this->view->setLayout('');
        return $this->view->render('errors/405', [
            'page_title' => '405 — Phương thức không được phép',
            'method' => $request->getMethod(),
            'path' => $request->getPath(),
            'allow' => $allowed,
        ]);
    }
}