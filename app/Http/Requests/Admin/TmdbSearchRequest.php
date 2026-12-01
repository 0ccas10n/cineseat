<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use InvalidArgumentException;

/** Query của `GET /api/admin/tmdb/search`. */
final class TmdbSearchRequest extends AdminFormRequest
{
    private const MAX_TEXT_LENGTH = 100;
    private const MAX_PAGE = 500;

    protected bool $noStore = true;

    protected function parse(): array
    {
        $text = $this->query->all()['q'] ?? null;
        if (!is_string($text) || !mb_check_encoding($text, 'UTF-8') || preg_match('/[\p{C}\p{Zl}\p{Zp}]/u', $text) !== 0) {
            throw new InvalidArgumentException('q must be a single line of text.');
        }
        $text = trim($text);
        $page = $this->queryPositiveInt('page', 1);
        if ($text === '' || mb_strlen($text) > self::MAX_TEXT_LENGTH || $page > self::MAX_PAGE) {
            throw new InvalidArgumentException('q or page is outside the supported range.');
        }

        return ['text' => $text, 'page' => $page];
    }

    public function searchText(): string
    {
        return $this->parsed('text');
    }

    public function page(): int
    {
        return $this->parsed('page');
    }
}
