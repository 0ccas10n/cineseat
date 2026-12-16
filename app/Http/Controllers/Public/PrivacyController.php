<?php

// Trang chính sách quyền riêng tư; Google OAuth cần link công khai này để chuyển app sang production.

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Http\Responses\PublicResponses;
use Illuminate\Http\Response;

final class PrivacyController
{
    public function __invoke(): Response
    {
        return PublicResponses::html('privacy', [
            'page_title' => 'Chính sách quyền riêng tư — CINEVERSE',
            'page_description' => 'CINEVERSE thu thập dữ liệu gì và dùng vào việc gì.',
        ]);
    }
}
