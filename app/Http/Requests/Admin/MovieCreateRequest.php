<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Services\AdminMovieService;

/** Form tạo phim: không nhận trường được bảo vệ, đủ mười một trường dạng chuỗi. */
final class MovieCreateRequest extends AdminFormRequest
{
    /** Cột không ghi được qua API quản trị. */
    public const PROTECTED_FIELDS = [
        'id', 'slug', 'tmdb_id', 'backdrop_path', 'trailer_key',
        'metadata_locale', 'metadata_synced_at', 'created_at', 'updated_at',
    ];

    protected function parse(): array
    {
        $this->rejectFields(self::PROTECTED_FIELDS);

        return ['fields' => $this->postStrings(AdminMovieService::FORM_FIELDS)];
    }

    /** @return array<string,string> */
    public function fields(): array
    {
        return $this->parsed('fields');
    }
}
