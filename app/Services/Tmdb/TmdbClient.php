<?php

declare(strict_types=1);

namespace App\Services\Tmdb;

use Illuminate\Http\Client\Factory;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Gọi API TMDB v3 bằng "API Read Access Token" (Q15). Không DB, không cache.
 * Tài liệu: https://developer.themoviedb.org/
 */
final class TmdbClient
{
    public const API_URL = 'https://api.themoviedb.org/3';

    private const MAX_ATTEMPTS = 2;
    private const DEFAULT_WAIT_SECONDS = 1;
    /** Người dùng đang chờ trang: `Retry-After` dài hơn mức này thì báo lỗi ngay. */
    private const MAX_WAIT_SECONDS = 2;

    public function __construct(private readonly string $token, private readonly Factory $http)
    {
    }

    /** @return array<array-key,mixed> @throws TmdbException */
    public function configuration(): array
    {
        return $this->get('/configuration');
    }

    /** @return array<array-key,mixed> @throws TmdbException */
    public function search(string $text, int $page, string $language): array
    {
        return $this->get('/search/movie', [
            'query' => $text, 'page' => $page, 'language' => $language, 'include_adult' => 'false',
        ]);
    }

    /**
     * @param list<string> $append endpoint con gộp vào cùng một request
     * @return array<array-key,mixed>
     * @throws TmdbException
     */
    public function movie(int $tmdbId, string $language, array $append): array
    {
        $query = ['language' => $language];
        if ($append !== []) {
            $query['append_to_response'] = implode(',', $append);
        }

        return $this->get('/movie/' . $tmdbId, $query);
    }

    /**
     * Thử lại một lần khi lỗi kết nối, 5xx hoặc 429.
     *
     * @param array<string,string|int> $query
     * @return array<array-key,mixed>
     * @throws TmdbException
     */
    private function get(string $path, array $query = []): array
    {
        if (preg_match('/\A[\x21-\x7e]+\z/D', $this->token) !== 1) {
            throw TmdbException::of(TmdbException::NOT_CONFIGURED);
        }
        for ($attempt = 1; ; $attempt++) {
            $last = $attempt >= self::MAX_ATTEMPTS;
            $wait = self::DEFAULT_WAIT_SECONDS;
            try {
                $response = $this->http->timeout(5)->connectTimeout(3)->withoutRedirecting()
                    ->withUserAgent('cinema-booking')->acceptJson()->withToken($this->token)
                    ->get(self::API_URL . $path, $query);
            } catch (Throwable) {
                // Không nối exception gốc: message của HTTP client có thể mang header của request.
                if ($last) {
                    throw TmdbException::of(TmdbException::UNAVAILABLE);
                }
                Sleep::for($wait)->seconds();
                continue;
            }

            $status = $response->status();
            if ($status === 200) {
                return $this->decode($response->body());
            }
            if ($status === 429) {
                $header = $response->header('Retry-After');
                if ($header !== '') {
                    $wait = ctype_digit($header) ? (int) $header : self::MAX_WAIT_SECONDS + 1;
                }
                if ($last || $wait > self::MAX_WAIT_SECONDS) {
                    throw TmdbException::of(TmdbException::RATE_LIMITED);
                }
            } elseif ($status < 500 || $last) {
                throw TmdbException::of(match ($status) {
                    401 => TmdbException::UNAUTHORIZED,
                    404 => TmdbException::NOT_FOUND,
                    default => TmdbException::UNAVAILABLE,
                });
            }
            Sleep::for($wait)->seconds();
        }
    }

    /** @return array<array-key,mixed> @throws TmdbException */
    private function decode(string $body): array
    {
        $decoded = json_decode($body, true, 32);
        if (!is_array($decoded) || !str_starts_with(ltrim($body), '{')) {
            throw TmdbException::of(TmdbException::UNAVAILABLE);
        }

        return $decoded;
    }
}
