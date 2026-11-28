<?php

declare(strict_types=1);

namespace App\Http\Responses;

/** Body 503 chung khi không dựng được trang: không phụ thuộc view, DB hay phiên. */
final class UnavailableResponse
{
    // `public/index.php` in hằng này trước khi boot Laravel.
    public const HTML = '<!DOCTYPE html><html lang="vi"><head><meta charset="utf-8">'
        . '<title>503 — Service Unavailable</title></head><body>'
        . '<h1>503</h1><p>Dịch vụ tạm thời không sẵn sàng. Vui lòng thử lại sau.</p>'
        . '</body></html>';
}
