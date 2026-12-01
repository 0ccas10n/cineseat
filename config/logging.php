<?php

declare(strict_types=1);

// Đưa log Laravel vào cùng luồng error log của Apache.
return [
    'default' => 'errorlog',
    'channels' => [
        'errorlog' => [
            'driver' => 'errorlog',
        ],
    ],
];
