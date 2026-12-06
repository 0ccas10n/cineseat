<?php

declare(strict_types=1);

namespace App\Services\Auth;

/**
 * Không lấy được danh tính từ Google (lỗi mạng, HTTP lỗi, dữ liệu thiếu). Thông điệp chỉ là mã lý do, không mang code,
 * token hay secret, và không nối exception gốc vì message của HTTP client có thể chứa dữ liệu request.
 */
final class GoogleOAuthException extends \RuntimeException
{
}
