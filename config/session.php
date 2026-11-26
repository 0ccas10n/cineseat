<?php

declare(strict_types=1);

return [
    'driver' => 'database',
    'connection' => 'mysql',
    'table' => 'sessions',
    'cookie' => 'cinema_session',
    'lifetime' => 1440,
    'http_only' => true,
    'same_site' => 'lax',
    'path' => '/',
    'secure' => getenv('CINEMA_APP_ENV') === 'production',
];
