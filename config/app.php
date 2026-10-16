<?php
declare(strict_types=1);

return [
    'app_env'    => getenv('CINEMA_APP_ENV') ?: 'development',
    'debug'      => getenv('CINEMA_APP_ENV') !== 'production',
    'timezone'   => 'Asia/Ho_Chi_Minh',
    'app_name'   => 'Cinema Booking',
    'app_url'    => getenv('CINEMA_APP_URL') ?: 'http://localhost:8080',
];