<?php

// Trang giới thiệu và ghi công nguồn dữ liệu phim.

declare(strict_types=1);

namespace App\Http\Controllers\Public;

use App\Http\Responses\PublicResponses;
use Illuminate\Http\Response;

final class AboutController
{
    public function __invoke(): Response
    {
        return PublicResponses::html('about', [
            'page_title' => 'Giới thiệu — Cinema Booking',
            'page_description' => 'Giới thiệu Cinema Booking và ghi công nguồn dữ liệu phim.',
        ]);
    }
}
