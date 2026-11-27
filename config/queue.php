<?php

declare(strict_types=1);

// Hàng đợi chỉ phục vụ email xác nhận đơn: bảng `jobs` cùng database và cùng connection với giao dịch thanh toán.
return [
    'default' => 'database',
    'connections' => [
        'database' => [
            'driver' => 'database',
            'connection' => null,
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 120,
            'after_commit' => false,
        ],
    ],
    'failed' => [
        'driver' => 'database-uuids',
        'database' => 'mysql',
        'table' => 'failed_jobs',
    ],
];
