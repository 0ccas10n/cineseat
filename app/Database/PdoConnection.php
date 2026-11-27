<?php

declare(strict_types=1);

namespace App\Database;

use PDO;

/**
 * Cầu nối tạm (P7, Q-P7-7): connection Laravel cho code còn sở hữu PDO của `App\Core\Database`.
 *
 * shortcut: xóa khi PaymentService chuyển sang Laravel (P8).
 */
final class PdoConnection
{
    /**
     * Mượn đúng PDO đang mở transaction của code cũ. Không có reconnector: mất kết nối thì ném, không
     * chạy lại câu ghi trên PDO khác (Laravel tự chạy lại khi bộ đếm transaction của nó bằng 0).
     */
    public static function borrow(PDO $pdo): UtcMySqlConnection
    {
        return new UtcMySqlConnection($pdo, '', '', ['driver' => 'mysql', 'name' => 'legacy-pdo']);
    }
}
