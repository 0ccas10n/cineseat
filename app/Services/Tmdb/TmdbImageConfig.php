<?php

declare(strict_types=1);

namespace App\Services\Tmdb;

use Illuminate\Contracts\Cache\Repository;

/**
 * URL ảnh TMDB = `images.secure_base_url` + size có trong danh sách TMDB công bố + `file_path` (Q15). Không có host
 * hay size viết sẵn; ảnh được hotlink, không tải về.
 */
final class TmdbImageConfig
{
    private const CACHE_KEY = 'tmdb.images';
    private const CACHE_SECONDS = 86400;
    /** `movies.poster_path`, `movies.backdrop_path` là VARCHAR(500). */
    private const MAX_URL_LENGTH = 500;
    private const BASE_PATTERN = '#\Ahttps://[A-Za-z0-9.-]+(:[0-9]{1,5})?/([A-Za-z0-9._~-]+/)*\z#D';
    private const SIZE_PATTERN = '/\A(w[1-9][0-9]{0,4}|original)\z/D';
    private const FILE_PATTERN = '#\A/[A-Za-z0-9_-]+\.(jpg|jpeg|png|svg)\z#D';

    public function __construct(
        private readonly TmdbClient $client,
        private readonly Repository $cache,
        private readonly int $posterMinWidth,
        private readonly int $backdropMinWidth
    ) {
    }

    /** @return ?string null khi không có ảnh hoặc `file_path` lạ @throws TmdbException */
    public function posterUrl(mixed $filePath): ?string
    {
        return $this->url($filePath, 'poster_sizes', $this->posterMinWidth);
    }

    /** @throws TmdbException */
    public function backdropUrl(mixed $filePath): ?string
    {
        return $this->url($filePath, 'backdrop_sizes', $this->backdropMinWidth);
    }

    private function url(mixed $filePath, string $sizeList, int $minWidth): ?string
    {
        if (!is_string($filePath) || preg_match(self::FILE_PATTERN, $filePath) !== 1) {
            return null;
        }
        $images = $this->images();
        $url = $images['base'] . $this->pick($images[$sizeList], $minWidth) . $filePath;

        return strlen($url) > self::MAX_URL_LENGTH ? null : $url;
    }

    /**
     * Size `w<n>` nhỏ nhất đạt bề rộng tối thiểu; không có thì `w` lớn nhất, rồi `original`.
     *
     * @param non-empty-list<string> $sizes
     */
    private function pick(array $sizes, int $minWidth): string
    {
        $widths = [];
        foreach ($sizes as $size) {
            if ($size !== 'original') {
                $widths[(int) substr($size, 1)] = $size;
            }
        }
        if ($widths === []) {
            return 'original';
        }
        ksort($widths);
        foreach ($widths as $width => $size) {
            if ($width >= $minWidth) {
                return $size;
            }
        }

        return $widths[array_key_last($widths)];
    }

    /**
     * Chỉ cache cấu hình đã kiểm, để một response hỏng không kẹt 24 giờ.
     *
     * @return array{base:string,poster_sizes:non-empty-list<string>,backdrop_sizes:non-empty-list<string>}
     * @throws TmdbException
     */
    private function images(): array
    {
        $cached = $this->cache->get(self::CACHE_KEY);
        if (is_array($cached)) {
            return $cached;
        }
        $raw = $this->client->configuration()['images'] ?? null;
        $base = is_array($raw) ? ($raw['secure_base_url'] ?? null) : null;
        if (!is_string($base) || preg_match(self::BASE_PATTERN, $base) !== 1) {
            throw TmdbException::of(TmdbException::UNAVAILABLE);
        }
        $images = ['base' => $base];
        foreach (['poster_sizes', 'backdrop_sizes'] as $list) {
            $sizes = is_array($raw[$list] ?? null) ? array_values(array_filter(
                $raw[$list],
                static fn (mixed $size): bool => is_string($size) && preg_match(self::SIZE_PATTERN, $size) === 1
            )) : [];
            if ($sizes === []) {
                throw TmdbException::of(TmdbException::UNAVAILABLE);
            }
            $images[$list] = $sizes;
        }
        $this->cache->put(self::CACHE_KEY, $images, self::CACHE_SECONDS);

        return $images;
    }
}
