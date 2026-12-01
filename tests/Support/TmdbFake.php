<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use RuntimeException;

/**
 * TMDB giả gắn vào `Factory`: cấu hình ảnh, tìm kiếm, chi tiết phim theo ngôn ngữ. Không gọi mạng thật. Dữ liệu
 * khai sau đè dữ liệu khai trước.
 */
final class TmdbFake
{
    public const IMAGE_BASE = 'https://img.example.test/p/';

    /** @var array<string,array<string,mixed>> khóa "<id>|<ngôn ngữ>" */
    private array $movies = [];
    /** @var array<string,mixed> */
    private array $search = ['total_pages' => 0, 'results' => []];
    /** Khác null: mọi request trả status này. */
    public ?int $failStatus = null;
    public int $requests = 0;

    public static function attach(Factory $http): self
    {
        $fake = new self();
        $http->preventStrayRequests();
        $http->fake(function (Request $request) use ($fake, $http) {
            $fake->requests++;
            if ($fake->failStatus !== null) {
                return $http->response(['status_code' => 1], $fake->failStatus);
            }
            $path = (string) parse_url($request->url(), PHP_URL_PATH);
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            if ($path === '/3/configuration') {
                return $http->response(['images' => [
                    'secure_base_url' => self::IMAGE_BASE,
                    'poster_sizes' => ['w92', 'w500', 'original'],
                    'backdrop_sizes' => ['w300', 'w1280', 'original'],
                ]]);
            }
            if ($path === '/3/search/movie') {
                return $http->response($fake->search);
            }
            if (preg_match('#\A/3/movie/([0-9]+)\z#', $path, $matches) === 1) {
                $movie = $fake->movies[$matches[1] . '|' . ($query['language'] ?? '')] ?? null;

                return $movie === null ? $http->response(['status_code' => 34], 404) : $http->response($movie);
            }
            throw new RuntimeException('Path TMDB giả không biết: ' . $path);
        });

        return $fake;
    }

    /** @param array<string,mixed> $document */
    public function movie(int $id, array $document, string $language = 'vi-VN'): void
    {
        $this->movies[$id . '|' . $language] = $document;
    }

    /** @param array<string,mixed> $document */
    public function search(array $document): void
    {
        $this->search = $document;
    }

    /** @return array<string,mixed> chi tiết phim đủ mọi trường, kèm `release_dates` và `videos` */
    public static function fullMovie(int $id): array
    {
        return [
            'id' => $id,
            'adult' => false,
            'title' => 'Ma Trận',
            'original_title' => 'The Matrix',
            'overview' => "Dòng một.\r\nDòng hai.",
            'runtime' => 136,
            'release_date' => '1999-03-31',
            'poster_path' => '/poster' . $id . '.jpg',
            'backdrop_path' => '/backdrop' . $id . '.jpg',
            'genres' => [['id' => 878, 'name' => 'Phim Giả Tượng'], ['id' => 28, 'name' => 'Phim Hành Động']],
            'release_dates' => ['results' => [
                ['iso_3166_1' => 'VN', 'release_dates' => [['certification' => 'T16', 'type' => 3]]],
            ]],
            'videos' => ['results' => [
                ['site' => 'YouTube', 'type' => 'Trailer', 'official' => false, 'key' => 'fan_key'],
                ['site' => 'YouTube', 'type' => 'Trailer', 'official' => true, 'key' => 'official_key-1'],
            ]],
        ];
    }
}
