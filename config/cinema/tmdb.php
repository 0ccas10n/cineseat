<?php

declare(strict_types=1);

/**
 * config/cinema/tmdb.php — nhập phim từ TMDB (M6, Q15).
 *
 * `read_token` là "API Read Access Token" của chủ dự án, chỉ đọc từ env; trống ⇒ tính năng nhập phim báo chưa cấu
 * hình, phần còn lại của ứng dụng không đổi. Host và size ảnh lấy từ `GET /configuration`; ở đây chỉ khai bề rộng
 * tối thiểu mong muốn để chọn trong danh sách size TMDB trả về.
 */
return [
    'read_token' => getenv('CINEMA_TMDB_READ_TOKEN') ?: '',
    'language' => 'vi-VN',
    'fallback_language' => 'en-US',
    // Poster lấy theo ngôn ngữ riêng (bản tiếng Anh); tên, mô tả, thể loại, trailer vẫn theo `language`.
    'poster_language' => 'en-US',
    'poster_min_width' => 500,
    'backdrop_min_width' => 1280,
];
