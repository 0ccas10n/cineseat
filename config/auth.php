<?php

declare(strict_types=1);

use App\Models\User;

return [
    'defaults' => [
        'guard' => 'web',
    ],
    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],
    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => User::class,
        ],
    ],
    // Không nạp broker mặc định vì ứng dụng chưa có luồng đặt lại mật khẩu.
    'passwords' => null,
];
