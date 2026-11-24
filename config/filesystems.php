<?php

declare(strict_types=1);

return [
    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            // Tắt route /storage/{path} khi APP_KEY có thể rỗng, xem lại ở P4/P8 nếu cần phục vụ file.
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],
    ],
];
