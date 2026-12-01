<?php

declare(strict_types=1);

return [
    'default' => 'database',
    'stores' => [
        'database' => [
            'driver' => 'database',
            'connection' => 'mysql',
            'table' => 'cache',
            'lock_table' => 'cache_locks',
        ],
    ],
];
