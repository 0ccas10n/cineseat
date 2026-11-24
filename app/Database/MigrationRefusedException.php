<?php

declare(strict_types=1);

namespace App\Database;

use RuntimeException;

// Báo lệnh Artisan bị từ chối trước khi nạp schema dump.
final class MigrationRefusedException extends RuntimeException
{
}
