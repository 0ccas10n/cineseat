<?php

// Mọi script trong scripts/drill/ nạp file này trước khi làm gì: chỉ chạy trong stack diễn tập (compose.drill.yaml),
// để không script nào ghi nhầm DB dev hay DB test của stack verify.

declare(strict_types=1);

if (
    PHP_SAPI !== 'cli'
    || getenv('CINEMA_DRILL_STACK') !== '1'
    || getenv('CINEMA_DB_NAME') !== 'cinema_booking_test'
    || getenv('CINEMA_APP_ENV') !== 'test'
) {
    fwrite(STDERR, "[drill] REFUSED: chỉ chạy trong stack diễn tập (CINEMA_DRILL_STACK=1, cinema_booking_test, env test).\n");
    exit(2);
}
