<?php

declare(strict_types=1);

/**
 * config/permissions.php — RBAC theo permission (F1b, TASKS 13.2).
 *
 * - `permissions`: danh sách permission hợp lệ; role/route tham chiếu tên ngoài
 *   danh sách ⇒ App\Services\Auth\Permissions ném lỗi cấu hình khi boot.
 * - `roles`: mã role (bảng `roles.code`) → permission. Role không có ở đây không được cấp gì.
 * - `routes`: "METHOD /path" khớp chính xác Request::getPath() → permission. Phải trùng đúng tập
 *   route Router đăng ký trong /api/admin, /admin, /api/staff, /staff; path chưa map ⇒ 403.
 */
return [
    'permissions' => [
        'catalog.manage',
        'bookings.view',
        'payments.review',
        'refunds.request',
        'refunds.approve',
        'refunds.record',
        'audit.view',
        'outbox.resend',
        'checkin.perform',
        'bookings.view_basic',
    ],
    'roles' => [
        // Admin liệt kê tường minh cả quyền staff để tự check-in được (D2).
        'admin' => [
            'catalog.manage',
            'bookings.view',
            'payments.review',
            'refunds.request',
            'refunds.approve',
            'refunds.record',
            'audit.view',
            'outbox.resend',
            'checkin.perform',
            'bookings.view_basic',
        ],
        'staff' => [
            'checkin.perform',
            'bookings.view_basic',
        ],
        'customer' => [],
    ],
    'routes' => [
        'GET /admin/showtimes' => 'catalog.manage',
        'GET /admin/showtimes/detail' => 'catalog.manage',
        'GET /admin/showtimes/create' => 'catalog.manage',
        'GET /admin/movies' => 'catalog.manage',
        'GET /admin/rooms' => 'catalog.manage',
        'GET /api/admin/showtimes' => 'catalog.manage',
        'POST /api/admin/showtimes' => 'catalog.manage',
        'GET /api/admin/showtimes/detail' => 'catalog.manage',
        'POST /api/admin/showtimes/publish' => 'catalog.manage',
        'POST /api/admin/showtimes/update' => 'catalog.manage',
        'POST /api/admin/showtimes/cancel' => 'catalog.manage',
        'GET /api/admin/movies' => 'catalog.manage',
        'POST /api/admin/movies' => 'catalog.manage',
        'GET /api/admin/movies/detail' => 'catalog.manage',
        'POST /api/admin/movies/update' => 'catalog.manage',
        'POST /api/admin/movies/archive' => 'catalog.manage',
        'GET /api/admin/rooms' => 'catalog.manage',
        'POST /api/admin/rooms' => 'catalog.manage',
        'GET /api/admin/rooms/detail' => 'catalog.manage',
        'GET /api/admin/rooms/seats' => 'catalog.manage',
        'POST /api/admin/rooms/update' => 'catalog.manage',
        'POST /api/admin/rooms/seats/update' => 'catalog.manage',
        'GET /api/admin/tmdb/search' => 'catalog.manage',
        'GET /api/admin/tmdb/preview' => 'catalog.manage',
        'GET /api/admin/tmdb/imported' => 'catalog.manage',
        'POST /api/admin/tmdb/import' => 'catalog.manage',
        'GET /admin/payments' => 'payments.review',
        'GET /api/admin/payments' => 'payments.review',
        'GET /api/admin/payments/detail' => 'payments.review',
        'POST /api/admin/payments/requeue' => 'payments.review',
        'POST /api/admin/payments/dismiss' => 'payments.review',
        'POST /api/admin/payments/record-capture' => 'refunds.record',
        'POST /api/admin/payment-reviews/investigate' => 'payments.review',
        'POST /api/admin/payment-reviews/resolve' => 'payments.review',
        'POST /api/admin/refunds/request' => 'refunds.request',
        'POST /api/admin/refunds/approve' => 'refunds.approve',
        'POST /api/admin/refunds/cancel' => 'refunds.approve',
        'POST /api/admin/refunds/mark-processing' => 'refunds.record',
        'POST /api/admin/refunds/record-result' => 'refunds.record',
        'POST /api/admin/refunds/record-external' => 'refunds.record',
        'GET /admin' => 'bookings.view',
        'GET /api/admin/dashboard' => 'bookings.view',
        'GET /admin/bookings' => 'bookings.view',
        'GET /api/admin/bookings' => 'bookings.view',
        'GET /api/admin/bookings/detail' => 'bookings.view',
        'GET /admin/price-rules' => 'catalog.manage',
        'GET /api/admin/price-rules' => 'catalog.manage',
        'POST /api/admin/price-rules' => 'catalog.manage',
        'POST /api/admin/price-rules/deactivate' => 'catalog.manage',
        'GET /admin/concessions' => 'catalog.manage',
        'GET /api/admin/concessions' => 'catalog.manage',
        'POST /api/admin/concessions' => 'catalog.manage',
        'POST /api/admin/concessions/update' => 'catalog.manage',
        'GET /admin/audit-logs' => 'audit.view',
        'GET /api/admin/audit-logs' => 'audit.view',
        'GET /admin/failed-mails' => 'outbox.resend',
        'GET /api/admin/failed-mails' => 'outbox.resend',
        'POST /api/admin/failed-mails/retry' => 'outbox.resend',
        'GET /staff/checkin' => 'checkin.perform',
        'POST /api/staff/checkins' => 'checkin.perform',
    ],
];
