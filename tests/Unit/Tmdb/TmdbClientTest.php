<?php

declare(strict_types=1);

namespace App\Tests\Unit\Tmdb;

use App\Services\Tmdb\TmdbClient;
use App\Services\Tmdb\TmdbException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Sleep;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** HTTP tới TMDB (M6): token chỉ ở header, mã lỗi cố định, retry hữu hạn. Không gọi mạng thật. */
final class TmdbClientTest extends TestCase
{
    private const TOKEN = 'fixture-token';

    private Factory $http;
    private int $calls = 0;

    protected function setUp(): void
    {
        Sleep::fake();
        $this->http = new Factory();
        $this->http->preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
    }

    public function test_sends_bearer_token_in_header_only(): void
    {
        $this->replies([[200, '{"results":[]}'], [200, '{"id":11}']]);

        $this->assertSame(['results' => []], $this->client()->search('Mưa đỏ', 2, 'vi-VN'));
        $this->assertSame(['id' => 11], $this->client()->movie(11, 'en-US', ['release_dates', 'videos']));

        [$search, $movie] = $this->http->recorded()->map(static fn (array $pair): Request => $pair[0])->all();
        foreach ([$search, $movie] as $request) {
            $this->assertSame(['Bearer ' . self::TOKEN], $request->header('Authorization'));
            $this->assertStringNotContainsString(self::TOKEN, $request->url());
            $this->assertSame('GET', $request->method());
        }
        $this->assertStringStartsWith('https://api.themoviedb.org/3/search/movie?', $search->url());
        $this->assertSame(['query' => 'Mưa đỏ', 'page' => '2', 'language' => 'vi-VN', 'include_adult' => 'false'],
            $this->query($search));
        $this->assertStringStartsWith('https://api.themoviedb.org/3/movie/11?', $movie->url());
        $this->assertSame(['language' => 'en-US', 'append_to_response' => 'release_dates,videos'], $this->query($movie));
    }

    /** @return array<string,array{0:string}> */
    public static function unusableTokens(): array
    {
        return ['trống' => [''], 'có khoảng trắng' => ['a b'], 'xuống dòng' => ["a\n"], 'ký tự ngoài ASCII' => ['tokén']];
    }

    #[DataProvider('unusableTokens')]
    public function test_blank_or_whitespace_token_is_not_configured_without_request(string $token): void
    {
        $this->replies([[200, '{}']]);

        $error = $this->fails(fn () => (new TmdbClient($token, $this->http))->configuration());

        $this->assertSame(['tmdb_not_configured', 503], [$error->reason(), $error->status()]);
        $this->http->assertNothingSent();
    }

    /** @return array<string,array{0:int,1:string,2:string,3:int}> */
    public static function failures(): array
    {
        return [
            'token sai' => [401, '{"status_code":7}', 'tmdb_unauthorized', 502],
            'không tìm thấy' => [404, '{"status_code":34}', 'tmdb_not_found', 404],
            'yêu cầu sai' => [400, '{}', 'tmdb_unavailable', 502],
            'lỗi máy chủ' => [500, '{}', 'tmdb_unavailable', 502],
            'chuyển hướng' => [302, '', 'tmdb_unavailable', 502],
            'không phải JSON' => [200, '<html>', 'tmdb_unavailable', 502],
            'JSON là danh sách' => [200, '[1,2]', 'tmdb_unavailable', 502],
            'JSON là chuỗi' => [200, '"x"', 'tmdb_unavailable', 502],
        ];
    }

    #[DataProvider('failures')]
    public function test_maps_status_to_reason(int $status, string $body, string $reason, int $code): void
    {
        $this->replies([[$status, $body], [$status, $body]]);

        $error = $this->fails(fn () => $this->client()->configuration());

        $this->assertSame([$reason, $code], [$error->reason(), $error->status()]);
    }

    public function test_retries_once_after_server_error(): void
    {
        $this->replies([[500, '{}'], [200, '{"images":{}}']]);

        $this->assertSame(['images' => []], $this->client()->configuration());
        $this->assertSame(2, $this->calls);
        Sleep::assertSleptTimes(1);
    }

    public function test_connection_failure_gives_up_after_two_attempts(): void
    {
        $this->http->fake(function (): never {
            $this->calls++;
            throw new ConnectionException('timeout Bearer ' . self::TOKEN);
        });

        $error = $this->fails(fn () => $this->client()->configuration());

        $this->assertSame('tmdb_unavailable', $error->reason());
        $this->assertSame(2, $this->calls);
        // Lỗi gốc của HTTP client có thể mang header: không được nối vào.
        $this->assertNull($error->getPrevious());
        $this->assertStringNotContainsString(self::TOKEN, $error->getMessage());
    }

    public function test_client_error_is_not_retried(): void
    {
        $this->replies([[401, '{}'], [200, '{}']]);

        $this->fails(fn () => $this->client()->configuration());

        $this->assertSame(1, $this->calls);
    }

    public function test_rate_limit_waits_once_then_succeeds(): void
    {
        $this->replies([[429, '{}'], [200, '{"id":1}']]);

        $this->assertSame(['id' => 1], $this->client()->configuration());
        $this->assertSame(2, $this->calls);
        Sleep::assertSleptTimes(1);
    }

    /** @return array<string,array{0:array<string,string>,1:int}> */
    public static function rateLimits(): array
    {
        return [
            'chờ quá lâu' => [['Retry-After' => '30'], 1],
            'ngày giờ' => [['Retry-After' => 'Wed, 02 Dec 2026 00:00:00 GMT'], 1],
            'vẫn 429 sau khi chờ' => [['Retry-After' => '2'], 2],
        ];
    }

    /** @param array<string,string> $headers */
    #[DataProvider('rateLimits')]
    public function test_rate_limit_gives_up(array $headers, int $attempts): void
    {
        $this->replies([[429, '{}', $headers], [429, '{}', $headers]]);

        $error = $this->fails(fn () => $this->client()->configuration());

        $this->assertSame(['tmdb_rate_limited', 429], [$error->reason(), $error->status()]);
        $this->assertSame($attempts, $this->calls);
    }

    private function client(): TmdbClient
    {
        return new TmdbClient(self::TOKEN, $this->http);
    }

    /** @param list<array{0:int,1:string,2?:array<string,string>}> $replies */
    private function replies(array $replies): void
    {
        $this->http->fake(function () use (&$replies) {
            $this->calls++;
            $reply = array_shift($replies) ?? $this->fail('Gọi TMDB nhiều hơn dự kiến.');

            return $this->http->response($reply[1], $reply[0], $reply[2] ?? []);
        });
    }

    private function fails(callable $action): TmdbException
    {
        try {
            $action();
        } catch (TmdbException $error) {
            return $error;
        }
        $this->fail('Phải ném TmdbException.');
    }

    /** @return array<string,string> */
    private function query(Request $request): array
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

        return $query;
    }
}
