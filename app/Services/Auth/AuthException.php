<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * AuthException — abstract base cho tất cả exception lớp Auth.
 *
 * Mỗi subclass đại diện cho một loại lỗi nghiệp vụ mà controller (Batch B+1)
 * ánh xạ sang HTTP status code tương ứng. Batch B chỉ có service result /
 * exception; HTTP response chưa có ở đợt này.
 *
 * Không phụ thuộc framework / HTTP; chỉ là RuntimeException có statusCode()
 * trả về int để controller tham chiếu nếu cần.
 */
abstract class AuthException extends \RuntimeException
{
    abstract public function statusCode(): int;
}
